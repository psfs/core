<?php

namespace PSFS\base\types\helpers;

/**
 * Browser headers on normal responses and explicitly selected production headers on other paths.
 *
 * - security.headers=false switches all of them off (deprecated).
 * - security.headers.frame_options: SAMEORIGIN (default), DENY or off (deprecated), to allow embedding.
 * - security.hsts.max_age: seconds, 0 (default) does not send HSTS. Only sent on HTTPS requests.
 * - security.csp: Content-Security-Policy value, empty (default) does not send it.
 * A header already set by the application is never overwritten.
 */
class SecurityHeadersHelper
{
    public const FRAME_SAMEORIGIN = 'SAMEORIGIN';
    public const FRAME_DENY = 'DENY';

    /**
     * @return array<string,string> header name => value
     */
    public static function resolve(bool $isSecureRequest): array
    {
        $disabled = CompatHelper::legacyEnabled(
            'security.headers',
            true,
            'security.headers=false disables the browser hardening headers; this switch will be removed'
        );
        if ($disabled) {
            return [];
        }
        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
        ];
        $frame = self::resolveFrameOptions();
        if (null !== $frame) {
            $headers['X-Frame-Options'] = $frame;
        }
        $hsts = max(0, CompatHelper::int('security.hsts.max_age', 0));
        if ($isSecureRequest && $hsts > 0) {
            $headers['Strict-Transport-Security'] = 'max-age=' . $hsts;
        }
        $csp = (string)LogHelper::setting('security.csp', '');
        if ('' !== trim($csp) && !preg_match('/[\x00-\x1f\x7f]/', $csp)) {
            $headers['Content-Security-Policy'] = trim($csp);
        }
        return ProductionHeaders::merge($headers, $isSecureRequest);
    }

    public static function resolveFrameOptions(): ?string
    {
        $value = strtoupper(trim((string)LogHelper::setting('security.headers.frame_options', self::FRAME_SAMEORIGIN)));
        if ('OFF' === $value) {
            CompatHelper::warnOnce(
                'security.headers.frame_options',
                'security.headers.frame_options=off lets any site embed the application in a frame; '
                . 'this switch will be removed'
            );
            return null;
        }
        return self::FRAME_DENY === $value ? self::FRAME_DENY : self::FRAME_SAMEORIGIN;
    }

    public static function apply(bool $isSecureRequest): void
    {
        $headers = self::resolve($isSecureRequest);
        self::send(self::missing($headers, ResponseHelper::$headers_sent));
    }

    /** Redirects and downloads never received the normal defaults. */
    public static function applyConfigured(): void
    {
        self::send(self::additional(ResponseHelper::$headers_sent));
    }

    /** @return array<string,string> Only explicitly configured headers absent from the response. */
    public static function additional(array $existing): array
    {
        if (SecurityProfile::current() !== SecurityProfile::Production
            || ($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS'
            || !CompatHelper::flag('security.headers', true)) {
            return [];
        }
        $headers = ProductionHeaders::merge([]);
        return self::missing($headers, $existing);
    }

    /** Preserve security headers written directly on a Swoole response before Core emits its buffer. */
    public static function forSwoole(object $response, array $headers = []): array
    {
        $native = $response->header ?? $response->headers ?? [];
        $existing = is_array($native) ? array_change_key_case($native) : [];
        $managed = ProductionHeaders::names();
        foreach (array_keys($headers) as $name) {
            $key = strtolower((string)$name);
            if (isset($managed[$key]) && array_key_exists($key, $existing)) {
                unset($headers[$name]);
            }
        }
        return $headers + self::additional($headers + $existing);
    }

    private static function send(array $headers): void
    {
        foreach ($headers as $name => $value) {
            ResponseHelper::setHeader($name . ': ' . $value);
        }
    }

    private static function missing(array $headers, array $existing): array
    {
        if ($headers === []) {
            return [];
        }
        $present = array_change_key_case($existing);
        foreach (headers_list() as $line) {
            $present[ResponseHeaderHelper::parseHeader($line)['normalized_key']] = true;
        }
        foreach (array_keys($headers) as $name) {
            if (array_key_exists(strtolower($name), $present)) {
                unset($headers[$name]);
            }
        }
        return $headers;
    }
}
