<?php

namespace PSFS\base\types\helpers;

use PSFS\base\config\Config;
use PSFS\base\exception\SecurityException;
use PSFS\base\Request;
use PSFS\base\types\traits\Helper\AuthCryptoTrait;
use PSFS\base\types\traits\Helper\AuthFlowTrait;
use PSFS\base\types\traits\Helper\AuthJwtTrait;
use PSFS\base\types\traits\Helper\AuthSignedTokenTrait;
use PSFS\base\types\traits\Helper\AuthTelemetryTrait;

class AuthHelper
{
    use AuthCryptoTrait;
    use AuthFlowTrait;
    use AuthTelemetryTrait;
    use AuthSignedTokenTrait;
    use AuthJwtTrait;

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
}
