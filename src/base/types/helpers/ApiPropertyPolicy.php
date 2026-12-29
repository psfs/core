<?php

namespace PSFS\base\types\helpers;

use Propel\Runtime\Map\TableMap;

/** One allowlist for a single model and operation. No request or policy state is shared. */
final class ApiPropertyPolicy
{
    private const LIMIT = 4096;

    private function __construct(private readonly array $aliases, private readonly array $allowed)
    {
    }

    /** Null denotes an invalid rule. An explicit empty list is a valid simulation. */
    public static function compile(TableMap $map, mixed $rule): ?self
    {
        if (is_string($rule)) {
            if (strlen($rule) > self::LIMIT || preg_match('/[\x00-\x1f\x7f]/', $rule)) {
                return null;
            }
            $rule = explode(',', $rule);
        }
        if (!is_array($rule) || count($rule) > self::LIMIT || array_values($rule) !== $rule) {
            return null;
        }
        $aliases = self::aliases($map);
        $allowed = [];
        foreach ($rule as $name) {
            if (!is_string($name) || strlen($name) > 512 || preg_match('/[\x00-\x1f\x7f]/', $name)) {
                return null;
            }
            $column = $aliases[strtolower(trim($name))] ?? null;
            if ($column === null) {
                return null;
            }
            $allowed[$column] = true;
        }
        return new self($aliases, $allowed);
    }

    /** Ambiguous aliases remain unmapped, regardless of column order. */
    private static function aliases(TableMap $map): array
    {
        $aliases = [];
        foreach ($map->getColumns() as $column) {
            $php = $column->getPhpName();
            foreach ([$php, $column->getName(), $column->getFullyQualifiedName()] as $alias) {
                $key = strtolower($alias);
                $collision = array_key_exists($key, $aliases) && $aliases[$key] !== $php;
                $aliases[$key] = $collision ? null : $php;
            }
        }
        return $aliases;
    }

    public function decision(string|int $field): string
    {
        $column = is_string($field) && strlen($field) <= 512 ? $this->aliases[strtolower($field)] ?? null : null;
        if ($column === null) {
            return 'unmapped';
        }
        return isset($this->allowed[$column]) ? 'allowed' : 'would_deny';
    }

    /** Only inspect top-level keys, with a shared work budget for a collection of rows. */
    public function summarize(array $rows): array
    {
        $counts = ['allowed' => 0, 'would_deny' => 0, 'unmapped' => 0, 'unsupported_rows' => 0];
        $remaining = self::LIMIT;
        foreach ($rows as $row) {
            if (--$remaining < 0) {
                return $counts + ['truncated' => true];
            }
            if (!is_array($row)) {
                ++$counts['unsupported_rows'];
                continue;
            }
            foreach ($row as $field => $_) {
                if (--$remaining < 0) {
                    return $counts + ['truncated' => true];
                }
                ++$counts[$this->decision($field)];
            }
        }
        return $counts;
    }

    public function selection(mixed $raw): array
    {
        if (!is_string($raw) || strlen($raw) > self::LIMIT) {
            return ['unsupported_selection' => true];
        }
        $counts = ['allowed' => 0, 'would_deny' => 0, 'unmapped' => 0];
        foreach (explode(',', $raw) as $field) {
            ++$counts[$this->decision($field)];
        }
        return $counts;
    }
}
