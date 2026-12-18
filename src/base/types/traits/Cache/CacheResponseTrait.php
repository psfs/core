<?php

namespace PSFS\base\types\traits\Cache;

use PSFS\base\Cache;
use PSFS\base\Logger;
use PSFS\base\Request;
use PSFS\base\Security;
use PSFS\base\config\Config;
use PSFS\base\types\Api;
use PSFS\base\types\helpers\CompatHelper;
use PSFS\base\types\helpers\FileHelper;
use PSFS\base\types\helpers\Inspector;

/**
 * Response cache of the GET actions: whether a request needs it, where it lives and how a write purges it.
 */
trait CacheResponseTrait
{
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
            $action = Security::getInstance()->getSessionKey(static::CACHE_SESSION_VAR);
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
        $action = Security::getInstance()->getSessionKey(static::CACHE_SESSION_VAR);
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
            $action = Security::getInstance()->getSessionKey(static::CACHE_SESSION_VAR);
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
