<?php

namespace PSFS\runtime\swoole;

use PSFS\base\Cache;
use PSFS\base\Request;
use PSFS\base\Router;
use PSFS\base\config\Config;
use PSFS\base\types\helpers\LogHelper;
use PSFS\base\Security;
use PSFS\base\SingletonRegistry;
use PSFS\base\Template;
use PSFS\base\extension\CustomTranslateExtension;
use PSFS\base\types\helpers\EventHelper;
use PSFS\base\types\helpers\Inspector;
use PSFS\base\types\helpers\MetadataReader;
use PSFS\base\types\helpers\ResponseHelper;
use PSFS\Dispatcher;

class SwooleRuntimeStateManager
{
    /** Kept per worker: they are rebuilt only when a file of CONFIG_DIR changes (swoole.worker_singletons) */
    private const DEFAULT_WORKER_SINGLETONS = [Config::class, Cache::class, Router::class];
    /** Files modified less than this many seconds ago always rebuild: mtime has one second resolution */
    private const STAMP_MIN_AGE = 2;

    private static string $workerStamp = '';

    public function resetBeforeRequest(): void
    {
        $this->refreshWorkerScope();
        ResponseHelper::$headers_sent = [];
        Inspector::reset();
        EventHelper::clear(EventHelper::EVENT_END_REQUEST);
        SingletonRegistry::clear();
        Dispatcher::dropInstance();
        Request::dropInstance();
        Security::dropInstance();
        Template::dropInstance();
        CustomTranslateExtension::resetRuntimeState();
    }

    public function cleanupAfterRequest(string $contextId): void
    {
        // The response is already out: this is the end of the request that a shutdown function would be in php-fpm
        MetadataReader::drainPendingRegenerations();
        if (session_status() === PHP_SESSION_ACTIVE) {
            $closed = session_write_close();
            if (false === $closed) {
                // Continue cleanup even if session close failed.
            }
        }
        if (function_exists('session_id')) {
            $sessionId = session_id('');
            if (false === $sessionId) {
                // Ignore invalid session id reset attempts.
            }
        }
        $_SESSION = [];
        ResponseHelper::$headers_sent = [];
        EventHelper::clear(EventHelper::EVENT_END_REQUEST);
        SingletonRegistry::clear();
        CustomTranslateExtension::resetRuntimeState();

        if (function_exists('header_remove')) {
            header_remove();
        }

        if (
            isset($_SERVER[SingletonRegistry::CONTEXT_SESSION]) &&
            $_SERVER[SingletonRegistry::CONTEXT_SESSION] === $contextId
        ) {
            unset($_SERVER[SingletonRegistry::CONTEXT_SESSION]);
        }
        unset($_SERVER[SwooleRequestHandler::RAW_BODY_SERVER_KEY]);
    }

    /**
     * swoole.worker_singletons: comma separated classes kept per worker. 'none' (or empty) rebuilds every singleton
     * on each request, as before.
     */
    private function refreshWorkerScope(): void
    {
        $classes = $this->workerClasses();
        SingletonRegistry::setWorkerClasses($classes);
        if ([] === $classes) {
            return;
        }
        $stamp = $this->configStamp();
        if ($stamp !== self::$workerStamp) {
            SingletonRegistry::clearWorker();
            self::$workerStamp = $stamp;
        }
    }

    /**
     * @return string[]
     */
    private function workerClasses(): array
    {
        $setting = LogHelper::setting('swoole.worker_singletons');
        if (null === $setting) {
            return self::DEFAULT_WORKER_SINGLETONS;
        }
        $list = array_filter(array_map('trim', explode(',', (string)$setting)));
        return 'none' === strtolower(implode(',', $list)) ? [] : array_values($list);
    }

    /**
     * @return string[]
     */
    protected function configFiles(): array
    {
        return glob(CONFIG_DIR . DIRECTORY_SEPARATOR . '*.json') ?: [];
    }

    private function configStamp(): string
    {
        if (!defined('CONFIG_DIR')) {
            return '';
        }
        clearstatcache();
        $parts = [];
        $recent = false;
        foreach ($this->configFiles() as $file) {
            $mtime = (int)@filemtime($file);
            $recent = $recent || time() - $mtime < self::STAMP_MIN_AGE;
            $parts[] = $file . ':' . $mtime . ':' . (int)@filesize($file);
        }
        return $recent ? 'recent:' . uniqid('', true) : md5(implode('|', $parts));
    }
}
