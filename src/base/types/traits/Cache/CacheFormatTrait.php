<?php

namespace PSFS\base\types\traits\Cache;

use PSFS\base\Cache;
use PSFS\base\Logger;
use PSFS\base\types\helpers\Inspector;

/**
 * Encoding of the cached data (json, gzip, json + gzip) in both directions.
 */
trait CacheFormatTrait
{
    /**
     * @param mixed $data
     * @param int $transform
     * @return mixed
     */
    public static function extractDataWithFormat($data = null, $transform = Cache::TEXT)
    {
        Inspector::stats('[Cache] Extracting data from cache', Inspector::SCOPE_DEBUG);
        switch ($transform) {
            case static::JSON:
                $data = json_decode($data ?: '', true);
                break;
            case static::JSONGZ:
                $data = self::extractDataWithFormat($data, static::GZIP);
                $data = self::extractDataWithFormat($data, static::JSON);
                break;
            case static::GZIP:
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
            case static::JSON:
                $data = json_encode($data, JSON_PRETTY_PRINT);
                break;
            case static::JSONGZ:
                $data = self::transformData($data, static::JSON);
                $data = self::transformData($data, static::GZIP);
                break;
            case static::GZIP:
                if (function_exists('gzcompress')) {
                    $data = gzcompress($data ?: '');
                }
                break;
        }
        return $data;
    }
}
