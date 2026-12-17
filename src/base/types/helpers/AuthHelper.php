<?php

namespace PSFS\base\types\helpers;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use PSFS\base\config\Config;
use PSFS\base\exception\SecurityException;
use PSFS\base\Logger;
use PSFS\base\Request;
use PSFS\base\Security;
use PSFS\base\types\traits\Helper\AuthCryptoTrait;
use PSFS\base\types\traits\Helper\AuthFlowTrait;
use PSFS\base\types\traits\Helper\AuthTelemetryTrait;
use Throwable;

class AuthHelper
{
    use AuthCryptoTrait;
    use AuthFlowTrait;
    use AuthTelemetryTrait;

    const CRYPTO_VERSION_PREFIX = 'v2:';
    /** Prefix of the admin auth cookie that carries a signed token instead of the credentials */
    const COOKIE_TOKEN_PREFIX = 'tk1.';
    const CRYPTO_CIPHER = 'aes-256-gcm';
    const CRYPTO_TAG_LENGTH = 16;
    private const COOKIE_SECRET_CONFIG_PARAM = 'auth.cookie.secret';
    const USER_ID_TOKEN = '12dea96fec20593566ab75692c9949596833adc9';
    const MANAGER_ID_TOKEN = 'd033e22ae348aeb5660fc2140aec35850c4da997';
    const ADMIN_ID_TOKEN = '889a3a791b3875cfae413574b53da4bb8a90d53e';
    // Retained for the cookie name and read-only decryption of historical cookies.
    const SESSION_TOKEN = '659d0629624c0071863f3783e19608ffd9eb97e2';
    const EXPIRATION_TIMESTAMP_FORMAT = 'YmdHis';

    /**
     * @return array
     */
    public static function getAdminFromCookie(): array
    {
        $authCookie = Request::getInstance()->getCookie(self::generateProfileHash());
        if (empty($authCookie)) {
            return self::authTuple();
        }
        return self::extractCredentialsFromCookie((string)$authCookie);
    }

    /**
     * @param string $role
     * @return string
     */
    public static function generateProfileHash(?string $role = AuthHelper::SESSION_TOKEN): string
    {
        $role = is_string($role) && $role !== '' ? $role : self::SESSION_TOKEN;
        return substr($role, 0, 8);
    }

    public static function checkBasicAuth(?string $user = null, ?string $pass = null, ?array $admins = []): array
    {
        $admins = $admins ?? [];
        [$candidateUser, $candidatePass] = self::resolveBasicCredentials($user, $pass, $admins);
        if (null === $candidateUser) {
            return self::authTuple();
        }
        if (AuthThrottle::isLocked($candidateUser)) {
            self::logInvalidAuthInput('basic_throttled');
            return self::authTuple();
        }
        if (!array_key_exists((string)$candidateUser, $admins)) {
            return self::rejectUnknownUser($candidateUser, $candidatePass);
        }
        return self::validateAdminHash($candidateUser, $candidatePass, $admins[$candidateUser] ?? []);
    }

    public static function checkComplexAuth(array $admins)
    {
        $authorization = Request::getInstance()->getHeader('Authorization');
        $token = self::extractAuthorizationToken($authorization, 'basic');
        if (null === $token) {
            if (!empty($authorization)) {
                self::logInvalidAuthInput('complex_invalid_authorization_header');
            }
            return self::authTuple();
        }
        if (AuthThrottle::isLocked(null)) {
            self::logInvalidAuthInput('complex_throttled');
            return self::authTuple();
        }
        $match = self::matchSignedToken($token, $admins);
        if (null !== $match) {
            return $match;
        }
        self::logInvalidAuthInput('complex_token_rejected');
        AuthThrottle::recordFailure(null);
        return self::authTuple();
    }

