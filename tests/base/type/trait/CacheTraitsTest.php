<?php

namespace PSFS\tests\base\type\trait;

use PHPUnit\Framework\TestCase;
use PSFS\base\Cache;
use PSFS\base\types\traits\Cache\CacheFormatTrait;
use PSFS\base\types\traits\Cache\CacheMemoTrait;

class CacheTraitsTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'psfs-cache-memo-' . uniqid('', true) . '.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        putenv('PSFS_CACHE_READ_MEMOIZE');
    }

    private function memo(): object
    {
        return new class {
            use CacheFormatTrait;
            use CacheMemoTrait;

            public const JSON = Cache::JSON;
            public const TEXT = Cache::TEXT;
            public const GZIP = Cache::GZIP;
            public const JSONGZ = Cache::JSONGZ;

            public function read(string $path): mixed
            {
                return $this->readMemoized($path, self::JSON);
            }

            public function forget(string $path): void
            {
                $this->forgetMemoized($path);
            }

            public function memoizable(int $transform): bool
            {
                return $this->isMemoizable($transform);
            }
        };
    }

    private function writeOld(string $json): void
    {
        file_put_contents($this->file, $json);
        touch($this->file, time() - 60);
    }

    public function testAnOldFileIsServedFromMemoryUntilItChanges(): void
    {
        $this->writeOld('{"a":1}');
        $subject = $this->memo();
        $this->assertSame(['a' => 1], $subject->read($this->file));

        file_put_contents($this->file, '{"a":22}');
        touch($this->file, time() - 60);
        $this->assertSame(['a' => 22], $subject->read($this->file));
    }

    public function testAFileModifiedAMomentAgoIsNeverMemoized(): void
    {
        file_put_contents($this->file, '{"a":1}');
        $subject = $this->memo();
        $this->assertSame(['a' => 1], $subject->read($this->file));

        file_put_contents($this->file, '{"a":99}');
        $this->assertSame(['a' => 99], $subject->read($this->file));
    }

    public function testAMissingFileReadsAsNothing(): void
    {
        $this->assertNull($this->memo()->read($this->file));
    }

    public function testForgettingAFileForcesAFreshRead(): void
    {
        $this->writeOld('{"a":1}');
        $subject = $this->memo();
        $subject->read($this->file);
        $subject->forget($this->file);
        $this->assertSame(['a' => 1], $subject->read($this->file));
    }

    public function testOnlyJsonFormatsAreMemoizable(): void
    {
        $subject = $this->memo();
        $this->assertTrue($subject->memoizable(Cache::JSON));
        $this->assertTrue($subject->memoizable(Cache::JSONGZ));
        $this->assertFalse($subject->memoizable(Cache::TEXT));
    }

    public function testTheMemoryCanBeDisabledWithTheCompatibilitySwitch(): void
    {
        putenv('PSFS_CACHE_READ_MEMOIZE=false');
        $this->assertFalse($this->memo()->memoizable(Cache::JSON));
    }

    public function testDataRoundTripsThroughEveryFormat(): void
    {
        $data = ['id' => 7, 'tags' => ['a', 'b']];
        foreach ([Cache::JSON, Cache::JSONGZ] as $format) {
            $encoded = Cache::transformData($data, $format);
            $this->assertSame($data, Cache::extractDataWithFormat($encoded, $format));
        }
        $this->assertSame('plain', Cache::extractDataWithFormat(Cache::transformData('plain', Cache::GZIP), Cache::GZIP));
        $this->assertSame('plain', Cache::transformData('plain', Cache::TEXT));
    }

    public function testAnEmptyJsonPayloadDecodesToNull(): void
    {
        $this->assertNull(Cache::extractDataWithFormat(null, Cache::JSON));
    }
}
