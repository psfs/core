<?php

namespace PSFS\base\types\helpers;

use PSFS\base\config\Config;
use PSFS\base\exception\ApiException;
use PSFS\base\types\traits\Helper\ForwardedClientIpTrait;
use PSFS\base\types\traits\Helper\IpAddressTrait;

/**
 * Enforces the optional administrative IP allowlist.
 */
class AdminWhitelistHelper
{
    use IpAddressTrait;
    use ForwardedClientIpTrait;

    public static function assertRequestAllowed(string $uri): void
    {
        $whitelist = Config::getParam('admin.whitelist', '');
        if (!self::isRequestAllowed($uri, $whitelist, $_SERVER)) {
            throw new ApiException(t('Restricted area'), 403);
        }
    }

    public static function isRequestAllowed(string $uri, mixed $whitelist, array $server): bool
    {
        $path = parse_url($uri, PHP_URL_PATH);
        if (!is_string($path) || preg_match('#^/admin(?:/|$)#i', rawurldecode($path)) !== 1) {
            return true;
        }

        if (self::isEmptyList($whitelist)) {
            return true;
        }

        $allowedIps = self::parseIpList($whitelist);
        if ($allowedIps === []) {
            return false;
        }

        $clientIp = self::resolveClientIp($server, self::trustedProxies());
        return self::containsIp($allowedIps, $clientIp);
    }

    private static function isEmptyList(mixed $value): bool
    {
        if (is_array($value)) {
            foreach ($value as $entry) {
                if (is_scalar($entry) && trim((string)$entry) !== '') {
                    return false;
                }
            }
            return true;
        }
        return $value === null || (is_scalar($value) && trim((string)$value) === '');
    }

    private static function parseIpList(mixed $value): array
    {
        $entries = is_array($value) ? $value : (is_scalar($value) ? explode(',', (string)$value) : []);
        $ips = [];
        foreach ($entries as $entry) {
            $packedIp = self::packIp(trim((string)$entry));
            if ($packedIp !== false) {
                $ips[] = $packedIp;
            }
        }
        return $ips;
    }

    private static function containsIp(array $packedIps, string|false $packedIp): bool
    {
        if ($packedIp === false) {
            return false;
        }
        foreach ($packedIps as $candidate) {
            if ($candidate === $packedIp) {
                return true;
            }
        }
        return false;
    }
}
