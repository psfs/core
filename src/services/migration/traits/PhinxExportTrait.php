<?php

namespace PSFS\services\migration\traits;

use Propel\Generator\Model\Column;

/**
 * Value export and ordering helpers shared by the Phinx statement renderers.
 */
trait PhinxExportTrait
{
    /**
     * @param array<string, mixed> $value
     */
    protected function export($value): string
    {
        if ($value instanceof \Phinx\Util\Literal) {
            return 'new \\Phinx\\Util\\Literal(' . var_export((string)$value, true) . ')';
        }

        if (is_array($value)) {
            $items = [];
            foreach ($value as $key => $item) {
                $items[] = (is_int($key) ? '' : var_export($key, true) . ' => ')
                    . $this->export($item);
            }
            return '[' . implode(', ', $items) . ']';
        }

        return var_export($value, true);
    }

    /** @return array<string, mixed> */
    protected function sortNamed(array $items): array
    {
        ksort($items, SORT_STRING);
        return $items;
    }

    protected static function columnName(Column $column): string
    {
        return $column->getName();
    }

    /**
     * @param array{0:Column,1:Column} $left
     * @param array{0:Column,1:Column} $right
     */
    protected static function compareRenamedColumns(array $left, array $right): int
    {
        return strcmp($left[0]->getName(), $right[0]->getName());
    }
}
