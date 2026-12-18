<?php

namespace PSFS\tests\runtime\swoole;

use PHPUnit\Framework\TestCase;
use PSFS\base\types\helpers\GeneratorHelper;
use PSFS\runtime\swoole\traits\StaticAssetPathTrait;
use PSFS\runtime\swoole\traits\StaticAssetResponseTrait;

class StaticAssetTraitsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = realpath(sys_get_temp_dir()) . DIRECTORY_SEPARATOR . 'psfs-static-' . uniqid('', true);
        mkdir($this->root . '/public', 0775, true);
        mkdir($this->root . '/external', 0775, true);
        file_put_contents($this->root . '/external/app.js', 'x');
        file_put_contents($this->root . '/public/site.css', 'body{}');
        symlink($this->root . '/external', $this->root . '/public/ui');
    }

    protected function tearDown(): void
    {
        @unlink($this->root . '/public/ui');
        GeneratorHelper::deleteDir($this->root);
        putenv('PSFS_SWOOLE_STATIC_SENDFILE');
        putenv('PSFS_SWOOLE_STATIC_ALLOWED_EXTENSIONS');
    }

    private function paths(): object
    {
        return new class {
            use StaticAssetPathTrait;

            public function servable(string $path): bool
            {
                return $this->isServablePath($path);
            }

            public function hidden(string $path): bool
            {
                return $this->hasHiddenSegment($path);
            }

            public function mount(string $root, string $path, ?string $mount): ?string
            {
                return $this->symlinkMountRoot($root, $path, $mount);
            }

            public function allowed(string $candidate, string $root, string $path, ?string $mount): bool
            {
                return $this->isWithinAllowedStaticRoot($candidate, $root, $path, $mount);
            }
        };
    }

    private function responses(): object
    {
        return new class {
            use StaticAssetResponseTrait;

            public function serve(object $response, string $method, string $path): void
            {
                $this->serveFile($response, $method, $path, 'text/css');
            }

            public function mime(string $path): string
            {
                return $this->resolveStaticMimeType($path);
            }
        };
    }

    private function fakeResponse(bool $withSendfile = true): object
    {
        return $withSendfile ? new class {
            public array $log = [];

            public function status(int $code): void
            {
                $this->log[] = ['status', $code];
            }

            public function header(string $name, string $value): void
            {
                $this->log[] = ['header', $name, $value];
            }

            public function end(string $body): void
            {
                $this->log[] = ['end', $body];
            }

            public function sendfile(string $path): void
            {
                $this->log[] = ['sendfile', $path];
            }
        } : new class {
            public array $log = [];

            public function end(string $body): void
            {
                $this->log[] = ['end', $body];
            }
        };
    }

    public function testHiddenAndExecutableFilesAreNeverServable(): void
    {
        $subject = $this->paths();

        $this->assertFalse($subject->servable('.env'));
        $this->assertFalse($subject->servable('assets/.git/config'));
        $this->assertFalse($subject->servable('index.php'));
        $this->assertTrue($subject->servable('.well-known/security.txt'));
        $this->assertTrue($subject->servable('assets/app.css'));
        $this->assertTrue($subject->hidden('a/.secret/b'));
    }

    public function testTheAllowedExtensionsSettingRestrictsWhatIsServed(): void
    {
        putenv('PSFS_SWOOLE_STATIC_ALLOWED_EXTENSIONS=css, js');
        $subject = $this->paths();

        $this->assertTrue($subject->servable('a.JS'));
        $this->assertFalse($subject->servable('a.png'));
    }

    public function testASymlinkedMountResolvesToItsRealDirectory(): void
    {
        $public = $this->root . '/public';
        $subject = $this->paths();

        $this->assertSame($this->root . '/external', $subject->mount($public, 'ui/app.js', 'ui'));
        $this->assertNull($subject->mount($public, 'ui/app.js', 'other'));
        $this->assertNull($subject->mount($public, 'site.css', 'ui'));
        $this->assertNull($subject->mount($public, '../x', '..'));
    }

    public function testAFileOutsideThePublicRootIsOnlyAllowedThroughTheMount(): void
    {
        $public = $this->root . '/public';
        $subject = $this->paths();
        $linked = $this->root . '/external/app.js';

        $this->assertTrue($subject->allowed($public . '/site.css', $public, 'site.css', null));
        $this->assertTrue($subject->allowed($linked, $public, 'ui/app.js', 'ui'));
        $this->assertFalse($subject->allowed($linked, $public, 'ui/app.js', null));
    }

    public function testAGetRequestSendsTheFileWithItsHeaders(): void
    {
        $response = $this->fakeResponse();
        $this->responses()->serve($response, 'GET', $this->root . '/public/site.css');

        $this->assertSame([['status', 200], ['header', 'Content-Type', 'text/css'], ['sendfile', $this->root . '/public/site.css']], $response->log);
    }

    public function testAHeadRequestOnlySendsTheHeaders(): void
    {
        $response = $this->fakeResponse();
        $this->responses()->serve($response, 'HEAD', $this->root . '/public/site.css');

        $this->assertSame([['status', 200], ['header', 'Content-Type', 'text/css'], ['end', '']], $response->log);
    }

    public function testWithoutSendfileTheBodyIsSentInMemory(): void
    {
        $response = $this->fakeResponse(false);
        $this->responses()->serve($response, 'GET', $this->root . '/public/site.css');

        $this->assertSame([['end', 'body{}']], $response->log);
    }

    public function testTheSendfileSwitchRestoresTheInMemoryBody(): void
    {
        putenv('PSFS_SWOOLE_STATIC_SENDFILE=false');
        $response = $this->fakeResponse();
        $this->responses()->serve($response, 'GET', $this->root . '/public/site.css');

        $this->assertSame(['end', 'body{}'], end($response->log));
    }

    public function testTheMimeTypeComesFromTheExtensionWithAGenericFallback(): void
    {
        $subject = $this->responses();

        $this->assertSame('text/css; charset=utf-8', $subject->mime('a.css'));
        $this->assertSame('application/octet-stream', $subject->mime('/nonexistent/file.zzz'));
    }
}
