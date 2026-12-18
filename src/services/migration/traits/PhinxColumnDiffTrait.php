<?php

namespace PSFS\services\migration\traits;

use Propel\Generator\Model\Column;
use Propel\Generator\Model\Diff\TableDiff;

/**
 * Renders the column and primary key changes of a Propel table diff.
 */
trait PhinxColumnDiffTrait
{
    abstract protected static function compareRenamedColumns(array $left, array $right): int;

    abstract protected function export($value): string;

    abstract protected function sortNamed(array $items): array;

    abstract protected function renderColumnOperation(string $table, string $method, Column $column, bool $withoutAutoIncrement = false): string;

    abstract protected static function columnName(Column $column): string;

    /** @return list<string> */
    protected function renderRenamedColumns(string $table, TableDiff $diff): array
    {
        $renamedColumns = $diff->getRenamedColumns();
        usort($renamedColumns, self::compareRenamedColumns(...));

        $statements = [];
        foreach ($renamedColumns as [$from, $to]) {
            $statements[] = $table . '->renameColumn(' . $this->export($from->getName()) . ', '
                . $this->export($to->getName()) . ')->update();';
        }
        return $statements;
    }

    /** @return list<string> */
    protected function renderAddedAndModifiedColumns(string $tableName, string $table, TableDiff $diff): array
    {
        $statements = [];
        foreach ($this->sortNamed($diff->getAddedColumns()) as $column) {
            $statements[] = $this->renderColumnOperation($table, 'addColumn', $column, $this->waitsForPrimaryKey($diff, $column));
        }
        foreach ($this->sortNamed($diff->getModifiedColumns()) as $name => $columnDiff) {
            if (!$columnDiff instanceof \Propel\Generator\Model\Diff\ColumnDiff
                || null === $columnDiff->getToColumn()) {
                throw new \InvalidArgumentException(sprintf(
                    'Unsupported Propel column diff for "%s.%s"',
                    $tableName,
                    $name
                ));
            }
            $column = $columnDiff->getToColumn();
            if (!$this->leavesPrimaryKey($diff, $column)) {
                $statements[] = $this->renderColumnOperation($table, 'changeColumn', $column, $this->waitsForPrimaryKey($diff, $column));
            }
        }
        return $statements;
    }

    /**
     * A column that stops being part of the primary key may become nullable only once the key no longer has it
     */
    protected function leavesPrimaryKey(TableDiff $diff, Column $column): bool
    {
        if (!$diff->hasModifiedPk() || null === $diff->getFromTable() || null === $diff->getToTable()) {
            return false;
        }
        $before = array_map(self::columnName(...), $diff->getFromTable()->getPrimaryKey());
        $after = array_map(self::columnName(...), $diff->getToTable()->getPrimaryKey());

        return in_array($column->getName(), $before, true) && !in_array($column->getName(), $after, true);
    }

    /**
     * MySQL only accepts an AUTO_INCREMENT column that is already a key: when the primary key changes in the same
     * migration, the column is created or changed first and becomes AUTO_INCREMENT after the new key exists
     */
    protected function waitsForPrimaryKey(TableDiff $diff, Column $column): bool
    {
        return $column->isAutoIncrement() && $diff->hasModifiedPk();
    }

    /**
     * An AUTO_INCREMENT column that is about to leave the table can not stay without a key: it stops being
     * AUTO_INCREMENT before the primary key changes
     *
     * @return list<string>
     */
    protected function renderAutoIncrementRelease(string $table, TableDiff $diff): array
    {
        $statements = [];
        foreach ($this->sortNamed($diff->getRemovedColumns()) as $column) {
            if ($column->isAutoIncrement()) {
                $statements[] = $this->renderColumnOperation($table, 'changeColumn', $column, true);
            }
        }
        return $statements;
    }

    /** @return list<string> */
    protected function renderColumnsAfterPrimaryKey(string $table, TableDiff $diff): array
    {
        $statements = [];
        $columns = array_filter($diff->getAddedColumns(), fn(Column $column): bool => $this->waitsForPrimaryKey($diff, $column));
        foreach ($diff->getModifiedColumns() as $columnDiff) {
            $column = $columnDiff instanceof \Propel\Generator\Model\Diff\ColumnDiff ? $columnDiff->getToColumn() : null;
            if (null !== $column && ($this->waitsForPrimaryKey($diff, $column) || $this->leavesPrimaryKey($diff, $column))) {
                $columns[$column->getName()] = $column;
            }
        }
        foreach ($this->sortNamed($columns) as $column) {
            $statements[] = $this->renderColumnOperation($table, 'changeColumn', $column);
        }
        return $statements;
    }

    /** @return list<string> */
    protected function renderPrimaryKeyChange(string $tableName, string $table, TableDiff $diff): array
    {
        if (!$diff->hasModifiedPk()) {
            return [];
        }

        $toTable = $diff->getToTable();
        if (null === $toTable) {
            throw new \InvalidArgumentException(sprintf('Propel table diff for "%s" has no target table', $tableName));
        }
        $keys = array_map(self::columnName(...), $toTable->getPrimaryKey());
        return [$table . '->changePrimaryKey(' . $this->export($keys === [] ? null : $keys) . ')->update();'];
    }

    /** @return list<string> */
    protected function renderRemovedColumns(string $table, TableDiff $diff): array
    {
        $statements = [];
        foreach ($this->sortNamed($diff->getRemovedColumns()) as $name => $_column) {
            $statements[] = $table . '->removeColumn(' . $this->export((string)$name) . ')->update();';
        }
        return $statements;
    }
}
