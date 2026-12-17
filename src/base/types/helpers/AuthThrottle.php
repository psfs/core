<?php

namespace PSFS\base\types\helpers;

use PSFS\base\Logger;

/**
 * Brute force protection for the administrative logins (Basic, cookie, PSFS token and JWT).
 *
 * Failed attempts are counted per client address + user and per client address. When a counter reaches its limit
 * inside the window the pair is locked and every credential check fails until the lock expires, even with the right
 * password. A successful login clears the counters of that address and user.
 *
 * - auth.throttle.enabled=false disables it (deprecated).
 * - auth.throttle.max_attempts (default 10) failures per address+user; the address alone allows five times as many.
 * - auth.throttle.window (default 900 s) counting window and auth.throttle.lockout (default 900 s) lock duration.
 * The state lives in cache/auth-throttle, one small file per counter.
 */
class AuthThrottle
{
    private const DIRECTORY = 'auth-throttle';
    private const ADDRESS_FACTOR = 5;
    private const DEFAULT_ATTEMPTS = 10;
    private const DEFAULT_SECONDS = 900;

    public static function isEnabled(): bool
    {
        return !CompatHelper::legacyEnabled(
            'auth.throttle.enabled',
            true,
            'auth.throttle.enabled=false leaves the admin login without brute force protection; '
            . 'this switch will be removed'
        );
    }

    public static function isLocked(?string $user, ?array $server = null): bool
    {
        if (!self::isEnabled()) {
            return false;
        }
        foreach (self::buckets($user, $server ?? $_SERVER) as [$key, $limit]) {
            $state = self::read($key);
            if ($state['locked_until'] > time()) {
                return true;
            }
        }
        return false;
    }

    public static function recordFailure(?string $user, ?array $server = null): void
    {
        if (!self::isEnabled()) {
            return;
        }
        foreach (self::buckets($user, $server ?? $_SERVER) as [$key, $limit]) {
            self::registerFailure($key, $limit);
        }
    }

    public static function recordSuccess(?string $user, ?array $server = null): void
    {
        if (!self::isEnabled() || null === $user || '' === $user) {
            return;
        }
        foreach (self::buckets($user, $server ?? $_SERVER) as [$key, $limit]) {
            if (str_contains($key, '|')) {
                self::clear($key);
            }
        }
    }

    /**
     * @return array<int,array{0:string,1:int}> bucket key and its failure limit
     */
    private static function buckets(?string $user, array $server): array
    {
        $address = AdminWhitelistHelper::clientAddress($server);
        $limit = max(1, CompatHelper::int('auth.throttle.max_attempts', self::DEFAULT_ATTEMPTS));
        $buckets = [['ip:' . $address, $limit * self::ADDRESS_FACTOR]];
        if (null !== $user && '' !== $user) {
            $buckets[] = ['ip:' . $address . '|user:' . strtolower($user), $limit];
        }
        return $buckets;
    }

    private static function registerFailure(string $key, int $limit): void
    {
        $now = time();
        $window = max(1, CompatHelper::int('auth.throttle.window', self::DEFAULT_SECONDS));
        $state = self::read($key);
        if ($now - $state['first'] > $window) {
            $state = ['count' => 0, 'first' => $now, 'locked_until' => 0];
        }
        $state['count']++;
        if ($state['count'] >= $limit) {
            $state['locked_until'] = $now + max(1, CompatHelper::int('auth.throttle.lockout', self::DEFAULT_SECONDS));
            Logger::log('[AuthThrottle] locked after ' . $state['count'] . ' failed logins', LOG_WARNING, ['bucket' => $key], false, LogHelper::CHANNEL_SECURITY);
        }
        self::write($key, $state);
    }

    /**
     * @return array{count:int,first:int,locked_until:int}
     */
    private static function read(string $key): array
    {
        $empty = ['count' => 0, 'first' => time(), 'locked_until' => 0];
        $path = self::path($key);
        $raw = is_file($path) ? @file_get_contents($path) : false;
        $state = false === $raw ? null : json_decode($raw, true);
        if (!is_array($state)) {
            return $empty;
        }
        return [
            'count' => (int)($state['count'] ?? 0),
            'first' => (int)($state['first'] ?? time()),
            'locked_until' => (int)($state['locked_until'] ?? 0),
        ];
    }

    private static function write(string $key, array $state): void
    {
        $path = self::path($key);
        $directory = dirname($path);
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            return;
        }
        @file_put_contents($path, json_encode($state), LOCK_EX);
        @chmod($path, 0600);
    }

    private static function clear(string $key): void
    {
        $path = self::path($key);
        if (is_file($path)) {
            @unlink($path);
        }
    }

    private static function path(string $key): string
    {
        return CACHE_DIR . DIRECTORY_SEPARATOR . self::DIRECTORY . DIRECTORY_SEPARATOR . hash('sha256', $key) . '.json';
    }
}
