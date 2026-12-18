<?php

namespace PSFS\base;

use PSFS\base\config\Config;
use PSFS\base\exception\ConfigException;
use PSFS\base\exception\GeneratorException;
use PSFS\base\types\helpers\CompatHelper;
use PSFS\base\types\helpers\FileHelper;
use PSFS\base\types\helpers\GeneratorHelper;
use PSFS\base\types\helpers\Inspector;
use PSFS\base\types\traits\Cache\CacheFormatTrait;
use PSFS\base\types\traits\Cache\CacheMemoTrait;
use PSFS\base\types\traits\Cache\CacheResponseTrait;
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

    use SingletonTrait;
    use CacheMemoTrait;
    use CacheFormatTrait;
    use CacheResponseTrait;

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
        $this->forgetMemoized($absolutePath);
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
}
