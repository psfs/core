<?php

namespace PSFS\runtime\swoole\traits;

use PSFS\base\types\helpers\SecurityHeadersHelper;
use PSFS\base\types\helpers\CompatHelper;

/**
 * Writes a static file to a Swoole response (status, headers, body or sendfile). The response is only an object
 * with the Swoole methods, the ones it lacks are skipped.
 */
trait StaticAssetResponseTrait
{
    private static function staticMimeMap(): array
    {
        return [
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
    }

    /**
     * Answers a GET/HEAD request with the file (HEAD only sends the headers).
     */
    private function serveFile(object $response, string $method, string $path, string $contentType): void
    {
        $this->setResponseStatus($response, 200);
        foreach (SecurityHeadersHelper::forSwoole($response) as $name => $value) {
            $this->setResponseHeader($response, $name, $value);
        }
        $this->setResponseHeader($response, 'Content-Type', $contentType);
        if ('HEAD' === $method) {
            $this->endResponse($response, '');
            return;
        }
        $this->sendFile($response, $path);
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
        if ($extension !== '' && array_key_exists($extension, self::staticMimeMap())) {
            return self::staticMimeMap()[$extension];
        }
        if (function_exists('mime_content_type')) {
            $detected = @mime_content_type($path);
            if (is_string($detected) && trim($detected) !== '') {
                return $detected;
            }
        }
        return self::staticMimeMap()[$extension] ?? 'application/octet-stream';
    }
}
