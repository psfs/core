<?php

namespace PSFS\base\types;

use Propel\Runtime\Collection\ArrayCollection;
use Propel\Runtime\Map\TableMap;
use Propel\Runtime\Util\PropelModelPager;
use PSFS\base\config\Config;
use PSFS\base\dto\JsonResponse;
use PSFS\base\Logger;
use PSFS\base\Singleton;
use PSFS\base\types\helpers\ApiHelper;
use PSFS\base\types\helpers\ApiPolicyAudit;
use PSFS\base\types\helpers\attributes\Cacheable;
use PSFS\base\types\helpers\attributes\HttpMethod;
use PSFS\base\types\helpers\attributes\Label;
use PSFS\base\types\helpers\attributes\ApiReturn;
use PSFS\base\types\helpers\attributes\Payload;
use PSFS\base\types\helpers\attributes\Route as RouteAttribute;
use PSFS\base\types\traits\Api\ApiCrudResponseTrait;
use PSFS\base\types\traits\Api\Crud\ApiListTrait;
use PSFS\base\types\traits\Api\ManagerTrait;

/**
 * @package PSFS\base
 */
abstract class Api extends Singleton
{
    use ManagerTrait, ApiListTrait, ApiCrudResponseTrait;

    const API_COMBO_FIELD = '__combo';
    const API_LIST_NAME_FIELD = '__name__';
    const API_FIELDS_RESULT_FIELD = '__fields';
    const API_MODEL_KEY_FIELD = '__pk';
    const API_ORDER_FIELD = '__order';
    const API_PAGE_FIELD = '__page';
    const API_LIMIT_FIELD = '__limit';
    const API_PK_SEPARATOR = '__|__';

    const API_ACTION_LIST = 'list';
    const API_ACTION_GET = 'read';
    const API_ACTION_POST = 'create';
    const API_ACTION_PUT = 'update';
    const API_ACTION_DELETE = 'delete';
    const API_ACTION_BULK = 'bulk';

    const HEADER_API_TOKEN = 'X-API-SEC-TOKEN';
    const HEADER_API_LANG = 'X-API-LANG';
    const HEADER_API_FIELDTYPE = 'X-FIELD-TYPE';

    /**
     * @var string
     */
    protected $domain;

    public function __construct(...$args)
    {
        $this->checkActions($args[0] ?? null);
        parent::__construct();
    }


    public function init()
    {
        parent::init();
        Logger::log(static::class . ' init', LOG_DEBUG);
        $this->domain = $this->getDomain();
        $this->hydrateRequestData();
        $this->hydrateOrders();
        if ($this instanceof CustomApi === false) {
            $this->createConnection($this->getTableMap());
        }
        $this->checkFieldType();
        $this->setLoaded(true);
        Logger::log(static::class . ' loaded', LOG_DEBUG);
    }

    private function auditProperties(string $action, string $source, mixed $data): void
    {
        ApiPolicyAudit::observe($this, fn() => $this->getTableMap(), $action, $source, $data);
    }

    private function checkActions($method)
    {
        $actionMap = [
            'modelList' => self::API_ACTION_LIST,
            'get' => self::API_ACTION_GET,
            'post' => self::API_ACTION_POST,
            'put' => self::API_ACTION_PUT,
            'delete' => self::API_ACTION_DELETE,
            'bulk' => self::API_ACTION_BULK,
        ];
        $this->action = $actionMap[(string)$method] ?? self::API_ACTION_LIST;
    }

    #[Label('Get list of {__API__} elements filtered')]
    #[HttpMethod('GET')]
    #[Cacheable(true)]
    #[RouteAttribute('/{__DOMAIN__}/api/{__API__}')]
    #[ApiReturn('\PSFS\base\dto\JsonResponse(data=[{__API__}])')]
    public function modelList()
    {
        $this->action = self::API_ACTION_LIST;
        $this->auditProperties(self::API_ACTION_LIST, 'selection', $this->query[self::API_FIELDS_RESULT_FIELD] ?? null);
        $code = 200;
        list($return, $total, $pages) = $this->getList();
        $this->auditProperties(self::API_ACTION_LIST, 'output', $return);
        $message = null;
        if (!$total) {
            $message = t('No items found for the search');
        }

        return $this->json(new JsonResponse($return, $code === 200, $total, $pages, $message), $code);
    }

