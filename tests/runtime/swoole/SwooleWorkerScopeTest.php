<?php

namespace PSFS\tests\runtime\swoole;

use PHPUnit\Framework\TestCase;
use PSFS\base\config\Config;
use PSFS\base\Router;
use PSFS\base\SingletonRegistry;
use PSFS\runtime\swoole\SwooleRuntimeStateManager;

/**
 * Singletons kept per Swoole worker (swoole.worker_singletons) and rebuilt when the files of config/ change
 */
class SwooleWorkerScopeTest extends TestCase
{
    private string $stampFile;

    protected function setUp(): void
    {
        $this->stampFile = CONFIG_DIR . DIRECTORY_SEPARATOR . 'worker-scope-test.json';
        $this->setStampFile('a', time() - 60);
    }

    protected function tearDown(): void
    {
        @unlink($this->stampFile);
        putenv('PSFS_SWOOLE_WORKER_SINGLETONS');
        SingletonRegistry::setWorkerClasses([]);
        SingletonRegistry::clear();
        Config::dropInstance();
        (new \ReflectionProperty(SwooleRuntimeStateManager::class, 'workerStamp'))->setValue(null, '');
    }

    private function setStampFile(string $content, int $mtime): void
    {
        file_put_contents($this->stampFile, $content);
        touch($this->stampFile, $mtime);
    }

    private function nextRequest(): void
    {
        // only the file of this test is watched: other tests write to config/ at any moment
        $file = $this->stampFile;
        (new class($file) extends SwooleRuntimeStateManager {
            public function __construct(private readonly string $file)
            {
            }

            protected function configFiles(): array
            {
                return [$this->file];
            }
        })->resetBeforeRequest();
    }

    public function testTheWorkerKeepsConfigAcrossRequestsWhileTheFilesDoNotChange(): void
    {
        $this->nextRequest();
        $first = Config::getInstance();
        $this->nextRequest();
        $this->assertSame($first, Config::getInstance());
    }

    public function testRequestScopedSingletonsAreStillRebuiltOnEveryRequest(): void
    {
        $this->nextRequest();
        $first = \PSFS\base\Security::getInstance();
        $this->nextRequest();
        $this->assertNotSame($first, \PSFS\base\Security::getInstance());
    }

    public function testAChangedConfigFileRebuildsTheWorkerSingletons(): void
    {
        $this->nextRequest();
        $first = Config::getInstance();
        $this->setStampFile('changed content', time() - 30);
        $this->nextRequest();
        $this->assertNotSame($first, Config::getInstance());
    }

    public function testAFileModifiedJustNowAlwaysRebuilds(): void
    {
        $this->setStampFile('fresh', time());
        $this->nextRequest();
        $first = Config::getInstance();
        $this->nextRequest();
        $this->assertNotSame($first, Config::getInstance());
    }

    public function testNoneRestoresOneInstancePerRequest(): void
    {
        putenv('PSFS_SWOOLE_WORKER_SINGLETONS=none');
        $this->nextRequest();
        $first = Config::getInstance();
        $this->nextRequest();
        $this->assertNotSame($first, Config::getInstance());
    }

    public function testTheListIsConfigurable(): void
    {
        putenv('PSFS_SWOOLE_WORKER_SINGLETONS=' . Router::class);
        $this->nextRequest();
        $config = Config::getInstance();
        $this->nextRequest();
        $this->assertNotSame($config, Config::getInstance(), 'Config is not in the list any more');
    }
}
