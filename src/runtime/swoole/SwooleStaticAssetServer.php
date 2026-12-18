<?php

namespace PSFS\runtime\swoole;

use PSFS\runtime\swoole\traits\StaticAssetPathTrait;
use PSFS\runtime\swoole\traits\StaticAssetResponseTrait;

class SwooleStaticAssetServer
{
    use StaticAssetPathTrait;
    use StaticAssetResponseTrait;

    public function tryServe(object $response, ?string $symlinkMount = null): bool
    {
        $method = $this->requestMethod();
        if (!$this->isSupportedMethod($method)) {
            return false;
        }
        $relativePath = $this->resolveRelativePathFromRequest();
        $candidate = null === $relativePath ? null : $this->resolveCandidateAssetPath($relativePath, $symlinkMount);
        if (null === $candidate) {
            return false;
        }
        $this->serveFile($response, $method, $candidate, $this->resolveStaticMimeType($candidate));
        return true;
    }

    public function tryServeSpaFallback(object $response, string $mount): bool
    {
        $method = $this->requestMethod();
        if (!$this->isSupportedMethod($method)) {
            return false;
        }
        $uriPath = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        if ($uriPath === $mount || !str_starts_with($uriPath, rtrim($mount, '/') . '/')) {
            return false;
        }
        $index = $this->resolveCandidateAssetPath(trim($mount, '/') . '/index.html', $mount);
        if (null === $index) {
            return false;
        }
        $this->serveFile($response, $method, $index, 'text/html; charset=utf-8');
        return true;
    }

    private function requestMethod(): string
    {
        return strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    }

    private function isSupportedMethod(string $method): bool
    {
        return in_array($method, ['GET', 'HEAD'], true);
    }
}
