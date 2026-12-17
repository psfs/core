<?php

namespace PSFS\base\types\helpers;

use PSFS\base\Cache;
use PSFS\base\config\Config;
use PSFS\base\exception\AccessDeniedException;
use PSFS\base\exception\AdminCredentialsException;
use PSFS\base\exception\AdminPasswordExpiredException;
use PSFS\base\Router;
use PSFS\base\Security;
use PSFS\base\types\helpers\AdminPasswordPolicy;
use PSFS\base\types\traits\TestTrait;

class SecurityHelper
{
    use TestTrait;

    const RAND_SEP = '?!.:,()[]+{}#|_-=';
    const SIGNED_TOKEN_PREFIX = 'psfs2.';
    const TOKEN_WINDOW = 300;
    const RAND_ODD = 0;
    const RAND_EVEN = 1;

    /**
     *
     * @param string $route
     *
     * @throws AccessDeniedException
     * @throws AdminCredentialsException
     */
    /**
     * The router matches the path of the URI (a leading "//x" is a host for parse_url) and tolerates repeated
     * slashes, so the admin-area check has to look at the same normalised path and not at the raw request URI.
     */
    public static function isAdminAreaRoute(string $route): bool
    {
        $path = parse_url($route, PHP_URL_PATH);
        $path = preg_replace('#/{2,}#', '/', is_string($path) && '' !== $path ? $path : $route);
        return 1 === preg_match('/^\/(admin(?:\-v2)?|setup\-admin)(?:\/|$)/i', (string)$path);
    }

    public static function checkRestrictedAccess(string $route): void
    {
        Inspector::stats('[SecurityHelper] Checking admin zone', Inspector::SCOPE_DEBUG);
        // Check whether access is in the admin area.
        if (!Config::getInstance()->checkTryToSaveConfig()
            && (self::isAdminAreaRoute($route) || Config::getParam('restricted', false))
        ) {
            if (!self::isTest() &&
                null === Cache::getInstance()->getDataFromFile(
                    CONFIG_DIR . DIRECTORY_SEPARATOR . 'admins.json',
                    Cache::JSONGZ,
                    true
                )) {
                throw new AdminCredentialsException();
            }
            if (!Security::getInstance()->checkAdmin()) {
                throw new AccessDeniedException();
            }
            Inspector::stats('[SecurityHelper] Admin access granted', Inspector::SCOPE_DEBUG);
        }
        // Config/setup POSTs may skip the regular gate; an already authenticated
        // administrator must still be stopped when their password has expired.
        $security = Security::getInstance();
        if (self::isAdminAreaRoute($route) && (!empty($security->getAdmin()) || $security->checkAdmin())) {
            AdminPasswordPolicy::initializeMissingDates();
            if (AdminPasswordPolicy::isCurrentAdminExpired() && !AdminPasswordPolicy::isAllowedWhileExpired($route)) {
                throw new AdminPasswordExpiredException();
            }
        }
    }

    /**
     * @param string $timestamp
     * @param string $hash
     * @return string
     */
    private static function mixSecret(string $timestamp, string $hash): string
    {
        $token = '';
        $length = strlen($timestamp);
        for ($i = 0; $i < $length; $i++) {
            $token = substr($hash, $i, 1) .
                substr($timestamp, $i, 1) .
                $token;
        }
        return $token;
    }

    /**
     * @param string $timestamp
     * @param string $hash
     * @param string $token
     * @return string
     */
    private static function mixToken(string $timestamp, string $hash, string $token): string
    {
        $mixedToken = '';
        $hashRest = strlen($hash) - strlen($timestamp);
        $charsLength = strlen(self::RAND_SEP) - 1;
        $tsLength = strlen($timestamp);
        $i = 0;
        $partCount = (int)ceil($hashRest / 4);
        $part = substr($hash, $tsLength + $partCount * $i, $partCount);
        while (false !== $part && strlen($part) > 0) {
            $mixedToken .= $part .
                substr(self::RAND_SEP, random_int(0, $charsLength), 1) .
                substr(self::RAND_SEP, random_int(0, $charsLength), 1);
            $part = substr($hash, $tsLength + $partCount * $i, $partCount);
            $i++;
        }
        return $mixedToken . $token;
    }

    /**
     * @param bool|null $isOdd
     * @return int
     */
    private static function getTs(?bool $isOdd = null): int
    {
        $timestamp = time();
        $tsIsOdd = (bool)((int)substr($timestamp, -1) % 2);
        if (false === $isOdd && !$tsIsOdd) {
            $timestamp--;
        } elseif (true === $isOdd && !$tsIsOdd) {
            $timestamp--;
        }
        return $timestamp;
    }

    /**
     * @param string $secret
     * @param string $module
     * @param boolean|null $isOdd
     *
     * @return string
     */
    public static function generateToken(
        string $secret,
        string $module = Router::PSFS_BASE_NAMESPACE,
        ?bool $isOdd = null
    ): string {
        if ('signed' === strtolower((string)LogHelper::setting('api.token.format', 'legacy'))) {
            return self::generateSignedToken($secret, $module);
        }
        return self::legacyToken($secret, $module, $isOdd);
    }

