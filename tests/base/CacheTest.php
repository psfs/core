<?php

namespace PSFS\tests\base;

use PHPUnit\Framework\TestCase;
use PSFS\base\Cache;
use PSFS\base\config\Config;
use PSFS\base\exception\GeneratorException;
use PSFS\base\Security;
use PSFS\base\types\helpers\FileHelper;
use PSFS\base\types\helpers\GeneratorHelper;

/**
 * Class CacheTest
 * @package PSFS\tests\base
 */
class CacheTest extends TestCase
{
    /**
     * Function to test the instance of Cache class
     * @return Cache
     * @throws GeneratorException
     */
    private function getInstance(): Cache
    {
        FileHelper::deleteDir(CACHE_DIR);
        GeneratorHelper::createDir(CACHE_DIR);
        Cache::dropInstance();
        $cache = Cache::getInstance();

        $this->assertNotNull($cache);
        $this->assertInstanceOf(Cache::class, $cache, 'Instance different from expected');

        return $cache;
    }

    /**
     * Test for basic usage of cache
     */
    public function testCacheUse()
    {
        $cache = $this->getInstance();

        // Test data
        $data = [uniqid('test', true) => microtime()];
        $hash = sha1(microtime());

        // TXT cache test
        $cache->storeData('tests' . DIRECTORY_SEPARATOR . $hash, json_encode($data));
        $this->assertFileExists(CACHE_DIR . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . $hash, 'Cache not stored!!');

        // Gather cache data from file without transformation
        $cachedData = $cache->readFromCache('tests' . DIRECTORY_SEPARATOR . $hash, 300, function () {
        });
        $this->assertEquals($cachedData, json_encode($data), 'Different data cached!');

        // Gather cache data from file with JSON transformation
        $cache->storeData('tests' . DIRECTORY_SEPARATOR . $hash, $data, Cache::JSONGZ);
        $cachedData = $cache->readFromCache('tests' . DIRECTORY_SEPARATOR . $hash, 300, function () {
        }, Cache::JSONGZ);
        $this->assertEquals($cachedData, $data, 'Error when try to gather cache with JSON transform');

        // Gather cache data from expired file
        sleep(2);
        $cachedData = $cache->readFromCache('tests' . DIRECTORY_SEPARATOR . $hash, 1, function () use ($data) {
            return $data;
        }, Cache::JSONGZ);
        $this->assertEquals($cachedData, $data, 'Error when try to gather cache with JSON transform');

        FileHelper::deleteDir(CACHE_DIR . DIRECTORY_SEPARATOR . 'test');
    }

    private function prepareTestVariables(): array
    {
        $session = Security::getInstance();
        $hash = sha1(microtime());
        $session->setSessionKey('__CACHE__', [
            'cache' => 600,
            'params' => [],
            'http' => 'GET',
            'slug' => 'test-' . $hash,
            'class' => 'Test',
            'method' => 'test' . ucfirst($hash),
            'module' => 'TEST',
        ]);

        return Cache::getInstance()->getRequestCacheHash();
    }

    /**
     * Test for specific cache functionality in requests
     */
    public function testCacheForRequests()
    {
        list($path, $hash) = $this->prepareTestVariables();
        $this->assertNotNull($hash, 'Invalid cache hash');
        $this->assertNotEmpty($path, 'Invalid path to save the cache');

        $config = Config::getInstance()->dumpConfig();
        $cache_data_config = Config::getParam('cache.data.enable');
        Config::save([], [
            'label' => ['cache.data.enable'],
            'value' => [true]
        ]);
        Config::getInstance()->setDebugMode(false);
        $this->assertNotFalse(Cache::needCache(), 'Test url expired or error checking cache');

        // Flushing cache
        Cache::getInstance()->flushCache();
        $this->assertDirectoryDoesNotExist(CACHE_DIR . DIRECTORY_SEPARATOR . $path, 'Cache directory not deleted properly');

        $config['cache.data.enable'] = $cache_data_config;
        Config::save($config, []);

        // Cleaning test data
        FileHelper::deleteDir(CACHE_DIR . DIRECTORY_SEPARATOR . 'tests');
        $this->assertDirectoryDoesNotExist(CACHE_DIR . DIRECTORY_SEPARATOR . 'tests', 'Test data directory not cleaned properly');

    }

