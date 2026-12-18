<?php

namespace PSFS\base\types\traits\Api;

use Propel\Runtime\ActiveQuery\ModelCriteria;
use Propel\Runtime\ActiveRecord\ActiveRecordInterface;
use PSFS\base\exception\ApiException;
use PSFS\base\Logger;
use PSFS\base\types\Api;

/**
 * Lookup of a model by its (possibly composite) primary key. The class using it must provide `$con` and
 * `getPkDbName()`.
 */
trait ApiPrimaryKeyTrait
{
    abstract protected function getPkDbName();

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
}
