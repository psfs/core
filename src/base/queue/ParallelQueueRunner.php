<?php

namespace PSFS\base\queue;

use PSFS\base\types\traits\Queue\ParallelWorkersTrait;
use RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;

class ParallelQueueRunner
{
    use ParallelWorkersTrait;

    public function run(
        string $queueName,
        int $workers,
        int $maxJobs,
        int $idleSleepUs,
        bool $stopWhenEmpty,
        ?OutputInterface $output = null
    ): int {
        if ($workers < 1) {
            throw new RuntimeException('Workers must be >= 1');
        }
        if (!$this->canSpawnProcesses()) {
            throw new RuntimeException('proc_open is required to run queue workers in parallel');
        }
        $processes = $this->spawnWorkers($queueName, $workers, $maxJobs, $idleSleepUs, $stopWhenEmpty, $output);

        return $this->superviseWorkers($processes, $output);
    }

    public function buildWorkerCommand(string $queueName, int $maxJobs, int $idleSleepUs, bool $stopWhenEmpty): string
    {
        $parts = [
            escapeshellarg(PHP_BINARY),
            escapeshellarg(SOURCE_DIR . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'psfs'),
            'psfs:queue:work',
            '--queue=' . escapeshellarg($queueName),
            '--max-jobs=' . escapeshellarg((string)$maxJobs),
            '--idle-sleep=' . escapeshellarg((string)$idleSleepUs),
            '--stop-when-empty=' . escapeshellarg($stopWhenEmpty ? '1' : '0'),
        ];
        return implode(' ', $parts);
    }

    protected function canSpawnProcesses(): bool
    {
        return function_exists('proc_open');
    }

    protected function createProcessDescriptor(): array
    {
        return [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
    }

    protected function openProcess(string $command, array $descriptor, array &$pipes, string $cwd)
    {
        return proc_open($command, $descriptor, $pipes, $cwd);
    }

    protected function setStreamBlocking($stream, bool $blocking): void
    {
        if (is_resource($stream)) {
            stream_set_blocking($stream, $blocking);
        }
    }

    protected function readStream($stream)
    {
        return stream_get_contents($stream);
    }

    protected function getProcessStatus($process): array
    {
        return proc_get_status($process);
    }

    protected function closeProcess($process): int
    {
        return proc_close($process);
    }

    protected function sleep(int $microseconds): void
    {
        usleep($microseconds);
    }

    protected function closeStream($stream): void
    {
        if (is_resource($stream)) {
            fclose($stream);
        }
    }
}
