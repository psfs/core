<?php

namespace PSFS\base\types\traits\Router;

use PSFS\base\Request;
use PSFS\base\config\Config;
use PSFS\base\types\helpers\CompatHelper;
use PSFS\base\types\helpers\RouterHelper;

/**
 * Picks the route that serves a request path. The class using it must provide the `$routing` table
 * (pattern => action).
 */
trait RouteMatchingTrait
{
    private ?array $routeIndex = null;
    private ?array $routeIndexSource = null;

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
        $legacy = CompatHelper::legacyEnabled(
            'router.match.indexed',
            true,
            'router.match.indexed=false matches every route with regular expressions on each request; this setting will be removed'
        );
        $pathKey = $legacy ? null : $this->staticMatchKey($path);
        $pathSegments = $this->countSegments($path);
        $best = ['exact' => null, 'fallback' => null];
        foreach ($legacy ? $this->legacyRouteEntries() : $this->routeIndex() as $entry) {
            if (!$this->entryMatchesPath($entry, $path, $pathKey)) {
                continue;
            }
            $score = $entry['score'] - abs($entry['segments'] - $pathSegments) * 2000;
            $best = $this->keepBestMatch($best, $entry, $httpRequest, $score);
        }
        return ($best['exact'] ?? $best['fallback'])[1] ?? null;
    }

    /**
     * A route without placeholders can only match its own path (with or without trailing slash).
     */
    private function entryMatchesPath(array $entry, string $path, ?string $pathKey): bool
    {
        if (null !== $pathKey && null !== $entry['key'] && $entry['key'] !== $pathKey) {
            return false;
        }
        return RouterHelper::matchRoutePattern($entry['route'], $path)
            && RouterHelper::compareSlashes($entry['route'], $path);
    }

    /**
     * Keeps, per kind (route of the request method, or of any method), the match with the highest score.
     *
     * @param array{exact:?array,fallback:?array} $best [score, [pattern, action]] by kind
     * @return array{exact:?array,fallback:?array}
     */
    private function keepBestMatch(array $best, array $entry, string $httpRequest, int|float $score): array
    {
        foreach (['exact' => $httpRequest, 'fallback' => 'ALL'] as $kind => $method) {
            if ($entry['method'] === $method && (null === $best[$kind] || $score > $best[$kind][0])) {
                $best[$kind] = [$score, [$entry['pattern'], $entry['action']]];
            }
        }
        return $best;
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
}
