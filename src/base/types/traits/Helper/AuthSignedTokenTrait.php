<?php

namespace PSFS\base\types\traits\Helper;

use PSFS\base\config\Config;
use PSFS\base\exception\SecurityException;
use PSFS\base\Request;
use PSFS\base\Security;
use PSFS\base\types\helpers\AdminTokenKey;
use PSFS\base\types\helpers\AuthThrottle;

/**
 * Signed PSFS tokens: the Authorization header (complex auth) and the admin cookie in the token format.
 * Used by AuthHelper, it needs encrypt()/decrypt() and the flow helpers of AuthFlowTrait and AuthTelemetryTrait.
 */
trait AuthSignedTokenTrait
{
    abstract public static function encrypt(string $data, string $key): string;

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
        if (!is_string($cookie) || !str_starts_with($cookie, static::COOKIE_TOKEN_PREFIX)) {
            return self::authTuple();
        }
        if (AuthThrottle::isLocked(null)) {
            self::logInvalidAuthInput('cookie_token_throttled');
            return self::authTuple();
        }
        $match = self::matchSignedToken(substr($cookie, strlen(static::COOKIE_TOKEN_PREFIX)), $admins);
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
            return static::COOKIE_TOKEN_PREFIX . self::generateToken($user, $password);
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
            $expiration = \DateTime::createFromFormat(static::EXPIRATION_TIMESTAMP_FORMAT, (string)$timestamp);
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
            'exp' => $timestamp->format(static::EXPIRATION_TIMESTAMP_FORMAT),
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
}
