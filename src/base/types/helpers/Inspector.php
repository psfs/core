<?php

namespace PSFS\base\types\helpers;

use PSFS\base\config\Config;

/**
 * Collects timing/memory checkpoints, only while profiling is enabled (profiling.enable).
 * Each scope keeps at most inspector.max_entries checkpoints (default 2000, 0 = unlimited) so long running
 * processes (queue workers, console commands) cannot grow it forever. inspector.always_collect=true restores
 * the previous behaviour of collecting even with profiling disabled.
 *
 * @package PSFS\base\types\helpers
 */
class Inspector
{

    const SCOPE_PROFILE = 'PROFILE';
    const SCOPE_DEBUG = 'DEBUG';

    protected static array $profiling = [];
    protected static array $debug = [];

    private const DEFAULT_MAX_ENTRIES = 2000;

    /** Settings resolved once per request/process (reset() clears them), the hot path must not re-read them */
    private static ?bool $alwaysCollect = null;
    private static ?int $maxEntries = null;

    public static function isCollecting(): bool
    {
        if (Config::getParam('profiling.enable')) {
            return true;
        }
        self::$alwaysCollect ??= CompatHelper::legacyEnabled(
            'inspector.always_collect',
            false,
            'inspector.always_collect=true collects profiling data on every call even with profiling disabled; this setting will be removed'
        );
        return self::$alwaysCollect;
    }

    /**
     * @param string|null $name
     * @return array
     */
    public static function collect($name = null): array
    {
        return [
            'ts' => microtime(true),
            // Use real memory mode to stay consistent with PSFS_START_MEM.
            'mem' => memory_get_usage(true),
            'files' => count(get_required_files()),
            'name' => SensitiveDataHelper::redact($name ?: static::class),
        ];
    }

    /**
     * @param string|null $name
     * @param string $scope
     */
    public static function stats($name = null, $scope = self::SCOPE_PROFILE): void
    {
        if (!self::isCollecting()) {
            return;
        }
        $entry = self::collect($name);
        self::$debug = self::appendCapped(self::$debug, $entry);
        if ($scope === self::SCOPE_PROFILE) {
            self::$profiling = self::appendCapped(self::$profiling, $entry);
        }
    }

    /**
     * Drops the oldest half when the cap is reached, so the cost of trimming is amortised.
     */
    private static function appendCapped(array $entries, array $entry): array
    {
        $max = self::$maxEntries ??= CompatHelper::int('inspector.max_entries', self::DEFAULT_MAX_ENTRIES);
        if ($max > 0 && count($entries) >= $max) {
            $entries = array_slice($entries, intdiv($max, 2));
        }
        $entries[] = $entry;
        return $entries;
    }

    /**
     * @param array $stats
     * @param float $timestamp
     * @param int $mem
     * @param int $files
     * @return array
     */
    protected static function calculateStats($stats, $timestamp, $mem = 0, $files = 0): array
    {
        return [
            'ts' => round($stats['ts'] - $timestamp, 4),
            'mem' => round(($stats['mem'] - $mem) / 1024 / 1024, 4),
            'files' => $stats['files'] - $files,
            'name' => $stats['name'],
        ];
    }

    /**
     * @param string $scope
     * @return array
     */
    protected static function processStats($scope = self::SCOPE_PROFILE): array
    {
        self::stats('Profiling collect start');
        $timestamp = defined('PSFS_START_TS') ? PSFS_START_TS : 0;
        $mem = defined('PSFS_START_MEM') ? PSFS_START_MEM : 0;
        $files = 0;
        $scopeSelected = $scope === self::SCOPE_DEBUG ? self::$debug : self::$profiling;
        foreach ($scopeSelected as &$value) {
            $value = self::calculateStats($value, $timestamp, $mem, $files);
        }
        $scopeSelected[] = self::calculateStats(self::collect('Profiling collect ends'), $timestamp, $mem, $files);
        return $scopeSelected;
    }

    /**
     * @param string|null $scope
     * @return array
     */
    public static function getStats($scope = self::SCOPE_PROFILE): array
    {
        return self::processStats($scope);
    }

    public static function reset(): void
    {
        self::$profiling = [];
        self::$debug = [];
        self::$alwaysCollect = null;
        self::$maxEntries = null;
    }
}
