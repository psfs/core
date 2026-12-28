<?php

namespace PSFS\base\queue;

use PSFS\base\types\helpers\SensitiveDataHelper;
use PSFS\base\Logger;
use PSFS\base\types\helpers\CompatHelper;
use PSFS\base\types\helpers\Inspector;
use Symfony\Component\Console\Output\OutputInterface;

class QueueWorker
{
    /** queue.worker.max_memory (MB). The worker returns when it is exceeded so the supervisor restarts it, 0 = off */
    private const DEFAULT_MAX_MEMORY_MB = 512;

    public function __construct(private readonly QueueDispatcher $dispatcher)
    {
    }

    public function work(
        string $queueName,
        int $maxJobs = 0,
        int $idleSleepUs = 200000,
        bool $stopWhenEmpty = false,
        ?OutputInterface $output = null
    ): int {
        $processed = 0;
        while (0 === $maxJobs || $processed < $maxJobs) {
            $message = $this->dispatcher->consume($queueName);
            if (null === $message) {
                if ($stopWhenEmpty) {
                    break;
                }
                usleep(max(1000, $idleSleepUs));
                continue;
            }
            $processed += $this->processMessage($message, $queueName, $output) ? 1 : 0;
            $this->releaseJobMemory();
            if ($this->memoryLimitReached()) {
                Logger::log('[QueueWorker] Memory limit reached, stopping so the supervisor restarts the worker', LOG_WARNING, [
                    'queue' => $queueName,
                    'memory' => memory_get_usage(true),
                ]);
                break;
            }
        }
        return $processed;
    }

    /**
     * @return bool true when the job ran, false when it failed (the failure is logged and shown, not thrown)
     */
    private function processMessage(array $message, string $queueName, ?OutputInterface $output): bool
    {
        try {
            $this->dispatcher->execute($message);
        } catch (\Throwable $exception) {
            Logger::log('[QueueWorker] Job execution failed: ' . $exception->getMessage(), LOG_ERR, [
                'queue' => $queueName,
                'code' => $message['code'] ?? null,
            ]);
            $output?->writeln(sprintf('<error>[queue] failed job %s on %s: %s</error>', $message['code'] ?? 'unknown', $queueName, SensitiveDataHelper::text($exception->getMessage())));
            return false;
        }
        $output?->writeln(sprintf('[queue] processed job %s on %s', $message['code'] ?? 'unknown', $queueName));
        return true;
    }

    private function releaseJobMemory(): void
    {
        Inspector::reset();
        gc_collect_cycles();
    }

    private function memoryLimitReached(): bool
    {
        $limit = CompatHelper::int('queue.worker.max_memory', self::DEFAULT_MAX_MEMORY_MB);
        return $limit > 0 && memory_get_usage(true) >= $limit * 1024 * 1024;
    }
}
