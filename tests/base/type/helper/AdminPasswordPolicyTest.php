<?php

namespace PSFS\tests\base\type\helper;

use PHPUnit\Framework\TestCase;
use PSFS\base\Cache;
use PSFS\base\types\helpers\AdminPasswordPolicy;
use PSFS\base\types\helpers\AuthHelper;

class AdminPasswordPolicyTest extends TestCase
{
    private string $adminsPath;
    private ?string $originalAdminsFile;

    protected function setUp(): void
    {
        $this->adminsPath = CONFIG_DIR . DIRECTORY_SEPARATOR . 'admins.json';
        $this->originalAdminsFile = is_file($this->adminsPath) ? file_get_contents($this->adminsPath) : null;
    }

    protected function tearDown(): void
    {
        if ($this->originalAdminsFile === null) {
            @unlink($this->adminsPath);
        } else {
            file_put_contents($this->adminsPath, $this->originalAdminsFile);
        }
    }

    public function testPasswordMustMeetLengthAndCharacterRequirements(): void
    {
        self::assertSame([], AdminPasswordPolicy::validateNewPassword('SecurePass9!'));
        self::assertNotEmpty(AdminPasswordPolicy::validateNewPassword('Short9!'));
        self::assertNotEmpty(AdminPasswordPolicy::validateNewPassword('lowercase9!'));
        self::assertNotEmpty(AdminPasswordPolicy::validateNewPassword('UPPERCASE9!'));
        self::assertNotEmpty(AdminPasswordPolicy::validateNewPassword('NoDigits!!X'));
        self::assertNotEmpty(AdminPasswordPolicy::validateNewPassword('NoSpecial99X'));
    }

    public function testExpirationCanBeScopedToConfiguredRoles(): void
    {
        $admin = ['profile' => AuthHelper::ADMIN_ID_TOKEN, 'password_changed_at' => 1000];
        $manager = ['profile' => AuthHelper::MANAGER_ID_TOKEN, 'password_changed_at' => 1000];
        $user = ['profile' => AuthHelper::USER_ID_TOKEN, 'password_changed_at' => 1000];

        self::assertTrue(AdminPasswordPolicy::isExpired($admin, 1, 'ADMIN', 1000 + 86401));
        self::assertFalse(AdminPasswordPolicy::isExpired($manager, 1, 'ADMIN', 1000 + 86401));
        self::assertTrue(AdminPasswordPolicy::isExpired($manager, 1, 'ADMIN,MANAGER', 1000 + 86401));
        self::assertTrue(AdminPasswordPolicy::isExpired($user, 1, null, 1000 + 86401));
        self::assertFalse(AdminPasswordPolicy::isExpired($admin, 2, null, 1000 + 86400));
    }

    public function testOnlyPasswordScreenBootstrapAndStaticAssetsRemainReachableAfterExpiry(): void
    {
        self::assertTrue(AdminPasswordPolicy::isAllowedWhileExpired('/admin/password/change'));
        self::assertTrue(AdminPasswordPolicy::isAllowedWhileExpired('/admin/api/v2/bootstrap'));
        self::assertTrue(AdminPasswordPolicy::isAllowedWhileExpired('/admin/assets/admin.js'));
        self::assertFalse(AdminPasswordPolicy::isAllowedWhileExpired('/admin/setup'));
        self::assertFalse(AdminPasswordPolicy::isAllowedWhileExpired('/admin/api/v2/users'));
    }

    public function testSelfServiceChangeValidatesOldPasswordConfirmationAndPolicyThenStoresModernHash(): void
    {
        $username = 'password-policy-test-admin';
        $current = 'CurrentPass8!';
        $next = 'NextSecurePass9!';
        $final = 'FinalSecurePass10#';
        Cache::getInstance()->storeData($this->adminsPath, [
            $username => [
                'hash' => sha1($username . $current),
                'profile' => AuthHelper::ADMIN_ID_TOKEN,
                'password_changed_at' => 100,
            ],
        ], Cache::JSONGZ, true);

        self::assertNotEmpty(AdminPasswordPolicy::changePassword($username, 'wrong', $next, $next));
        self::assertNotEmpty(AdminPasswordPolicy::changePassword($username, $current, $next, 'DifferentPass9!'));
        self::assertNotEmpty(AdminPasswordPolicy::changePassword($username, $current, $current, $current));
        self::assertNotEmpty(AdminPasswordPolicy::changePassword($username, $current, 'weak', 'weak'));

        $before = time();
        self::assertSame([], AdminPasswordPolicy::changePassword($username, $current, $next, $next));
        $admins = Cache::getInstance()->getDataFromFile($this->adminsPath, Cache::JSONGZ, true);
        self::assertSame(AuthHelper::ADMIN_ID_TOKEN, $admins[$username]['profile']);
        self::assertGreaterThanOrEqual($before, $admins[$username]['password_changed_at']);
        self::assertTrue(password_verify($username . $next, $admins[$username]['hash']));
        self::assertFalse(password_verify($username . $current, $admins[$username]['hash']));

        self::assertSame([], AdminPasswordPolicy::changePassword($username, $next, $final, $final));
        $admins = Cache::getInstance()->getDataFromFile($this->adminsPath, Cache::JSONGZ, true);
        self::assertTrue(password_verify($username . $final, $admins[$username]['hash']));
    }
}