    /**
     * Test privileges in folder
     * @throws GeneratorException
     */
    public function testPrivileges()
    {
        list($path, $hash) = $this->prepareTestVariables();
        GeneratorHelper::createDir(dirname(CACHE_DIR . DIRECTORY_SEPARATOR . $path));
        GeneratorHelper::createDir(CACHE_DIR . DIRECTORY_SEPARATOR . $path);
        $cache = $this->getInstance();
        chmod(realpath(CACHE_DIR . DIRECTORY_SEPARATOR . $path), 0600);
        $cache->storeData($path . $hash, json_encode(''));
        chmod(realpath(CACHE_DIR . DIRECTORY_SEPARATOR . $path), 0777);
        FileHelper::deleteDir(CACHE_DIR . DIRECTORY_SEPARATOR . $path);
        chmod(realpath(CACHE_DIR . DIRECTORY_SEPARATOR . 'TEST'), 0777);
        FileHelper::deleteDir(CACHE_DIR . DIRECTORY_SEPARATOR . 'TEST');
    }

    public function testReadFromCacheReturnsNullWhenFileIsMissing(): void
    {
        $cache = $this->getInstance();
        $called = false;
        $data = $cache->readFromCache('tests' . DIRECTORY_SEPARATOR . uniqid('missing_', true), 300, function () use (&$called) {
            $called = true;
            return ['should' => 'not-run'];
        }, Cache::JSON);

        $this->assertNull($data);
        $this->assertFalse($called);
    }

    public function testExpiredEntryWithoutCallbackIsAMissUnlessLegacySwitchIsSet(): void
    {
        $cache = $this->getInstance();
        $path = 'tests' . DIRECTORY_SEPARATOR . sha1(microtime(true) . 'expired');
        $cache->storeData($path, 'payload', Cache::TEXT);

        $this->assertSame('payload', $cache->readFromCache($path, 300), 'fresh entries are served');

        touch(CACHE_DIR . DIRECTORY_SEPARATOR . $path, time() - 3600);
        $this->assertNull($cache->readFromCache($path, 300), 'expired entries are not served');

        putenv('PSFS_CACHE_READ_NEVER_EXPIRE=true');
        try {
            $this->assertSame('payload', $cache->readFromCache($path, 300));
        } finally {
            putenv('PSFS_CACHE_READ_NEVER_EXPIRE');
        }
    }

    public function testWritesPurgeTheResponseCacheOfTheControllerUnlessLegacySwitchIsSet(): void
    {
        $action = [
            'class' => 'PSFS\\tests\\FlushProbeController',
            'http' => 'GET',
            'slug' => 'flush-probe',
            'module' => 'FlushProbeModule',
            'method' => 'list',
            'params' => [],
        ];
        $entry = CACHE_DIR . DIRECTORY_SEPARATOR . 'json' . DIRECTORY_SEPARATOR
            . \PSFS\base\types\helpers\FileHelper::generateCachePath($action, []);
        $controllerDir = CACHE_DIR . DIRECTORY_SEPARATOR . 'json' . DIRECTORY_SEPARATOR . 'FlushProbeModule';
        $purge = new \ReflectionMethod(Cache::class, 'purgeControllerCache');
        $cache = $this->getInstance();

        mkdir($entry, 0777, true);
        file_put_contents($entry . 'response', 'cached');
        try {
            putenv('PSFS_CACHE_FLUSH_LEGACY=true');
            $purge->invoke($cache, $action);
            $this->assertFileExists($entry . 'response', 'legacy mode never purged');

            putenv('PSFS_CACHE_FLUSH_LEGACY');
            $purge->invoke($cache, $action);
            $this->assertFileDoesNotExist($entry . 'response');
        } finally {
            putenv('PSFS_CACHE_FLUSH_LEGACY');
            \PSFS\base\types\helpers\FileHelper::deleteDir($controllerDir);
        }
    }