    /**
     * Admin auth cookie in the token format (auth.cookie.store_password=false): the same signed token as the PSFS
     * token, so the cookie never holds the password. Cookies in the credentials format are read by getAdminFromCookie.
     */
    public static function checkCookieToken(array $admins): array
    {
        $cookie = Request::getInstance()->getCookie(self::generateProfileHash());
        if (!is_string($cookie) || !str_starts_with($cookie, self::COOKIE_TOKEN_PREFIX)) {
            return self::authTuple();
        }
        if (AuthThrottle::isLocked(null)) {
            self::logInvalidAuthInput('cookie_token_throttled');
            return self::authTuple();
        }
        $match = self::matchSignedToken(substr($cookie, strlen(self::COOKIE_TOKEN_PREFIX)), $admins);
        if (null !== $match) {
            return $match;
        }
        self::logInvalidAuthInput('cookie_token_rejected');
        AuthThrottle::recordFailure(null);
        return self::authTuple();
    }

    /**
     * @return string|false the cookie value, false when auth.cookie.secret is missing or invalid
     */
    public static function encryptCookieToken(string $user, string $password): false|string
    {
        if (null === self::getCookieEncryptionKey()) {
            return false;
        }
        try {
            return self::COOKIE_TOKEN_PREFIX . self::generateToken($user, $password);
        } catch (SecurityException) {
            return false;
        }
    }

    private static function matchSignedToken(string $token, array $admins): ?array
    {
        $requestUserAgent = self::extractRequestUserAgent();
        $now = new \DateTime('now', new \DateTimeZone('UTC'));
        foreach ($admins as $admin => $profile) {
            [$decodedUser, $timestamp, $userAgent] = self::decodeToken($token, AdminTokenKey::forVerification((string)$admin, (array)$profile));
            if (!self::isValidComplexTokenPayload($decodedUser, $timestamp, $userAgent, $requestUserAgent)) {
                continue;
            }
            $expiration = \DateTime::createFromFormat(self::EXPIRATION_TIMESTAMP_FORMAT, (string)$timestamp);
            if (false === $expiration) {
                self::logInvalidAuthInput('complex_invalid_expiration_timestamp');
                continue;
            }
            if ($decodedUser === $admin && $expiration > $now) {
                return self::authTuple($admin, (string)($profile['hash'] ?? null));
            }
        }
        return null;
    }

    public static function encrypt(string $data, string $key): string
    {
        $cipher = self::secureEncrypt($data, $key);
        if (false !== $cipher) {
            return self::CRYPTO_VERSION_PREFIX . $cipher;
        }
        return self::legacyEncrypt($data, $key);
    }

    public static function encryptCookieCredentials(string $data): false|string
    {
        $key = self::getCookieEncryptionKey();
        if (null === $key) {
            return false;
        }

        $payload = self::secureEncrypt($data, $key);
        return false === $payload ? false : self::CRYPTO_VERSION_PREFIX . $payload;
    }

    public static function decryptCookieCredentials(string $encryptedData): false|string
    {
        if (!str_starts_with($encryptedData, self::CRYPTO_VERSION_PREFIX)) {
            return false;
        }

        $key = self::getCookieEncryptionKey();
        if (null === $key) {
            return false;
        }

        return self::secureDecrypt(substr($encryptedData, strlen(self::CRYPTO_VERSION_PREFIX)), $key);
    }

    public static function decrypt(string $encrypted_data, string $key): false|string
    {
        if (str_starts_with($encrypted_data, self::CRYPTO_VERSION_PREFIX)) {
            $payload = substr($encrypted_data, strlen(self::CRYPTO_VERSION_PREFIX));
            $data = self::secureDecrypt($payload, $key);
            if (false !== $data) {
                return $data;
            }
            // Versioned payloads should not be reinterpreted by legacy XOR decrypt,
            // otherwise invalid random plaintext can bypass fallback detection.
            return false;
        }
        $legacyData = self::legacyDecrypt($encrypted_data, $key);
        if (false !== $legacyData) {
            self::logLegacyFallbackUsage('legacy_xor_decrypt');
        }

        return $legacyData;
    }

    private static function getCookieEncryptionKey(): ?string
    {
        $secret = Config::getParam(self::COOKIE_SECRET_CONFIG_PARAM);
        if (!is_string($secret) || preg_match('/\A[a-f0-9]{64}\z/i', $secret) !== 1) {
            return null;
        }

        $key = hex2bin($secret);
        return false === $key ? null : $key;
    }

