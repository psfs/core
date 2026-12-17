<?php

namespace PSFS\base\types\traits\Api;

use Propel\Runtime\ActiveQuery\ModelCriteria;
use Propel\Runtime\ActiveRecord\ActiveRecordInterface;
use Propel\Runtime\Map\TableMap;
use Propel\Runtime\Propel;
use PSFS\base\config\Config;
use PSFS\base\exception\ApiException;
use PSFS\base\Logger;
use PSFS\base\Request;
use PSFS\base\types\Api;
use PSFS\base\types\helpers\ApiHelper;
use PSFS\base\types\helpers\CompatHelper;
use PSFS\base\types\traits\JsonTrait;

/**
 * @package PSFS\base\types\traits
 * @property iterable|null $list Populated by ApiListTrait.
 * @property array<string, string> $extraColumns Populated by MutationExtraColumnsTrait.
 */
trait ApiTrait
{
    private const BULK_COMMIT_EVERY = 100;

    /** @var array<int,int|string> request key of every model of the bulk list */
    protected array $bulkSourceKeys = [];

    use ConnectionTrait;
    use MutationTrait;
    use JsonTrait {
        JsonTrait::json as _json;
    }

    /**
     * @var \Propel\Runtime\ActiveRecord\ActiveRecordInterface
     */
    protected $model;

    /**
     * @var string
     */
    protected $action;

    /**
     * @return mixed
     */
    public function getApi()
    {
        $parts = $this->extractModelNamespaceParts();
        return $parts[count($parts) - 1];
    }

    /**
     * @return mixed
     */
    public function getDomain()
    {
        $parts = $this->extractModelNamespaceParts();
        return strlen($parts[0]) || 1 === count($parts) ? $parts[0] : $parts[1];
    }

    /**
     * @return \Propel\Runtime\ActiveRecord\ActiveRecordInterface
     */
    protected function getModel()
    {
        return $this->model;
    }

    /**
     * @return array
     */
    protected function renderModel()
    {
        return (null !== $this->model) ? $this->model->toArray() : [];
    }

    protected function extractFields()
    {
    }


    protected function hydrateFromRequest()
    {
        $class = $this->newModelReflection();
        $this->model = $class->newInstance();
        $this->hydrateModelFromRequest($this->model, $this->data);
    }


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

    /**
     * @return array<int, string>
     */
    private function extractModelNamespaceParts(): array
    {
        return explode("\\", (string)($this->getModelNamespace() ?? ''));
    }

    private function newModelReflection(): \ReflectionClass
    {
        return new \ReflectionClass((string)$this->getModelNamespace());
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
        $size = max(1, CompatHelper::int('api.bulk.commit_every', self::BULK_COMMIT_EVERY));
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

    /**
     * @return array
     */
    protected function exportList()
    {
        $list = [];

        foreach ($this->list as $item) {
            $list[] = $item->toArray();
        }
        return $list;
    }

    /**
     *
     * @param ModelCriteria $query
     */
    protected function joinTables(ModelCriteria &$query)
    {
        //TODO for specific implementations
    }

    /**
     * @param ModelCriteria $query
     * @param string $primaryKey
     * @return ActiveRecordInterface|null
     * @throws ApiException
     */
    protected function findPk(ModelCriteria $query, $primaryKey)
    {
        $pkTokens = $this->parsePrimaryKeyTokens($primaryKey);
        if ($this->hasSinglePrimaryKeyToken($pkTokens)) {
            $query->filterByPrimaryKey($pkTokens[0]);
        } else {
            $this->applyCompositePrimaryKeyFilters($query, $pkTokens);
        }
        $results = $query->find($this->con);
        return $results->getFirst();
    }

    /**
     * @return ModelCriteria
     */
    protected function prepareQuery()
    {
        $query = ApiHelper::extractQuery($this->getModelNamespace(), $this->con);
        $this->joinTables($query);
        $this->checkI18n($query);
        $this->addExtraColumns($query, $this->action);
        return $query;
    }

    /**
     *
     * @param string $primaryKey
     */
    protected function hydrateModel($primaryKey)
    {
        try {
            $query = $this->prepareQuery();
            $this->model = $this->findPk($query, $primaryKey);
        } catch (\Throwable $e) {
            Logger::log(get_class($this) . ': ' . $e->getMessage(), LOG_ERR);
        }
    }

    /**
     *
     * @param integer $primaryKey
     *
     * @return null|ActiveRecordInterface
     */
    protected function _get($primaryKey)
    {
        $this->hydrateModel($primaryKey);
        $model = $this->getModel();
        return null !== $model ? $model : null;
    }

    /**
     * @param ModelCriteria $query
     */
    protected function checkReturnFields(ModelCriteria &$query)
    {
        $returnFields = Request::getInstance()->getQuery(Api::API_FIELDS_RESULT_FIELD);
        if (null !== $returnFields) {
            $select = $this->resolveReturnFields($returnFields);
            if (!empty($select)) {
                $query->select($select);
            }
        }
    }

    /**
     *
     * @param \PSFS\base\dto\JsonResponse $response
     * @param int $status
     *
     */
    public function json($response, $status = 200)
    {
        $this->closeTransaction($status);
        return $this->_json($response, $status);
    }

    /**
     * @param string $primaryKey
     * @return array<int, string>
     */
    protected function parsePrimaryKeyTokens(string $primaryKey): array
    {
        return explode(Api::API_PK_SEPARATOR, urldecode($primaryKey));
    }

    /**
     * @param array<int, string> $pkTokens
     */
    protected function hasSinglePrimaryKeyToken(array $pkTokens): bool
    {
        return count($pkTokens) === 1 && !empty($pkTokens[0]);
    }

    /**
     * @param ModelCriteria $query
     * @param array<int, string> $pkTokens
     */
    protected function applyCompositePrimaryKeyFilters(ModelCriteria $query, array $pkTokens): void
    {
        $item = 0;
        foreach ($this->getPkDbName() as $phpName) {
            try {
                $query->filterBy($phpName, $pkTokens[$item]);
                $item++;
                if ($item >= count($pkTokens)) {
                    break;
                }
            } catch (\Throwable $e) {
                Logger::log($e->getMessage(), LOG_DEBUG);
            }
        }
    }

    /**
     * @param string $returnFields
     * @return array<int, string>
     */
    protected function resolveReturnFields(string $returnFields): array
    {
        $fields = explode(',', $returnFields);
        $select = [];
        $tablemap = $this->getTableMap();
        foreach ($fields as $field) {
            if (in_array($field, $this->extraColumns, true)) {
                $select[] = $field;
                continue;
            }
            if (null !== ApiHelper::checkFieldExists($tablemap, $field)) {
                $select[] = $field;
            }
        }
        return $select;
    }

    protected function resolveTableMapDatabaseName(TableMap $tableMap): string
    {
        if (method_exists($tableMap, 'getDatabaseName')) {
            $databaseName = (string)$tableMap->getDatabaseName();
            if ($databaseName !== '') {
                return $databaseName;
            }
        }
        if (defined(get_class($tableMap) . '::DATABASE_NAME')) {
            return (string)constant(get_class($tableMap) . '::DATABASE_NAME');
        }
        return (string)Config::getParam('database.name', 'default');
    }
}
