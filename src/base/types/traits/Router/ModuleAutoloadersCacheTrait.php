<?php

namespace PSFS\base\types\traits\Router;

use PSFS\base\Cache;
use PSFS\base\config\Config;
use PSFS\base\Logger;
use PSFS\base\types\helpers\CompatHelper;

/**
 * Remembers the autoloaders of the external modules found by the last scan of vendor/<module>/src.
 *
 * The class using it must provide the `$cache` property (PSFS\base\Cache).
 */
trait ModuleAutoloadersCacheTrait
{
    /** @var string[] */
    private array $foundAutoloaders = [];

    /**
     * @return string
     */
    private function getExternalModules()
    {
        $externalModules = Config::getParam('modules.extend', '');
        $externalModules .= ',psfs/auth,psfs/nosql';
        return $externalModules;
    }

    private function autoloadersCacheFile(): string
    {
        return CONFIG_DIR . DIRECTORY_SEPARATOR . 'external-autoloaders.json';
    }

    private function autoloadersSignature(): string
    {
        return sha1($this->getExternalModules() . '|' . Config::getParam('hide.modules', '') . '|' . VENDOR_DIR);
    }

    /**
     * Outside debug mode the module autoloaders found by the last scan are included straight away, instead of
     * walking vendor/<module>/src on every request. Any generation of the routes (which scans with hydration)
     * refreshes the list; router.modules.cache=false scans on every request as before.
     */
    private function includeCachedAutoloaders(): bool
    {
        if (!$this->autoloadersCacheEnabled()) {
            return false;
        }
        $files = $this->readCachedAutoloaders();
        if (null === $files) {
            return false;
        }
        foreach ($files as $file) {
            include_once $file;
        }
        return true;
    }

    /**
     * @return string[]|null the cached files when the signature matches and all of them still exist
     */
    private function readCachedAutoloaders(): ?array
    {
        $cached = $this->cache->getDataFromFile($this->autoloadersCacheFile(), Cache::JSON, true);
        if (!is_array($cached) || ($cached['signature'] ?? null) !== $this->autoloadersSignature()
            || !is_array($cached['files'] ?? null)) {
            return null;
        }
        foreach ($cached['files'] as $file) {
            if (!is_string($file) || !is_file($file)) {
                return null;
            }
        }
        return $cached['files'];
    }

    private function storeAutoloaders(): void
    {
        if (!$this->autoloadersCacheEnabled()) {
            return;
        }
        try {
            $this->cache->storeData($this->autoloadersCacheFile(), [
                'signature' => $this->autoloadersSignature(),
                'files' => array_values(array_unique($this->foundAutoloaders)),
            ], Cache::JSON, true);
        } catch (\Throwable $exception) {
            Logger::log('[Router] Unable to store the module autoloaders: ' . $exception->getMessage(), LOG_WARNING);
        }
    }

    private function autoloadersCacheEnabled(): bool
    {
        return !Config::getParam('debug', true) && !CompatHelper::legacyEnabled(
            'router.modules.cache',
            true,
            'router.modules.cache=false scans the external modules on every request; this setting will be removed'
        );
    }
}
