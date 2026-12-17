<?php

namespace PSFS\base\types\helpers;

use PSFS\base\exception\ApiException;
use PSFS\base\Request;

/**
 * Protects the creation of the first administrator. Until /admin/setup saves one, anybody who reaches the
 * application first can become its superadmin. With admin.setup.token (or PSFS_ADMIN_SETUP_TOKEN) the setup only
 * works for a request that carries that value: the X-PSFS-SETUP-TOKEN header or a setup_token query/form parameter
 * (open /admin/setup?setup_token=... in the browser, the form posts back to the same URL).
 * Without the token the setup stays open and a warning is logged once.
 */
final class AdminSetupGuard
{
    public const HEADER = 'X-PSFS-SETUP-TOKEN';
    public const PARAMETER = 'setup_token';

    /**
     * @throws ApiException when a token is configured and the request does not carry it
     */
    public static function assertAllowed(): void
    {
        $expected = trim((string)LogHelper::setting('admin.setup.token', ''));
        if ('' === $expected) {
            CompatHelper::warnOnce(
                'admin.setup.token',
                'The first administrator can be created by anyone who reaches /admin/setup; '
                . 'set admin.setup.token to restrict it'
            );
            return;
        }
        if (AuthThrottle::isLocked(null)) {
            throw new ApiException(t('Restricted area'), 429);
        }
        if (!hash_equals($expected, self::presentedToken())) {
            AuthThrottle::recordFailure(null);
            throw new ApiException(t('Restricted area'), 403);
        }
    }

    private static function presentedToken(): string
    {
        $request = Request::getInstance();
        $header = $request->getHeader(self::HEADER);
        if (is_string($header) && '' !== $header) {
            return $header;
        }
        $value = $request->getQuery(self::PARAMETER) ?? $request->getData()[self::PARAMETER] ?? '';
        return is_string($value) ? $value : '';
    }
}