    private static function legacyToken(string $secret, string $module, ?bool $isOdd = null): string
    {
        $timestamp = self::getTs($isOdd);
        $hash = hash_hmac('sha256', strtolower($module), $secret);
        $token = self::mixSecret($timestamp, $hash);
        return self::mixToken($timestamp, $hash, $token);
    }

    /**
     * psfs2.<timestamp>.<nonce>.<hmac>: the signature covers module, timestamp and nonce, so a captured token cannot
     * be turned into a new one and expires after TOKEN_WINDOW seconds.
     */
    public static function generateSignedToken(
        string $secret,
        string $module = Router::PSFS_BASE_NAMESPACE,
        ?int $timestamp = null
    ): string {
        $timestamp ??= time();
        $nonce = bin2hex(random_bytes(8));
        return self::SIGNED_TOKEN_PREFIX . $timestamp . '.' . $nonce . '.'
            . self::signToken($secret, strtolower($module), $timestamp, $nonce);
    }

    private static function signToken(string $secret, string $module, int $timestamp, string $nonce): string
    {
        return hash_hmac('sha256', $module . '|' . $timestamp . '|' . $nonce, $secret);
    }

    private static function checkSignedToken(string $token, string $secret, string $module): bool
    {
        $parts = explode('.', substr($token, strlen(self::SIGNED_TOKEN_PREFIX)));
        if (3 !== count($parts) || !ctype_digit($parts[0]) || !ctype_xdigit($parts[1])) {
            return false;
        }
        if (abs(time() - (int)$parts[0]) >= self::TOKEN_WINDOW) {
            return false;
        }
        return hash_equals(self::signToken($secret, strtolower($module), (int)$parts[0], $parts[1]), $parts[2]);
    }

    /**
     * Tokens without signature (the original format) can be forged by anyone who has seen one. They are still
     * accepted so clients keep working while they migrate; api.token.legacy=false rejects them.
     */
    private static function acceptsLegacyToken(): bool
    {
        if (!CompatHelper::flag('api.token.legacy', true)) {
            return false;
        }
        CompatHelper::warnOnce(
            'api.token.legacy',
            'An AuthApi client sent an unsigned token, which can be forged from any captured one; '
            . 'set api.token.format=signed on the clients and then api.token.legacy=false'
        );
        return true;
    }

    /**
     * @param string $part
     * @return array
     */
    private static function extractTs(string $part): array
    {
        $partToken = '';
        $timestamp = '';
        $part = strrev($part);
        for ($i = 0, $ct = strlen($part); $i < $ct; $i++) {
            if ($i % 2 == 0) {
                $timestamp .= substr($part, $i, 1);
            } else {
                $partToken .= substr($part, $i, 1);
            }
        }
        $timestamp = (int)$timestamp;
        return [$partToken, $timestamp];
    }

    /**
     * @param array $parts
     * @return array
     */
    private static function parseTokenParts(array $parts): array
    {
        list($partToken, $timestamp) = self::extractTs(array_pop($parts));
        $token = null;
        if ($timestamp > 0) {
            $token = $partToken . implode('', $parts);
        }
        return [$token, $timestamp];
    }

    /**
     * @param string $token
     * @param boolean $force
     *
     * @return null|string
     */
    private static function decodeToken(string $token, bool $force = false): ?string
    {
        $decoded = null;
        $parts = self::extractTokenParts($token);
        list($token, $timestamp) = self::parseTokenParts($parts);
        if ($force || time() - (int)$timestamp < 300) {
            $decoded = $token;
        }
        return $decoded;
    }

    /**
     * @param string $token
     * @return array
     */
    private static function extractTokenParts(string $token): array
    {
        for ($i = 0, $ct = strlen(self::RAND_SEP); $i < $ct; $i++) {
            $token = str_replace(substr(self::RAND_SEP, $i, 1), "|", $token);
        }
        return array_unique(explode('||', $token));
    }

    /**
     * @param string $token
     * @param string $secret
     * @param string $module
     *
     * @return bool
     */
    public static function checkToken(string $token, string $secret, string $module = Router::PSFS_BASE_NAMESPACE): bool
    {
        if (0 === strlen($token) || 0 === strlen($secret)) {
            return false;
        }
        if (str_starts_with($token, self::SIGNED_TOKEN_PREFIX)) {
            return self::checkSignedToken($token, $secret, $module);
        }
        if (!self::acceptsLegacyToken()) {
            return false;
        }
        $module = strtolower($module);
        $decodedToken = self::decodeToken($token);
        $expectedToken = self::decodeToken(self::legacyToken($secret, $module), true);

        return null !== $decodedToken && null !== $expectedToken && hash_equals($expectedToken, $decodedToken);
    }

}
