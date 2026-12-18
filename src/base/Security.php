<?php

namespace PSFS\base;

use PSFS\base\types\helpers\AdminFileHelper;
use PSFS\base\types\helpers\AuthHelper;
use PSFS\base\types\helpers\ResponseHelper;
use PSFS\base\types\traits\SecureTrait;
use PSFS\base\types\traits\Security\AdminAuthenticationTrait;
use PSFS\base\types\traits\Security\AdminRolesTrait;
use PSFS\base\types\traits\Security\FlashesTrait;
use PSFS\base\types\traits\Security\ProfileTrait;
use PSFS\base\types\traits\Security\SessionIdentityTrait;
use PSFS\base\types\traits\SingletonTrait;
use PSFS\base\types\traits\TestTrait;

/**
 * @package PSFS
 */
class Security
{
    // sha1('FLASHES')
    const FLASH_MESSAGE_TOKEN = '4680c68435db1bfbf17c3fcc4f7b39d2c6122504';
    const LOGGED_USER_TOKEN = '__U_T_L__';

    use SecureTrait;
    use SingletonTrait;
    use TestTrait;
    use ProfileTrait;
    use FlashesTrait;
    use AdminAuthenticationTrait;
    use AdminRolesTrait;
    use SessionIdentityTrait;

    /**
     * @var bool
     */
    private $authorized = false;

    /**
     * @var bool
     */
    private $checked = false;


    public function init()
    {
        $this->initSession();
        if (null === $this->getSessionKey('__FLASH_CLEAR__')) {
            $this->clearFlashes();
            $this->setSessionKey('__FLASH_CLEAR__', microtime(true));
        }
        $this->user = $this->readIdentityFromSession(AuthHelper::USER_ID_TOKEN);
        $this->admin = $this->readIdentityFromSession(AuthHelper::ADMIN_ID_TOKEN);
        if (null === $this->admin) {
            $this->checkAdmin();
        }
        $this->setLoaded(true);
    }

    /**
     * @return array
     */
    public function getAdmins(): array
    {
        AdminFileHelper::tightenOnce();
        $admins = Cache::getInstance()->getDataFromFile(
            CONFIG_DIR . DIRECTORY_SEPARATOR . 'admins.json',
            Cache::JSONGZ,
            true
        );
        return is_array($admins) ? $admins : [];
    }

    /**
     * @param string $user
     * @param string $pass
     * @param boolean $force
     *
     * @return bool
     */
    public function checkAdmin($user = null, $pass = null, $force = false)
    {
        Logger::log('Checking admin session', LOG_DEBUG, null, false, 'security');
        if (!$this->shouldCheckAdmin($force)) {
            return $this->authorized || self::isTest();
        }
        $admins = $this->getAdmins();
        if (empty($admins)) {
            return $this->authorized || self::isTest();
        }
        [$user, $token] = $this->resolveAdminCredentials($admins, $user, $pass);
        $this->authorizeAdminCredentials($admins, $user, $token, $pass);
        $this->checked = true;

        return $this->authorized || self::isTest();
    }

    private function shouldCheckAdmin(bool $force): bool
    {
        return ((!$this->authorized && !$this->checked) || $force);
    }

    /**
     * @return bool
     */
    public function canAccessRestrictedAdmin()
    {
        return (null !== $this->admin && !preg_match('/^\/admin\/login/i', (string)Request::requestUri())) || self::isTest();
    }

    /**
     *
     * @param string|null $route
     *
     * @return string|null
     * @throws exception\GeneratorException
     */
    public function notAuthorized($route)
    {
        return Template::getInstance()->render('notauthorized.html.twig', array(
            'route' => $route,
        ));
    }

    public function clearAdminAuthentication(): void
    {
        $this->authorized = false;
        $this->checked = false;
        $this->user = null;
        $this->admin = null;
        $this->setSessionKey(AuthHelper::USER_ID_TOKEN, null);
        $this->setSessionKey(AuthHelper::ADMIN_ID_TOKEN, null);
        ResponseHelper::setAuthHeaders(true);
        ResponseHelper::setCookieHeaders([
            [
                'name' => AuthHelper::generateProfileHash(),
                'value' => '',
                'expire' => time() - 3600,
                'httpOnly' => true,
                'path' => '/',
                'domain' => '',
            ],
        ]);
        $this->closeSession();
    }
}
