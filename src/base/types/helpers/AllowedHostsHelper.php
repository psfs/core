<?php

namespace PSFS\base\types\helpers;

/**
 * Host names the application answers for (allowed.hosts, CSV or array, exact names or *.example.com).
 * The host that PSFS uses to build absolute URLs, redirects and the default cookie domain comes from headers the
 * client can set (Host, X-Forwarded-Host, Forwarded). With allowed.hosts a host outside the list is replaced by the
 * first exact name of the list. Without it every host is accepted, as before, and a warning is logged once.
 */
final class AllowedHostsHelper
{
    public static function resolve(string $host, string $fallback): string
    {
        $allowed = SettingListHelper::read('allowed.hosts');
        if ([] === $allowed) {
            return $host;
        }
        if (self::isAllowed($host, $allowed)) {
            return $host;
        }
        CompatHelper::warnOnce(
            'allowed.hosts.rejected',
            'A request carried a host that is not in allowed.hosts and it was replaced',
            ['host' => substr($host, 0, 100)]
        );
        return self::firstExactHost($allowed) ?? $fallback;
    }

    /**
     * @param string[] $allowed
     */
    public static function isAllowed(string $host, array $allowed): bool
    {
        $host = strtolower($host);
        foreach ($allowed as $pattern) {
            if (self::matches($host, strtolower($pattern))) {
                return true;
            }
        }
        return false;
    }

    private static function matches(string $host, string $pattern): bool
    {
        if (!str_starts_with($pattern, '*.')) {
            return $host === $pattern;
        }
        $suffix = substr($pattern, 1);
        return strlen($host) > strlen($suffix) && str_ends_with($host, $suffix);
    }

    /**
     * @param string[] $allowed
     */
    private static function firstExactHost(array $allowed): ?string
    {
        foreach ($allowed as $pattern) {
            if (!str_starts_with($pattern, '*.')) {
                return $pattern;
            }
        }
        return null;
    }
}
