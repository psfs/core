<?php

namespace PSFS\base\types\helpers;

/**
 * Browser hardening headers added to every response.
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
        $csp = trim((string)LogHelper::setting('security.csp', ''));
        if ('' !== $csp && !preg_match('/[\r\n]/', $csp)) {
            $headers['Content-Security-Policy'] = $csp;
        }
        return $headers;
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
        foreach (self::resolve($isSecureRequest) as $name => $value) {
            if (!array_key_exists(ResponseHeaderHelper::normalizeHeaderKey($name), ResponseHelper::$headers_sent)) {
                ResponseHelper::setHeader($name . ': ' . $value);
            }
        }
    }
}
