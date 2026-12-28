<?php

namespace PSFS\services\migration;

use Propel\Generator\Model\Diff\DatabaseDiff;
use Propel\Generator\Model\Diff\TableDiff;
use PSFS\services\migration\traits\PhinxColumnDiffTrait;
use PSFS\services\migration\traits\PhinxDatabaseDiffTrait;
use PSFS\services\migration\traits\PhinxExportTrait;
use PSFS\services\migration\traits\PhinxIndexDiffTrait;
use PSFS\services\migration\traits\PhinxTableRenderTrait;

/**
 * Converts Propel DatabaseDiff, TableDiff, and ColumnDiff nodes into declarative Phinx operations.
 *
 * The returned strings are PHP statements for Phinx's Table API, never SQL.
 */
final class PropelDiffToPhinxMigrationGenerator
{
    use PhinxExportTrait;
    use PhinxTableRenderTrait;
    use PhinxColumnDiffTrait;
    use PhinxIndexDiffTrait;
    use PhinxDatabaseDiffTrait;

    private readonly I18nDataMigration $i18n;

    public function __construct(?PropelColumnTranslator $columns = null, ?I18nDataMigration $i18n = null)
    {
        $this->columns = $columns ?? new PropelColumnTranslator();
        $this->i18n = $i18n ?? new I18nDataMigration();
    }

    /**
     * @return array{up: list<string>, down: list<string>}
     */
    public function translate(object $databaseDiff): array
    {
        if (!$databaseDiff instanceof DatabaseDiff) {
            throw new \InvalidArgumentException(sprintf(
                'Expected %s, got %s',
                DatabaseDiff::class,
                get_debug_type($databaseDiff)
            ));
        }

        if ($databaseDiff->getPossibleRenamedTables() !== []) {
            $table = (string)array_key_first($databaseDiff->getPossibleRenamedTables());
            throw new \InvalidArgumentException(sprintf(
                'Propel marked table rename "%s" as ambiguous; resolve the rename before generating a migration',
                $table
            ));
        }

        return [
            'up' => $this->renderDiff($databaseDiff),
            'down' => $this->renderDiff($databaseDiff->getReverseDiff()),
        ];
    }

    /** @return list<string> */
    private function renderDiff(DatabaseDiff $diff): array
    {
        $modifiedTables = $this->modifiedTables($diff);

        return array_merge(
            $this->renderRenamedTables($diff),
            $this->renderModifiedTableForeignKeyDrops($modifiedTables),
            $this->renderRemovedTableForeignKeyDrops($diff),
            $this->renderAddedTables($diff),
            $this->i18n->copyIntoTranslations($diff, $modifiedTables),
            $this->renderModifiedTables($modifiedTables),
            // foreign keys go last: the keys they reference may have been changed by the tables above
            $this->renderModifiedTableForeignKeys($modifiedTables),
            $this->renderAddedTableForeignKeys($diff),
            $this->i18n->copyBackFromTranslations($diff, $modifiedTables),
            $this->renderRemovedTables($diff)
        );
    }

    /** @return list<string> */
    protected function renderTableDiff(string $tableName, TableDiff $diff): array
    {
        $table = '$this->table(' . $this->export($tableName) . ')';

        return $diff->hasModifiedPk()
            ? $this->renderTableDiffWithPrimaryKeyChange($tableName, $table, $diff)
            : array_merge(
                $this->renderRemovedIndices($table, $diff),
                $this->renderModifiedIndexDrops($table, $diff),
                $this->renderRenamedColumns($table, $diff),
                $this->renderAddedAndModifiedColumns($tableName, $table, $diff),
                $this->renderRemovedColumns($table, $diff),
                $this->renderModifiedIndexAdds($table, $diff),
                $this->renderAddedIndices($table, $diff)
            );
    }

    /**
     * Changing the primary key is a delicate step: a foreign key may rely on the old key as its index, and
     * MySQL only accepts an AUTO_INCREMENT column that is already a key. So the indexes the new key does not
     * replace are created before it changes, the ones it makes redundant are dropped after, and the columns that
     * become AUTO_INCREMENT are changed once the new key exists.
     *
     * @return list<string>
     */
    protected function renderTableDiffWithPrimaryKeyChange(string $tableName, string $table, TableDiff $diff): array
    {
        return array_merge(
            $this->renderModifiedIndexDrops($table, $diff),
            $this->renderRenamedColumns($table, $diff),
            $this->renderAddedAndModifiedColumns($tableName, $table, $diff),
            $this->renderModifiedIndexAdds($table, $diff),
            $this->renderAddedIndices($table, $diff),
            $this->renderAutoIncrementRelease($table, $diff),
            $this->renderPrimaryKeyChange($tableName, $table, $diff),
            $this->renderColumnsAfterPrimaryKey($table, $diff),
            $this->renderRemovedIndices($table, $diff),
            $this->renderRemovedColumns($table, $diff)
        );
    }
}
