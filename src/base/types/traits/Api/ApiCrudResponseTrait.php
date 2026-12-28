<?php

namespace PSFS\base\types\traits\Api;

use PSFS\base\types\helpers\SensitiveDataHelper;
use PSFS\base\Logger;

trait ApiCrudResponseTrait
{
    protected function buildMutationErrorMessage(string $publicPrefix, \Throwable $e, bool $debug): string
    {
        if ($debug) {
            return t($publicPrefix) . '<br>' . SensitiveDataHelper::text($e->getMessage());
        }
        return t($publicPrefix) . '<br>' . $e->getCode();
    }

    protected function logCriticalException(\Throwable $e): void
    {
        $context = $this->extractExceptionContext($e);
        Logger::log($e->getMessage(), LOG_ERR, $context);
    }

    /**
     * @return array<int, string>
     */
    protected function extractExceptionContext(\Throwable $e): array
    {
        $context = [];
        if (null !== $e->getPrevious()) {
            $context[] = $e->getPrevious()->getMessage();
        }
        return $context;
    }
}
