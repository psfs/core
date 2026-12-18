<?php

namespace PSFS\base\types\traits;

use PSFS\base\config\Config;
use PSFS\base\types\helpers\LogHelper;
use PSFS\base\types\helpers\SlackHelper;

/**
 * Reports the last PHP error of the process (and the json, preg and DateTime failures PHP only exposes through
 * their own getters) when the request finishes.
 */
trait LastPhpErrorTrait
{
    private static function reportLastError(): void
    {
        $error = self::detectLastError();
        // Log errors respecting the configured error_reporting level
        if (null !== $error && (error_reporting() & $error['type'])) {
            self::logPhpError($error);
        }
    }

    /**
     * Normalizes the errors while preserving the original fallback order: PHP, json, preg and DateTime.
     *
     * @return array{type:int,file:string,line:int,message:string}|null
     */
    private static function detectLastError(): ?array
    {
        return error_get_last()
            ?? (json_last_error() !== JSON_ERROR_NONE ? self::warningError(json_last_error_msg()) : null)
            ?? (preg_last_error() !== PREG_NO_ERROR ? self::warningError(preg_last_error_msg()) : null)
            ?? (self::hasDateTimeErrors() ? self::warningError('DateTime errors detected') : null);
    }

    private static function hasDateTimeErrors(): bool
    {
        $dateErrors = \DateTime::getLastErrors();
        return $dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0);
    }

    /**
     * @return array{type:int,file:string,line:int,message:string}
     */
    private static function warningError(string $message): array
    {
        return ['type' => E_WARNING, 'file' => '', 'line' => 0, 'message' => $message];
    }

    /**
     * @param array{type:int,file:string,line:int,message:string} $error
     */
    private static function logPhpError(array $error): void
    {
        $level = LogHelper::reportPhpError($error['type'], (string)$error['message'], (string)$error['file'], (int)$error['line']);

        // Slack only for real failures, not for PHP warnings, notices or deprecations
        if (null !== Config::getParam('log.slack.hook') && \Monolog\Level::Critical === $level) {
            SlackHelper::getInstance()->trace($error['message'], $error['file'], $error['line'], $error);
        }
    }
}
