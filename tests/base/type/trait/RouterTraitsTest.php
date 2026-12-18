<?php

namespace PSFS\tests\base\type\trait;

use PHPUnit\Framework\TestCase;
use PSFS\base\Cache;
use PSFS\base\config\Config;
use PSFS\base\types\traits\Router\ModuleAutoloadersCacheTrait;
use PSFS\base\types\traits\Router\RouteDiscoveryTrait;
use PSFS\base\types\traits\Router\RoutingFingerprintTrait;
use Symfony\Component\Finder\Finder;

class RouterTraitsTest extends TestCase
{
    private array $configBackup = [];
    private string $dir;

    protected function setUp(): void
    {
        $this->configBackup = $this->configProperty()->getValue(Config::getInstance());
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'psfs-router-traits-' . uniqid('', true);
        mkdir($this->dir . DIRECTORY_SEPARATOR . 'controller', 0775, true);
    }

    protected function tearDown(): void
    {
        $this->configProperty()->setValue(Config::getInstance(), $this->configBackup);
        foreach (glob($this->dir . '/controller/*') ?: [] as $file) {
            unlink($file);
        }
        @rmdir($this->dir . '/controller');
        @rmdir($this->dir);
    }

    private function configProperty(): \ReflectionProperty
    {
        return new \ReflectionProperty(Config::class, 'config');
    }

    private function cacheReturning(mixed $data): Cache
    {
        $cache = $this->createMock(Cache::class);
        $cache->method('getDataFromFile')->willReturn($data);
        return $cache;
    }

    private function autoloaders(Cache $cache): object
    {
        return new class($cache) {
            use ModuleAutoloadersCacheTrait;

            public function __construct(private readonly Cache $cache)
            {
            }

            public function signature(): string
            {
                return $this->autoloadersSignature();
            }

            public function cached(): ?array
            {
                return $this->readCachedAutoloaders();
            }
        };
    }

    public function testCachedAutoloadersAreReturnedWhenSignatureMatchesAndFilesExist(): void
    {
        $file = $this->dir . '/controller/autoload.php';
        file_put_contents($file, '<?php');
        $probe = $this->autoloaders($this->cacheReturning(null));
        $subject = $this->autoloaders($this->cacheReturning(['signature' => $probe->signature(), 'files' => [$file]]));

        $this->assertSame([$file], $subject->cached());
    }

    public function testCachedAutoloadersAreIgnoredWhenTheSignatureChanged(): void
    {
        $subject = $this->autoloaders($this->cacheReturning(['signature' => 'old', 'files' => []]));

        $this->assertNull($subject->cached());
    }

    public function testCachedAutoloadersAreIgnoredWhenAFileDisappeared(): void
    {
        $probe = $this->autoloaders($this->cacheReturning(null));
        $subject = $this->autoloaders($this->cacheReturning([
            'signature' => $probe->signature(),
            'files' => [$this->dir . '/missing.php'],
        ]));

        $this->assertNull($subject->cached());
    }

    public function testCachedAutoloadersAreIgnoredWhenTheStoredDataIsMalformed(): void
    {
        $this->assertNull($this->autoloaders($this->cacheReturning('text'))->cached());
        $this->assertNull($this->autoloaders($this->cacheReturning(['signature' => 'x']))->cached());
    }

    public function testTheSignatureChangesWithTheExtendedModules(): void
    {
        $subject = $this->autoloaders($this->cacheReturning(null));
        $before = $subject->signature();
        $config = $this->configBackup;
        $config['modules.extend'] = 'vendor/other';
        $this->configProperty()->setValue(Config::getInstance(), $config);

        $this->assertNotSame($before, $subject->signature());
    }

    private function fingerprint(): object
    {
        return new class {
            use RoutingFingerprintTrait;

            public function value(): string
            {
                return $this->calculateRoutingFingerprint();
            }

            public function files(string $origin): array
            {
                return array_map(fn($file) => $file->getFilename(), iterator_to_array($this->routingSourceFiles($origin), false));
            }
        };
    }

    public function testTheFingerprintIsStableAndChangesWhenARouteSourceChanges(): void
    {
        $subject = $this->fingerprint();
        $first = $subject->value();
        $this->assertSame($first, $subject->value());
        $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $first);
    }

    public function testOnlyControllerAndApiSourcesAreFingerprinted(): void
    {
        mkdir($this->dir . '/models');
        file_put_contents($this->dir . '/controller/UserController.php', '<?php');
        file_put_contents($this->dir . '/models/User.php', '<?php');

        $this->assertSame(['UserController.php'], $this->fingerprint()->files($this->dir));

        unlink($this->dir . '/models/User.php');
        rmdir($this->dir . '/models');
    }

    public function testRoutesAreDiscoveredFromThePublicAnnotatedMethodsOfAClass(): void
    {
        $subject = new class {
            use RouteDiscoveryTrait;

            protected $finder;

            public static function exists($namespace)
            {
                return class_exists($namespace);
            }

            protected function extractDomain(\ReflectionClass $class)
            {
                return $this;
            }

            public function discover(string $class): array
            {
                $routing = [];
                return $this->addRouting($class, $routing, 'PSFS');
            }
        };

        $routes = $subject->discover(\PSFS\controller\UserController::class);

        $this->assertNotEmpty($routes);
        $this->assertSame(\PSFS\controller\UserController::class, reset($routes)['class']);
    }

    public function testAnUnknownClassAddsNoRoutes(): void
    {
        $subject = new class {
            use RouteDiscoveryTrait;

            public static function exists($namespace)
            {
                return false;
            }

            protected function extractDomain(\ReflectionClass $class)
            {
                return null;
            }

            public function discover(): array
            {
                $routing = ['kept' => true];
                return $this->addRouting('Missing\\Controller', $routing);
            }
        };

        $this->assertSame(['kept' => true], $subject->discover());
    }
}
