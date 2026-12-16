<?php

namespace PSFS\base\types\helpers;

use PSFS\base\Cache;
use PSFS\base\Security;
use PSFS\base\config\Config;

/**
 * Password quality and expiration rules for administrative accounts.
 *
 * This class deliberately uses PHP 7.2-compatible syntax because the frozen
 * TKS copy still targets that runtime.
 */
class AdminPasswordPolicy
{
    const CHANGE_PATH = '/admin/password/change';
    const BOOTSTRAP_PATH = '/admin/api/v2/bootstrap';

    public static function expirationDays()
    {
        $value = Config::getParam('security.expiration_days', null);
        if (is_int($value)) {
            return $value > 0 ? $value : 0;
        }
        if (is_string($value) && preg_match('/^[0-9]+$/D', trim($value))) {
            $days = (int)trim($value);
            return $days > 0 ? $days : 0;
        }
        return 0;
    }

    public static function validateNewPassword($password)
    {
        $errors = [];
        if (!is_string($password)) {
            return [t('The new password is invalid.')];
        }

        $length = function_exists('mb_strlen') ? mb_strlen($password, 'UTF-8') : strlen($password);
        if ($length < 10) {
            $errors[] = t('It must be at least 10 characters long.');
        }
        if (preg_match('/\p{Lu}/u', $password) !== 1) {
            $errors[] = t('It must include at least one uppercase letter.');
        }
        if (preg_match('/\p{Ll}/u', $password) !== 1) {
            $errors[] = t('It must include at least one lowercase letter.');
        }
        if (preg_match('/[0-9]/', $password) !== 1) {
            $errors[] = t('It must include at least one digit.');
        }
        if (preg_match('/[\p{P}\p{S}]/u', $password) !== 1) {
            $errors[] = t('It must include at least one special character.');
        }
        return $errors;
    }

    public static function isExpired(array $admin, $days, $roles = null, $now = null)
    {
        $days = (int)$days;
        if ($days <= 0 || !self::roleIsConfigured($admin['profile'] ?? null, $roles)) {
            return false;
        }
        $changedAt = $admin['password_changed_at'] ?? null;
        if (!is_numeric($changedAt) || (int)$changedAt <= 0) {
            return false;
        }
        $now = null === $now ? time() : (int)$now;
        return $now - (int)$changedAt >= $days * 86400;
    }

    public static function roleIsConfigured($profile, $roles = null)
    {
        if (!is_string($roles) || trim($roles) === '') {
            return true;
        }
        $configured = array_filter(array_map('trim', explode(',', strtoupper($roles))));
        if (!$configured) {
            return true;
        }

        $role = self::roleName($profile);
        $knownRoles = ['ADMIN', 'MANAGER', 'USER'];
        $recognized = array_values(array_intersect($configured, $knownRoles));
        if (!$recognized) {
            return true;
        }
        return in_array($role, $recognized, true);
    }

    public static function isCurrentAdminExpired()
    {
        $days = self::expirationDays();
        if ($days <= 0) {
            return false;
        }
        $identity = Security::getInstance()->getAdmin();
        $username = is_array($identity) ? ($identity['alias'] ?? null) : null;
        if (!is_string($username) || $username === '') {
            return false;
        }
        $admins = self::getAdmins();
        return isset($admins[$username]) && self::isExpired(
            $admins[$username],
            $days,
            Config::getParam('security.expiration_roles', null)
        );
    }

    /** Initialize legacy records once when expiration is enabled. */
    public static function initializeMissingDates()
    {
        if (self::expirationDays() <= 0) {
            return;
        }
        $admins = self::getAdmins();
        if (!$admins) {
            return;
        }
        $now = time();
        $changed = false;
        foreach ($admins as $username => $admin) {
            if (is_array($admin) && (!isset($admin['password_changed_at']) || !is_numeric($admin['password_changed_at']))) {
                $admins[$username]['password_changed_at'] = $now;
                $changed = true;
            }
        }
        if ($changed) {
            Cache::getInstance()->storeData(CONFIG_DIR . DIRECTORY_SEPARATOR . 'admins.json', $admins, Cache::JSONGZ, true);
        }
    }

    public static function isAllowedWhileExpired($route)
    {
        $path = parse_url((string)$route, PHP_URL_PATH);
        $path = is_string($path) ? preg_replace('#/{2,}#', '/', $path) : (string)$route;
        return $path === self::CHANGE_PATH
            || $path === self::BOOTSTRAP_PATH
            || strpos($path, '/admin/assets/') === 0;
    }

    public static function changePassword($username, $currentPassword, $newPassword, $confirmation)
    {
        $admins = self::getAdmins();
        if (!is_string($username) || !isset($admins[$username]) || !is_array($admins[$username])) {
            return [t('The administrator account could not be validated.')];
        }
        if (!is_string($currentPassword) || !self::verifyPassword($username, $currentPassword, (string)($admins[$username]['hash'] ?? ''))) {
            return [t('The current password is incorrect.')];
        }
        if (!is_string($newPassword) || !is_string($confirmation) || !hash_equals($newPassword, $confirmation)) {
            return [t('The confirmation does not match the new password.')];
        }
        if (hash_equals($currentPassword, $newPassword)) {
            return [t('The new password must be different from the current password.')];
        }
        $errors = self::validateNewPassword($newPassword);
        if ($errors) {
            return $errors;
        }

        $hash = password_hash($username . $newPassword, PASSWORD_DEFAULT);
        if (!is_string($hash) || $hash === '') {
            return [t('The new password could not be saved.')];
        }
        $admins[$username]['hash'] = $hash;
        $admins[$username]['password_changed_at'] = time();
        Cache::getInstance()->storeData(CONFIG_DIR . DIRECTORY_SEPARATOR . 'admins.json', $admins, Cache::JSONGZ, true);
        return [];
    }

    private static function verifyPassword($username, $password, $storedHash)
    {
        if ($storedHash === '') {
            return false;
        }
        $info = password_get_info($storedHash);
        if (!empty($info['algo'])) {
            return password_verify($username . $password, $storedHash);
        }
        return hash_equals($storedHash, sha1($username . $password));
    }

    private static function roleName($profile)
    {
        if ($profile === AuthHelper::ADMIN_ID_TOKEN) {
            return 'ADMIN';
        }
        if ($profile === AuthHelper::MANAGER_ID_TOKEN) {
            return 'MANAGER';
        }
        if ($profile === AuthHelper::USER_ID_TOKEN) {
            return 'USER';
        }
        return '';
    }

    private static function getAdmins()
    {
        $admins = Cache::getInstance()->getDataFromFile(
            CONFIG_DIR . DIRECTORY_SEPARATOR . 'admins.json',
            Cache::JSONGZ,
            true
        );
        return is_array($admins) ? $admins : [];
    }
}
