<?php

namespace PSFS\tests\base\type\helper;

use PHPUnit\Framework\TestCase;
use PSFS\base\types\helpers\AuthHelper;
use PSFS\base\types\helpers\AuthThrottle;
use PSFS\base\types\helpers\CompatHelper;

class AuthThrottleTest extends TestCase
{
    private const SERVER = ['REMOTE_ADDR' => '203.0.113.50'];
    private const OTHER = ['REMOTE_ADDR' => '203.0.113.99'];

    protected function setUp(): void
    {
        $this->clearState();
        putenv('PSFS_AUTH_THROTTLE_MAX_ATTEMPTS=3');
        CompatHelper::reset();
    }

    protected function tearDown(): void
    {
        foreach (['ENABLED', 'MAX_ATTEMPTS', 'WINDOW', 'LOCKOUT'] as $key) {
            putenv('PSFS_AUTH_THROTTLE_' . $key);
        }
        $this->clearState();
        unset($_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW']);
    }

    private function clearState(): void
    {
        foreach (glob(CACHE_DIR . '/auth-throttle/*.json') ?: [] as $file) {
            unlink($file);
        }
    }

    private function failTimes(int $times, string $user = 'alice', array $server = self::SERVER): void
    {
        for ($i = 0; $i < $times; $i++) {
            AuthThrottle::recordFailure($user, $server);
        }
    }

    public function testLocksTheAddressAndUserAfterTheConfiguredFailures(): void
    {
        $this->failTimes(2);
        $this->assertFalse(AuthThrottle::isLocked('alice', self::SERVER));
        $this->failTimes(1);
        $this->assertTrue(AuthThrottle::isLocked('alice', self::SERVER));
    }

    public function testOtherUsersAndAddressesAreNotLocked(): void
    {
        $this->failTimes(3);
        $this->assertFalse(AuthThrottle::isLocked('bob', self::SERVER), 'another user from the same address');
        $this->assertFalse(AuthThrottle::isLocked('alice', self::OTHER), 'the same user from another address');
    }

    public function testTheAddressAloneLocksAfterFiveTimesTheLimit(): void
    {
        for ($i = 0; $i < 14; $i++) {
            AuthThrottle::recordFailure('user' . $i, self::SERVER);
        }
        $this->assertFalse(AuthThrottle::isLocked('fresh', self::SERVER));
        AuthThrottle::recordFailure('another', self::SERVER);
        $this->assertTrue(AuthThrottle::isLocked('fresh', self::SERVER));
    }

    public function testSuccessClearsTheCountersOfThePair(): void
    {
        $this->failTimes(2);
        AuthThrottle::recordSuccess('alice', self::SERVER);
        $this->failTimes(2);
        $this->assertFalse(AuthThrottle::isLocked('alice', self::SERVER));
    }

    public function testTheLockExpires(): void
    {
        $this->failTimes(3);
        $this->assertTrue(AuthThrottle::isLocked('alice', self::SERVER));
        foreach (glob(CACHE_DIR . '/auth-throttle/*.json') as $file) {
            $state = json_decode((string)file_get_contents($file), true);
            $state['locked_until'] = time() - 1;
            file_put_contents($file, json_encode($state));
        }
        $this->assertFalse(AuthThrottle::isLocked('alice', self::SERVER));
    }

    public function testFailuresOutsideTheWindowStartANewCount(): void
    {
        $this->failTimes(2);
        foreach (glob(CACHE_DIR . '/auth-throttle/*.json') as $file) {
            $state = json_decode((string)file_get_contents($file), true);
            $state['first'] = time() - 10_000;
            file_put_contents($file, json_encode($state));
        }
        $this->failTimes(2);
        $this->assertFalse(AuthThrottle::isLocked('alice', self::SERVER));
    }

    public function testTheLegacySwitchDisablesTheProtection(): void
    {
        putenv('PSFS_AUTH_THROTTLE_ENABLED=false');
        $this->failTimes(50);
        $this->assertFalse(AuthThrottle::isLocked('alice', self::SERVER));
        $this->assertSame([], glob(CACHE_DIR . '/auth-throttle/*.json') ?: []);
    }

    public function testStateFilesAreOwnerOnlyAndDoNotExposeTheUser(): void
    {
        $this->failTimes(1);
        $files = glob(CACHE_DIR . '/auth-throttle/*.json');
        $this->assertNotEmpty($files);
        foreach ($files as $file) {
            $this->assertSame(0600, fileperms($file) & 0777);
            $this->assertStringNotContainsString('alice', basename($file));
        }
    }

    public function testBasicAuthIsBlockedAfterRepeatedFailuresEvenWithTheRightPassword(): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.50';
        $admins = ['alice' => ['hash' => sha1('alicesecret'), 'profile' => 'p']];

        for ($i = 0; $i < 3; $i++) {
            $this->assertSame([null, null], AuthHelper::checkBasicAuth('alice', 'wrong', $admins));
        }
        $this->assertSame([null, null], AuthHelper::checkBasicAuth('alice', 'secret', $admins));
        $this->assertTrue(AuthThrottle::isLocked('alice', ['REMOTE_ADDR' => '203.0.113.50']));
    }

    public function testBasicAuthSucceedsAndResetsTheCounterBelowTheLimit(): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.50';
        $admins = ['alice' => ['hash' => sha1('alicesecret'), 'profile' => 'p']];

        AuthHelper::checkBasicAuth('alice', 'wrong', $admins);
        $this->assertSame(['alice', sha1('alicesecret')], AuthHelper::checkBasicAuth('alice', 'secret', $admins));
        AuthHelper::checkBasicAuth('alice', 'wrong', $admins);
        AuthHelper::checkBasicAuth('alice', 'wrong', $admins);
        $this->assertFalse(AuthThrottle::isLocked('alice', ['REMOTE_ADDR' => '203.0.113.50']));
    }

    public function testUnknownUsersWithAPasswordCountAsFailures(): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.50';
        for ($i = 0; $i < 3; $i++) {
            AuthHelper::checkBasicAuth('ghost', 'guess', []);
        }
        $this->assertTrue(AuthThrottle::isLocked('ghost', ['REMOTE_ADDR' => '203.0.113.50']));
    }
}
