<?php

namespace PSFS\tests\base;

use PHPUnit\Framework\TestCase;
use PSFS\base\config\Config;
use PSFS\base\Router;
use PSFS\base\exception\ApiException;
use PSFS\Dispatcher;

class AdminWhitelistTest extends TestCase
{
    private array $serverBackup = [];
    private Config $config;
    private array $configBackup = [];

    protected function setUp(): void
    {
        $this->serverBackup = $_SERVER;
        $this->config = Config::getInstance();
        $property = new \ReflectionProperty(Config::class, 'config');
        $this->configBackup = $property->getValue($this->config);
    }

    protected function tearDown(): void
    {
        $property = new \ReflectionProperty(Config::class, 'config');
        $property->setValue($this->config, $this->configBackup);
        $_SERVER = $this->serverBackup;
    }

    private function runRequest(array $configValues, array $server, string $path, bool $allowed): void
    {
        $property = new \ReflectionProperty(Config::class, 'config');
        $property->setValue($this->config, $configValues);
        $_SERVER = $server + ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $path];

        $dispatcher = (new \ReflectionClass(Dispatcher::class))->newInstanceWithoutConstructor();
        $config = $this->createMock(Config::class);
        $config->method('isConfigured')->willReturn(true);
        $router = $this->createMock(Router::class);
        $dispatcherConfig = new \ReflectionProperty(Dispatcher::class, 'config');
        $dispatcherConfig->setValue($dispatcher, $config);
        $dispatcherRouter = new \ReflectionProperty(Dispatcher::class, 'router');
        $dispatcherRouter->setValue($dispatcher, $router);

        if ($allowed) {
            $router->expects(self::once())->method('execute')->with($path)->willReturn('allowed');
            self::assertSame('allowed', $dispatcher->run($path));
            return;
        }

        $router->method('execute')->willReturn('routed');
        $router->expects(self::once())->method('httpNotFound')
            ->with(self::callback(static function ($exception): bool {
                return $exception instanceof ApiException && $exception->getCode() === 403;
            }), true)
            ->willReturn('forbidden');
        self::assertSame('forbidden', $dispatcher->run($path));
    }

    public function testAdminRouteIsDeniedBeforeRouterWhenRemoteIpIsNotWhitelisted(): void
    {
        $this->runRequest(
            ['admin.whitelist' => '203.0.113.10'],
            ['REMOTE_ADDR' => '198.51.100.20'],
            '/admin/config',
            false
        );
    }

    public function testAdminRootIsAlsoProtected(): void
    {
        $this->runRequest(
            ['admin.whitelist' => '203.0.113.10'],
            ['REMOTE_ADDR' => '198.51.100.20'],
            '/admin',
            false
        );
    }

    public function testConfiguredWhitelistWithNoValidIpsDeniesAdminAccess(): void
    {
        $this->runRequest(
            ['admin.whitelist' => 'not-an-ip, 10.0.0.0/24'],
            ['REMOTE_ADDR' => '198.51.100.20'],
            '/admin/config',
            false
        );
    }

    public function testRightmostForwardedForAddressCanMatchWhitelist(): void
    {
        $this->runRequest(
            ['admin.whitelist' => '203.0.113.10'],
            [
                'REMOTE_ADDR' => '10.0.0.2',
                'HTTP_X_FORWARDED_FOR' => '198.51.100.20, 203.0.113.10',
            ],
            '/admin/setup',
            true
        );
    }

    public function testLeftmostForwardedForAddressCannotSpoofWhitelist(): void
    {
        $this->runRequest(
            ['admin.whitelist' => '203.0.113.10'],
            ['REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_FORWARDED_FOR' => '203.0.113.10, 198.51.100.20'],
            '/admin/config',
            false
        );
    }

    public function testForwardedHeaderCanMatchWhitelistWhenConfiguredByProxy(): void
    {
        $this->runRequest(
            ['admin.whitelist' => '203.0.113.10'],
            [
                'REMOTE_ADDR' => '10.0.0.2',
                'HTTP_FORWARDED' => 'for=203.0.113.10;proto=https',
            ],
            '/admin/config',
            true
        );
    }

    public function testRealIpHeaderCanMatchWhitelistWhenConfiguredByProxy(): void
    {
        $this->runRequest(
            ['admin.whitelist' => '203.0.113.10'],
            ['REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_REAL_IP' => '203.0.113.10'],
            '/admin/routes/show',
            true
        );
    }

    public function testEmptyWhitelistKeepsAdminRoutesOpen(): void
    {
        $this->runRequest(
            ['admin.whitelist' => ''],
            ['REMOTE_ADDR' => '198.51.100.20'],
            '/admin/config',
            true
        );
    }

    public function testAdminPrefixDoesNotMatchSimilarPaths(): void
    {
        $this->runRequest(
            ['admin.whitelist' => '203.0.113.10'],
            ['REMOTE_ADDR' => '198.51.100.20'],
            '/administrator/config',
            true
        );
    }

    public function testIpv6WhitelistMatchesEquivalentCanonicalAddress(): void
    {
        $this->runRequest(
            ['admin.whitelist' => '2001:db8:0:0:0:0:0:10'],
            ['REMOTE_ADDR' => '2001:db8::10'],
            '/admin/config',
            true
        );
    }

    public function testForwardedForClientPortIsRemovedBeforeExactIpComparison(): void
    {
        $this->runRequest(
            ['admin.whitelist' => '2001:db8::10'],
            ['REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_FORWARDED_FOR' => '[2001:db8::10]:54321'],
            '/admin/config',
            true
        );
    }

    public function testWhitelistDoesNotAffectNonAdminRoutes(): void
    {
        $this->runRequest(
            ['admin.whitelist' => '203.0.113.10'],
            ['REMOTE_ADDR' => '198.51.100.20'],
            '/api/users',
            true
        );
    }
}
