<?php

namespace PSFS\base\types\traits\Queue;

use PSFS\base\types\helpers\FileHelper;

/**
 * Offset mode of the file queue (queue.file.offset, default). The next job is read from the stored offset instead
 * of rewriting the file, so draining N jobs reads and writes O(N) bytes. The consumed head is dropped when the
 * queue empties or once it is big enough.
 *
 * The class using it must provide nothing else: every collaborator is in this trait or in FileHelper.
 */
trait FileQueueOffsetTrait
{
    /** Consumed bytes from which the queue file is compacted (once at least half of it is consumed) */
    private static function compactMinBytes(): int
    {
        return 1048576;
    }

    private function popFirstLine(string $queueFile): ?array
    {
        $size = (int)filesize($queueFile);
        $offset = $this->readOffset($queueFile);
        $found = $this->readNextLine($queueFile, $offset > $size ? 0 : $offset);
        if (null === $found) {
            return null;
        }
        if (null === $found['line']) {
            $this->dropQueue($queueFile);
            return null;
        }
        $this->advance($queueFile, $found['next'], $size);
        $decoded = json_decode($found['line'], true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @return array{line:?string,next:int}|null null when the file cannot be opened, line null when nothing is left
     */
    private function readNextLine(string $queueFile, int $offset): ?array
    {
        $handle = fopen($queueFile, 'rb');
        if (false === $handle) {
            return null;
        }
        try {
            fseek($handle, $offset);
            $line = $this->firstNonEmptyLine($handle);
            return ['line' => $line, 'next' => (int)ftell($handle)];
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param resource $handle
     */
    private function firstNonEmptyLine($handle): ?string
    {
        while (($line = fgets($handle)) !== false) {
            $line = trim($line);
            if ('' !== $line) {
                return $line;
            }
        }
        return null;
    }

    private function advance(string $queueFile, int $next, int $size): void
    {
        if ($next >= $size) {
            $this->dropQueue($queueFile);
            return;
        }
        if ($next >= self::compactMinBytes() && $next * 2 >= $size && $this->compact($queueFile, $next)) {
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

    /**
     * The rewriting mode knows nothing about offsets: a consumed head left by the offset mode is dropped first.
     */
    protected function compactPendingOffset(string $queueFile): void
    {
        $offset = $this->readOffset($queueFile);
        if ($offset > 0 && is_file($queueFile)) {
            $this->compact($queueFile, min($offset, (int)filesize($queueFile)));
        }
    }

    /**
     * Number of non empty lines still to consume, starting at the stored offset.
     */
    private function countPendingLines(string $queueFile): int
    {
        $handle = fopen($queueFile, 'rb');
        if (false === $handle) {
            return 0;
        }
        $offset = $this->readOffset($queueFile);
        if ($offset > 0 && $offset <= (int)filesize($queueFile)) {
            fseek($handle, $offset);
        }
        try {
            $count = 0;
            while (($line = fgets($handle)) !== false) {
                $count += '' !== trim($line) ? 1 : 0;
            }
            return $count;
        } finally {
            fclose($handle);
        }
    }
}
