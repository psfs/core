<?php

namespace PSFS\base;

use PSFS\base\config\Config;
use PSFS\base\exception\ConfigException;
use PSFS\base\exception\GeneratorException;
use PSFS\base\types\Api;
use PSFS\base\types\helpers\CompatHelper;
use PSFS\base\types\helpers\FileHelper;
use PSFS\base\types\helpers\GeneratorHelper;
use PSFS\base\types\helpers\Inspector;
use PSFS\base\types\traits\SingletonTrait;

/**
 * @package PSFS\base
 */
class Cache
{
    /**
     * @var \Memcache
     */
    protected $memcache = null;

    const JSON = 1;
    const TEXT = 2;
    const GZIP = 3;
    const JSONGZ = 4;
    const MEMCACHE = 5;
    const REDIS = 6;

    const CACHE_SESSION_VAR = '__CACHE__';
    private const MEMO_MAX_FILES = 32;
    /** Files modified less than this many seconds ago are never memoized, mtime has one second resolution */
    private const MEMO_MIN_AGE = 2;

    /** @var array<string,array{0:string,1:mixed}> */
    private static array $memo = [];

    use SingletonTrait;

    public function __construct()
    {
        $this->setLoaded(true);
    }

    /**
     * @return bool
     */
    public static function canUseMemcache()
    {
        return Config::getParam('psfs.memcache', false) && !Config::getParam('debug') && class_exists('Memcached');
    }

    /**
     * @return bool
     */
    public static function canUseRedis()
    {
        return Config::getParam('psfs.redis', false) && !Config::getParam('debug') && class_exists('Redis');
    }

    /**
     * @param string $data
     * @param string $path
     * @throws GeneratorException
     * @throws ConfigException
     */
    private function saveTextToFile($data, $path)
    {
        GeneratorHelper::createDir(dirname($path));
        if (false === FileHelper::writeFile($path, $data)) {
            throw new ConfigException(t('Insufficient permissions to write file ') . $path);
        }
    }

    /**
     * @param string $path
     * @param int $transform
     * @param boolean $absolute
     * @return mixed
     */
    public function getDataFromFile($path, $transform = Cache::TEXT, $absolute = false)
    {
        Inspector::stats('[Cache] Gathering data from cache', Inspector::SCOPE_DEBUG);
        $absolutePath = $absolute ? $path : CACHE_DIR . DIRECTORY_SEPARATOR . $path;
        if ($absolute && $this->isMemoizable($transform)) {
            return $this->readMemoized($absolutePath, $transform);
        }
        $data = null;
        if (file_exists($absolutePath)) {
            $data = FileHelper::readFile($absolutePath);
        }
        return self::extractDataWithFormat($data, $transform);
    }

