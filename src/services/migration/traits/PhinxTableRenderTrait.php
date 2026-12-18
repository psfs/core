<?php

namespace PSFS\services\migration\traits;

use Propel\Generator\Model\Column;
use Propel\Generator\Model\Index;
use Propel\Generator\Model\Table;

use PSFS\services\migration\PropelColumnTranslator;

/**
 * Renders the statements that create a table and the column, index and foreign key operations.
 */
trait PhinxTableRenderTrait
{
    private readonly PropelColumnTranslator $columns;

    abstract protected function export($value): string;

    abstract protected static function columnName(Column $column): string;

    protected function renderColumnOperation(string $table, string $method, Column $column, bool $withoutAutoIncrement = false): string
    {
        $options = $this->columns->options($column);
        if ($withoutAutoIncrement) {
            unset($options['identity']);
        }

        return $table . '->' . $method . '(' . $this->export($column->getName()) . ', '
            . $this->export($this->columns->type($column)) . ', '
            . $this->export($options) . ')->update();';
    }

    protected function renderIndexOperation(string $table, Index $index, bool $unique): string
    {
        return $table . $this->renderIndex($index, $unique) . '->update();';
    }

    protected function renderForeignKeyOperation(string $table, $foreignKey): string
    {
        $localColumns = $foreignKey->getLocalColumns();
        $foreignColumns = $foreignKey->getForeignColumns();
        $options = ['constraint' => $foreignKey->getName()];
        if ($foreignKey->hasOnDelete()) {
            $options['delete'] = $foreignKey->getOnDelete();
        }
        if ($foreignKey->hasOnUpdate()) {
            $options['update'] = $foreignKey->getOnUpdate();
        }

        return $table . '->addForeignKey(' . $this->export($localColumns) . ', '
            . $this->export($foreignKey->getForeignTableName()) . ', '
            . $this->export($foreignColumns) . ', ' . $this->export($options) . ')->update();';
    }

    protected function renderDropForeignKey(string $table, $foreignKey): string
    {
        return $table . '->dropForeignKey(' . $this->export($foreignKey->getLocalColumns()) . ', '
            . $this->export($foreignKey->getName()) . ')->update();';
    }

    protected function renderCreateTable(Table $table): string
    {
        $primaryKey = array_map(self::columnName(...), $table->getPrimaryKey());
        $options = ['id' => false];
        if ($primaryKey !== []) {
            $options['primary_key'] = $primaryKey;
        }
        if ($table->hasDescription()) {
            $options['comment'] = $table->getDescription();
        }

        $statement = sprintf(
            '$this->table(%s, %s)',
            $this->export($table->getName()),
            $this->export($options)
        );

        foreach ($table->getColumns() as $column) {
            $statement .= '->addColumn(' . $this->export($column->getName())
                . ', ' . $this->export($this->columns->type($column))
                . ', ' . $this->export($this->columns->options($column)) . ')';
        }

        foreach ($table->getIndices() as $index) {
            $statement .= $this->renderIndex($index, false);
        }
        foreach ($table->getUnices() as $index) {
            $statement .= $this->renderIndex($index, true);
        }

        return $statement . '->create();';
    }

    protected function renderIndex(Index $index, bool $unique): string
    {
        $columns = array_map(self::columnName(...), $index->getColumnObjects());
        if ($columns === []) {
            throw new \InvalidArgumentException(sprintf(
                'Propel index "%s" has no columns',
                (string)$index->getName()
            ));
        }

        $options = [];
        if (null !== $index->getName() && '' !== $index->getName()) {
            $options['name'] = $index->getName();
        }
        if ($unique) {
            $options['unique'] = true;
        }
        $limits = $this->prefixLengths($index, $columns);
        if ([] !== $limits) {
            $options['limit'] = $limits;
        }

        return '->addIndex(' . $this->export($columns) . ', ' . $this->export($options) . ')';
    }

    /**
     * Indexes over a text or binary column, or over only the first characters of a string, record the length they cover
     *
     * @param string[] $columns
     * @return array<string, int>
     */
    protected function prefixLengths(Index $index, array $columns): array
    {
        $limits = [];
        foreach ($index->getColumnObjects() as $column) {
            $name = $column->getName();
            if (!in_array($name, $columns, true) || !$index->hasColumnSize($name)) {
                continue;
            }
            $length = (int)$index->getColumnSize($name);
            if ($this->isPrefix($column, $length)) {
                $limits[$name] = $length;
            }
        }

        return $limits;
    }

    protected function isPrefix(Column $column, int $length): bool
    {
        return 'text' === $this->columns->type($column) || 'blob' === $this->columns->type($column)
            || null === $column->getSize() || $length < (int)$column->getSize();
    }
}
