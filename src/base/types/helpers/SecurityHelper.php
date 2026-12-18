<?php

namespace PSFS\base\types\helpers;

use PSFS\base\Cache;
use PSFS\base\config\Config;
use PSFS\base\exception\AccessDeniedException;
use PSFS\base\exception\AdminCredentialsException;
use PSFS\base\exception\AdminPasswordExpiredException;
use PSFS\base\Security;
use PSFS\base\types\traits\Helper\ApiTokenTrait;
use PSFS\base\types\traits\TestTrait;

class SecurityHelper
{
    use TestTrait;
    use ApiTokenTrait;

    const RAND_SEP = '?!.:,()[]+{}#|_-=';
    const SIGNED_TOKEN_PREFIX = 'psfs2.';
    const TOKEN_WINDOW = 300;
    const RAND_ODD = 0;
    const RAND_EVEN = 1;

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
            self::assertAdminAuthenticated();
        }
        // Config/setup POSTs may skip the regular gate; an already authenticated
        // administrator must still be stopped when their password has expired.
        $security = Security::getInstance();
        if (self::isAdminAreaRoute($route) && (!empty($security->getAdmin()) || $security->checkAdmin())) {
            self::assertPasswordNotExpired($route);
        }
    }

    /**
     * @throws AdminCredentialsException when there is no admins file yet
     * @throws AccessDeniedException when the request is not an authenticated admin
     */
    private static function assertAdminAuthenticated(): void
    {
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

    /**
     * @throws AdminPasswordExpiredException
     */
    private static function assertPasswordNotExpired(string $route): void
    {
        AdminPasswordPolicy::initializeMissingDates();
        if (AdminPasswordPolicy::isCurrentAdminExpired() && !AdminPasswordPolicy::isAllowedWhileExpired($route)) {
            throw new AdminPasswordExpiredException();
        }
    }
}
