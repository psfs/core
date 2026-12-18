<?php

namespace PSFS\runtime\swoole;

use PSFS\runtime\swoole\traits\UpstreamOriginTrait;

final class UiDevelopmentProxyResolver
{
    use UpstreamOriginTrait;

    public function resolve(string $requestUri, mixed $configuredPath, mixed $developmentUpstream): ?UiDevelopmentProxyTarget
    {
        $mount = $this->resolveMount($configuredPath);
        $upstream = $this->normalizeUpstream($developmentUpstream);
        $path = explode('?', $requestUri, 2)[0] ?: '/';

        if ($mount === null || $upstream === null || !$this->matches($path, $mount)) {
            return null;
        }

        return new UiDevelopmentProxyTarget($mount, $upstream);
    }

    public function resolveMount(mixed $configuredPath): ?string
    {
        return $this->normalizeMount($configuredPath);
    }

    public function matchesMount(string $requestUri, string $mount): bool
    {
        return $this->matches(explode('?', $requestUri, 2)[0] ?: '/', $mount);
    }

    public function canonicalMountRoot(string $requestUri, string $mount): ?string
    {
        $parts = parse_url($requestUri);
        $path = (string)($parts['path'] ?? '/');
        if ($path !== $mount) {
            return null;
        }

        return $mount . '/' . (isset($parts['query']) && $parts['query'] !== '' ? '?' . $parts['query'] : '');
    }

    private function normalizeMount(mixed $value): ?string
    {
        if (!is_string($value) || $value === '' || $value[0] !== '/') {
            return null;
        }
        if (($value !== '/' && str_ends_with($value, '/')) || str_contains($value, '?') || str_contains($value, '#')) {
            return null;
        }
        return $value;
    }

    private function normalizeUpstream(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        $parts = parse_url($value);
        return is_array($parts) && $this->isOriginOnly($parts) ? rtrim($value, '/') : null;
    }

    private function matches(string $path, string $mount): bool
    {
        return $mount === '/' || $path === $mount || str_starts_with($path, $mount . '/');
    }
}