    private function isMemoizable(int $transform): bool
    {
        return in_array($transform, [self::JSON, self::JSONGZ], true)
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
            unset(self::$memo[$absolutePath]);
            return self::extractDataWithFormat(null, $transform);
        }
        $stamp = $mtime . ':' . $size . ':' . $transform;
        if (isset(self::$memo[$absolutePath]) && self::$memo[$absolutePath][0] === $stamp) {
            return self::$memo[$absolutePath][1];
        }
        $data = self::extractDataWithFormat(FileHelper::readFile($absolutePath), $transform);
        if (time() - $mtime < self::MEMO_MIN_AGE) {
            unset(self::$memo[$absolutePath]);
            return $data;
        }
        if (count(self::$memo) >= self::MEMO_MAX_FILES) {
            array_shift(self::$memo);
        }
        self::$memo[$absolutePath] = [$stamp, $data];
        return $data;
    }

    /**
     * @param string $path
     * @param int $expires
     * @param boolean $absolute
     * @return bool
     */
    private function hasExpiredCache($path, $expires = 300, $absolute = false)
    {
        Inspector::stats('[Cache] Checking expiration', Inspector::SCOPE_DEBUG);
        $absolutePath = ($absolute) ? $path : CACHE_DIR . DIRECTORY_SEPARATOR . $path;
        clearstatcache(true, $absolutePath);
        $lasModificationDate = @filemtime($absolutePath);
        if (false === $lasModificationDate) {
            return true;
        }
        return ($lasModificationDate + $expires <= time());
    }

    /**
     * @param mixed $data
     * @param int $transform
     * @return mixed
     */
    public static function extractDataWithFormat($data = null, $transform = Cache::TEXT)
    {
        Inspector::stats('[Cache] Extracting data from cache', Inspector::SCOPE_DEBUG);
        switch ($transform) {
            case self::JSON:
                $data = json_decode($data ?: '', true);
                break;
            case self::JSONGZ:
                $data = self::extractDataWithFormat($data, self::GZIP);
                $data = self::extractDataWithFormat($data, self::JSON);
                break;
            case self::GZIP:
                if (null !== $data && function_exists('gzuncompress')) {
                    $data = @gzuncompress($data ?: '');
                }
                break;
        }
        return $data;
    }

    /**
     * @param string $data
     * @param int $transform
     * @return string
     */
    public static function transformData($data, $transform = Cache::TEXT)
    {
        Logger::log('Transform data in cache', LOG_DEBUG, null, false, 'cache');
        switch ($transform) {
            case self::JSON:
                $data = json_encode($data, JSON_PRETTY_PRINT);
                break;
            case self::JSONGZ:
                $data = self::transformData($data, self::JSON);
                $data = self::transformData($data, self::GZIP);
                break;
            case self::GZIP:
                if (function_exists('gzcompress')) {
                    $data = gzcompress($data ?: '');
                }
                break;
        }
        return $data;
    }

    /**
     * @param string $path
     * @param mixed $data
     * @param int $transform
     * @param bool $absolute
     * @throws GeneratorException
     * @throws ConfigException
     */
    public function storeData($path, $data, $transform = Cache::TEXT, $absolute = false)
    {
        Inspector::stats('[Cache] Store data in cache', Inspector::SCOPE_DEBUG);
        $data = self::transformData($data, $transform);
        $absolutePath = $absolute ? $path : CACHE_DIR . DIRECTORY_SEPARATOR . $path;
        unset(self::$memo[$absolutePath]);
        $this->saveTextToFile($data, $absolutePath);
    }

    /**
     * @param string $path
     * @param int $expires
     * @param callable $function
     * @param int $transform
     * @param bool $ignoreExpiration
     * @return mixed|null
     * @throws GeneratorException
     * @throws ConfigException
     */
    public function readFromCache(
        $path,
        $expires = 300,
        $function = null,
        $transform = Cache::TEXT,
        $ignoreExpiration = false
    ) {
        $data = null;
        Inspector::stats('[Cache] Reading data from cache: ' . json_encode(['path' => $path]), Inspector::SCOPE_DEBUG);
        if (file_exists(CACHE_DIR . DIRECTORY_SEPARATOR . $path)) {
            if (!$ignoreExpiration && $this->hasExpiredCache($path, $expires)) {
                return $this->refreshExpired($path, $function, $transform);
            }
            $data = $this->getDataFromFile($path, $transform);
        }
        return $data;
    }

    /**
     * An expired entry is regenerated with $function when there is one. Without it the entry is a miss, so the
     * caller regenerates it (cache.read.never_expire=true restores the old behaviour of serving it forever).
     */
    private function refreshExpired(string $path, mixed $function, int $transform): mixed
    {
        if (is_callable($function)) {
            $data = $function();
            $this->storeData($path, $data, $transform);
            return $data;
        }
        if (CompatHelper::legacyEnabled(
            'cache.read.never_expire',
            false,
            'cache.read.never_expire=true serves expired cache entries forever when no regeneration callback is given; this setting will be removed'
        )) {
            return $this->getDataFromFile($path, $transform);
        }
        return null;
    }

    /**
     * @return bool
     */
    private static function checkAdminSite()
    {
        return Security::getInstance()->canAccessRestrictedAdmin();
    }

    /**
     * @return integer|boolean
     */
    public static function needCache()
    {
        $needCache = false;
        Logger::log('Checking cache requirements', LOG_DEBUG, null, false, 'cache');
        if (!self::checkAdminSite() && !Config::getParam('debug') && Config::getParam('cache.data.enable', false)) {
            $action = Security::getInstance()->getSessionKey(self::CACHE_SESSION_VAR);
            Logger::log('Gathering cache params from Session', LOG_DEBUG, $action, false, 'cache');
            if (null !== $action && array_key_exists('cache', $action) && $action['cache'] > 0) {
                $needCache = $action['cache'];
            }
        }
        return $needCache;
    }

    /**
     * @return array
     */
    public function getRequestCacheHash()
    {
        $hashPath = null;
        $filename = null;
        $action = Security::getInstance()->getSessionKey(self::CACHE_SESSION_VAR);
        Inspector::stats('[Cache] Gathering cache hash for request', Inspector::SCOPE_DEBUG);
        if (null !== $action && $action['cache'] > 0) {
            $query = $action['params'];
            $query[Api::HEADER_API_LANG] = Request::header(Api::HEADER_API_LANG, 'en');
            $filename = FileHelper::generateHashFilename($action['http'], $action['slug'], $query);
            $hashPath = FileHelper::generateCachePath($action, $query);
            Inspector::stats(
                '[Cache] Cache file calculated: ' . json_encode(['file' => $filename, 'hash' => $hashPath]),
                Inspector::SCOPE_DEBUG
            );
            Logger::log('Cache file calculated', LOG_DEBUG, ['file' => $filename, 'hash' => $hashPath], false, 'cache');
        }
        return [$hashPath, $filename];
    }

    public function flushCache()
    {
        if (Config::getParam('cache.data.enable', false)) {
            Inspector::stats('[Cache] Flushing cache', Inspector::SCOPE_DEBUG);
            $action = Security::getInstance()->getSessionKey(self::CACHE_SESSION_VAR);
            if (is_array($action)) {
                $this->purgeControllerCache($action);
            }
        }
    }

    /**
     * Writes invalidate every cached response of the controller class (module/Class under cache/json), which is
     * where the response cache of GET actions lives. cache.flush.legacy=true restores the previous behaviour,
     * where the computed path never existed and nothing was purged.
     */
    private function purgeControllerCache(array $action): void
    {
        if (CompatHelper::legacyEnabled(
            'cache.flush.legacy',
            false,
            'cache.flush.legacy=true keeps the response cache from being purged after POST/PUT/DELETE; this setting will be removed'
        )) {
            return;
        }
        $relative = rtrim(FileHelper::generateCachePath($action, (array)($action['params'] ?? [])), DIRECTORY_SEPARATOR);
        $controllerPath = dirname($relative, 3);
        if ('.' === $controllerPath || str_contains($controllerPath, '..')) {
            return;
        }
        FileHelper::deleteDir(CACHE_DIR . DIRECTORY_SEPARATOR . 'json' . DIRECTORY_SEPARATOR . $controllerPath);
    }
}