    public function testAbsoluteStateFilesAreDecodedOncePerVersionOfTheFile(): void
    {
        $cache = $this->getInstance();
        $file = CACHE_DIR . DIRECTORY_SEPARATOR . 'memo-state.json';
        file_put_contents($file, '{"v":1}');
        touch($file, time() - 60);

        $this->assertSame(['v' => 1], $cache->getDataFromFile($file, Cache::JSON, true));
        // Same size and mtime: the memo answers, so the content on disk is not read again
        file_put_contents($file, '{"v":2}');
        touch($file, time() - 60);
        $this->assertSame(['v' => 1], $cache->getDataFromFile($file, Cache::JSON, true));

        // A different size is a new version of the file
        file_put_contents($file, '{"v":22}');
        touch($file, time() - 60);
        $this->assertSame(['v' => 22], $cache->getDataFromFile($file, Cache::JSON, true));

        // Storing through the cache never serves the previous version
        $cache->storeData($file, ['v' => 3], Cache::JSON, true);
        $this->assertSame(['v' => 3], $cache->getDataFromFile($file, Cache::JSON, true));

        putenv('PSFS_CACHE_READ_MEMOIZE=false');
        try {
            file_put_contents($file, '{"v":4}');
            touch($file, time() - 120);
            $this->assertSame(['v' => 4], $cache->getDataFromFile($file, Cache::JSON, true));
        } finally {
            putenv('PSFS_CACHE_READ_MEMOIZE');
        }
    }

    public function testFilesModifiedJustNowAreNeverMemoized(): void
    {
        $cache = $this->getInstance();
        $file = CACHE_DIR . DIRECTORY_SEPARATOR . 'fresh-state.json';
        file_put_contents($file, '{"v":1}');
        $this->assertSame(['v' => 1], $cache->getDataFromFile($file, Cache::JSON, true));
        file_put_contents($file, '{"v":2}');
        $this->assertSame(['v' => 2], $cache->getDataFromFile($file, Cache::JSON, true));
    }

    public function testReadFromCacheCanIgnoreExpiration(): void
    {
        $cache = $this->getInstance();
        $hash = sha1(microtime(true));
        $path = 'tests' . DIRECTORY_SEPARATOR . $hash;
        $payload = ['old' => true];
        $cache->storeData($path, $payload, Cache::JSONGZ);
        touch(CACHE_DIR . DIRECTORY_SEPARATOR . $path, time() - 3600);

        $called = false;
        $result = $cache->readFromCache($path, 1, function () use (&$called) {
            $called = true;
            return ['new' => true];
        }, Cache::JSONGZ, true);

        $this->assertFalse($called);
        $this->assertSame($payload, $result);
    }

    public function testGetDataFromFileAbsolutePathSupportsTransforms(): void
    {
        $cache = $this->getInstance();
        $tmpPath = CACHE_DIR . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . uniqid('abs_', true);
        $cache->storeData($tmpPath, ['abs' => 'ok'], Cache::JSONGZ, true);

        $decoded = $cache->getDataFromFile($tmpPath, Cache::JSONGZ, true);
        $this->assertSame(['abs' => 'ok'], $decoded);
    }

    public function testNeedCacheReturnsFalseWhenNoSessionAction(): void
    {
        $cache = $this->getInstance();
        $config = Config::getInstance()->dumpConfig();
        $config['debug'] = false;
        $config['cache.data.enable'] = true;
        Config::save($config, []);
        Config::getInstance()->loadConfigData(true);
        Security::getInstance()->setSessionKey(Cache::CACHE_SESSION_VAR, null);

        $this->assertFalse(Cache::needCache());
        $this->assertInstanceOf(Cache::class, $cache);
    }

    public function testRequestCacheHashReturnsNullWhenNoCacheAction(): void
    {
        $cache = $this->getInstance();
        Security::getInstance()->setSessionKey(Cache::CACHE_SESSION_VAR, null);
        [$path, $filename] = $cache->getRequestCacheHash();

        $this->assertNull($path);
        $this->assertNull($filename);
    }
}
