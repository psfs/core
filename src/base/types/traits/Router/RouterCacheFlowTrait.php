<?php

namespace PSFS\base\types\traits\Router;

use PSFS\base\Cache;
use PSFS\base\Logger;
use PSFS\base\config\Config;
use PSFS\base\exception\RouterException;
use PSFS\base\types\helpers\CompatHelper;
use PSFS\base\types\helpers\Inspector;
use PSFS\base\types\helpers\RouterHelper;

trait RouterCacheFlowTrait
{
    use RouteMatchingTrait;

    /** @var array{0:float,1:string}|null */
    private ?array $fingerprintMemo = null;

    /**
     * Contract: provided by ModulesTrait.
     */
    abstract protected function calculateRoutingFingerprint(): string;

    /**
     * @param array $action
     * @param array $params
     * @return bool
     */
    protected function checkRequirements(array $action, $params = [])
    {
        Inspector::stats('[Router] Checking request requirements', Inspector::SCOPE_DEBUG);
        if (!empty($params) && !empty($action['requirements'])) {
            $checked = 0;
            foreach (array_keys($params) as $key) {
                if (in_array($key, $action['requirements'], true) && strlen($params[$key])) {
                    $checked++;
                }
            }
            return count($action['requirements']) === $checked;
        }
        return true;
    }

    private function loadRoutingCache(): array
    {
        $cached = $this->cache->getDataFromFile(CONFIG_DIR . DIRECTORY_SEPARATOR . 'urls.json', $this->cacheType, true);
        if (is_array($cached) && count($cached) === 2) {
            return [$cached[0] ?: [], $cached[1] ?: []];
        }
        return [[], []];
    }

    private function loadDomainsCache(): array
    {
        $domains = $this->cache->getDataFromFile(
            CONFIG_DIR . DIRECTORY_SEPARATOR . 'domains.json',
            $this->cacheType,
            true
        );
        return is_array($domains) ? $domains : [];
    }

    private function shouldRebuildRouting(): bool
    {
        if (empty($this->routing)) {
            return true;
        }
        if (!Config::getParam('debug', true)) {
            return false;
        }
        return !$this->isRoutingMetaFresh();
    }

    private function mapNotFoundException(RouterException $exception): RouterException
    {
        Logger::log($exception->getMessage(), LOG_WARNING);
        return new RouterException(t('Page not found'), $exception->getCode());
    }

    private function normalizeHomeAction(mixed $home): ?string
    {
        if (null === $home) {
            return null;
        }
        $value = trim((string)$home);
        return '' === $value ? null : $value;
    }

    private function resolveHomeRouteParams(string $home): ?array
    {
        $homeParams = null;
        foreach ($this->routing as $pattern => $params) {
            [, $route] = RouterHelper::extractHttpRoute($pattern);
            if (preg_match('/' . preg_quote($route, '/') . '$/i', '/' . $home)) {
                $homeParams = $params;
            }
        }
        return is_array($homeParams) ? $homeParams : null;
    }

    private function isRoutingMetaFresh(): bool
    {
        $meta = $this->loadRoutingMeta();
        if (empty($meta['fingerprint'])) {
            return false;
        }
        $currentFingerprint = $this->currentRoutingFingerprint();
        return hash_equals((string)$meta['fingerprint'], (string)$currentFingerprint);
    }

    /**
     * router.fingerprint.ttl (seconds, default 0 = every request) keeps the fingerprint of the controllers
     * for a while in long lived workers, so debug mode does not walk every controller file on each request.
     */
    private function currentRoutingFingerprint(): string
    {
        $ttl = CompatHelper::int('router.fingerprint.ttl', 0);
        if ($ttl > 0 && null !== $this->fingerprintMemo && microtime(true) - $this->fingerprintMemo[0] < $ttl) {
            return $this->fingerprintMemo[1];
        }
        $fingerprint = $this->calculateRoutingFingerprint();
        $this->fingerprintMemo = [microtime(true), $fingerprint];
        return $fingerprint;
    }

    private function loadRoutingMeta(): array
    {
        $metaPath = CONFIG_DIR . DIRECTORY_SEPARATOR . $this->routingMetaFileName();
        $meta = $this->cache->getDataFromFile($metaPath, Cache::JSON, true);
        return is_array($meta) ? $meta : [];
    }

    private function storeRoutingMeta(): void
    {
        $metaPath = CONFIG_DIR . DIRECTORY_SEPARATOR . $this->routingMetaFileName();
        $payload = [
            'fingerprint' => $this->calculateRoutingFingerprint(),
            'updated_at' => date('c'),
        ];
        $this->cache->storeData($metaPath, $payload, Cache::JSON, true);
    }

    private function routingMetaFileName(): string
    {
        return 'routes.meta.json';
    }
}
