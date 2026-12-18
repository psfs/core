<?php

namespace PSFS\services\migration\traits;

use Propel\Generator\Model\Diff\TableDiff;
use Propel\Generator\Model\Index;

/**
 * Renders the index and foreign key changes of a Propel table diff.
 */
trait PhinxIndexDiffTrait
{
    abstract protected function sortNamed(array $items): array;

    abstract protected function export($value): string;

    abstract protected function renderIndexOperation(string $table, Index $index, bool $unique): string;

    abstract protected function renderForeignKeyOperation(string $table, $foreignKey): string;

    /** @return list<string> */
    protected function renderRemovedIndices(string $table, TableDiff $diff): array
    {
        $statements = [];
        foreach ($this->sortNamed($diff->getRemovedIndices()) as $name => $_index) {
            $statements[] = $table . '->removeIndexByName(' . $this->export((string)$name) . ')->update();';
        }
        return $statements;
    }

    /** @return list<string> */
    protected function renderModifiedIndexDrops(string $table, TableDiff $diff): array
    {
        $statements = [];
        foreach ($this->sortNamed($diff->getModifiedIndices()) as $name => $_indexes) {
            $statements[] = $table . '->removeIndexByName(' . $this->export((string)$name) . ')->update();';
        }
        return $statements;
    }

    /**
     * The new version of a modified index is created after the columns it may use exist
     *
     * @return list<string>
     */
    protected function renderModifiedIndexAdds(string $table, TableDiff $diff): array
    {
        $statements = [];
        foreach ($this->sortNamed($diff->getModifiedIndices()) as [, $to]) {
            $statements[] = $this->renderIndexOperation($table, $to, $to->isUnique());
        }
        return $statements;
    }

    /** @return list<string> */
    protected function renderAddedIndices(string $table, TableDiff $diff): array
    {
        $statements = [];
        foreach ($this->sortNamed($diff->getAddedIndices()) as $index) {
            $statements[] = $this->renderIndexOperation($table, $index, $index->isUnique());
        }
        return $statements;
    }

    /** @return list<string> */
    protected function renderForeignKeyChanges(string $table, TableDiff $diff): array
    {
        $statements = [];
        foreach ($this->sortNamed($diff->getModifiedFks()) as [, $to]) {
            $statements[] = $this->renderForeignKeyOperation($table, $to);
        }
        foreach ($this->sortNamed($diff->getAddedFks()) as $foreignKey) {
            $statements[] = $this->renderForeignKeyOperation($table, $foreignKey);
        }
        return $statements;
    }
}
