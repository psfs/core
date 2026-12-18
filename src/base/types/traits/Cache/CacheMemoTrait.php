<?php

namespace PSFS\base\types\traits\Cache;

use PSFS\base\types\helpers\CompatHelper;
use PSFS\base\types\helpers\FileHelper;

/**
 * Per process memory of the decoded state files. The class using it must define the JSON and JSONGZ formats and
 * extractDataWithFormat() (CacheFormatTrait).
 */
trait CacheMemoTrait
{

    /** @var array<string,array{0:string,1:mixed}> */
    private static array $memo = [];

    private static function memoMaxFiles(): int
    {
        return 32;
    }

    /** Files modified less than this many seconds ago are never memoized, mtime has one second resolution */
    private static function memoMinAge(): int
    {
        return 2;
    }

    private function isMemoizable(int $transform): bool
    {
        return in_array($transform, [static::JSON, static::JSONGZ], true)
            && !CompatHelper::legacyEnabled(
                'cache.read.memoize',
                true,
                'cache.read.memoize=false decodes the state files (config, routes, domains) on every read; this setting will be removed'
            );
    }

    /**
     * State files (config.json, urls.json, domains.json...) are decoded once per process and again only when their
     * mtime or size change, so long lived workers and repeated reads in a request do not parse them every time.
     */
    private function readMemoized(string $absolutePath, int $transform): mixed
    {
        clearstatcache(true, $absolutePath);
        $mtime = @filemtime($absolutePath);
        $size = @filesize($absolutePath);
        if (false === $mtime || false === $size) {
            $this->forgetMemoized($absolutePath);
            return self::extractDataWithFormat(null, $transform);
        }
        $stamp = $mtime . ':' . $size . ':' . $transform;
        if (isset(self::$memo[$absolutePath]) && self::$memo[$absolutePath][0] === $stamp) {
            return self::$memo[$absolutePath][1];
        }
        $data = self::extractDataWithFormat(FileHelper::readFile($absolutePath), $transform);
        $this->rememberMemoized($absolutePath, $stamp, $data, $mtime);
        return $data;
    }

    private function rememberMemoized(string $absolutePath, string $stamp, mixed $data, int $mtime): void
    {
        if (time() - $mtime < self::memoMinAge()) {
            $this->forgetMemoized($absolutePath);
            return;
        }
        if (count(self::$memo) >= self::memoMaxFiles()) {
            array_shift(self::$memo);
        }
        self::$memo[$absolutePath] = [$stamp, $data];
    }

    private function forgetMemoized(string $absolutePath): void
    {
        unset(self::$memo[$absolutePath]);
    }
}
