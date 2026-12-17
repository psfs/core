<?php

namespace PSFS\base\types\helpers;

/**
 * Raises memory_limit / max_execution_time for a heavy task and gives them back afterwards, so a long
 * lived worker does not keep an open limit for every later request.
 * runtime.limits.restore=false keeps the previous behaviour (the raised limits are never restored).
 */
final class RuntimeLimits
{
    /**
     * @return array{memory:string|false,time:string|false}
     */
    public static function lift(): array
    {
        $previous = [
            'memory' => ini_get('memory_limit'),
            'time' => ini_get('max_execution_time'),
        ];
        ini_set('memory_limit', '-1');
        ini_set('max_execution_time', '0');
        return $previous;
    }

    /**
     * @param array{memory:string|false,time:string|false} $previous
     */
    public static function restore(array $previous): void
    {
        if (!CompatHelper::legacyEnabled(
            'runtime.limits.restore',
            true,
            'runtime.limits.restore=false leaves memory_limit and max_execution_time lifted after heavy tasks; this setting will be removed'
        )) {
            foreach (['memory' => 'memory_limit', 'time' => 'max_execution_time'] as $key => $directive) {
                if (false !== $previous[$key]) {
                    ini_set($directive, (string)$previous[$key]);
                }
            }
        }
    }
}
