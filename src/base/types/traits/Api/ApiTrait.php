<?php

namespace PSFS\base\types\traits\Api;

use Propel\Runtime\ActiveQuery\ModelCriteria;
use Propel\Runtime\ActiveRecord\ActiveRecordInterface;
use Propel\Runtime\Map\TableMap;
use PSFS\base\config\Config;
use PSFS\base\Logger;
use PSFS\base\Request;
use PSFS\base\types\Api;
use PSFS\base\types\helpers\ApiHelper;
use PSFS\base\types\traits\JsonTrait;

/**
 * @package PSFS\base\types\traits
 * @property iterable|null $list Populated by ApiListTrait.
 * @property array<string, string> $extraColumns Populated by MutationExtraColumnsTrait.
 */
trait ApiTrait
{
    use ConnectionTrait;
    use MutationTrait;
    use ApiBulkTrait;
    use ApiPrimaryKeyTrait;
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


    /**
     * @return array<int, string>
     */
    private function extractModelNamespaceParts(): array
    {
        return explode("\\", (string)($this->getModelNamespace() ?? ''));
    }

    protected function newModelReflection(): \ReflectionClass
    {
        return new \ReflectionClass((string)$this->getModelNamespace());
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
