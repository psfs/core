<?php

namespace PSFS\tests\base\type\trait;

use PHPUnit\Framework\TestCase;
use PSFS\base\types\helpers\AuthHelper;
use PSFS\base\types\traits\Security\AdminRolesTrait;
use PSFS\base\types\traits\Security\SessionIdentityTrait;

class SecurityTraitsTest extends TestCase
{
    private function roles(?array $logged, array $admins): object
    {
        return new class($logged, $admins) {
            use AdminRolesTrait;

            public function __construct(private ?array $logged, private array $admins)
            {
            }

            public function getAdmin()
            {
                return $this->logged;
            }

            public function getAdmins(): array
            {
                return $this->admins;
            }
        };
    }

    private function admins(string $profile): array
    {
        return ['root' => ['hash' => 'h', 'profile' => $profile]];
    }

    public function testEachRoleIsRecognisedByTheProfileOfTheLoggedAdmin(): void
    {
        $super = $this->roles(['alias' => 'root'], $this->admins(AuthHelper::ADMIN_ID_TOKEN));
        $manager = $this->roles(['alias' => 'root'], $this->admins(AuthHelper::MANAGER_ID_TOKEN));
        $user = $this->roles(['alias' => 'root'], $this->admins(AuthHelper::USER_ID_TOKEN));

        $this->assertTrue($super->isSuperAdmin());
        $this->assertFalse($super->isManager());
        $this->assertTrue($manager->isManager());
        $this->assertFalse($manager->isSuperAdmin());
        $this->assertTrue($user->isUser());
        $this->assertFalse($user->isManager());
    }

    public function testNobodyHasARoleWhenNoAdminIsLoggedInOrTheAliasIsUnknown(): void
    {
        $admins = $this->admins(AuthHelper::ADMIN_ID_TOKEN);

        $this->assertFalse($this->roles(null, $admins)->isSuperAdmin());
        $this->assertFalse($this->roles(['name' => 'x'], $admins)->isSuperAdmin());
        $this->assertFalse($this->roles(['alias' => 'ghost'], $admins)->isSuperAdmin());
    }

    private function identity(mixed $stored, bool $present = true): object
    {
        return new class($stored, $present) {
            use SessionIdentityTrait;

            public function __construct(private mixed $stored, private bool $present)
            {
            }

            public function hasSessionKey(string $key): bool
            {
                return $this->present;
            }

            public function getSessionKey(string $key): mixed
            {
                return $this->stored;
            }

            public function read(string $key): ?array
            {
                return $this->readIdentityFromSession($key);
            }
        };
    }

    public function testAnArrayStoredInTheSessionIsReturnedAsIs(): void
    {
        $this->assertSame(['alias' => 'a'], $this->identity(['alias' => 'a'])->read('k'));
    }

    public function testJsonTextIsDecoded(): void
    {
        $this->assertSame(['alias' => 'a'], $this->identity('{"alias":"a"}')->read('k'));
    }

    public function testHistoricSerializedSessionsAreStillRead(): void
    {
        $this->assertSame(['alias' => 'a'], $this->identity(serialize(['alias' => 'a']))->read('k'));
    }

    public function testSerializedObjectsAreNeverInstantiated(): void
    {
        $this->assertNull($this->identity(serialize(new \stdClass()))->read('k'));
    }

    public function testMissingBlankOrUnusableIdentitiesAreNull(): void
    {
        $this->assertNull($this->identity(['a' => 1], false)->read('k'));
        $this->assertNull($this->identity('   ')->read('k'));
        $this->assertNull($this->identity(42)->read('k'));
        $this->assertNull($this->identity('garbage')->read('k'));
    }
}
