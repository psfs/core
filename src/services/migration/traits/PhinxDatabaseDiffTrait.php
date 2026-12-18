<?php

namespace PSFS\services\migration\traits;

use Propel\Generator\Model\Diff\DatabaseDiff;
use Propel\Generator\Model\Diff\TableDiff;
use Propel\Generator\Model\Table;

/**
 * Renders the table level changes of a Propel database diff.
 */
trait PhinxDatabaseDiffTrait
{
    abstract protected function sortNamed(array $items): array;

    abstract protected function export($value): string;

    abstract protected function renderDropForeignKey(string $table, $foreignKey): string;

    abstract protected function renderCreateTable(Table $table): string;

    abstract protected function renderForeignKeyOperation(string $table, $foreignKey): string;

    abstract protected function renderForeignKeyChanges(string $table, TableDiff $diff): array;

    abstract protected function renderTableDiff(string $tableName, TableDiff $diff): array;

    /** @return array<string, TableDiff> */
    protected function modifiedTables(DatabaseDiff $diff): array
    {
        $tables = [];
        foreach ($this->sortNamed($diff->getModifiedTables()) as $name => $tableDiff) {
            if (!$tableDiff instanceof TableDiff) {
                throw new \InvalidArgumentException(sprintf(
                    'Unsupported Propel table diff node for "%s": %s',
                    $name,
                    get_debug_type($tableDiff)
                ));
            }
            $tables[$name] = $tableDiff;
        }

        return $tables;
    }

    /** @return list<string> */
    protected function renderRenamedTables(DatabaseDiff $diff): array
    {
        $statements = [];
        foreach ($this->sortNamed($diff->getRenamedTables()) as $oldName => $newName) {
            $statements[] = sprintf(
                '$this->table(%s)->rename(%s)->update();',
                $this->export($oldName),
                $this->export($newName)
            );
        }
        return $statements;
    }

    /** @param array<string, TableDiff> $tables @return list<string> */
    protected function renderModifiedTableForeignKeyDrops(array $tables): array
    {
        $statements = [];
        foreach ($tables as $name => $diff) {
            $table = '$this->table(' . $this->export($name) . ')';
            foreach ($this->sortNamed($diff->getRemovedFks()) as $foreignKey) {
                $statements[] = $this->renderDropForeignKey($table, $foreignKey);
            }
            foreach ($this->sortNamed($diff->getModifiedFks()) as [$from]) {
                $statements[] = $this->renderDropForeignKey($table, $from);
            }
        }
        return $statements;
    }

    /** @return list<string> */
    protected function renderRemovedTableForeignKeyDrops(DatabaseDiff $diff): array
    {
        $statements = [];
        foreach ($this->sortNamed($diff->getRemovedTables()) as $name => $removedTable) {
            foreach ($this->sortNamed($removedTable->getForeignKeys()) as $foreignKey) {
                $statements[] = '$this->table(' . $this->export($name) . ')->dropForeignKey('
                    . $this->export($foreignKey->getLocalColumns()) . ', '
                    . $this->export($foreignKey->getName()) . ')->update();';
            }
        }
        return $statements;
    }

    /** @return list<string> */
    protected function renderRemovedTables(DatabaseDiff $diff): array
    {
        $statements = [];
        foreach ($this->sortNamed($diff->getRemovedTables()) as $name => $_removedTable) {
            $statements[] = sprintf('$this->table(%s)->drop()->update();', $this->export($name));
        }
        return $statements;
    }

    /** @return list<string> */
    protected function renderAddedTables(DatabaseDiff $diff): array
    {
        $statements = [];
        foreach ($this->sortNamed($diff->getAddedTables()) as $table) {
            $statements[] = $this->renderCreateTable($table);
        }
        return $statements;
    }

    /** @return list<string> */
    protected function renderAddedTableForeignKeys(DatabaseDiff $diff): array
    {
        $statements = [];
        foreach ($this->sortNamed($diff->getAddedTables()) as $name => $table) {
            foreach ($this->sortNamed($table->getForeignKeys()) as $foreignKey) {
                $statements[] = $this->renderForeignKeyOperation(
                    '$this->table(' . $this->export($name) . ')',
                    $foreignKey
                );
            }
        }
        return $statements;
    }

    /** @param array<string, TableDiff> $tables @return list<string> */
    protected function renderModifiedTableForeignKeys(array $tables): array
    {
        $statements = [];
        foreach ($tables as $name => $tableDiff) {
            array_push($statements, ...$this->renderForeignKeyChanges('$this->table(' . $this->export($name) . ')', $tableDiff));
        }
        return $statements;
    }

    /** @param array<string, TableDiff> $tables @return list<string> */
    protected function renderModifiedTables(array $tables): array
    {
        $statements = [];
        foreach ($tables as $name => $tableDiff) {
            array_push($statements, ...$this->renderTableDiff($name, $tableDiff));
        }
        return $statements;
    }
}
