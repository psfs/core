<?php

namespace PSFS\tests\services\migration;

use PHPUnit\Framework\TestCase;
use Propel\Generator\Model\Column;
use Propel\Generator\Model\Diff\TableDiff;
use Propel\Generator\Model\Table;
use PSFS\services\migration\PropelColumnTranslator;
use PSFS\services\migration\traits\PhinxColumnDiffTrait;
use PSFS\services\migration\traits\PhinxExportTrait;
use PSFS\services\migration\traits\PhinxIndexDiffTrait;
use PSFS\services\migration\traits\PhinxTableRenderTrait;

class PhinxRenderTraitsTest extends TestCase
{
    private function renderer(): object
    {
        return new class {
            use PhinxExportTrait;
            use PhinxTableRenderTrait;
            use PhinxColumnDiffTrait;
            use PhinxIndexDiffTrait;

            public function __construct()
            {
                $this->columns = new PropelColumnTranslator();
            }

            public function call(string $method, ...$arguments): mixed
            {
                return $this->$method(...$arguments);
            }
        };
    }

    public function testExportRendersScalarsArraysAndLiterals(): void
    {
        $renderer = $this->renderer();

        $this->assertSame("'a'", $renderer->call('export', 'a'));
        $this->assertSame("['x' => 1, 2]", $renderer->call('export', ['x' => 1, 2]));
        $this->assertSame(
            "new \\Phinx\\Util\\Literal('NOW()')",
            $renderer->call('export', new \Phinx\Util\Literal('NOW()'))
        );
    }

    public function testNamedItemsAreSortedByKey(): void
    {
        $this->assertSame(['a' => 1, 'b' => 2], $this->renderer()->call('sortNamed', ['b' => 2, 'a' => 1]));
    }

    public function testColumnOperationCanDropTheAutoIncrement(): void
    {
        $column = new Column('id', 'INTEGER');
        $column->setAutoIncrement(true);
        $column->setNotNull(true);
        $renderer = $this->renderer();

        $with = $renderer->call('renderColumnOperation', '$t', 'addColumn', $column);
        $without = $renderer->call('renderColumnOperation', '$t', 'addColumn', $column, true);

        $this->assertStringStartsWith("\$t->addColumn('id', ", $with);
        $this->assertStringContainsString('identity', $with);
        $this->assertStringNotContainsString('identity', $without);
    }

    public function testCreateTableDeclaresPrimaryKeyAndColumns(): void
    {
        $table = new Table('users');
        $id = new Column('id', 'INTEGER');
        $id->setPrimaryKey(true);
        $table->addColumn($id);

        $statement = $this->renderer()->call('renderCreateTable', $table);

        $this->assertStringStartsWith("\$this->table('users', ['id' => false, 'primary_key' => ['id']])", $statement);
        $this->assertStringEndsWith('->create();', $statement);
    }

    public function testForeignKeyOperationsKeepActionsAndConstraintName(): void
    {
        $foreignKey = new class {
            public function getLocalColumns(): array
            {
                return ['user_id'];
            }

            public function getForeignColumns(): array
            {
                return ['id'];
            }

            public function getForeignTableName(): string
            {
                return 'users';
            }

            public function getName(): string
            {
                return 'fk_user';
            }

            public function hasOnDelete(): bool
            {
                return true;
            }

            public function getOnDelete(): string
            {
                return 'CASCADE';
            }

            public function hasOnUpdate(): bool
            {
                return false;
            }
        };
        $renderer = $this->renderer();

        $add = $renderer->call('renderForeignKeyOperation', '$t', $foreignKey);
        $drop = $renderer->call('renderDropForeignKey', '$t', $foreignKey);

        $this->assertSame(
            "\$t->addForeignKey(['user_id'], 'users', ['id'], ['constraint' => 'fk_user', 'delete' => 'CASCADE'])->update();",
            $add
        );
        $this->assertSame("\$t->dropForeignKey(['user_id'], 'fk_user')->update();", $drop);
    }

    public function testRemovedAndAddedColumnsAreRenderedByName(): void
    {
        $diff = new TableDiff();
        $column = new Column('legacy', 'VARCHAR', 20);
        $diff->setRemovedColumns(['legacy' => $column]);
        $renderer = $this->renderer();

        $this->assertSame(["\$t->removeColumn('legacy')->update();"], $renderer->call('renderRemovedColumns', '$t', $diff));
        $this->assertSame([], $renderer->call('renderAutoIncrementRelease', '$t', $diff));
        $this->assertSame([], $renderer->call('renderPrimaryKeyChange', 'users', '$t', $diff));
    }

    public function testRemovedIndicesAreDroppedByName(): void
    {
        $diff = new TableDiff();
        $diff->setRemovedIndices(['idx_b' => new \Propel\Generator\Model\Index('idx_b'), 'idx_a' => new \Propel\Generator\Model\Index('idx_a')]);

        $this->assertSame([
            "\$t->removeIndexByName('idx_a')->update();",
            "\$t->removeIndexByName('idx_b')->update();",
        ], $this->renderer()->call('renderRemovedIndices', '$t', $diff));
    }
}
