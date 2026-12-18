<?php

namespace PSFS\base\queue;

use PSFS\base\config\Config;
use PSFS\base\types\helpers\CompatHelper;
use PSFS\base\types\helpers\FileHelper;
use PSFS\base\types\traits\Queue\FileQueueOffsetTrait;
use PSFS\base\types\traits\Queue\FileQueueRewriteTrait;

class FileJobQueue implements JobQueueInterface
{
    use FileQueueOffsetTrait;
    use FileQueueRewriteTrait;

    private string $basePath;

    public function __construct(?string $basePath = null)
    {
        $this->basePath = rtrim((string)($basePath ?: Config::getParam('job.queue.file.path', CACHE_DIR . DIRECTORY_SEPARATOR . 'queue')), DIRECTORY_SEPARATOR);
    }

    public function enqueue(string $queue, array $payload): bool
    {
        $queueFile = $this->queueFile($queue);
        $lockPath = $queueFile . '.lock';
        $line = json_encode($payload);
        if (false === $line) {
            return false;
        }
        $line .= PHP_EOL;

        return true === FileHelper::withExclusiveLock($lockPath, $this->appendLine(...), $queueFile, $line);
    }

    private function appendLine(string $queueFile, string $line): bool
    {
        $dir = dirname($queueFile);
        if (!is_dir($dir) && mkdir($dir, 0775, true) === false && !is_dir($dir)) {
            return false;
        }
        $handle = fopen($queueFile, 'ab');
        if (false === $handle) {
            return false;
        }
        try {
            return false !== fwrite($handle, $line);
        } finally {
            fclose($handle);
        }
    }

    public function dequeue(string $queue): ?array
    {
        $queueFile = $this->queueFile($queue);
        if (!is_file($queueFile) || !is_readable($queueFile)) {
            return null;
        }
        $lockPath = $queueFile . '.lock';

        if (CompatHelper::legacyEnabled(
            'queue.file.offset',
            true,
            'queue.file.offset=false rewrites the whole queue file on every dequeue; this setting will be removed'
        )) {
            return FileHelper::withExclusiveLock($lockPath, $this->popFirstLineRewriting(...), $queueFile);
        }
        return FileHelper::withExclusiveLock($lockPath, $this->popFirstLine(...), $queueFile);
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function size(string $queue): int
    {
        $queueFile = $this->queueFile($queue);
        if (!is_file($queueFile) || !is_readable($queueFile)) {
            return 0;
        }
        return $this->countPendingLines($queueFile);
    }

    protected function queueFile(string $queue): string
    {
        $slug = trim((string)preg_replace('/[^a-z0-9\-_]+/i', '-', strtolower($queue)), '-');
        if ('' === $slug) {
            $slug = 'default';
        }
        return $this->basePath . DIRECTORY_SEPARATOR . $slug . '-' . sha1($queue) . '.queue';
    }
}
