<?php

namespace PSFS\tests\base\controller;

use PHPUnit\Framework\TestCase;
use PSFS\base\Cache;
use PSFS\base\Request;
use PSFS\base\Security;
use PSFS\base\exception\ConfigException;
use PSFS\base\types\helpers\AuthHelper;
use PSFS\controller\ConfigController;
use PSFS\controller\AdminFrontendConfigController;
use PSFS\controller\AdminFrontendUsersController;
use PSFS\controller\UserController;
use PSFS\base\exception\ApiException;

class AdminAccessControlTest extends TestCase
{
    private string $adminsPath;
    private bool $adminsExisted = false;
    private string $adminsBackup = '';

    protected function setUp(): void
    {
        $this->adminsPath = CONFIG_DIR . DIRECTORY_SEPARATOR . 'admins.json';
        Security::setTest(false);
        Security::dropInstance();
        if (file_exists($this->adminsPath)) {
            $this->adminsExisted = true;
            $this->adminsBackup = (string)file_get_contents($this->adminsPath);
        }
    }

    protected function tearDown(): void
    {
        Security::dropInstance();
        if ($this->adminsExisted) {
            file_put_contents($this->adminsPath, $this->adminsBackup);
        } else {
            @unlink($this->adminsPath);
        }
    }

    public function testManagerCannotWriteAdminUsers(): void
    {
        $this->seedAdmins([
            'manager' => ['hash' => sha1('manager:pass'), 'profile' => AuthHelper::MANAGER_ID_TOKEN],
        ]);
        Security::getInstance()->updateAdmin('manager', AuthHelper::MANAGER_ID_TOKEN);

        $method = new \ReflectionMethod(UserController::class, 'assertSuperAdminUserAccess');

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(403);
        $method->invoke(null);
    }

    public function testManagerCannotWriteConfig(): void
    {
        $this->seedAdmins([
            'manager' => ['hash' => sha1('manager:pass'), 'profile' => AuthHelper::MANAGER_ID_TOKEN],
        ]);
        Security::getInstance()->updateAdmin('manager', AuthHelper::MANAGER_ID_TOKEN);

        $method = new \ReflectionMethod(ConfigController::class, 'assertSuperAdminConfigAccess');

        $this->expectException(ConfigException::class);
        $method->invoke(null);
    }

    public function testManagerCannotReadAdminSetup(): void
    {
        $this->seedAdmins([
            'manager' => ['hash' => sha1('manager:pass'), 'profile' => AuthHelper::MANAGER_ID_TOKEN],
        ]);
        Security::getInstance()->updateAdmin('manager', AuthHelper::MANAGER_ID_TOKEN);
        Request::getInstance()->setServer(['REQUEST_METHOD' => 'GET']);
        $controller = (new \ReflectionClass(UserController::class))->newInstanceWithoutConstructor();

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(403);
        $controller->adminers();
    }

    public function testInitialAdminSetupIsAvailableWhenNoAdminsExist(): void
    {
        @unlink($this->adminsPath);

        $method = new \ReflectionMethod(UserController::class, 'assertSuperAdminUserAccess');
        $method->invoke(null);
        $this->assertTrue(true);
    }

    public function testManagerCannotReadAdminConfig(): void
    {
        $this->seedAdmins([
            'manager' => ['hash' => sha1('manager:pass'), 'profile' => AuthHelper::MANAGER_ID_TOKEN],
        ]);
        Security::getInstance()->updateAdmin('manager', AuthHelper::MANAGER_ID_TOKEN);
        $controller = (new \ReflectionClass(ConfigController::class))->newInstanceWithoutConstructor();

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('Restricted area');
        $controller->config();
    }

    public function testManagerCannotReadAdminConfigApi(): void
    {
        $this->seedAdmins([
            'manager' => ['hash' => sha1('manager:pass'), 'profile' => AuthHelper::MANAGER_ID_TOKEN],
        ]);
        Security::getInstance()->updateAdmin('manager', AuthHelper::MANAGER_ID_TOKEN);
        $controller = (new \ReflectionClass(AdminFrontendConfigController::class))->newInstanceWithoutConstructor();

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('Restricted area');
        $controller->show();
    }

    public function testManagerCannotReadAdminUsersApi(): void
    {
        $this->seedAdmins([
            'manager' => ['hash' => sha1('manager:pass'), 'profile' => AuthHelper::MANAGER_ID_TOKEN],
        ]);
        Security::getInstance()->updateAdmin('manager', AuthHelper::MANAGER_ID_TOKEN);
        $controller = (new \ReflectionClass(AdminFrontendUsersController::class))->newInstanceWithoutConstructor();

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(403);
        $controller->index();
    }

    public function testSuperAdminCanWriteAdminUsersAndConfig(): void
    {
        $this->seedAdmins([
            'admin' => ['hash' => sha1('admin:pass'), 'profile' => AuthHelper::ADMIN_ID_TOKEN],
        ]);
        Security::getInstance()->updateAdmin('admin', AuthHelper::ADMIN_ID_TOKEN);

        $userMethod = new \ReflectionMethod(UserController::class, 'assertSuperAdminUserAccess');
        $userMethod->invoke(null);
        $this->assertTrue(true);

        $configMethod = new \ReflectionMethod(ConfigController::class, 'assertSuperAdminConfigAccess');
        $configMethod->invoke(null);
        $this->assertTrue(true);
    }

    public function testSetupAllowsBootstrapWhenNoAdminProfileExists(): void
    {
        @unlink($this->adminsPath);
        Security::getInstance()->updateAdmin('manager', AuthHelper::MANAGER_ID_TOKEN);

        $method = new \ReflectionMethod(UserController::class, 'assertSuperAdminUserAccess');
        $method->invoke(null);
        $this->assertTrue(true);
    }

    public function testConfigIsDeniedWhenNoAdminProfileExists(): void
    {
        @unlink($this->adminsPath);
        Security::getInstance()->updateAdmin('manager', AuthHelper::MANAGER_ID_TOKEN);
        $controller = (new \ReflectionClass(ConfigController::class))->newInstanceWithoutConstructor();

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('Restricted area');
        $controller->config();
    }

    public function testConfigApiIsDeniedWhenNoAdminProfileExists(): void
    {
        @unlink($this->adminsPath);
        Security::getInstance()->updateAdmin('manager', AuthHelper::MANAGER_ID_TOKEN);
        $controller = (new \ReflectionClass(AdminFrontendConfigController::class))->newInstanceWithoutConstructor();

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('Restricted area');
        $controller->show();
    }

    public function testUsersApiIsDeniedWhenNoAdminProfileExists(): void
    {
        @unlink($this->adminsPath);
        Security::getInstance()->updateAdmin('manager', AuthHelper::MANAGER_ID_TOKEN);
        $controller = (new \ReflectionClass(AdminFrontendUsersController::class))->newInstanceWithoutConstructor();

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(403);
        $controller->index();
    }

    private function seedAdmins(array $admins): void
    {
        Cache::getInstance()->storeData($this->adminsPath, $admins, Cache::JSONGZ, true);
    }
}
