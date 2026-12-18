<?php

namespace PSFS\base\types\traits\Helper;

use PSFS\base\types\helpers\SettingListHelper;

/**
 * Packed binary IP addresses and the CIDR ranges of the trusted proxies (admin.whitelist.trusted_proxies).
 */
trait IpAddressTrait
{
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

    private static function packIp(string $ip): string|false
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        return inet_pton($ip);
    }
}
