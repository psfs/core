<?php

namespace PSFS\base\types\traits\Security;

use PSFS\base\Logger;

/**
 * Reads the identity (user or admin) kept in the session. The class using it must provide `hasSessionKey()` and
 * `getSessionKey()` (SecureTrait).
 */
trait SessionIdentityTrait
{
    abstract public function hasSessionKey(string $key);

    abstract public function getSessionKey(string $key);

    private function readIdentityFromSession(string $key): ?array
    {
        if (!$this->hasSessionKey($key)) {
            return null;
        }
        $data = $this->getSessionKey($key);
        if (is_array($data)) {
            return $data;
        }
        return is_string($data) && '' !== trim($data) ? $this->decodeStoredIdentity($data, $key) : null;
    }

    private function decodeStoredIdentity(string $data, string $key): ?array
    {
        $decoded = json_decode($data, true);
        if (is_array($decoded)) {
            return $decoded;
        }
        // Legacy compatibility: historic sessions were stored serialized.
        $legacyData = @unserialize($data, ['allowed_classes' => false]);
        if (is_array($legacyData)) {
            Logger::log('[LegacyFallback] session_serialized_' . $key, LOG_NOTICE, null, false, 'security');
            return $legacyData;
        }

        return null;
    }
}
