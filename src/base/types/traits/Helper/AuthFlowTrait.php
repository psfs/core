<?php

namespace PSFS\base\types\traits\Helper;

use Firebase\JWT\JWT;
use PSFS\base\Request;
use PSFS\base\types\helpers\AdminPasswordHasher;
use PSFS\base\types\helpers\AuthHelper;
use PSFS\base\types\helpers\AuthThrottle;
use Throwable;

trait AuthFlowTrait
{
    /** bcrypt hash of a random string, only used to spend the verification time for unknown users */
    private const DUMMY_PASSWORD_HASH = '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';

    /**
     * @param string|null $authorization
     * @param string $scheme
     * @return string|null
     */
    private static function extractAuthorizationToken(?string $authorization, string $scheme): ?string
    {
        if (null === $authorization || '' === trim($authorization)) {
            return null;
        }
        $pattern = 'basic' === strtolower($scheme)
            ? '/^Basic\s+(.+)$/i'
            : '/^Bearer\s+(.+)$/i';
        if (preg_match($pattern, $authorization, $matches) !== 1) {
            return null;
        }
        $token = trim((string)($matches[1] ?? ''));
        return '' === $token ? null : $token;
    }

    private static function resolveBasicCredentials(?string $user, ?string $pass, array $admins): array
    {
        $request = Request::getInstance();
        $candidateUser = $user ?: $request->getServer('PHP_AUTH_USER');
        $candidatePass = $pass ?: $request->getServer('PHP_AUTH_PW');
        if (self::shouldTryCookieCredentials($candidateUser, $admins)) {
            [$cookieUser, $cookiePass] = self::getAdminFromCookie();
            if (null !== $cookieUser) {
                $candidateUser = $cookieUser;
                $candidatePass = $cookiePass;
            }
        }
        return [is_string($candidateUser) ? $candidateUser : null, is_string($candidatePass) ? $candidatePass : null];
    }

    private static function shouldTryCookieCredentials(?string $user, array $admins): bool
    {
        return null === $user || (array_key_exists($user, $admins) && empty($admins[$user]));
    }

    private static function validateAdminHash(?string $user, ?string $pass, array $profile): array
    {
        if (null === $user || null === $pass) {
            return self::authTuple();
        }
        $storedHash = (string)($profile['hash'] ?? '');
        if ('' === $storedHash) {
            return self::authTuple();
        }
        $legacyHash = sha1($user . $pass);
        if (self::isPasswordHash($storedHash)) {
            return password_verify($user . $pass, $storedHash)
                ? self::acceptedCredentials($user, $storedHash)
                : self::rejectedCredentials($user, 'basic_hash_mismatch');
        }
        if (hash_equals($storedHash, $legacyHash)) {
            self::logLegacyFallbackUsage('basic_auth_legacy_sha1_hash');
            AdminPasswordHasher::upgradeStoredHash($user, $pass, $legacyHash);
            return self::acceptedCredentials($user, $legacyHash);
        }
        return self::rejectedCredentials($user, 'basic_hash_mismatch');
    }

    private static function acceptedCredentials(string $user, string $hash): array
    {
        AuthThrottle::recordSuccess($user);
        return self::authTuple($user, $hash);
    }

    private static function rejectedCredentials(?string $user, string $reason): array
    {
        self::logInvalidAuthInput($reason);
        AuthThrottle::recordFailure($user);
        return self::authTuple();
    }

    /**
     * An unknown user costs the same hashing work as a known one, so the response time does not reveal which
     * usernames exist. Only attempts that carry a password count as failures.
     */
    private static function rejectUnknownUser(?string $user, ?string $pass): array
    {
        if (null === $pass || '' === $pass) {
            return self::authTuple();
        }
        password_verify($user . $pass, self::DUMMY_PASSWORD_HASH);
        return self::rejectedCredentials($user, 'basic_unknown_user');
    }

    private static function extractCredentialsFromCookie(string $authCookie): array
    {
        if (str_starts_with($authCookie, self::COOKIE_TOKEN_PREFIX)) {
            // token format, checked by checkCookieToken(), it holds no credentials
            return self::authTuple();
        }
        $secret = AuthHelper::decryptCookieCredentials($authCookie);
        if (is_string($secret) && str_contains($secret, ':')) {
            [$user, $pass] = explode(':', $secret, 2);
            return self::authTuple($user, $pass);
        }

        // Read-only fallback for cookies written with the historical source key.
        $legacySecret = self::decrypt($authCookie, AuthHelper::SESSION_TOKEN);
        if (is_string($legacySecret) && str_contains($legacySecret, ':')) {
            self::logLegacyFallbackUsage('cookie_key_session_token');
            [$user, $pass] = explode(':', $legacySecret, 2);
            return self::authTuple($user, $pass);
        }

        // Older installations also used ADMIN_ID_TOKEN as the cookie key.
        $legacySecret = self::decrypt($authCookie, AuthHelper::ADMIN_ID_TOKEN);
        if (is_string($legacySecret) && str_contains($legacySecret, ':')) {
            self::logLegacyFallbackUsage('cookie_key_admin_token');
            [$user, $pass] = explode(':', $legacySecret, 2);
            return self::authTuple($user, $pass);
        }
        self::logInvalidAuthInput('cookie_payload_invalid');
        return self::authTuple();
    }

    private static function decodeJwtPayloadWithoutVerification(string $token): ?array
    {
        try {
            $parts = explode('.', $token);
            if (count($parts) < 2) {
                self::logInvalidAuthInput('jwt_parts_invalid');
                return null;
            }
            $payload = json_decode(JWT::urlsafeB64Decode($parts[1]), true);
            if (!is_array($payload)) {
                self::logInvalidAuthInput('jwt_payload_invalid_json');
                return null;
            }
            return $payload;
        } catch (Throwable) {
            self::logInvalidAuthInput('jwt_payload_decode_exception');
            return null;
        }
    }

    private static function isValidComplexTokenPayload(
        ?string $user,
        ?string $timestamp,
        ?string $userAgent,
        string $requestUserAgent
    ): bool {
        if (null === $user || null === $timestamp) {
            return false;
        }
        if (null === $userAgent || $userAgent !== $requestUserAgent) {
            self::logInvalidAuthInput('complex_user_agent_mismatch');
            return false;
        }
        return true;
    }

    private static function extractRequestUserAgent(): string
    {
        return array_key_exists('HTTP_USER_AGENT', $_SERVER) ? (string)$_SERVER['HTTP_USER_AGENT'] : 'psfs';
    }

    private static function authTuple(?string $user = null, ?string $token = null): array
    {
        return [$user, $token];
    }

    private static function tokenTuple(
        ?string $user = null,
        ?string $timestamp = null,
        ?string $userAgent = null
    ): array {
        return [$user, $timestamp, $userAgent];
    }
}
