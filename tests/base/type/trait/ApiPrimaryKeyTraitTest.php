<?php

namespace PSFS\tests\base\type\trait;

use PHPUnit\Framework\TestCase;
use Propel\Runtime\ActiveQuery\ModelCriteria;
use PSFS\base\types\Api;
use PSFS\base\types\traits\Api\ApiPrimaryKeyTrait;

class ApiPrimaryKeyTraitTest extends TestCase
{
    private function harness(array $pkNames = ['Id', 'Lang']): object
    {
        return new class($pkNames) {
            use ApiPrimaryKeyTrait;

            public $con = null;

            public function __construct(private array $pkNames)
            {
            }

            protected function getPkDbName()
            {
                return $this->pkNames;
            }

            public function tokens(string $key): array
            {
                return $this->parsePrimaryKeyTokens($key);
            }

            public function single(array $tokens): bool
            {
                return $this->hasSinglePrimaryKeyToken($tokens);
            }

            public function composite(ModelCriteria $query, array $tokens): void
            {
                $this->applyCompositePrimaryKeyFilters($query, $tokens);
            }
        };
    }

    public function testThePrimaryKeyIsSplitByTheSeparatorAndUrlDecoded(): void
    {
        $key = 'a%20b' . Api::API_PK_SEPARATOR . 'es';

        $this->assertSame(['a b', 'es'], $this->harness()->tokens($key));
    }

    public function testOnlyOneNonEmptyTokenIsASinglePrimaryKey(): void
    {
        $subject = $this->harness();

        $this->assertTrue($subject->single(['7']));
        $this->assertFalse($subject->single(['']));
        $this->assertFalse($subject->single(['7', 'es']));
    }

    public function testEveryTokenFiltersItsPrimaryKeyColumnInOrder(): void
    {
        $query = $this->createMock(ModelCriteria::class);
        $calls = [];
        $query->method('filterBy')->willReturnCallback(function ($column, $value) use (&$calls, $query) {
            $calls[] = [$column, $value];
            return $query;
        });

        $this->harness()->composite($query, ['7', 'es']);

        $this->assertSame([['Id', '7'], ['Lang', 'es']], $calls);
    }

    public function testFilteringStopsWhenTheTokensRunOut(): void
    {
        $query = $this->createMock(ModelCriteria::class);
        $query->expects($this->once())->method('filterBy')->with('Id', '7');

        $this->harness(['Id', 'Lang', 'Extra'])->composite($query, ['7']);
    }

    public function testAColumnThatFailsToFilterIsSkippedWithoutBreakingTheLookup(): void
    {
        $query = $this->createMock(ModelCriteria::class);
        $query->method('filterBy')->willThrowException(new \RuntimeException('bad column'));

        $this->harness()->composite($query, ['7', 'es']);
        $this->addToAssertionCount(1);
    }
}
