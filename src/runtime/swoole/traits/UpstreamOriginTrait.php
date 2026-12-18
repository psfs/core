<?php

namespace PSFS\runtime\swoole\traits;

/**
 * An upstream of the UI development proxy is only an origin: http(s) scheme and host, with an optional port and
 * a root path. Credentials, query and fragment are not allowed.
 */
trait UpstreamOriginTrait
{
    /**
     * @param array<string,mixed> $parts the result of parse_url()
     */
    private function isOriginOnly(array $parts): bool
    {
        if (!in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true) || empty($parts['host'])) {
            return false;
        }
        foreach (['query', 'fragment', 'user', 'pass'] as $forbidden) {
            if (isset($parts[$forbidden])) {
                return false;
            }
        }
        return !isset($parts['path']) || in_array($parts['path'], ['', '/'], true);
    }
}
