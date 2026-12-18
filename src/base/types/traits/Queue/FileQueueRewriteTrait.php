<?php

namespace PSFS\base\types\traits\Queue;

use PSFS\base\types\helpers\FileHelper;

/**
 * Legacy mode of the file queue (queue.file.offset=false): every dequeue rewrites the whole queue file.
 * It needs compactPendingOffset() from FileQueueOffsetTrait to drop a head consumed by the offset mode.
 */
trait FileQueueRewriteTrait
{
    abstract protected function compactPendingOffset(string $queueFile): void;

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
        if (null === $result || null === $result['first']) {
            $this->discardTempFile($tmpPath);
            return null;
        }
        if (!$this->commitDequeuedState($queueFile, $tmpPath, $result['has_remaining'])) {
            return null;
        }

        $decoded = json_decode($result['first'], true);
        return is_array($decoded) ? $decoded : null;
    }

    private function discardTempFile(string $tmpPath): void
    {
        if (file_exists($tmpPath)) {
            unlink($tmpPath);
        }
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
        return $queueFile . '.' . uniqid('tmp_', true);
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
                if ('' === $line) {
                    continue;
                }
                if (null === $first) {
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

        return ['first' => $first, 'has_remaining' => $hasRemaining];
    }

    protected function commitDequeuedState(string $queueFile, string $tmpPath, bool $hasRemaining): bool
    {
        if (!$hasRemaining) {
            FileHelper::deleteFile($queueFile);
            $this->discardTempFile($tmpPath);
            return true;
        }
        if (rename($tmpPath, $queueFile)) {
            return true;
        }

        $remaining = file_get_contents($tmpPath);
        $this->discardTempFile($tmpPath);

        return false !== $remaining && FileHelper::writeFileAtomic($queueFile, $remaining);
    }
}
