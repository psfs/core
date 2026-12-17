<?php

namespace PSFS\tests\base\type\helper;

use PHPUnit\Framework\TestCase;
use PSFS\base\config\Config;
use PSFS\base\types\helpers\AdminPasswordHasher;
use PSFS\base\types\helpers\AdminTokenKey;
use PSFS\base\exception\SecurityException;

class AdminPasswordHasherTest extends TestCase
{
    private array $configBackup = [];

    private function setCookieSecret(?string $secret): void
    {
        $property = new \ReflectionProperty(Config::class, 'config');
        $config = $property->getValue(Config::getInstance());
        $this->configBackup = $this->configBackup ?: $config;
        if (null === $secret) {
            unset($config['auth.cookie.secret']);
        } else {
            $config['auth.cookie.secret'] = $secret;
        }
        $property->setValue(Config::getInstance(), $config);
    }

    protected function tearDown(): void
    {
        if ([] !== $this->configBackup) {
            (new \ReflectionProperty(Config::class, 'config'))->setValue(Config::getInstance(), $this->configBackup);
        }
        putenv('PSFS_AUTH_PASSWORD_LEGACY_HASH');
        putenv('PSFS_AUTH_PASSWORD_MIGRATE_ON_LOGIN');
    }

    public function testNewPasswordsUseASaltedHashOverUserAndPassword(): void
    {
        $hash = AdminPasswordHasher::hash('alice', 'S3cret!pass');
        $this->assertTrue(password_verify('aliceS3cret!pass', $hash));
        $this->assertFalse(AdminPasswordHasher::isLegacy($hash));
        $this->assertNotSame($hash, AdminPasswordHasher::hash('alice', 'S3cret!pass'), 'salted');
    }

    public function testLegacySwitchKeepsStoringSha1(): void
    {
        putenv('PSFS_AUTH_PASSWORD_LEGACY_HASH=true');
        $hash = AdminPasswordHasher::hash('alice', 'S3cret!pass');
        $this->assertSame(sha1('aliceS3cret!pass'), $hash);
        $this->assertTrue(AdminPasswordHasher::isLegacy($hash));
    }

    public function testIsLegacyOnlyForUnsaltedDigests(): void
    {
        $this->assertTrue(AdminPasswordHasher::isLegacy(sha1('x')));
        $this->assertFalse(AdminPasswordHasher::isLegacy(''));
        $this->assertFalse(AdminPasswordHasher::isLegacy(password_hash('x', PASSWORD_BCRYPT)));
    }

    public function testUpgradeRewritesOnlyTheVerifiedHash(): void
    {
        $legacy = sha1('aliceS3cret!pass');
        $admins = ['alice' => ['hash' => $legacy, 'profile' => 'p'], 'bob' => ['hash' => sha1('bobx'), 'profile' => 'p']];

        $upgraded = AdminPasswordHasher::upgradedAdmins($admins, 'alice', 'S3cret!pass', $legacy);
        $this->assertTrue(password_verify('aliceS3cret!pass', $upgraded['alice']['hash']));
        $this->assertSame('p', $upgraded['alice']['profile']);
        $this->assertSame($admins['bob'], $upgraded['bob']);

        $this->assertNull(AdminPasswordHasher::upgradedAdmins($admins, 'alice', 'S3cret!pass', sha1('stale')));
        $this->assertNull(AdminPasswordHasher::upgradedAdmins($admins, 'ghost', 'x', $legacy));
    }

    public function testTokenKeyOfALegacyUserIsTheStoredHashAndSigningMatches(): void
    {
        $profile = ['hash' => sha1('aliceS3cret!pass')];
        $this->assertSame($profile['hash'], AdminTokenKey::forVerification('alice', $profile));
        $this->assertSame($profile['hash'], AdminTokenKey::forSigning('alice', 'S3cret!pass', ['alice' => $profile]));
        $this->assertSame(sha1('ghostpw'), AdminTokenKey::forSigning('ghost', 'pw', []));
    }

    public function testTokenKeyOfAHashedUserIsDerivedAndSigningMatchesVerification(): void
    {
        $this->setCookieSecret(str_repeat('ab', 32));
        $hash = AdminPasswordHasher::hash('alice', 'S3cret!pass');
        $admins = ['alice' => ['hash' => $hash]];
        $verification = AdminTokenKey::forVerification('alice', $admins['alice']);
        $signing = AdminTokenKey::forSigning('alice', 'S3cret!pass', $admins);

        $this->assertSame($verification, $signing);
        $this->assertNotSame($hash, $verification, 'the key is not the stored digest when a server secret exists');
        $this->assertNotSame($verification, AdminTokenKey::forVerification('bob', $admins['alice']));
    }

    public function testTokenKeyChangesWithTheServerSecretAndFallsBackToTheDigestWithoutOne(): void
    {
        $profile = ['hash' => AdminPasswordHasher::hash('alice', 'S3cret!pass')];
        $this->setCookieSecret(str_repeat('ab', 32));
        $first = AdminTokenKey::forVerification('alice', $profile);
        $this->setCookieSecret(str_repeat('cd', 32));
        $this->assertNotSame($first, AdminTokenKey::forVerification('alice', $profile));
        $this->setCookieSecret(null);
        $this->assertSame($profile['hash'], AdminTokenKey::forVerification('alice', $profile));
    }

    public function testSigningWithAWrongPasswordIsRefused(): void
    {
        $admins = ['alice' => ['hash' => AdminPasswordHasher::hash('alice', 'S3cret!pass')]];
        $this->expectException(SecurityException::class);
        AdminTokenKey::forSigning('alice', 'wrong', $admins);
    }
}
