<?php

namespace PSFS\base\types\helpers;

use PSFS\base\types\traits\Helper\SetCookieParserTrait;
use PSFS\base\types\traits\Helper\SetCookieRenderTrait;

class ResponseCookieHelper
{
    use SetCookieParserTrait;
    use SetCookieRenderTrait;

    public static function buildCookiePayload(array $cookie, bool $isSecureRequest, ?string $defaultDomain): ?array
    {
        if (!self::hasRequiredCookieKeys($cookie)) {
            return null;
        }

        $httpOnly = self::resolveHttpOnlyFlag($cookie);
        $secure = self::resolveSecureFlag($cookie, $isSecureRequest);
        $sameSite = self::normalizeSameSite((string)($cookie['sameSite'] ?? $cookie['samesite'] ?? 'Lax'));
        $cookieDomain = self::normalizeCookieDomain((string)($cookie['domain'] ?? $defaultDomain));

        if ($sameSite === 'None' && $secure === false) {
            $secure = true;
        }

        $options = [
            'expires' => array_key_exists('expire', $cookie) ? (int)$cookie['expire'] : 0,
            'path' => (string)($cookie['path'] ?? '/'),
            'secure' => $secure,
            'httponly' => $httpOnly,
            'samesite' => $sameSite,
        ];
        if (!empty($cookieDomain)) {
            $options['domain'] = $cookieDomain;
        }

        return [
            'name' => (string)$cookie['name'],
            'value' => (string)$cookie['value'],
            'options' => $options,
        ];
    }

    private static function hasRequiredCookieKeys(array $cookie): bool
    {
        return array_key_exists('name', $cookie) && array_key_exists('value', $cookie);
    }

    private static function resolveHttpOnlyFlag(array $cookie): bool
    {
        if (array_key_exists('httpOnly', $cookie)) {
            return (bool)$cookie['httpOnly'];
        }
        if (array_key_exists('http', $cookie)) {
            return (bool)$cookie['http'];
        }
        return true;
    }

    private static function resolveSecureFlag(array $cookie, bool $isSecureRequest): bool
    {
        if (array_key_exists('secure', $cookie)) {
            return (bool)$cookie['secure'];
        }
        return $isSecureRequest;
    }

    public static function normalizeCookieDomain(?string $domain): ?string
    {
        $host = self::extractHost(trim((string)$domain));
        if (null === $host) {
            return null;
        }
        [$host] = explode(':', $host, 2);
        $host = strtolower(trim($host));
        if ($host === '' || $host === 'localhost' || filter_var($host, FILTER_VALIDATE_IP)) {
            return null;
        }

        return $host;
    }

    /**
     * The host of a value that may be a URL, null when there is none.
     */
    private static function extractHost(string $domain): ?string
    {
        if ($domain === '') {
            return null;
        }
        if (!str_contains($domain, '://')) {
            return $domain;
        }
        $parsed = parse_url($domain);
        return false === $parsed || empty($parsed['host']) ? null : (string)$parsed['host'];
    }

    public static function normalizeSameSite(?string $sameSite): string
    {
        $value = strtolower(trim((string)$sameSite));
        if ($value === 'strict') {
            return 'Strict';
        }
        if ($value === 'none') {
            return 'None';
        }
        return 'Lax';
    }
}
