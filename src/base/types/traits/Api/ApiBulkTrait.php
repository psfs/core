<?php

namespace PSFS\base\types\traits\Api;

use Propel\Runtime\ActiveRecord\ActiveRecordInterface;
use Propel\Runtime\Map\TableMap;
use Propel\Runtime\Propel;
use PSFS\base\config\Config;
use PSFS\base\Logger;
use PSFS\base\types\helpers\CompatHelper;

/**
 * Bulk insert of the models of a request. The class using it must provide `$data` (the request body), `$list`
 * (the hydrated models), `$bulkSavedCount`, `getTableMap()`, `resolveTableMapDatabaseName()`,
 * `getModelNamespace()` and `hydrateModelFromRequest()` (ApiTrait and its siblings).
 */
trait ApiBulkTrait
{
    /** @var mixed Contract: the hydrated models, declared by ApiListTrait. */
    protected $list;

    /** Contract: declared by MutationRequestHydrationTrait. */
    protected int $bulkSavedCount = 0;

    abstract protected function newModelReflection(): \ReflectionClass;

    abstract protected function getTableMap(): ?TableMap;

    abstract protected function resolveTableMapDatabaseName(TableMap $tableMap): string;

    abstract protected function hydrateModelFromRequest(ActiveRecordInterface $model, array $data = []);

    private static function defaultBulkCommitEvery(): int
    {
        return 100;
    }

    /** @var array<int,int|string> request key of every model of the bulk list */
    protected array $bulkSourceKeys = [];

    protected function hydrateBulkRequest()
    {
        $class = $this->newModelReflection();
        $this->list = [];
        $this->bulkSourceKeys = [];
        foreach ($this->data as $key => $item) {
            if (!is_array($item)) {
                continue;
            }
            if ($this->hasBulkCapacity()) {
                $model = $class->newInstance();
                $this->hydrateModelFromRequest($model, $item);
                $this->list[] = $model;
                $this->bulkSourceKeys[] = $key;
                continue;
            }
            Logger::log(t('Max items per bulk insert raised'), LOG_INFO, [count($this->data) . t('items')]);
        }
    }

    private function hasBulkCapacity(): bool
    {
        return count($this->list) < Config::getParam('api.block.limit', 1000);
    }


    /**
     * Saves the models in blocks of api.bulk.commit_every rows (default 100) with one commit per block. When a
     * block fails it is rolled back and its rows are saved one by one, so the result is the same as saving
     * row by row: every valid row is stored and every invalid one is logged. 1 commits every row (previous way).
     */
    protected function saveBulk()
    {
        $tablemap = $this->getTableMap();
        $this->bulkSavedCount = 0;
        $databaseName = $this->resolveTableMapDatabaseName($tablemap);
        $size = max(1, CompatHelper::int('api.bulk.commit_every', self::defaultBulkCommitEvery()));
        foreach (array_chunk(array_keys($this->list), $size) as $block) {
            $this->bulkSavedCount += $this->saveBulkBlock($databaseName, $block);
        }
    }

    /**
     * @param int[] $indexes
     */
    private function saveBulkBlock(string $databaseName, array $indexes): int
    {
        if (count($indexes) > 1) {
            $con = $this->getWriteConnection($databaseName);
            try {
                foreach ($indexes as $index) {
                    $this->list[$index]->save($con);
                }
                $con->commit();
                return count($indexes);
            } catch (\Throwable $e) {
                Logger::log($e->getMessage(), LOG_WARNING, ['bulk_block' => count($indexes), 'replay' => 'row by row']);
                $con->rollBack();
                $this->rebuildBulkModels($indexes);
            }
        }
        $saved = 0;
        foreach ($indexes as $index) {
            $saved += $this->saveBulkRow($databaseName, $index) ? 1 : 0;
        }
        return $saved;
    }

    private function saveBulkRow(string $databaseName, int $index): bool
    {
        $con = $this->getWriteConnection($databaseName);
        try {
            $this->list[$index]->save($con);
            $con->commit();
            return true;
        } catch (\Throwable $e) {
            Logger::log($e->getMessage(), LOG_ERR, $this->list[$index]->toArray());
            $con->rollBack();
            return false;
        }
    }

    /**
     * A rolled back model keeps the state of a saved one (not new, with its generated key), so the rows of a
     * failed block are hydrated again from the request before being saved on their own.
     *
     * @param int[] $indexes
     */
    private function rebuildBulkModels(array $indexes): void
    {
        $class = $this->newModelReflection();
        foreach ($indexes as $index) {
            $key = $this->bulkSourceKeys[$index] ?? null;
            if (null === $key || !isset($this->data[$key])) {
                continue;
            }
            $model = $class->newInstance();
            $this->hydrateModelFromRequest($model, (array)$this->data[$key]);
            $this->list[$index] = $model;
        }
    }

    protected function getWriteConnection(string $databaseName)
    {
        return Propel::getWriteConnection($databaseName);
    }
}
