<?php

namespace PSFS\tests\base;

use PHPUnit\Framework\TestCase;
use PSFS\base\config\Config;
use PSFS\base\Router;

class RouterModuleAutoloadersTest extends TestCase
{
    private array $configBackup = [];
    private string $autoloader;
    private string $cacheFile;

    protected function setUp(): void
    {
        $this->configBackup = $this->configProperty()->getValue(Config::getInstance());
        $this->setDebug(false);
        $this->autoloader = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'psfs-autoload-' . uniqid('', true) . '.php';
        file_put_contents($this->autoloader, "<?php\n\$GLOBALS['psfs_test_autoloaded'] = (\$GLOBALS['psfs_test_autoloaded'] ?? 0) + 1;\n");
        $this->cacheFile = CONFIG_DIR . DIRECTORY_SEPARATOR . 'external-autoloaders.json';
        @unlink($this->cacheFile);
        unset($GLOBALS['psfs_test_autoloaded']);
    }

    protected function tearDown(): void
    {
        $this->configProperty()->setValue(Config::getInstance(), $this->configBackup);
        putenv('PSFS_ROUTER_MODULES_CACHE');
        @unlink($this->autoloader);
        @unlink($this->cacheFile);
        unset($GLOBALS['psfs_test_autoloaded']);
    }

    public function testStoredAutoloadersAreIncludedWithoutScanning(): void
    {
        $router = Router::getInstance();
        $this->setFound($router, [$this->autoloader]);
        $this->call($router, 'storeAutoloaders');
        $this->assertFileExists($this->cacheFile);

        $this->assertTrue($this->call($router, 'includeCachedAutoloaders'));
        $this->assertSame(1, $GLOBALS['psfs_test_autoloaded']);
    }

    public function testListIsDiscardedWhenAFileDisappearsOrTheSwitchIsSet(): void
    {
        $router = Router::getInstance();
        $this->setFound($router, [$this->autoloader]);
        $this->call($router, 'storeAutoloaders');

        putenv('PSFS_ROUTER_MODULES_CACHE=false');
        $this->assertFalse($this->call($router, 'includeCachedAutoloaders'), 'legacy mode scans every request');
        putenv('PSFS_ROUTER_MODULES_CACHE');

        unlink($this->autoloader);
        $this->assertFalse($this->call($router, 'includeCachedAutoloaders'));
        $this->assertArrayNotHasKey('psfs_test_autoloaded', $GLOBALS);
    }

    public function testDebugModeAlwaysScans(): void
    {
        $router = Router::getInstance();
        $this->setFound($router, [$this->autoloader]);
        $this->call($router, 'storeAutoloaders');

        $this->setDebug(true);
        $this->assertFalse($this->call($router, 'includeCachedAutoloaders'));
    }

    private function call(Router $router, string $method): mixed
    {
        return (new \ReflectionMethod(Router::class, $method))->invoke($router);
    }

    private function setFound(Router $router, array $files): void
    {
        (new \ReflectionProperty(Router::class, 'foundAutoloaders'))->setValue($router, $files);
    }

    private function setDebug(bool $debug): void
    {
        $config = $this->configProperty()->getValue(Config::getInstance());
        $config['debug'] = $debug;
        $this->configProperty()->setValue(Config::getInstance(), $config);
    }

    private function configProperty(): \ReflectionProperty
    {
        return new \ReflectionProperty(Config::class, 'config');
    }
}