    #[Label('Get unique element for {__API__}')]
    #[HttpMethod('GET')]
    #[Cacheable(true)]
    #[RouteAttribute('/{__DOMAIN__}/api/{__API__}/{pk}')]
    #[ApiReturn('\PSFS\base\dto\JsonResponse(data={__API__})')]
    public function get($pk)
    {
        $this->action = self::API_ACTION_GET;
        $total = null;
        $pages = 1;
        $message = null;
        list($code, $return) = $this->getSingleResult($pk);
        if ($code === 200) {
            $this->auditProperties(self::API_ACTION_GET, 'output', $return);
        } else {
            $message = t('Requested item was not found');
        }

        return $this->json(new JsonResponse($return, $code === 200, $total, $pages, $message), $code);
    }

    #[Label('Create a new {__API__}')]
    #[HttpMethod('POST')]
    #[RouteAttribute('/{__DOMAIN__}/api/{__API__}')]
    #[Payload('{__API__}')]
    #[ApiReturn('\PSFS\base\dto\JsonResponse(data={__API__})')]
    public function post()
    {
        $this->action = self::API_ACTION_POST;
        $this->auditProperties(self::API_ACTION_POST, 'input', $this->data);
        $saved = false;
        $status = 400;
        $model = null;
        $message = null;
        try {
            $this->hydrateFromRequest();
            if (false !== $this->model->save($this->con)) {
                $status = 200;
                $saved = true;
                $model = $this->model->toArray($this->fieldType ?: TableMap::TYPE_PHPNAME, true, [], true);
            } else {
                $message = t('Selected model could not be saved');
            }
        } catch (\Throwable $e) {
            $message = $this->buildMutationErrorMessage(
                'An error occurred while saving the item: ',
                $e,
                (bool)Config::getParam('debug')
            );
            $this->logCriticalException($e);
        }

        $this->auditProperties(self::API_ACTION_POST, 'output', $model);
        return $this->json(new JsonResponse($model, $saved, $saved ? 1 : 0, 0, $message), $status);
    }

    #[Label('Modify {__API__} model')]
    #[HttpMethod('PUT')]
    #[RouteAttribute('/{__DOMAIN__}/api/{__API__}/{pk}')]
    #[Payload('{__API__}')]
    #[ApiReturn('\PSFS\base\dto\JsonResponse(data={__API__})')]
    public function put($pk)
    {
        $this->action = self::API_ACTION_PUT;
        $this->auditProperties(self::API_ACTION_PUT, 'input', $this->data);
        $this->hydrateModel($pk);
        $status = 400;
        $updated = false;
        $model = null;
        $message = null;
        if (null !== $this->model) {
            try {
                $this->hydrateModelFromRequest($this->model, $this->data);
                if ($this->model->save($this->con) !== false) {
                    $updated = true;
                    $status = 200;
                    $model = $this->model->toArray($this->fieldType ?: TableMap::TYPE_PHPNAME, true, [], true);
                } else {
                    $message = t('An error occurred while updating the item, please check logs');
                }
            } catch (\Throwable $e) {
                $message = $this->buildMutationErrorMessage(
                    'An error occurred while updating the item, please check logs: ',
                    $e,
                    (bool)Config::getParam('debug')
                );
                $this->logCriticalException($e);
            }
        } else {
            $message = t('Referenced model for update was not found');
        }

        $this->auditProperties(self::API_ACTION_PUT, 'output', $model);
        return $this->json(new JsonResponse($model, $updated, $updated ? 1 : 0, 0, $message), $status);
    }