    public static function generateToken(string $user, string $password, $userAgent = null): string
    {
        $tz = new \DateTimeZone('UTC');
        $timestamp = new \DateTime('now', $tz);
        $timestamp->modify(Config::getParam('auth.expiration', '+1 day'));
        if (null === $userAgent && array_key_exists('HTTP_USER_AGENT', $_SERVER)) {
            $userAgent = $_SERVER['HTTP_USER_AGENT'];
        }
        $data = [
            'sub' => $user,
            'exp' => $timestamp->format(self::EXPIRATION_TIMESTAMP_FORMAT),
            'ua' => $userAgent ?? 'psfs',
        ];
        return self::encrypt(json_encode($data), AdminTokenKey::forSigning($user, $password));
    }

    public static function decodeToken(string $token, string $password): array
    {
        $secret = self::decrypt($token, $password);
        if (false === $secret || '' === trim((string)$secret)) {
            self::logInvalidAuthInput('token_decrypt_failed');
            return self::tokenTuple();
        }
        if (self::isJson($secret)) {
            $payload = json_decode($secret, true);
            if (is_array($payload)) {
                $user = isset($payload['sub']) ? (string)$payload['sub'] : null;
                $timestamp = isset($payload['exp']) ? (string)$payload['exp'] : null;
                $userAgent = isset($payload['ua']) ? (string)$payload['ua'] : null;
                return self::tokenTuple($user, $timestamp, $userAgent);
            }
            self::logInvalidAuthInput('token_json_payload_invalid');
            return self::tokenTuple();
        }
        if (str_contains($secret, Security::LOGGED_USER_TOKEN)) {
            [$user, $timestamp, $userAgent] = array_pad(explode(Security::LOGGED_USER_TOKEN, $secret), 3, null);
            self::logLegacyFallbackUsage('token_payload_delimited');
            return self::tokenTuple($user, $timestamp, $userAgent);
        }
        self::logInvalidAuthInput('token_payload_unknown_format');
        return self::tokenTuple();
    }

    public static function checkJwtAuth(array $admins)
    {
        $authorization = Request::getInstance()->getHeader('Authorization');
        if (empty($authorization)) {
            return self::authTuple();
        }
        $token = self::extractAuthorizationToken($authorization, 'bearer');
        if (null === $token) {
            self::logInvalidAuthInput('jwt_invalid_authorization_header');
            return self::authTuple();
        }
        if (AuthThrottle::isLocked(null)) {
            self::logInvalidAuthInput('jwt_throttled');
            return self::authTuple();
        }
        $payload = self::decodeJwtPayloadWithoutVerification($token);
        if (!is_array($payload) || !array_key_exists('sub', $payload)) {
            self::logInvalidAuthInput('jwt_missing_subject');
            return self::authTuple();
        }
        $subject = (string)$payload['sub'];
        if (!array_key_exists($subject, $admins)) {
            self::logInvalidAuthInput('jwt_subject_not_found');
            return self::authTuple();
        }
        $profile = $admins[$subject] ?? [];
        $hash = (string)($profile['hash'] ?? '');
        if ('' === $hash) {
            self::logInvalidAuthInput('jwt_hash_missing');
            return self::authTuple();
        }
        try {
            $algorithm = (string)Config::getParam('jwt.alg', 'HS256');
            $decoded = (array)JWT::decode($token, new Key(AdminTokenKey::forVerification($subject, (array)$profile), $algorithm));
            if ($decoded !== $payload) {
                self::logInvalidAuthInput('jwt_payload_mismatch');
                return self::authTuple();
            }
            if (time() < (int)($decoded['iat'] ?? 0)) {
                throw new SecurityException(t('Token not valid yet'));
            }
            if (time() > (int)($decoded['exp'] ?? 0)) {
                throw new SecurityException(t('Token expired'));
            }
            return self::authTuple($subject, $hash);
        } catch (Throwable $exception) {
            self::logInvalidAuthInput('jwt_decode_failure');
            AuthThrottle::recordFailure(null);
            Logger::log('[AuthInvalid] jwt_decode_failure:' . get_class($exception), LOG_WARNING, null, false, 'security');
            return self::authTuple();
        }
    }
}
