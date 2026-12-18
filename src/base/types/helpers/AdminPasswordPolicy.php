<?php

namespace PSFS\base\types\helpers;

use PSFS\base\Cache;
use PSFS\base\Security;
use PSFS\base\config\Config;
use PSFS\base\types\traits\Helper\AdminPasswordChangeTrait;
use PSFS\base\types\traits\Helper\AdminPasswordRulesTrait;

/**
 * Password quality and expiration rules for administrative accounts.
 *
 * This class deliberately uses PHP 7.2-compatible syntax because the frozen
 * TKS copy still targets that runtime.
 */
class AdminPasswordPolicy
{
    use AdminPasswordRulesTrait;
    use AdminPasswordChangeTrait;

    const CHANGE_PATH = '/admin/password/change';
    const BOOTSTRAP_PATH = '/admin/api/v2/bootstrap';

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
