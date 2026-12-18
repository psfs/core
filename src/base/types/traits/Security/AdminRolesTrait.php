<?php

namespace PSFS\base\types\traits\Security;

use PSFS\base\types\helpers\AuthHelper;

/**
 * Role checks of the logged admin. The class using it must provide `getAdmins()` and `getAdmin()`.
 */
trait AdminRolesTrait
{
    abstract public function getAdmin();

    abstract public function getAdmins(): array;

    /**
     * @return mixed profile token of the logged admin in the admins file, null when nobody is logged in
     */
    private function loggedAdminProfile(): mixed
    {
        $logged = $this->getAdmin();
        $users = $this->getAdmins();
        if (is_array($logged) && array_key_exists('alias', $logged) && array_key_exists($logged['alias'], $users)) {
            return $users[$logged['alias']]['profile'];
        }
        return null;
    }

    private function checkAdminRole($role = AuthHelper::USER_ID_TOKEN)
    {
        $profile = $this->loggedAdminProfile();
        return null !== $profile && $role === $profile;
    }

    /**
     * @return bool
     */
    public function isSuperAdmin()
    {
        return $this->checkAdminRole(AuthHelper::ADMIN_ID_TOKEN);
    }

    /**
     * @return bool
     */
    public function isManager()
    {
        return $this->checkAdminRole(AuthHelper::MANAGER_ID_TOKEN);
    }

    /**
     * @return bool
     */
    public function isUser()
    {
        return $this->checkAdminRole();
    }
}
