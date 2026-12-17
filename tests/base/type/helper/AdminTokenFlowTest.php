<?php

namespace PSFS\tests\base\type\helper;

use PHPUnit\Framework\TestCase;
use PSFS\base\config\Config;
use PSFS\base\exception\SecurityException;
use PSFS\base\extension\TemplateFunctions;
use PSFS\base\Request;
use PSFS\base\types\helpers\AdminFileHelper;
use PSFS\base\types\helpers\AdminPasswordHasher;
use PSFS\base\types\helpers\AuthHelper;

/**
 * PSFS token and JWT round trips against config/admins.json for a user with a modern hash and one with the legacy sha1
 */
class AdminTokenFlowTest extends TestCase
{
    private string $backup = '';
    private array $configBackup = [];
    private array $serverBackup = [];
    private array $stored = [];

    protected function setUp(): void
    {
        $this->serverBackup = $_SERVER;
        $_SERVER['HTTP_USER_AGENT'] = 'phpunit';
        $path = AdminFileHelper::path();
        $this->backup = $path . '.flow.bak';
        if (is_file($path)) {
            rename($path, $this->backup);
        }
        $property = new \ReflectionProperty(Config::class, 'config');
        $this->configBackup = $property->getValue(Config::getInstance());
        $config = $this->configBackup;
        $config['auth.cookie.secret'] = str_repeat('1f', 32);
        $property->setValue(Config::getInstance(), $config);
        $this->stored = $this->buildAdmins();
        AdminFileHelper::store($this->stored);
    }

    protected function tearDown(): void
    {
        $path = AdminFileHelper::path();
        @unlink($path);
        if (is_file($this->backup)) {
            rename($this->backup, $path);
        }
        (new \ReflectionProperty(Config::class, 'config'))->setValue(Config::getInstance(), $this->configBackup);
        $_SERVER = $this->serverBackup;
    }

    private function admins(): array
    {
        return $this->stored;
    }

    private function buildAdmins(): array
    {
        return [
            'alice' => ['hash' => AdminPasswordHasher::hash('alice', 'S3cret!pass'), 'profile' => 'p'],
            'bob' => ['hash' => sha1('bob' . 'Legacy!pass1'), 'profile' => 'p'],
        ];
    }

    private function authorization(string $value): void
    {
        $_SERVER['HTTP_AUTHORIZATION'] = $value;
        Request::getInstance()->setServer($_SERVER);
    }

    public function testPsfsTokenRoundTripForAHashedAndALegacyUser(): void
    {
        $admins = $this->admins();
        foreach ([['alice', 'S3cret!pass'], ['bob', 'Legacy!pass1']] as [$user, $password]) {
            $this->authorization('Basic ' . AuthHelper::generateToken($user, $password));
            $this->assertSame([$user, $admins[$user]['hash']], AuthHelper::checkComplexAuth($admins), $user);
        }
    }

    public function testJwtRoundTripForAHashedAndALegacyUser(): void
    {
        $admins = $this->admins();
        foreach ([['alice', 'S3cret!pass'], ['bob', 'Legacy!pass1']] as [$user, $password]) {
            $this->authorization('Bearer ' . TemplateFunctions::generateJWTToken($user, 'psfs', $password));
            $this->assertSame([$user, $admins[$user]['hash']], AuthHelper::checkJwtAuth($admins), $user);
        }
    }

    public function testATokenSignedWithTheStoredDigestAloneIsNotAccepted(): void
    {
        $admins = $this->admins();
        // what an attacker who only read admins.json can do: use the digest as the key
        $forged = AuthHelper::encrypt(json_encode(['sub' => 'alice', 'exp' => date('YmdHis', time() + 600), 'ua' => 'phpunit']), $admins['alice']['hash']);
        $this->authorization('Basic ' . $forged);
        $this->assertSame([null, null], AuthHelper::checkComplexAuth($admins));
    }

    public function testMintingATokenWithAWrongPasswordIsRefused(): void
    {
        $this->expectException(SecurityException::class);
        AuthHelper::generateToken('alice', 'not-the-password');
    }

    public function testBasicLoginWorksWithTheModernHash(): void
    {
        $admins = $this->admins();
        $this->assertSame(['alice', $admins['alice']['hash']], AuthHelper::checkBasicAuth('alice', 'S3cret!pass', $admins));
        $this->assertSame([null, null], AuthHelper::checkBasicAuth('alice', 'nope', $admins));
    }

    private function cookie(?string $value): void
    {
        $cookies = new \ReflectionProperty(Request::class, 'cookies');
        $cookies->setValue(Request::getInstance(), null === $value ? [] : [AuthHelper::generateProfileHash() => $value]);
    }

    public function testTheAuthCookieHoldsASignedTokenAndNeverThePassword(): void
    {
        $admins = $this->admins();
        foreach ([['alice', 'S3cret!pass'], ['bob', 'Legacy!pass1']] as [$user, $password]) {
            $value = AuthHelper::encryptCookieToken($user, $password);
            $this->assertIsString($value, $user);
            $this->assertStringStartsWith(AuthHelper::COOKIE_TOKEN_PREFIX, $value);
            $this->assertStringNotContainsString($password, $value);
            $this->cookie($value);
            $this->assertSame([$user, $admins[$user]['hash']], AuthHelper::checkCookieToken($admins), $user);
            // the credentials reader must not take it for a credentials cookie
            $this->assertSame([null, null], AuthHelper::getAdminFromCookie(), $user);
        }
        $this->cookie(null);
    }

    public function testTheCookieTokenIsRefusedWhenForgedOrAfterAPasswordChange(): void
    {
        $admins = $this->admins();
        $forged = AuthHelper::COOKIE_TOKEN_PREFIX . AuthHelper::encrypt(
            json_encode(['sub' => 'alice', 'exp' => date('YmdHis', time() + 600), 'ua' => 'phpunit']),
            $admins['alice']['hash']
        );
        $this->cookie($forged);
        $this->assertSame([null, null], AuthHelper::checkCookieToken($admins));

        $this->cookie(AuthHelper::encryptCookieToken('alice', 'S3cret!pass'));
        $admins['alice']['hash'] = AdminPasswordHasher::hash('alice', 'Another!pass9');
        $this->assertSame([null, null], AuthHelper::checkCookieToken($admins));
        $this->cookie(null);
    }

    public function testTheCookieTokenNeedsTheInstallationSecretAndIgnoresCredentialCookies(): void
    {
        $admins = $this->admins();
        $this->cookie(AuthHelper::encryptCookieCredentials('alice:S3cret!pass'));
        $this->assertSame([null, null], AuthHelper::checkCookieToken($admins));
        $this->cookie(null);

        $property = new \ReflectionProperty(Config::class, 'config');
        $config = $property->getValue(Config::getInstance());
        unset($config['auth.cookie.secret']);
        $property->setValue(Config::getInstance(), $config);
        $this->assertFalse(AuthHelper::encryptCookieToken('alice', 'S3cret!pass'));
    }
}
