<?php

namespace PSFS\base\types\traits\Router;

use PSFS\base\Cache;
use PSFS\base\Logger;
use PSFS\base\Request;
use PSFS\base\config\Config;
use PSFS\base\exception\RouterException;
use PSFS\base\types\helpers\CompatHelper;
use PSFS\base\types\helpers\Inspector;
use PSFS\base\types\helpers\RouterHelper;

trait RouterCacheFlowTrait
{
    private ?array $routeIndex = null;
    private ?array $routeIndexSource = null;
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

    private function buildMatchContext(string $route): array
    {
        $parts = parse_url($route);
        $path = array_key_exists('path', $parts) ? $parts['path'] : $route;
        if ('/' !== $path) {
            $path = rtrim($path, '/');
            if ('' === $path) {
                $path = '/';
            }
        }
        return [$path, Request::getInstance()->getMethod()];
    }

    private function findMatchingRoute(string $path, string $httpRequest): ?array
    {
        // Fast path: native psfs extension (same semantics, ~20x faster). Falls back to PHP when absent.
        if (\function_exists('psfs_find_route')) {
            return \psfs_find_route($this->routing, $path, $httpRequest, (bool)Config::getParam('allow.double.slashes', true));
        }
        $bestExact = null;
        $bestExactScore = PHP_INT_MIN;
        $bestFallback = null;
        $bestFallbackScore = PHP_INT_MIN;
        $legacy = CompatHelper::legacyEnabled(
            'router.match.indexed',
            true,
            'router.match.indexed=false matches every route with regular expressions on each request; this setting will be removed'
        );
        $pathKey = $legacy ? null : $this->staticMatchKey($path);
        $pathSegments = $this->countSegments($path);
        foreach ($legacy ? $this->legacyRouteEntries() : $this->routeIndex() as $entry) {
            if (null !== $pathKey && null !== $entry['key'] && $entry['key'] !== $pathKey) {
                // A route without placeholders can only match its own path (with or without trailing slash)
                continue;
            }
            if (!RouterHelper::matchRoutePattern($entry['route'], $path) || !RouterHelper::compareSlashes(
                    $entry['route'],
                    $path
                )) {
                continue;
            }
            $score = $entry['score'] - abs($entry['segments'] - $pathSegments) * 2000;
            if ($entry['method'] === $httpRequest && $score > $bestExactScore) {
                $bestExact = [$entry['pattern'], $entry['action']];
                $bestExactScore = $score;
            }
            if ($entry['method'] === 'ALL' && $score > $bestFallbackScore) {
                $bestFallback = [$entry['pattern'], $entry['action']];
                $bestFallbackScore = $score;
            }
        }
        return $bestExact ?? $bestFallback;
    }

    /**
     * Key a static route has to share with the request path: lower case, double slashes collapsed as the
     * matcher does and no trailing slashes.
     */
    private function staticMatchKey(string $path): string
    {
        if (Config::getParam('allow.double.slashes', true)) {
            $path = preg_replace('/\/\//', '/', $path);
        }
        return strtolower(rtrim($path, '/'));
    }

    /**
     * Per-route data that does not depend on the request, computed once while the routing table is the same.
     *
     * @return array<int,array{pattern:string,action:mixed,method:string,route:string,key:?string,score:int,segments:int}>
     */
    private function routeIndex(): array
    {
        if (null === $this->routeIndex || $this->routeIndexSource !== $this->routing) {
            $this->routeIndexSource = $this->routing;
            $this->routeIndex = [];
            foreach ($this->routing as $pattern => $action) {
                [$method, $route] = RouterHelper::extractHttpRoute($pattern);
                $this->routeIndex[] = [
                    'pattern' => $pattern,
                    'action' => $action,
                    'method' => $method,
                    'route' => $route,
                    'key' => str_contains($route, '{') ? null : strtolower(rtrim($route, '/')),
                    'score' => $this->calculateRouteSpecificity($route),
                    'segments' => $this->countSegments($route),
                ];
            }
        }
        return $this->routeIndex;
    }

    private function legacyRouteEntries(): array
    {
        $entries = [];
        foreach ($this->routing as $pattern => $action) {
            [$method, $route] = RouterHelper::extractHttpRoute($pattern);
            $entries[] = [
                'pattern' => $pattern,
                'action' => $action,
                'method' => $method,
                'route' => $route,
                'key' => null,
                'score' => $this->calculateRouteSpecificity($route),
                'segments' => $this->countSegments($route),
            ];
        }
        return $entries;
    }

    private function calculateRouteSpecificity(string $routePattern): int
    {
        $trimmed = trim($routePattern, '/');
        if ('' === $trimmed) {
            return 0;
        }
        $parts = explode('/', $trimmed);
        $total = count($parts);
        $dynamic = 0;
        $staticLen = 0;
        foreach ($parts as $part) {
            if (preg_match('/^\{[^}]+\}$/', $part)) {
                $dynamic++;
                continue;
            }
            $staticLen += strlen($part);
        }
        return ($total * 1000) + (($total - $dynamic) * 100) + $staticLen - ($dynamic * 10);
    }

    private function countSegments(string $path): int
    {
        $trimmed = trim($path, '/');
        if ('' === $trimmed) {
            return 0;
        }
        return count(explode('/', $trimmed));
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
