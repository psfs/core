<?php

namespace PSFS\base\types\helpers;

use PSFS\base\config\Config;
use PSFS\base\runtime\RuntimeMode;

/** Only named settings can emit a header. Never retain a policy or transport decision between requests. */
final class ProductionHeaders
{
    private const PREFIX = 'security.headers.production.';
    private const NAMES = [
        'content_type_options' => 'X-Content-Type-Options',
        'referrer_policy' => 'Referrer-Policy',
        'frame_options' => 'X-Frame-Options',
        'permissions_policy' => 'Permissions-Policy',
        'csp' => 'Content-Security-Policy',
        'csp_report_only' => 'Content-Security-Policy-Report-Only',
        'hsts_max_age' => 'Strict-Transport-Security',
    ];
    private const DIRECTIVES = [
        'default-src', 'script-src', 'script-src-elem', 'script-src-attr', 'style-src', 'style-src-elem',
        'style-src-attr', 'img-src', 'connect-src', 'font-src', 'object-src', 'media-src', 'frame-src',
        'child-src', 'worker-src', 'manifest-src', 'base-uri', 'form-action', 'frame-ancestors', 'sandbox',
        'report-uri', 'report-to', 'upgrade-insecure-requests', 'block-all-mixed-content',
        'trusted-types', 'require-trusted-types-for',
    ];
    private const REFERRERS = [
        'no-referrer', 'no-referrer-when-downgrade', 'origin', 'origin-when-cross-origin',
        'same-origin', 'strict-origin', 'strict-origin-when-cross-origin', 'unsafe-url',
    ];

    /** @return string[] Fixed identifiers only. */
    public static function findings(Config $config): array
    {
        $checks = [];
        foreach (self::settings($config) as $key => $value) {
            if ($value === null) {
                $checks[] = 'headers_invalid_' . $key;
            } elseif (SecurityProfile::current() === SecurityProfile::Audit) {
                $checks[] = 'headers_configured_' . $key;
            }
        }
        return $checks;
    }

    /** Even an invalid explicit max age must not silently restore legacy HSTS. */
    public static function usesStrictHsts(): bool
    {
        return SecurityProfile::current() === SecurityProfile::Production
            && array_key_exists('hsts_max_age', self::settings(Config::getInstance()));
    }

    /** @return array<string,string> */
    public static function merge(array $headers, bool $https = true): array
    {
        if (SecurityProfile::current() !== SecurityProfile::Production) {
            return $headers;
        }
        foreach (self::settings(Config::getInstance()) as $key => $value) {
            if ($key === 'hsts_max_age' && ($value === null || !$https || !self::isHttps())) {
                unset($headers[self::NAMES[$key]]);
                continue;
            }
            if ($value === null || $key === 'trusted_proxies') {
                continue;
            }
            $name = self::NAMES[$key];
            if ($value === 'off') {
                unset($headers[$name]);
            } else {
                $headers[$name] = $value;
            }
        }
        return $headers;
    }

    /** @return array<string,string|null> Invalid settings are distinct from missing ones for audit. */
    private static function settings(Config $config): array
    {
        $settings = [];
        $keys = array_keys(self::NAMES);
        $keys[] = 'trusted_proxies';
        foreach ($keys as $key) {
            $name = self::PREFIX . $key;
            $raw = getenv('PSFS_' . strtoupper(str_replace('.', '_', $name)));
            if ($raw === false || $raw === '') {
                $raw = $config->get($name);
            }
            if ($raw !== null && $raw !== '') {
                $settings[$key] = self::validate($key, $raw);
            }
        }
        return $settings;
    }

    private static function validate(string $key, mixed $raw): ?string
    {
        if (!is_string($raw) && !is_int($raw)) {
            return null;
        }
        $value = (string)$raw;
        if (strlen($value) > 4096 || preg_match('/[^\x20-\x7e]/', $value)) {
            return null;
        }
        $value = trim($value);
        switch ($key) {
            case 'content_type_options':
                return in_array($value, ['nosniff', 'off'], true) ? $value : null;
            case 'referrer_policy':
                return in_array($value, self::REFERRERS, true) ? $value : null;
            case 'frame_options':
                return self::frame($value);
            case 'permissions_policy':
                return self::permissions($value);
            case 'csp':
            case 'csp_report_only':
                return self::csp($value);
            case 'hsts_max_age':
                return preg_match('/^(0|[1-9][0-9]{0,8})$/D', $value) ? 'max-age=' . $value : null;
            case 'trusted_proxies':
                return self::proxies($value);
            default:
                return null;
        }
    }

    private static function frame(string $value): ?string
    {
        return match (strtoupper($value)) {
            'DENY', 'SAMEORIGIN' => strtoupper($value),
            'OFF' => 'off',
            default => null,
        };
    }

    private static function permissions(string $value): ?string
    {
        foreach (explode(',', $value) as $feature) {
            if (!preg_match('~^[a-z][a-z0-9-]*\s*=\s*(?:\*|\((?:self|"https://[a-zA-Z0-9.*:-]+"| )*\))$~D', trim($feature))) {
                return null;
            }
        }
        return $value;
    }

    private static function csp(string $value): ?string
    {
        // Check directive boundaries, not the browser-specific semantics of each source list.
        foreach (explode(';', rtrim($value, ';')) as $directive) {
            $name = strtolower(explode(' ', trim($directive), 2)[0]);
            if (!in_array($name, self::DIRECTIVES, true) || str_contains($directive, ',')) {
                return null;
            }
        }
        return $value;
    }

    private static function proxies(string $value): ?string
    {
        foreach (explode(',', $value) as $ip) {
            if (!filter_var(trim($ip), FILTER_VALIDATE_IP)) {
                return null;
            }
        }
        return $value;
    }

    /** @return array<string,int|string> Normalized names used for case-insensitive precedence. */
    public static function names(): array
    {
        return array_change_key_case(array_flip(self::NAMES));
    }

    public static function isHttps(): bool
    {
        // SwooleRequestHydrator derives both HTTPS and REQUEST_SCHEME from the forwarded header.
        if (!RuntimeMode::isLongRunningServer() && in_array(strtolower((string)($_SERVER['HTTPS'] ?? '')), ['on', '1'], true)) {
            return true;
        }
        if (SecurityProfile::current() !== SecurityProfile::Production
            || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) !== 'https') {
            return false;
        }
        $trusted = self::settings(Config::getInstance())['trusted_proxies'] ?? null;
        return $trusted !== null && in_array($_SERVER['REMOTE_ADDR'] ?? '', array_map('trim', explode(',', $trusted)), true);
    }
}
