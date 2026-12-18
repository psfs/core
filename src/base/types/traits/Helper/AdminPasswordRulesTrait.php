<?php

namespace PSFS\base\types\traits\Helper;

use PSFS\base\config\Config;
use PSFS\base\types\helpers\AuthHelper;

/**
 * Password quality and expiration rules for administrative accounts.
 *
 * Like AdminPasswordPolicy it uses PHP 7.2-compatible syntax because the frozen TKS copy still targets that runtime.
 */
trait AdminPasswordRulesTrait
{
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
        if (!is_string($password)) {
            return [t('The new password is invalid.')];
        }
        $errors = [];
        $length = function_exists('mb_strlen') ? mb_strlen($password, 'UTF-8') : strlen($password);
        if ($length < 10) {
            $errors[] = t('It must be at least 10 characters long.');
        }
        foreach (self::characterRules() as $rule) {
            if (preg_match($rule[0], $password) !== 1) {
                $errors[] = $rule[1];
            }
        }
        return $errors;
    }

    /**
     * @return array<int,array{0:string,1:string}> pattern the password must match and the message when it does not
     */
    private static function characterRules()
    {
        return [
            ['/\p{Lu}/u', t('It must include at least one uppercase letter.')],
            ['/\p{Ll}/u', t('It must include at least one lowercase letter.')],
            ['/[0-9]/', t('It must include at least one digit.')],
            ['/[\p{P}\p{S}]/u', t('It must include at least one special character.')],
        ];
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
}
