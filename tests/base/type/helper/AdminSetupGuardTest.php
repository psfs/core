<?php

namespace PSFS\tests\base\type\helper;

use PHPUnit\Framework\TestCase;
use PSFS\base\exception\ApiException;
use PSFS\base\Request;
use PSFS\base\types\helpers\AdminSetupGuard;

class AdminSetupGuardTest extends TestCase
{
    private array $serverBackup = [];

    protected function setUp(): void
    {
        $this->serverBackup = $_SERVER;
        $_SERVER['REMOTE_ADDR'] = '203.0.113.77';
        $this->clearThrottle();
    }

    protected function tearDown(): void
    {
        putenv('PSFS_ADMIN_SETUP_TOKEN');
        putenv('PSFS_AUTH_THROTTLE_MAX_ATTEMPTS');
        $_SERVER = $this->serverBackup;
        Request::getInstance()->setServer($this->serverBackup);
        $this->clearThrottle();
    }

    private function clearThrottle(): void
    {
        foreach (glob(CACHE_DIR . '/auth-throttle/*.json') ?: [] as $file) {
            unlink($file);
        }
    }

    private function request(array $server = [], array $query = []): void
    {
        $_SERVER = array_merge($this->serverBackup, ['REMOTE_ADDR' => '203.0.113.77'], $server);
        $request = Request::getInstance();
        $request->setServer($_SERVER);
        (new \ReflectionProperty($request, 'query'))->setValue($request, $query);
    }

    public function testSetupStaysOpenWhileNoTokenIsConfigured(): void
    {
        $this->request();
        AdminSetupGuard::assertAllowed();
        $this->addToAssertionCount(1);
    }

    public function testConfiguredTokenIsRequired(): void
    {
        putenv('PSFS_ADMIN_SETUP_TOKEN=s3tup-t0ken');
        $this->request();
        $this->expectException(ApiException::class);
        AdminSetupGuard::assertAllowed();
    }

    public function testHeaderAndQueryParameterAreAccepted(): void
    {
        putenv('PSFS_ADMIN_SETUP_TOKEN=s3tup-t0ken');
        $this->request(['HTTP_X_PSFS_SETUP_TOKEN' => 's3tup-t0ken']);
        AdminSetupGuard::assertAllowed();
        $this->request([], ['setup_token' => 's3tup-t0ken']);
        AdminSetupGuard::assertAllowed();
        $this->addToAssertionCount(2);
    }

    public function testWrongTokenIsRejectedAndRepeatedGuessesAreThrottled(): void
    {
        putenv('PSFS_ADMIN_SETUP_TOKEN=s3tup-t0ken');
        putenv('PSFS_AUTH_THROTTLE_MAX_ATTEMPTS=2');
        $this->request([], ['setup_token' => 'guess']);
        $codes = [];
        for ($i = 0; $i < 12; $i++) {
            try {
                AdminSetupGuard::assertAllowed();
            } catch (ApiException $exception) {
                $codes[] = $exception->getCode();
            }
        }
        $this->assertSame(403, $codes[0]);
        $this->assertContains(429, $codes, 'a locked address gets 429 even before checking the token');

        $this->request(['HTTP_X_PSFS_SETUP_TOKEN' => 's3tup-t0ken']);
        $this->expectException(ApiException::class);
        AdminSetupGuard::assertAllowed();
    }
}
