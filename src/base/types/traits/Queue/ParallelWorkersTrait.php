<?php

namespace PSFS\base\types\traits\Queue;

use RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Starts the worker processes of a queue and waits for them, relaying their output. The process primitives
 * (openProcess, readStream, getProcessStatus...) and buildWorkerCommand() are provided by the class using it,
 * so a test can replace them.
 */
trait ParallelWorkersTrait
{
    abstract public function buildWorkerCommand(string $queueName, int $maxJobs, int $idleSleepUs, bool $stopWhenEmpty): string;

    abstract protected function createProcessDescriptor(): array;

    abstract protected function openProcess(string $command, array $descriptor, array &$pipes, string $cwd);

    abstract protected function setStreamBlocking($stream, bool $blocking): void;

    abstract protected function readStream($stream);

    abstract protected function getProcessStatus($process): array;

    abstract protected function closeProcess($process): int;

    abstract protected function sleep(int $microseconds): void;

    abstract protected function closeStream($stream): void;

    /**
     * @return array<int,array{index:int,process:mixed,stdout:resource,stderr:resource}>
     */
    private function spawnWorkers(
        string $queueName,
        int $workers,
        int $maxJobs,
        int $idleSleepUs,
        bool $stopWhenEmpty,
        ?OutputInterface $output
    ): array {
        $processes = [];
        for ($index = 1; $index <= $workers; $index++) {
            $command = $this->buildWorkerCommand($queueName, $maxJobs, $idleSleepUs, $stopWhenEmpty);
            $processes[] = $this->spawnWorker($index, $command);
            if (null !== $output) {
                $output->writeln(sprintf('[queue] spawned worker %d for %s', $index, $queueName));
            }
        }
        return $processes;
    }

    /**
     * @return array{index:int,process:mixed,stdout:resource,stderr:resource}
     */
    private function spawnWorker(int $index, string $command): array
    {
        $pipes = [];
        $process = $this->openProcess($command, $this->createProcessDescriptor(), $pipes, BASE_DIR);
        if (!is_resource($process)) {
            throw new RuntimeException(sprintf('Unable to spawn worker %d', $index));
        }
        $this->closeStream($pipes[0] ?? null);
        $this->setStreamBlocking($pipes[1] ?? null, false);
        $this->setStreamBlocking($pipes[2] ?? null, false);

        return ['index' => $index, 'process' => $process, 'stdout' => $pipes[1], 'stderr' => $pipes[2]];
    }

    /**
     * Relays the output of the workers until all of them have finished.
     *
     * @return int the highest exit code of the workers
     */
    private function superviseWorkers(array $processes, ?OutputInterface $output): int
    {
        $exitCode = 0;
        do {
            $running = false;
            foreach ($processes as $key => $processData) {
                $exit = $this->pollWorker($processData, $output);
                if (null === $exit) {
                    $running = true;
                    continue;
                }
                $exitCode = max($exitCode, $exit);
                unset($processes[$key]);
            }
            if ($running) {
                $this->sleep(100000);
            }
        } while ($running || [] !== $processes);

        return $exitCode;
    }

    /**
     * @return int|null null while the worker is running, its exit code once it finished (and its streams closed)
     */
    private function pollWorker(array $worker, ?OutputInterface $output): ?int
    {
        $this->flushStream($worker['stdout'], sprintf('[worker:%d]', $worker['index']), $output);
        $this->flushStream($worker['stderr'], sprintf('[worker:%d:err]', $worker['index']), $output);
        if ($this->getProcessStatus($worker['process'])['running']) {
            return null;
        }
        $exit = $this->closeProcess($worker['process']);
        $this->closeStream($worker['stdout']);
        $this->closeStream($worker['stderr']);
        return $exit;
    }

    private function flushStream($stream, string $prefix, ?OutputInterface $output): void
    {
        if (!is_resource($stream)) {
            return;
        }
        // Without an output the streams are still drained: a full pipe would block the worker process
        $chunk = $this->readStream($stream);
        if (null === $output || false === $chunk || '' === $chunk) {
            return;
        }
        foreach (preg_split('/\R/', trim($chunk)) as $line) {
            if ('' !== $line) {
                $output->writeln($prefix . ' ' . $line);
            }
        }
    }
}
