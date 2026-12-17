<?php

namespace PSFS\base\types\helpers;

use PSFS\base\config\Config;
use PSFS\base\exception\ApiException;

/**
 * Enforces the optional administrative IP allowlist.
 */
class AdminWhitelistHelper
{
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

    private const FORWARDING_HEADERS = [
        'HTTP_X_FORWARDED_FOR',
        'HTTP_FORWARDED',
        'HTTP_CF_CONNECTING_IP',
        'HTTP_TRUE_CLIENT_IP',
        'HTTP_X_REAL_IP',
        'HTTP_CLIENT_IP',
        'HTTP_X_CLIENT_IP',
        'HTTP_X_CLUSTER_CLIENT_IP',
        'HTTP_FORWARDED_FOR',
        'HTTP_X_FORWARDED',
    ];

    /**
     * Trusted proxies as IPs or CIDR ranges (a load balancer such as an AWS ALB has no fixed address, trust its subnet)
     * @return array<int,array{0:string,1:int}>|null [packed network, prefix bits]; null while the setting is not configured
     */
    private static function trustedProxies(): ?array
    {
        $entries = SettingListHelper::read('admin.whitelist.trusted_proxies');
        if ([] === $entries) {
            return null;
        }
        return array_values(array_filter(array_map([self::class, 'parseRange'], $entries)));
    }

    /**
     * @return array{0:string,1:int}|null
     */
    private static function parseRange(mixed $entry): ?array
    {
        [$address, $prefix] = array_pad(explode('/', trim((string)$entry), 2), 2, null);
        $packed = self::packIp((string)$address);
        if (false === $packed) {
            return null;
        }
        $maxBits = strlen($packed) * 8;
        if (null === $prefix) {
            return [$packed, $maxBits];
        }
        return ctype_digit($prefix) && (int)$prefix <= $maxBits ? [$packed, (int)$prefix] : null;
    }

    /**
     * @param array<int,array{0:string,1:int}> $ranges
     */
    private static function isTrustedProxy(string|false $remote, array $ranges): bool
    {
        foreach ($ranges as [$network, $bits]) {
            if (false !== $remote && self::isInRange($remote, $network, $bits)) {
                return true;
            }
        }
        return false;
    }

    private static function isInRange(string $packedIp, string $network, int $bits): bool
    {
        if (strlen($packedIp) !== strlen($network)) {
            return false;
        }
        $fullBytes = intdiv($bits, 8);
        if (substr($packedIp, 0, $fullBytes) !== substr($network, 0, $fullBytes)) {
            return false;
        }
        $remainder = $bits % 8;
        if (0 === $remainder) {
            return true;
        }
        $mask = (0xFF << (8 - $remainder)) & 0xFF;
        return (ord($packedIp[$fullBytes]) & $mask) === (ord($network[$fullBytes]) & $mask);
    }

    /**
     * @param array<int,array{0:string,1:int}>|null $trustedProxies null keeps the legacy behaviour:
     *        forwarding headers are always trusted
     */
    /**
     * Client address with the same proxy trust rules as the whitelist, textual form; '' when it is unknown
     */
    public static function clientAddress(array $server): string
    {
        $packed = self::resolveClientIp($server, self::trustedProxies());
        return false === $packed ? '' : (string)inet_ntop($packed);
    }

    private static function resolveClientIp(array $server, ?array $trustedProxies = null): string|false
    {
        $remote = self::packIp(isset($server['REMOTE_ADDR']) ? trim((string)$server['REMOTE_ADDR']) : '');
        if (null === $trustedProxies) {
            self::warnUntrustedForwarding();
        } elseif (!self::isTrustedProxy($remote, $trustedProxies)) {
            return $remote;
        }
        return self::lastForwardedAddress($server) ?? $remote;
    }

    private static function warnUntrustedForwarding(): void
    {
        CompatHelper::warnOnce(
            'admin.whitelist.trusted_proxies',
            'admin.whitelist trusts X-Forwarded-For and similar headers from any client; '
            . 'set admin.whitelist.trusted_proxies to the IPs or CIDR ranges of your reverse proxies'
        );
    }

    /**
     * ALB's append mode puts the connecting client at the end of X-Forwarded-For;
     * earlier entries can be supplied by the client and must not win.
     * Non-XFF headers are trusted only when the edge proxy overwrites them.
     */
    private static function lastForwardedAddress(array $server): ?string
    {
        foreach (self::FORWARDING_HEADERS as $header) {
            $chain = self::readForwardedChain($server[$header] ?? '', $header);
            if ($chain !== []) {
                return $chain[count($chain) - 1];
            }
        }
        return null;
    }

    private static function readForwardedChain(mixed $value, string $header): array
    {
        $value = trim((string)$value);
        if ($value === '') {
            return [];
        }

        if ($header === 'HTTP_FORWARDED') {
            preg_match_all('/(?:^|[,;])\s*for\s*=\s*("?)(\[[^]]+\](?::\d+)?|[^;, "]+)\1/i', $value, $matches);
            $values = $matches[2] ?? [];
        } else {
            $values = explode(',', $value);
        }

        $chain = [];
        foreach ($values as $candidate) {
            $candidate = trim($candidate, " \t\n\r\0\x0B\"");
            $candidate = self::removePort($candidate);
            $packedIp = self::packIp($candidate);
            if ($packedIp !== false) {
                $chain[] = $packedIp;
            }
        }
        return $chain;
    }

    private static function removePort(string $candidate): string
    {
        if (strlen($candidate) > 1 && $candidate[0] === '[' && strpos($candidate, ']') !== false) {
            return substr($candidate, 1, strpos($candidate, ']') - 1);
        }
        if (substr_count($candidate, ':') === 1) {
            $parts = explode(':', $candidate, 2);
            if (ctype_digit($parts[1]) && filter_var($parts[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                return $parts[0];
            }
        }
        return $candidate;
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

    private static function packIp(string $ip): string|false
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        return inet_pton($ip);
    }
}
