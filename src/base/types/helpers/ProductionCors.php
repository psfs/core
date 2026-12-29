<?php

namespace PSFS\base\types\helpers;

use PSFS\base\config\Config;

/** Immutable deployment policy. Never retain a worker's previous request or decision. */
final class ProductionCors
{
    private const METHODS = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'];

    private function __construct(
        public readonly array $origins,
        public readonly array $methods,
        public readonly array $allowed,
        public readonly array $exposed,
        public readonly bool $credentials,
        public readonly ?string $maxAge,
    ) {
    }

    private static function read(Config $config, string $key, mixed $default): mixed
    {
        $env = getenv('PSFS_SECURITY_CORS_PRODUCTION_' . strtoupper($key));
        return $env === false || $env === '' ? $config->get('security.cors.production.' . $key, $default) : $env;
    }

    public static function active(): bool
    {
        return SecurityProfile::current() === SecurityProfile::Production && self::selected(Config::getInstance());
    }

    private static function selected(Config $config): bool
    {
        return !in_array(self::read($config, 'enabled', false), [false, 0, '0', 'false', '', null], true);
    }

    public static function findings(Config $config, array $legacy): array
    {
        if (!self::selected($config)) {
            return $legacy;
        }
        $audit = SecurityProfile::current() === SecurityProfile::Audit;
        $checks = $audit ? $legacy : [];
        if (self::load($config) === null) {
            $checks[] = 'cors_production_invalid';
        } elseif ($audit) {
            $checks[] = 'cors_production_configured';
        }
        return $checks;
    }

    /** A single invalid option denies the entire policy, including otherwise valid origins. */
    public static function load(Config $config): ?self
    {
        $enabled = self::read($config, 'enabled', false);
        $credentials = self::read($config, 'credentials', false);
        $yes = [true, 1, '1', 'true'];
        if (!in_array($enabled, $yes, true) || !in_array($credentials, array_merge($yes, [false, 0, '0', 'false']), true)) {
            return null;
        }
        $origins = self::items(self::read($config, 'origins', ''));
        $methods = self::items(self::read($config, 'methods', 'GET, HEAD'));
        $allowed = self::headerNames(self::read($config, 'allow_headers', ''));
        $exposed = self::headerNames(self::read($config, 'expose_headers', ''));
        $age = self::read($config, 'max_age', null);
        if (!$origins || !$methods || array_diff($methods, self::METHODS) || $allowed === null || $exposed === null) {
            return null;
        }
        foreach ($origins as $origin) {
            if (!self::validOrigin($origin)) {
                return null;
            }
        }
        if ($age !== null && !self::validAge($age)) {
            return null;
        }
        return new self($origins, $methods, $allowed, $exposed, in_array($credentials, $yes, true), $age === null ? null : (string)$age);
    }

    private static function validAge(mixed $age): bool
    {
        return (is_string($age) || is_int($age)) && preg_match('/^(0|[1-9][0-9]{0,4})$/D', (string)$age)
            && (int)$age <= 86400;
    }

    /** @return string[]|null */
    private static function items(mixed $raw): ?array
    {
        if (!is_string($raw) || strlen($raw) > 4096 || preg_match('/[^\x20-\x7e]/', $raw)) {
            return null;
        }
        if ($raw === '') {
            return [];
        }
        $items = array_map('trim', explode(',', $raw));
        return in_array('', $items, true) ? null : array_values(array_unique($items));
    }

    /** @return string[]|null */
    private static function headerNames(mixed $raw): ?array
    {
        $names = self::items($raw);
        if ($names === null) {
            return null;
        }
        foreach ($names as $name) {
            if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]*$/D', $name)) {
                return null;
            }
        }
        return $names;
    }

    private static function validOrigin(string $origin): bool
    {
        if (!preg_match('~^https?://([a-z0-9.-]+|\[[0-9a-f:]+\])(?::([1-9][0-9]{0,4}))?$~D', $origin, $parts)) {
            return false;
        }
        if (isset($parts[2]) && (int)$parts[2] > 65535) {
            return false;
        }
        $host = $parts[1];
        if ($host[0] === '[') {
            return false !== filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6);
        }
        if (preg_match('/(?:^|\.)(?:[0-9]+|0x[0-9a-f]+)$/D', $host)) {
            return false !== filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4);
        }
        return !str_ends_with($host, '.') && false !== filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME);
    }

    public function allowedOrigin(mixed $origin, mixed $method): ?string
    {
        if (!in_array($method, $this->methods, true)) {
            return null;
        }
        foreach ($this->origins as $allowed) {
            if ($allowed === $origin) {
                return $allowed;
            }
        }
        return null;
    }

    public function permitsHeaders(mixed $requested): bool
    {
        $names = self::headerNames($requested);
        return $names !== null && $names !== []
            && !array_diff(array_map('strtolower', $names), array_map('strtolower', $this->allowed));
    }
}
