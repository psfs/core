<?php

namespace PSFS\base\types\helpers;

use PSFS\base\exception\ApiException;
use PSFS\base\exception\GeneratorException;
use PSFS\base\exception\RouterException;
use PSFS\base\runtime\RuntimeMode;

/** Read the deployment setting at each output boundary, including in persistent workers. */
enum SecurityProfile: string
{
    case Legacy = 'legacy';
    case Audit = 'audit';
    case Production = 'production';

    public static function allowsPublicDiagnostics(): bool
    {
        return self::current() !== self::Production;
    }

    public static function allowsDebugOutput(): bool
    {
        return self::allowsPublicDiagnostics() || (PHP_SAPI === 'cli' && !RuntimeMode::isLongRunningServer());
    }

    /** Preserve HTTP codes and the existing zero fallback, never emit SQLSTATE as a status line. */
    public static function errorStatus(\Throwable $error): int|string
    {
        $code = $error->getCode();
        if (self::allowsPublicDiagnostics() || !$code) {
            return $code;
        }
        return preg_match('/^[1-5][0-9]{2}$/D', (string)$code) === 1 ? $code : 500;
    }

    public static function errorMessage(\Throwable $error, bool $validatingModule = false): string
    {
        if (self::allowsPublicDiagnostics() || self::isPublicApiError($error)
            || ($validatingModule && $error instanceof GeneratorException)) {
            return SensitiveDataHelper::text($error->getMessage());
        }
        if ($error instanceof RouterException && $error->getCode() === 412) {
            return t('Preconditions failed');
        }
        if ($error instanceof RouterException || $error->getCode() === 404) {
            return t('Page not found');
        }
        return t('Something went wrong, check the logs');
    }

    public static function isPublicApiError(\Throwable $error): bool
    {
        return $error instanceof ApiException && $error->getCode() >= 400 && $error->getCode() < 500;
    }

    public static function current(): self
    {
        return self::tryFrom(trim((string)getenv('PSFS_SECURITY_PROFILE'))) ?? self::Legacy;
    }
}
