<?php

namespace PSFS\base\types\traits\Api;

use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Map\TableMap;
use Propel\Runtime\Propel;
use PSFS\base\config\Config;
use PSFS\base\Logger;
use PSFS\base\Request;
use PSFS\base\types\helpers\CompatHelper;

/**
 * @package PSFS\base\types\traits\Api
 */
trait ConnectionTrait
{

    /**
     * @var ConnectionInterface
     */
    protected $con = null;

    /**
     * @var int
     */
    protected $items = 0;

    /**
     * @param TableMap $tableMap
     */
    protected function createConnection(TableMap $tableMap)
    {
        $tableMapClass = get_class($tableMap);
        $databaseName = (defined($tableMapClass . '::DATABASE_NAME'))
            ? (string)constant($tableMapClass . '::DATABASE_NAME')
            : '';
        if ($databaseName === '' && method_exists($tableMap, 'getDatabaseName')) {
            $databaseName = (string)$tableMap->getDatabaseName();
        }
        if ($databaseName === '') {
            $databaseName = (string)Config::getParam('database.name', 'default');
        }
        $this->con = Propel::getConnection($databaseName);
        if ($this->needsTransaction()) {
            $this->con->beginTransaction();
        }
        if (method_exists($this->con, 'useDebug')) {
            Logger::log('Enabling debug queries mode', LOG_INFO);
            $this->con->useDebug(Config::getParam('debug'));
        }
    }

    /**
     * Reads (GET/HEAD) do not need BEGIN/COMMIT round trips. api.transaction.on_read=true restores them.
     */
    private function needsTransaction(): bool
    {
        if (!in_array(strtoupper((string)Request::getInstance()->getMethod()), ['GET', 'HEAD'], true)) {
            return true;
        }
        return CompatHelper::legacyEnabled(
            'api.transaction.on_read',
            false,
            'api.transaction.on_read=true opens a database transaction for every read request; this setting will be removed'
        );
    }

    /**
     *
     * @param int $status
     */
    protected function closeTransaction($status)
    {
        if (null !== $this->con) {
            $this->traceDebugQuery();
            if (null !== $this->con && $this->con->inTransaction()) {
                if ($status === 200) {
                    $this->con->commit();
                } else {
                    $this->con->rollBack();
                }
            }
            Propel::closeConnections();
        }
    }


    protected function traceDebugQuery()
    {
        if (Config::getParam('debug')) {
            // Interpolated SQL can contain positional credentials without field labels.
            $query = $this->con->getLastExecutedQuery();
            Logger::log($query ? 'Executed query' : 'Empty Query', LOG_DEBUG, ['bytes' => strlen((string)$query)]);
        }
    }


    protected function checkTransaction()
    {
        if (null !== $this->con && !$this->con->inTransaction()) {
            $this->con->beginTransaction();
        }
        if (null !== $this->con && $this->con->inTransaction()) {
            $this->items++;
        }
        if ($this->items >= Config::getParam('api.block.limit', 1000)) {
            $this->con->commit();
            $this->items = 0;
        }
    }
}
