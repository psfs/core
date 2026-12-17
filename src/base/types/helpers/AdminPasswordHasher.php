<?php

namespace PSFS\base\types\helpers;

use PSFS\base\Logger;
use PSFS\base\Security;

/**
 * Credential hashes of config/admins.json.
 *
 * New and changed passwords are stored with password_hash (bcrypt/argon2 through PASSWORD_DEFAULT) over
 * "<user><password>". The historical sha1("<user><password>") is still verified, and a successful login with it
 * upgrades the stored hash (auth.password.migrate_on_login=false keeps it, deprecated).
 * auth.password.legacy_hash=true makes new passwords be stored as sha1 again, for projects that still share
 * admins.json with something that only understands it (deprecated).
 */
final class AdminPasswordHasher
{
    public static function hash(string $user, string $password): string
    {
        if (CompatHelper::legacyEnabled(
            'auth.password.legacy_hash',
            false,
            'auth.password.legacy_hash=true stores administrator passwords as an unsalted sha1; this switch will be removed'
        )) {
            return sha1($user . $password);
        }
        $hash = password_hash($user . $password, PASSWORD_DEFAULT);
        return is_string($hash) ? $hash : sha1($user . $password);
    }

    public static function isLegacy(string $hash): bool
    {
        return '' !== $hash && 0 === (password_get_info($hash)['algo'] ?? 0);
    }

    /**
     * @param array<string,array<string,mixed>> $admins
     * @return array<string,array<string,mixed>>|null null when the stored hash is not the one that was verified
     */
    public static function upgradedAdmins(array $admins, string $user, string $password, string $verifiedLegacyHash): ?array
    {
        if (($admins[$user]['hash'] ?? null) !== $verifiedLegacyHash) {
            return null;
        }
        $admins[$user]['hash'] = self::hash($user, $password);
        return $admins;
    }

    /**
     * Rewrites the stored sha1 of a user whose password has just been verified. Never runs in unit tests or when the
     * file no longer holds the hash that was verified (somebody else changed it in the meantime).
     */
    public static function upgradeStoredHash(string $user, string $password, string $verifiedLegacyHash): void
    {
        if (SecurityHelper::isTest() || !CompatHelper::flag('auth.password.migrate_on_login', true)) {
            return;
        }
        try {
            $upgraded = self::upgradedAdmins(Security::getInstance()->getAdmins(), $user, $password, $verifiedLegacyHash);
            if (null !== $upgraded) {
                AdminFileHelper::store($upgraded);
            }
        } catch (\Throwable $exception) {
            Logger::log('[AdminPasswordHasher] hash upgrade failed: ' . $exception->getMessage(), LOG_WARNING, null, false, LogHelper::CHANNEL_SECURITY);
        }
    }
}
