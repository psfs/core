<?php

namespace PSFS\base\reflection;

use PSFS\base\Cache;
use PSFS\base\Logger;
use PSFS\base\types\helpers\CompatHelper;
use ReflectionClass;

class FileReflectionCacheRepository implements ReflectionCacheRepositoryInterface
{
    protected string $className;
    protected string $cacheFilename;
    protected string $signatureFilename;
    protected Cache $cache;

    private const MEMO_MAX_CLASSES = 1024;
    /** Sources modified less than this many seconds ago are never memoized, mtime has one second resolution */
    private const MEMO_MIN_AGE = 2;

    /** @var array<string,array{0:string,1:array}> class => [source stamp, properties] */
    private static array $memo = [];

    public function __construct(string $className, ?Cache $cache = null)
    {
        $this->className = ltrim($className, '\\');
        $this->cacheFilename = $this->buildCacheFilename($this->className);
        $this->signatureFilename = $this->cacheFilename . '.sig';
        $this->cache = $cache ?? Cache::getInstance();
    }

    /**
     * The properties of a class only change with its source, so a process keeps them while the source file keeps
     * its mtime and size. cache.reflections.memoize=false reads the cache files on every call, as before.
     */
    public function read(): array
    {
        $stamp = $this->memoStamp();
        if (null !== $stamp && isset(self::$memo[$this->className]) && self::$memo[$this->className][0] === $stamp) {
            return self::$memo[$this->className][1];
        }
        $properties = $this->readFromFiles();
        if (null !== $stamp && [] !== $properties) {
            $this->remember($stamp, $properties);
        }
        return $properties;
    }

    private function memoStamp(): ?string
    {
        if (CompatHelper::legacyEnabled(
            'cache.reflections.memoize',
            true,
            'cache.reflections.memoize=false reads and validates the reflection cache files on every call; this setting will be removed'
        ) || !class_exists($this->className)) {
            return null;
        }
        $file = (new ReflectionClass($this->className))->getFileName();
        if (!is_string($file)) {
            return null;
        }
        clearstatcache(true, $file);
        $mtime = @filemtime($file);
        $size = @filesize($file);
        if (false === $mtime || false === $size || time() - $mtime < self::MEMO_MIN_AGE) {
            return null;
        }
        return $mtime . ':' . $size;
    }

    private function remember(string $stamp, array $properties): void
    {
        if (count(self::$memo) >= self::MEMO_MAX_CLASSES) {
            array_shift(self::$memo);
        }
        self::$memo[$this->className] = [$stamp, $properties];
    }

    private function readFromFiles(): array
    {
        $stored = $this->cache->getDataFromFile($this->cacheFilename, Cache::JSON);
        if (!is_array($stored)) {
            return [];
        }
        $storedSignature = $this->cache->getDataFromFile($this->signatureFilename, Cache::TEXT);
        if (is_string($storedSignature) && '' !== trim($storedSignature)) {
            $currentSignature = $this->getSourceSignature();
            if (trim($storedSignature) !== $currentSignature) {
                $this->invalidate();
                return [];
            }
        }
        return $stored;
    }

    public function save(array $properties): bool
    {
        unset(self::$memo[$this->className]);
        try {
            $this->cache->storeData($this->cacheFilename, $properties, Cache::JSON);
            $this->cache->storeData($this->signatureFilename, $this->getSourceSignature(), Cache::TEXT);
            return true;
        } catch (\Throwable $exception) {
            Logger::log('[Reflections][File] ' . $exception->getMessage(), LOG_WARNING);
            return false;
        }
    }

    public function refresh(): array
    {
        $this->invalidate();
        return $this->read();
    }

    public function invalidate(): void
    {
        unset(self::$memo[$this->className]);
        $cacheFile = $this->getCachePath();
        $signatureFile = $this->getSignaturePath();
        if (file_exists($cacheFile) && @unlink($cacheFile) === false) {
            Logger::log(
                '[FileReflectionCacheRepositori::invalidate] Failed to delete cache file: ' . $cacheFile,
                LOG_WARNING
            );
        }
        if (file_exists($signatureFile) && @unlink($signatureFile) === false) {
            Logger::log(
                '[FileReflectionCacheRepositori::invalidate] Failed to delete signature file: ' . $signatureFile,
                LOG_WARNING
            );
        }
    }

    public function getCachePath(): string
    {
        return CACHE_DIR . DIRECTORY_SEPARATOR . $this->cacheFilename;
    }

    public function getSignaturePath(): string
    {
        return CACHE_DIR . DIRECTORY_SEPARATOR . $this->signatureFilename;
    }

    public function getSourceSignature(): string
    {
        $file = null;
        if (class_exists($this->className)) {
            $reflection = new ReflectionClass($this->className);
            $file = $reflection->getFileName();
        }
        if (is_string($file) && file_exists($file)) {
            return (string)filemtime($file) . ':' . sha1_file($file);
        }
        return 'class:' . sha1($this->className);
    }

    public function getClassName(): string
    {
        return $this->className;
    }

    private function buildCacheFilename(string $className): string
    {
        $hash = sha1($className);
        return 'reflections' . DIRECTORY_SEPARATOR . substr($hash, 0, 2) . DIRECTORY_SEPARATOR . substr(
                $hash,
                2,
                2
            ) . DIRECTORY_SEPARATOR . $hash . '.json';
    }
}
