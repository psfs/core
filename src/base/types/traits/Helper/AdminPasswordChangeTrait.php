<?php

namespace PSFS\base\types\traits\Helper;

use PSFS\base\types\helpers\AdminFileHelper;
use PSFS\base\types\helpers\AdminPasswordHasher;

/**
 * Change of the password of an administrator. It needs validateNewPassword() (AdminPasswordRulesTrait) and
 * getAdmins() of the class using it.
 *
 * Like AdminPasswordPolicy it uses PHP 7.2-compatible syntax because the frozen TKS copy still targets that runtime.
 */
trait AdminPasswordChangeTrait
{
    public static function changePassword($username, $currentPassword, $newPassword, $confirmation)
    {
        $admins = self::getAdmins();
        $error = self::credentialError($admins, $username, $currentPassword)
            ?? self::confirmationError($currentPassword, $newPassword, $confirmation);
        if (null !== $error) {
            return [$error];
        }
        $errors = self::validateNewPassword($newPassword);
        if ($errors) {
            return $errors;
        }

        $admins[$username]['hash'] = AdminPasswordHasher::hash($username, $newPassword);
        $admins[$username]['password_changed_at'] = time();
        AdminFileHelper::store($admins);
        return [];
    }

    /**
     * @return string|null why the account or its current password cannot be validated
     */
    private static function credentialError(array $admins, $username, $currentPassword)
    {
        if (!is_string($username) || !isset($admins[$username]) || !is_array($admins[$username])) {
            return t('The administrator account could not be validated.');
        }
        $hash = (string)($admins[$username]['hash'] ?? '');
        if (!is_string($currentPassword) || !self::verifyPassword($username, $currentPassword, $hash)) {
            return t('The current password is incorrect.');
        }
        return null;
    }

    /**
     * @return string|null why the new password and its confirmation are not acceptable
     */
    private static function confirmationError($currentPassword, $newPassword, $confirmation)
    {
        if (!is_string($newPassword) || !is_string($confirmation) || !hash_equals($newPassword, $confirmation)) {
            return t('The confirmation does not match the new password.');
        }
        if (hash_equals($currentPassword, $newPassword)) {
            return t('The new password must be different from the current password.');
        }
        return null;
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
}
