<?php

namespace PSFS\runtime\swoole;

use PSFS\base\types\helpers\CompatHelper;
use PSFS\base\types\helpers\LogHelper;

class SwooleStaticAssetServer
{
    private const BLOCKED_EXTENSIONS = ['php', 'phtml', 'phar', 'inc', 'twig', 'env', 'ini', 'sql', 'log', 'bak', 'lock'];
    private const STATIC_MIME_MAP = [
        'css' => 'text/css; charset=utf-8',
        'js' => 'application/javascript; charset=utf-8',
        'json' => 'application/json; charset=utf-8',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'ico' => 'image/x-icon',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf' => 'font/ttf',
        'map' => 'application/json; charset=utf-8',
        'txt' => 'text/plain; charset=utf-8',
        'html' => 'text/html; charset=utf-8',
    ];

    public function tryServe(object $response, ?string $symlinkMount = null): bool
    {
        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if (!$this->isSupportedMethod($method)) {
            return false;
        }

        $relativePath = $this->resolveRelativePathFromRequest();
        if ($relativePath === null) {
            return false;
        }

        $candidate = $this->resolveCandidateAssetPath($relativePath, $symlinkMount);
        if ($candidate === null) {
            return false;
        }

        $this->setResponseStatus($response, 200);
        $this->setResponseHeader($response, 'Content-Type', $this->resolveStaticMimeType($candidate));

        if ($method === 'HEAD') {
            $this->endResponse($response, '');
            return true;
        }

        $this->sendFile($response, $candidate);
        return true;
    }

    public function tryServeSpaFallback(object $response, string $mount): bool
    {
        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if (!$this->isSupportedMethod($method)) {
            return false;
        }
        $uriPath = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        if ($uriPath === $mount || !str_starts_with($uriPath, rtrim($mount, '/') . '/')) {
            return false;
        }

        $index = $this->resolveCandidateAssetPath(trim($mount, '/') . '/index.html', $mount);
        if ($index === null) {
            return false;
        }

        $this->setResponseStatus($response, 200);
        $this->setResponseHeader($response, 'Content-Type', 'text/html; charset=utf-8');
        if ($method === 'HEAD') {
            $this->endResponse($response, '');
            return true;
        }
        $this->sendFile($response, $index);
        return true;
    }

    /**
     * Streams the file from disk with Response::sendfile() instead of loading it whole in the worker memory.
     * swoole.static.sendfile=false restores the in-memory payload.
     */
    private function sendFile(object $response, string $path): void
    {
        if (method_exists($response, 'sendfile') && filesize($path) > 0 && !CompatHelper::legacyEnabled(
            'swoole.static.sendfile',
            true,
            'swoole.static.sendfile=false loads every static asset in memory; this setting will be removed'
        )) {
            $response->sendfile($path);
            return;
        }
        $payload = file_get_contents($path);
        if ($payload === false) {
            $this->setResponseStatus($response, 500);
            $this->endResponse($response, 'Internal server error');
            return;
        }
        $this->endResponse($response, $payload);
    }

    private function isSupportedMethod(string $method): bool
    {
        return in_array($method, ['GET', 'HEAD'], true);
    }

    private function resolveRelativePathFromRequest(): ?string
    {
        $uriPath = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        if ($uriPath === '' || $uriPath === '/') {
            return null;
        }

        $relativePath = ltrim(rawurldecode($uriPath), '/');
        if ($relativePath === '' || str_contains($relativePath, "\0")) {
            return null;
        }

        return $relativePath;
    }

    private function resolveCandidateAssetPath(string $relativePath, ?string $symlinkMount = null): ?string
    {
        $publicRoot = realpath(WEB_DIR);
        if ($publicRoot === false || !$this->isServablePath($relativePath)) {
            return null;
        }

        $candidate = realpath($publicRoot . DIRECTORY_SEPARATOR . $relativePath);
        if ($candidate === false || !is_file($candidate)) {
            return null;
        }

        if (!$this->isWithinAllowedStaticRoot($candidate, $publicRoot, $relativePath, $symlinkMount)) {
            return null;
        }

        return $candidate;
    }

    /**
     * Never serves hidden files or directories (.env, .git, .htaccess) nor executable sources, even if they
     * sit in the public directory. swoole.static.allowed_extensions (CSV) restricts the served extensions
     * further, empty (default) allows any other extension.
     */
    private function isServablePath(string $relativePath): bool
    {
        if ($this->hasHiddenSegment($relativePath)) {
            return false;
        }
        $extension = strtolower(pathinfo($relativePath, PATHINFO_EXTENSION));
        if (in_array($extension, self::BLOCKED_EXTENSIONS, true)) {
            return false;
        }
        $allowed = $this->allowedExtensions();
        return [] === $allowed || in_array($extension, $allowed, true);
    }

    private function hasHiddenSegment(string $relativePath): bool
    {
        foreach (explode('/', str_replace('\\', '/', $relativePath)) as $segment) {
            if (str_starts_with($segment, '.') && '.well-known' !== $segment) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return string[]
     */
    private function allowedExtensions(): array
    {
        $configured = strtolower((string)LogHelper::setting('swoole.static.allowed_extensions', ''));
        return array_values(array_filter(array_map('trim', explode(',', $configured))));
    }

    private function isWithinAllowedStaticRoot(
        string $candidate,
        string $publicRoot,
        string $relativePath,
        ?string $symlinkMount
    ): bool
    {
        if ($this->isWithinRoot($candidate, $publicRoot)) {
            return true;
        }

        $firstSegment = explode(DIRECTORY_SEPARATOR, $relativePath, 2)[0] ?? '';
        if ($firstSegment === '' || str_contains($firstSegment, '..')) {
            return false;
        }
        if (trim((string)$symlinkMount, '/') !== $firstSegment) {
            return false;
        }
        $mountPath = $publicRoot . DIRECTORY_SEPARATOR . $firstSegment;
        if (!is_link($mountPath)) {
            return false;
        }
        $linkedRoot = realpath($mountPath);
        return $linkedRoot !== false && is_dir($linkedRoot) && $this->isWithinRoot($candidate, $linkedRoot);
    }

    private function isWithinRoot(string $candidate, string $root): bool
    {
        return $candidate === $root || str_starts_with($candidate, $root . DIRECTORY_SEPARATOR);
    }

    private function setResponseStatus(object $response, int $status): void
    {
        if (method_exists($response, 'status')) {
            $response->status($status);
        }
    }

    private function setResponseHeader(object $response, string $name, string $value): void
    {
        if (method_exists($response, 'header')) {
            $response->header($name, $value);
        }
    }

    private function endResponse(object $response, string $payload): void
    {
        if (method_exists($response, 'end')) {
            $response->end($payload);
        }
    }

    private function resolveStaticMimeType(string $path): string
    {
        $extension = strtolower((string)pathinfo($path, PATHINFO_EXTENSION));
        if ($extension !== '' && array_key_exists($extension, self::STATIC_MIME_MAP)) {
            return self::STATIC_MIME_MAP[$extension];
        }
        if (function_exists('mime_content_type')) {
            $detected = @mime_content_type($path);
            if (is_string($detected) && trim($detected) !== '') {
                return $detected;
            }
        }
        return self::STATIC_MIME_MAP[$extension] ?? 'application/octet-stream';
    }
}
