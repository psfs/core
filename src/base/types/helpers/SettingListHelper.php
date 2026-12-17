<?php

namespace PSFS\base\types\helpers;

use PSFS\base\config\Config;

/**
 * Reads a list setting that can be written as a CSV string or a JSON array, with the usual PSFS_<KEY> environment
 * override (a non-empty variable wins over the configuration).
 */
final class SettingListHelper
{
    /**
     * @return string[] trimmed, without empty entries
     */
    public static function read(string $key): array
    {
        $env = getenv('PSFS_' . strtoupper(str_replace('.', '_', $key)));
        $value = (false !== $env && '' !== trim($env)) ? $env : Config::getParam($key, '');
        $entries = is_array($value) ? $value : explode(',', is_scalar($value) ? (string)$value : '');
        $list = [];
        foreach ($entries as $entry) {
            $entry = is_scalar($entry) ? trim((string)$entry) : '';
            if ('' !== $entry) {
                $list[] = $entry;
            }
        }
        return $list;
    }
}
