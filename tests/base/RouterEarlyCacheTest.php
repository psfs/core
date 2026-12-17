<?php

namespace PSFS\tests\base;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use PSFS\base\Cache;
use PSFS\base\config\Config;
use PSFS\base\exception\RequestTerminationException;
use PSFS\base\runtime\RuntimeMode;
use PSFS\base\Router;
use PSFS\base\Security;
use PSFS\base\types\helpers\FileHelper;

class RouterEarlyCacheTest extends TestCase
{
    private array $configBackup = [];

    protected function setUp(): void
    {
        $this->configBackup = $this->configProperty()->getValue(Config::getInstance());
        $config = $this->configBackup;
        $config['debug'] = false;
        $config['cache.data.enable'] = true;
        $this->configProperty()->setValue(Config::getInstance(), $config);
        EarlyCacheProbeController::$built = 0;
        FileHelper::deleteDir(CACHE_DIR . DIRECTORY_SEPARATOR . 'json' . DIRECTORY_SEPARATOR . 'EARLY');
        Security::setTest(false);
    }

    protected function tearDown(): void
    {
        $this->configProperty()->setValue(Config::getInstance(), $this->configBackup);
        putenv('PSFS_ROUTER_CACHE_EARLY');
        Security::dropInstance();
        FileHelper::deleteDir(CACHE_DIR . DIRECTORY_SEPARATOR . 'json' . DIRECTORY_SEPARATOR . 'EARLY');
    }

    #[RunInSeparateProcess]
    public function testControllerIsNotBuiltOnACacheHitButStillOnAMiss(): void
    {
        RuntimeMode::enableSwoole();
        $action = [
            'cache' => 600,
            'params' => [],
            'http' => 'GET',
            'slug' => 'early-probe',
            'class' => EarlyCacheProbeController::class,
            'method' => 'run',
            'module' => 'EARLY',
        ];
        $router = Router::getInstance();
        $execute = new \ReflectionMethod(Router::class, 'executeCachedRoute');

        // Miss: the action runs, so the controller has to exist
        $execute->invoke($router, '/early', $action, null, []);
        $this->assertSame(1, EarlyCacheProbeController::$built);

        // Hit: the response is served from the cache and the controller is not built
        Security::getInstance()->setSessionKey(Cache::CACHE_SESSION_VAR, $action);
        [$path, $name] = Cache::getInstance()->getRequestCacheHash();
        Cache::getInstance()->storeData('json' . DIRECTORY_SEPARATOR . $path . $name, 'CACHED');
        Cache::getInstance()->storeData('json' . DIRECTORY_SEPARATOR . $path . $name . '.headers', [], Cache::JSON);
        ob_start();
        try {
            $execute->invoke($router, '/early', $action, null, []);
            $this->fail('Serving a cached response ends the request');
        } catch (RequestTerminationException) {
            $this->addToAssertionCount(1);
        } finally {
            ob_end_clean();
        }
        $this->assertSame(1, EarlyCacheProbeController::$built, 'a cache hit does not build the controller');
    }

    private function configProperty(): \ReflectionProperty
    {
        return new \ReflectionProperty(Config::class, 'config');
    }
}

class EarlyCacheProbeController
{
    public static int $built = 0;

    public function __construct()
    {
        self::$built++;
    }

    public function run(): string
    {
        return 'fresh';
    }
}
