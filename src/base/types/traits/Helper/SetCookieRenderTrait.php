<?php

namespace PSFS\base\types\traits\Helper;

/**
 * Writes a Set-Cookie header line. The class using it must provide `normalizeSameSite()`.
 */
trait SetCookieRenderTrait
{
    public static function renderSetCookieHeaderValue(array $payload): string
    {
        $name = (string)($payload['name'] ?? '');
        $value = (string)($payload['value'] ?? '');
        $options = is_array($payload['options'] ?? null) ? $payload['options'] : [];

        $parts = [$name . '=' . rawurlencode($value)];
        if (!empty($options['expires'])) {
            $parts[] = 'Expires=' . gmdate('D, d M Y H:i:s \\G\\M\\T', (int)$options['expires']);
        }
        $parts[] = 'Path=' . (string)($options['path'] ?? '/');
        if (!empty($options['domain'])) {
            $parts[] = 'Domain=' . (string)$options['domain'];
        }
        $parts = array_merge($parts, self::cookieFlagAttributes($options));
        $sameSite = (string)($options['samesite'] ?? 'Lax');
        if ($sameSite !== '') {
            $parts[] = 'SameSite=' . $sameSite;
        }

        return implode('; ', $parts);
    }

    /**
     * @return string[] the Secure and HttpOnly attributes that are set
     */
    private static function cookieFlagAttributes(array $options): array
    {
        return array_keys(array_filter(['Secure' => $options['secure'] ?? false, 'HttpOnly' => $options['httponly'] ?? false]));
    }

    public static function buildSessionCookieHeaderValue(string $sessionName, string $sessionId, array $params): string
    {
        $lifetime = max(0, (int)($params['lifetime'] ?? 0));
        $payload = [
            'name' => $sessionName,
            'value' => $sessionId,
            'options' => [
                'expires' => $lifetime > 0 ? time() + $lifetime : 0,
                'path' => (string)($params['path'] ?? '/'),
                'domain' => (string)($params['domain'] ?? ''),
                'secure' => (bool)($params['secure'] ?? false),
                'httponly' => (bool)($params['httponly'] ?? false),
                'samesite' => self::normalizeSameSite((string)($params['samesite'] ?? 'Lax')),
            ],
        ];

        $line = self::renderSetCookieHeaderValue($payload);
        if ($lifetime > 0) {
            $line .= '; Max-Age=' . $lifetime;
        }
        return $line;
    }
}
