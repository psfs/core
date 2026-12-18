<?php

namespace PSFS\tests\base\type\trait;

use PHPUnit\Framework\TestCase;
use PSFS\base\types\helpers\GeneratorHelper;
use PSFS\base\types\traits\Queue\FileQueueOffsetTrait;
use PSFS\base\types\traits\Queue\FileQueueRewriteTrait;

class FileQueueTraitsTest extends TestCase
{
    private string $dir;
    private string $file;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'psfs-queue-traits-' . uniqid('', true);
        mkdir($this->dir, 0775, true);
        $this->file = $this->dir . DIRECTORY_SEPARATOR . 'jobs.queue';
    }

    protected function tearDown(): void
    {
        GeneratorHelper::deleteDir($this->dir);
    }

    private function harness(): object
    {
        return new class {
            use FileQueueOffsetTrait;
            use FileQueueRewriteTrait;

            public function pop(string $file): ?array
            {
                return $this->popFirstLine($file);
            }

            public function popRewriting(string $file): ?array
            {
                return $this->popFirstLineRewriting($file);
            }

            public function pending(string $file): int
            {
                return $this->countPendingLines($file);
            }

            public function offset(string $file): int
            {
                return $this->readOffset($file);
            }

            public function compactHead(string $file): void
            {
                $this->compactPendingOffset($file);
            }

            public function commit(string $file, string $tmp, bool $remaining): bool
            {
                return $this->commitDequeuedState($file, $tmp, $remaining);
            }
        };
    }

    public function testOffsetModePopsInOrderAndKeepsTheFileUntilEmpty(): void
    {
        file_put_contents($this->file, "{\"id\":1}\n\n{\"id\":2}\n");
        $queue = $this->harness();

        $this->assertSame(['id' => 1], $queue->pop($this->file));
        $this->assertFileExists($this->file . '.pos');
        $this->assertSame(1, $queue->pending($this->file));
        $this->assertSame(['id' => 2], $queue->pop($this->file));
        $this->assertFileDoesNotExist($this->file);
        $this->assertFileDoesNotExist($this->file . '.pos');
    }

    public function testOffsetBeyondTheFileSizeRestartsFromTheBeginning(): void
    {
        file_put_contents($this->file, "{\"id\":7}\n{\"id\":8}\n");
        file_put_contents($this->file . '.pos', '99999');

        $this->assertSame(['id' => 7], $this->harness()->pop($this->file));
    }

    public function testAnInvalidOffsetFileCountsAsZero(): void
    {
        file_put_contents($this->file, "{\"id\":1}\n");
        file_put_contents($this->file . '.pos', 'abc');

        $this->assertSame(0, $this->harness()->offset($this->file));
    }

    public function testAnEmptyQueueIsDroppedAndReturnsNull(): void
    {
        file_put_contents($this->file, "\n\n");

        $this->assertNull($this->harness()->pop($this->file));
        $this->assertFileDoesNotExist($this->file);
    }

    public function testAPayloadThatIsNotAnArrayIsReturnedAsNull(): void
    {
        file_put_contents($this->file, "\"text\"\n{\"id\":2}\n");
        $queue = $this->harness();

        $this->assertNull($queue->pop($this->file));
        $this->assertSame(['id' => 2], $queue->pop($this->file));
    }

    public function testRewritingModeRemovesTheFirstJobAndKeepsTheRest(): void
    {
        file_put_contents($this->file, "{\"id\":1}\n{\"id\":2}\n{\"id\":3}\n");
        $queue = $this->harness();

        $this->assertSame(['id' => 1], $queue->popRewriting($this->file));
        $this->assertSame("{\"id\":2}\n{\"id\":3}\n", file_get_contents($this->file));
        $this->assertSame(['id' => 2], $queue->popRewriting($this->file));
        $this->assertSame(['id' => 3], $queue->popRewriting($this->file));
        $this->assertFileDoesNotExist($this->file);
        $this->assertSame([], glob($this->file . '.tmp_*') ?: []);
    }

    public function testRewritingModeDropsTheHeadConsumedByTheOffsetMode(): void
    {
        file_put_contents($this->file, "{\"id\":1}\n{\"id\":2}\n");
        $queue = $this->harness();
        $queue->pop($this->file);

        $this->assertSame(['id' => 2], $queue->popRewriting($this->file));
        $this->assertFileDoesNotExist($this->file . '.pos');
    }

    public function testCompactPendingOffsetKeepsOnlyTheUnconsumedJobs(): void
    {
        file_put_contents($this->file, "{\"id\":1}\n{\"id\":2}\n{\"id\":3}\n");
        file_put_contents($this->file . '.pos', (string)strlen("{\"id\":1}\n"));

        $this->harness()->compactHead($this->file);

        $this->assertSame("{\"id\":2}\n{\"id\":3}\n", file_get_contents($this->file));
        $this->assertFileDoesNotExist($this->file . '.pos');
    }

    public function testCommitWithoutRemainingJobsDeletesBothFiles(): void
    {
        $tmp = $this->file . '.tmp_x';
        file_put_contents($this->file, "{\"id\":1}\n");
        file_put_contents($tmp, '');

        $this->assertTrue($this->harness()->commit($this->file, $tmp, false));
        $this->assertFileDoesNotExist($this->file);
        $this->assertFileDoesNotExist($tmp);
    }

    public function testCommitWithRemainingJobsReplacesTheQueueFile(): void
    {
        $tmp = $this->file . '.tmp_x';
        file_put_contents($this->file, "{\"id\":1}\n{\"id\":2}\n");
        file_put_contents($tmp, "{\"id\":2}\n");

        $this->assertTrue($this->harness()->commit($this->file, $tmp, true));
        $this->assertSame("{\"id\":2}\n", file_get_contents($this->file));
        $this->assertFileDoesNotExist($tmp);
    }

    public function testPendingLinesOfAMissingOrEmptyFileAreZero(): void
    {
        file_put_contents($this->file, "\n \n");

        $this->assertSame(0, $this->harness()->pending($this->file));
    }
}
