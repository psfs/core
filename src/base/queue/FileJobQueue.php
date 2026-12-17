<?php

namespace PSFS\base\queue;

use PSFS\base\config\Config;
use PSFS\base\types\helpers\CompatHelper;
use PSFS\base\types\helpers\FileHelper;

class FileJobQueue implements JobQueueInterface
{
    /** Consumed bytes from which the queue file is compacted (once at least half of it is consumed) */
    private const COMPACT_MIN_BYTES = 1048576;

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

    /**
     * Reads the next job from the stored offset instead of rewriting the file, so draining N jobs reads and
     * writes O(N) bytes. The consumed head is dropped when the queue empties or once it is big enough.
     */
    private function popFirstLine(string $queueFile): ?array
    {
        $offset = $this->readOffset($queueFile);
        $size = (int)filesize($queueFile);
        if ($offset > $size) {
            $offset = 0;
        }
        $handle = fopen($queueFile, 'rb');
        if (false === $handle) {
            return null;
        }
        try {
            fseek($handle, $offset);
            $first = null;
            while (($line = fgets($handle)) !== false) {
                $line = trim($line);
                if ('' !== $line) {
                    $first = $line;
                    break;
                }
            }
            $next = (int)ftell($handle);
        } finally {
            fclose($handle);
        }
        if (null === $first) {
            $this->dropQueue($queueFile);
            return null;
        }
        $this->advance($queueFile, $next, $size);
        $decoded = json_decode($first, true);
        return is_array($decoded) ? $decoded : null;
    }

    private function advance(string $queueFile, int $next, int $size): void
    {
        if ($next >= $size) {
            $this->dropQueue($queueFile);
            return;
        }
        if ($next >= self::COMPACT_MIN_BYTES && $next * 2 >= $size && $this->compact($queueFile, $next)) {
            return;
        }
        FileHelper::writeFileAtomic($this->offsetFile($queueFile), (string)$next);
    }

    private function compact(string $queueFile, int $offset): bool
    {
        $remaining = file_get_contents($queueFile, false, null, $offset);
        if (false === $remaining || !FileHelper::writeFileAtomic($queueFile, $remaining)) {
            return false;
        }
        FileHelper::deleteFile($this->offsetFile($queueFile));
        return true;
    }

    private function dropQueue(string $queueFile): void
    {
        FileHelper::deleteFile($queueFile);
        FileHelper::deleteFile($this->offsetFile($queueFile));
    }

    private function offsetFile(string $queueFile): string
    {
        return $queueFile . '.pos';
    }

    private function readOffset(string $queueFile): int
    {
        $file = $this->offsetFile($queueFile);
        if (!is_file($file)) {
            return 0;
        }
        $value = trim((string)@file_get_contents($file));
        return ctype_digit($value) ? (int)$value : 0;
    }

    private function popFirstLineRewriting(string $queueFile): ?array
    {
        $this->compactPendingOffset($queueFile);
        $input = fopen($queueFile, 'rb');
        if (false === $input) {
            return null;
        }

        $tmpPath = $this->createTempQueuePath($queueFile);
        $output = fopen($tmpPath, 'wb');
        if (false === $output) {
            fclose($input);
            return $this->dequeueUsingFullRead($queueFile);
        }

        $result = $this->dequeueIntoTemp($input, $output);
        if ($result === null) {
            if (file_exists($tmpPath)) {
                unlink($tmpPath);
            }
            return null;
        }

        if ($result['first'] === null) {
            if (file_exists($tmpPath)) {
                unlink($tmpPath);
            }
            return null;
        }

        if (!$this->commitDequeuedState($queueFile, $tmpPath, $result['has_remaining'])) {
            return null;
        }

        $decoded = json_decode($result['first'], true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * The rewriting mode knows nothing about offsets: a consumed head left by the offset mode is dropped first.
     */
    private function compactPendingOffset(string $queueFile): void
    {
        $offset = $this->readOffset($queueFile);
        if ($offset > 0 && is_file($queueFile)) {
            $this->compact($queueFile, min($offset, (int)filesize($queueFile)));
        }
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
        $handle = fopen($queueFile, 'rb');
        if (false === $handle) {
            return 0;
        }
        $count = 0;
        $offset = $this->readOffset($queueFile);
        if ($offset > 0 && $offset <= (int)filesize($queueFile)) {
            fseek($handle, $offset);
        }
        try {
            while (($line = fgets($handle)) !== false) {
                if ('' !== trim($line)) {
                    $count++;
                }
            }
        } finally {
            fclose($handle);
        }
        return $count;
    }

    protected function queueFile(string $queue): string
    {
        $slug = trim((string)preg_replace('/[^a-z0-9\-_]+/i', '-', strtolower($queue)), '-');
        if ('' === $slug) {
            $slug = 'default';
        }
        return $this->basePath . DIRECTORY_SEPARATOR . $slug . '-' . sha1($queue) . '.queue';
    }

    protected function dequeueUsingFullRead(string $queueFile): ?array
    {
        $lines = file($queueFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (false === $lines || [] === $lines) {
            return null;
        }
        $raw = array_shift($lines);
        $rewritten = [] === $lines ? '' : implode(PHP_EOL, $lines) . PHP_EOL;
        if (!FileHelper::writeFileAtomic($queueFile, $rewritten)) {
            return null;
        }
        if ('' === $rewritten) {
            FileHelper::deleteFile($queueFile);
        }
        $decoded = json_decode((string)$raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    protected function createTempQueuePath(string $queueFile): string
    {
        $random = uniqid('tmp_', true);
        return $queueFile . '.' . $random;
    }

    /**
     * @param resource $input
     * @param resource $output
     * @return array{first:?string,has_remaining:bool}|null
     */
    protected function dequeueIntoTemp($input, $output): ?array
    {
        $first = null;
        $hasRemaining = false;

        try {
            while (($line = fgets($input)) !== false) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }

                if ($first === null) {
                    $first = $line;
                    continue;
                }

                if (false === fwrite($output, $line . PHP_EOL)) {
                    return null;
                }
                $hasRemaining = true;
            }
        } finally {
            fclose($input);
            fclose($output);
        }

        return [
            'first' => $first,
            'has_remaining' => $hasRemaining,
        ];
    }

    protected function commitDequeuedState(string $queueFile, string $tmpPath, bool $hasRemaining): bool
    {
        if (!$hasRemaining) {
            FileHelper::deleteFile($queueFile);
            if (file_exists($tmpPath)) {
                unlink($tmpPath);
            }
            return true;
        }

        if (rename($tmpPath, $queueFile)) {
            return true;
        }

        $remaining = file_get_contents($tmpPath);
        if (file_exists($tmpPath)) {
            unlink($tmpPath);
        }

        return false !== $remaining && FileHelper::writeFileAtomic($queueFile, $remaining);
    }
}