    #[Label('Delete {__API__} model')]
    #[HttpMethod('DELETE')]
    #[RouteAttribute('/{__DOMAIN__}/api/{__API__}/{pk}')]
    #[ApiReturn('\PSFS\base\dto\JsonResponse(data={__API__})')]
    public function delete($pk = null)
    {
        $this->action = self::API_ACTION_DELETE;
        $this->closeTransaction(200);
        $deleted = false;
        $message = null;
        if (null !== $pk) {
            try {
                $this->con->beginTransaction();
                $this->hydrateModel($pk);
                if (null !== $this->model) {
                    if (method_exists($this->model, 'clearAllReferences')) {
                        $this->model->clearAllReferences(true);
                    }
                    $this->model->delete($this->con);
                    $deleted = true;
                }
            } catch (\Throwable $e) {
                $this->logCriticalException($e);
            }
        }

        return $this->json(new JsonResponse(null, $deleted, $deleted ? 1 : 0, 0, $message), ($deleted) ? 200 : 400);
    }

    #[Label('Bulk insert for {__API__} model')]
    #[HttpMethod('POST')]
    #[RouteAttribute('/{__DOMAIN__}/api/{__API__}s')]
    #[Payload('[{__API__}]')]
    #[ApiReturn('\PSFS\base\dto\JsonResponse(data=[{__API__}])')]
    public function bulk()
    {
        $this->action = self::API_ACTION_BULK;
        $this->auditProperties(self::API_ACTION_BULK, 'input', $this->data);
        $saved = false;
        $status = 400;
        $message = null;
        $savedCount = 0;
        try {
            $this->hydrateBulkRequest();
            $this->saveBulk();
            $savedCount = $this->getBulkSavedCount();
            $saved = true;
            $status = 200;
        } catch (\Throwable $e) {
            Logger::log($e->getMessage(), LOG_ERR, ['bulk_items' => count((array)$this->getRequest()->getData())]);
            $message = t('Bulk insert rolled back');
        }
        $rows = $this->exportList();
        $this->auditProperties(self::API_ACTION_BULK, 'output', $rows);
        return $this->json(new JsonResponse($rows, $saved, $savedCount, 1, $message), $status);
    }

    private function extractDataWithFormat()
    {
        $return = [];
        $modelPk = ApiHelper::extractPrimaryKeyColumnName($this->getTableMap());
        if (!$modelPk instanceof \Propel\Runtime\Map\ColumnMap) {
            return $return;
        }
        foreach ($this->list->getData() as $data) {
            $return[] = ApiHelper::mapArrayObject($this->getModelNamespace(), $modelPk, $this->query, $data);
        }
        return $return;
    }

    /**
     * @return array
     */
    private function getList()
    {
        $return = [];
        $total = 0;
        $pages = 0;
        try {
            $this->paginate();
            if (null !== $this->list) {
                if (array_key_exists(self::API_FIELDS_RESULT_FIELD, $this->query) && Config::getParam(
                        'api.field.types'
                    )) {
                    $return = $this->extractDataWithFormat();
                } else {
                    $return = $this->list->toArray(null, false, $this->fieldType ?: TableMap::TYPE_PHPNAME, false);
                }
                $total = 0;
                $pages = 0;
                if ($this->list instanceof PropelModelPager) {
                    $total = $this->list->getNbResults();
                    $pages = $this->list->getLastPage();
                } elseif ($this->list instanceof ArrayCollection) {
                    $total = count($return);
                    $pages = 1;
                }
            }
        } catch (\Throwable $e) {
            Logger::log(get_class($this) . ': ' . $e->getMessage(), LOG_ERR);
        }

        return array($return, $total, $pages);
    }

    /**
     * @param integer $pk
     *
     * @return array
     */
    private function getSingleResult($pk)
    {
        $model = $this->_get($pk);
        $code = 200;
        $return = array();
        if (null === $model || !method_exists($model, 'toArray')) {
            $code = 404;
        } else {
            $return = $model->toArray($this->fieldType ?: TableMap::TYPE_PHPNAME, true, [], true);
        }

        return array($code, $return);
    }
}
