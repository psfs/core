<?php

namespace PSFS\base\types\helpers;

use PSFS\base\config\Config;

final class CorsResponse
{
    private const METHOD = 'HTTP_ACCESS_CONTROL_REQUEST_METHOD';
    private const HEADERS = 'HTTP_ACCESS_CONTROL_REQUEST_HEADERS';

    /** Null continues routing. Only a CORS preflight terminates the request. */
    public static function apply(array $server): ?string
    {
        $method = $server['REQUEST_METHOD'] ?? '';
        $origin = $server['HTTP_ORIGIN'] ?? null;
        $options = $method === 'OPTIONS';
        $preflight = $options && $origin !== null && array_key_exists(self::METHOD, $server);
        ResponseHelper::setHeader($options
            ? 'Vary: Origin, Access-Control-Request-Method, Access-Control-Request-Headers'
            : 'Vary: Origin');
        $policy = ProductionCors::load(Config::getInstance());
        $target = $preflight ? $server[self::METHOD] : $method;
        if ($policy === null) {
            return $preflight ? 'HTTP/1.1 403 Forbidden' : null;
        }
        $allowed = $policy->allowedOrigin($origin, $target);
        if ($allowed === null) {
            return $preflight ? 'HTTP/1.1 403 Forbidden' : null;
        }
        if ($preflight && array_key_exists(self::HEADERS, $server) && !$policy->permitsHeaders($server[self::HEADERS])) {
            return 'HTTP/1.1 403 Forbidden';
        }
        ResponseHelper::setHeader('Access-Control-Allow-Origin: ' . $allowed);
        if ($policy->credentials) {
            ResponseHelper::setHeader('Access-Control-Allow-Credentials: true');
        }
        if (!$preflight) {
            if ($policy->exposed !== []) {
                ResponseHelper::setHeader('Access-Control-Expose-Headers: ' . implode(', ', $policy->exposed));
            }
            return null;
        }
        ResponseHelper::setHeader('Access-Control-Allow-Methods: ' . implode(', ', $policy->methods));
        if ($policy->allowed !== []) {
            ResponseHelper::setHeader('Access-Control-Allow-Headers: ' . implode(', ', $policy->allowed));
        }
        if ($policy->maxAge !== null) {
            ResponseHelper::setHeader('Access-Control-Max-Age: ' . $policy->maxAge);
        }
        return 'HTTP/1.1 204 No Content';
    }

    /** Recompute CORS from this request, including when reading pre-migration cache entries. */
    public static function cacheHeaders(array $lines): array
    {
        if (!ProductionCors::active()) {
            return $lines;
        }
        return array_values(array_filter($lines, [self::class, 'isCacheableHeader']));
    }

    public static function isCacheableHeader(string $line): bool
    {
        return !str_starts_with(ResponseHeaderHelper::parseHeader($line)['normalized_key'], 'access-control-');
    }

    public static function vary(array $values): string
    {
        $tokens = [];
        foreach ($values as $line) {
            foreach (explode(',', $line) as $token) {
                $token = trim($token);
                if ($token === '*') {
                    return '*';
                }
                if ($token !== '') {
                    $tokens[strtolower($token)] ??= $token;
                }
            }
        }
        return implode(', ', $tokens);
    }

    public static function mergeVary(string $value): string
    {
        $values = (array)(ResponseHelper::$headers_sent['vary'] ?? []);
        foreach (headers_list() as $line) {
            $header = ResponseHeaderHelper::parseHeader($line);
            if ($header['normalized_key'] === 'vary') {
                $values[] = $header['value'];
            }
        }
        $values[] = $value;
        return self::vary($values);
    }
}
