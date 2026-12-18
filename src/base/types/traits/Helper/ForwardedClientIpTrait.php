<?php

namespace PSFS\base\types\traits\Helper;

use PSFS\base\types\helpers\CompatHelper;

/**
 * Client address of a request behind reverse proxies. It needs the IP helpers of IpAddressTrait.
 */
trait ForwardedClientIpTrait
{
    private static function forwardingHeaders(): array
    {
        return [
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
    }

    /**
     * Client address with the same proxy trust rules as the whitelist, textual form; '' when it is unknown
     */
    public static function clientAddress(array $server): string
    {
        $packed = self::resolveClientIp($server, self::trustedProxies());
        return false === $packed ? '' : (string)inet_ntop($packed);
    }

    /**
     * @param array<int,array{0:string,1:int}>|null $trustedProxies null keeps the legacy behaviour:
     *        forwarding headers are always trusted
     */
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
        foreach (self::forwardingHeaders() as $header) {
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
        $chain = [];
        foreach (self::forwardedCandidates($value, $header) as $candidate) {
            $packedIp = self::packIp(self::removePort(trim($candidate, " \t\n\r\0\x0B\"")));
            if ($packedIp !== false) {
                $chain[] = $packedIp;
            }
        }
        return $chain;
    }

    /**
     * @return string[] the raw addresses of the header, the `for=` values of the standard Forwarded header
     */
    private static function forwardedCandidates(string $value, string $header): array
    {
        if ($header !== 'HTTP_FORWARDED') {
            return explode(',', $value);
        }
        preg_match_all('/(?:^|[,;])\s*for\s*=\s*("?)(\[[^]]+\](?::\d+)?|[^;, "]+)\1/i', $value, $matches);
        return $matches[2] ?? [];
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
}
