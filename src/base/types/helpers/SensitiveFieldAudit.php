<?php

namespace PSFS\base\types\helpers;

use PSFS\base\Logger;

/** Observes field names only. Neither request-controlled labels nor values leave this class. */
final class SensitiveFieldAudit
{
    public const CHANNEL = 'security.audit';

    public static function configuration(array $fields): void
    {
        self::observe('config', $fields);
    }

    public static function input(array $query, array $body): void
    {
        self::observe('api.input', [$query, $body]);
    }

    public static function output(mixed $fields): void
    {
        self::observe('api.output', $fields);
    }

    private static function observe(string $source, mixed $fields): void
    {
        try {
            if (!CompatHelper::flag('security.audit.fields')) {
                return;
            }
            if (is_object($fields)) {
                $fields = get_object_vars($fields);
            }
            if (!is_array($fields)) {
                return;
            }
            $counts = [];
            $budget = 4096;
            self::countFields($fields, $counts, $budget, 0);
            if ($counts !== []) {
                Logger::getInstance()->addLog('Sensitive field audit', \Monolog\Level::Notice, [
                    'source' => $source,
                    'counts' => $counts,
                ], false, self::CHANNEL);
            }
        } catch (\Throwable) {
            // Diagnostics must not change the result of a configuration write or API operation.
        }
    }

    private static function countFields(array $fields, array &$counts, int &$budget, int $depth): void
    {
        foreach ($fields as $name => $value) {
            if (--$budget < 0 || $depth >= 12) {
                $counts['truncated'] = true;
                return;
            }
            $category = is_string($name) ? SensitiveDataHelper::classify($name) : null;
            if ($category !== null) {
                $counts[$category] = ($counts[$category] ?? 0) + 1;
            } elseif (is_array($value) || is_object($value)) {
                $nested = is_array($value) ? $value : get_object_vars($value);
                self::countFields($nested, $counts, $budget, $depth + 1);
            }
        }
    }
}
