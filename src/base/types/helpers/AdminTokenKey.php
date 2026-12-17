<?php

namespace PSFS\base\types\helpers;

use PSFS\base\config\Config;
use PSFS\base\exception\SecurityException;
use PSFS\base\Security;

/**
 * Key that signs and verifies the PSFS token and the JWT of an administrator.
 *
 * A user whose password is still stored as the historical sha1 keeps using that hash as key, so the tokens that
 * clients already hold stay valid. A user with a password_hash digest gets a key derived from the digest and the
 * server secret (auth.cookie.secret): reading admins.json is not enough to forge a token any more. Without that
 * secret the digest itself is the key.
 */
final class AdminTokenKey
{
    private const COOKIE_SECRET = 'auth.cookie.secret';

    /**
     * @param array<string,mixed> $profile entry of the user in admins.json
     */
    public static function forVerification(string $user, array $profile): string
    {
        $hash = (string)($profile['hash'] ?? '');
        return '' === $hash || AdminPasswordHasher::isLegacy($hash) ? $hash : self::derive($user, $hash);
    }

    /**
     * Key to mint a token for $user knowing the password, the same one forVerification returns.
     * @throws SecurityException when the user exists and the password is wrong
     */
    public static function forSigning(string $user, string $password, ?array $admins = null): string
    {
        $admins ??= Security::getInstance()->getAdmins();
        $hash = (string)($admins[$user]['hash'] ?? '');
        if ('' === $hash || AdminPasswordHasher::isLegacy($hash)) {
            return sha1($user . $password);
        }
        if (!password_verify($user . $password, $hash)) {
            throw new SecurityException(t('Invalid credentials'));
        }
        return self::derive($user, $hash);
    }

    private static function derive(string $user, string $hash): string
    {
        $secret = Config::getParam(self::COOKIE_SECRET);
        if (!is_string($secret) || 1 !== preg_match('/\A[a-f0-9]{64}\z/i', $secret)) {
            return $hash;
        }
        return hash_hmac('sha256', 'psfs-token|' . $user . '|' . $hash, (string)hex2bin($secret));
    }
}
