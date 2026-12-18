<?php

namespace PSFS\base\types\traits\Helper;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use PSFS\base\config\Config;
use PSFS\base\exception\SecurityException;
use PSFS\base\Logger;
use PSFS\base\Request;
use PSFS\base\types\helpers\AdminTokenKey;
use PSFS\base\types\helpers\AuthThrottle;
use Throwable;

/**
 * Bearer JWT authentication of the admins. Used by AuthHelper, it needs the flow helpers of AuthFlowTrait and
 * AuthTelemetryTrait.
 */
trait AuthJwtTrait
{
    public static function checkJwtAuth(array $admins)
    {
        $authorization = Request::getInstance()->getHeader('Authorization');
        if (empty($authorization)) {
            return self::authTuple();
        }
        $token = self::extractAuthorizationToken($authorization, 'bearer');
        if (null === $token) {
            return self::rejectJwt('jwt_invalid_authorization_header');
        }
        if (AuthThrottle::isLocked(null)) {
            return self::rejectJwt('jwt_throttled');
        }
        $payload = self::decodeJwtPayloadWithoutVerification($token);
        $failure = self::jwtPayloadFailure($payload, $admins);
        if (null !== $failure) {
            return self::rejectJwt($failure);
        }
        $subject = (string)$payload['sub'];
        return self::verifyJwt($token, $payload, $subject, (array)$admins[$subject]);
    }

    private static function rejectJwt(string $reason): array
    {
        self::logInvalidAuthInput($reason);
        return self::authTuple();
    }

    /**
     * @return string|null the reason to reject the unverified payload, null when it names a known admin with a hash
     */
    private static function jwtPayloadFailure(?array $payload, array $admins): ?string
    {
        if (!is_array($payload) || !array_key_exists('sub', $payload)) {
            return 'jwt_missing_subject';
        }
        $subject = (string)$payload['sub'];
        if (!array_key_exists($subject, $admins)) {
            return 'jwt_subject_not_found';
        }
        return '' === (string)(((array)$admins[$subject])['hash'] ?? '') ? 'jwt_hash_missing' : null;
    }

    private static function verifyJwt(string $token, array $payload, string $subject, array $profile): array
    {
        try {
            $algorithm = (string)Config::getParam('jwt.alg', 'HS256');
            $decoded = (array)JWT::decode($token, new Key(AdminTokenKey::forVerification($subject, $profile), $algorithm));
            if ($decoded !== $payload) {
                return self::rejectJwt('jwt_payload_mismatch');
            }
            self::assertJwtIsCurrent($decoded);
            return self::authTuple($subject, (string)$profile['hash']);
        } catch (Throwable $exception) {
            self::logInvalidAuthInput('jwt_decode_failure');
            AuthThrottle::recordFailure(null);
            Logger::log('[AuthInvalid] jwt_decode_failure:' . get_class($exception), LOG_WARNING, null, false, 'security');
            return self::authTuple();
        }
    }

    /**
     * @throws SecurityException when the token is not valid yet or has expired
     */
    private static function assertJwtIsCurrent(array $decoded): void
    {
        if (time() < (int)($decoded['iat'] ?? 0)) {
            throw new SecurityException(t('Token not valid yet'));
        }
        if (time() > (int)($decoded['exp'] ?? 0)) {
            throw new SecurityException(t('Token expired'));
        }
    }
}
