<?php

namespace PSFS\base\types\traits;

use PSFS\base\types\helpers\SecurityProfile;
use PSFS\base\config\Config;
use PSFS\base\dto\JsonResponse;
use PSFS\base\dto\ProfilingJsonResponse;
use PSFS\base\exception\GeneratorException;
use PSFS\base\types\helpers\SensitiveFieldAudit;
use PSFS\base\Logger;
use PSFS\base\types\Api;
use PSFS\base\types\helpers\I18nHelper;
use PSFS\base\types\helpers\Inspector;
use PSFS\base\types\helpers\ResponseHelper;

/**
 * @package PSFS\base\types\traits
 */
trait JsonTrait
{
    use OutputTrait;

    /**
     * @param mixed $response
     * @param int $statusCode
     *
     * @throws GeneratorException
     */
    public function json($response, $statusCode = 200)
    {
        if (SecurityProfile::allowsPublicDiagnostics() && Config::getParam('profiling.enable')) {
            if (is_array($response)) {
                $response['profiling'] = Inspector::getStats();
            } elseif ($response instanceof JsonResponse) {
                $response = ProfilingJsonResponse::createFromPrevious(
                    $response,
                    Inspector::getStats(Config::getParam('log.level'))
                );
            }
        }

        $this->decodeJsonResponse($response);
        if ($this instanceof Api) {
            SensitiveFieldAudit::output($response);
        }

        $mask = JSON_UNESCAPED_LINE_TERMINATORS | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_BIGINT_AS_STRING;
        if (Config::getParam('output.json.strict_numbers')) {
            $mask = JSON_UNESCAPED_LINE_TERMINATORS | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_BIGINT_AS_STRING | JSON_NUMERIC_CHECK;
        }

        $data = json_encode($response, $mask);
        if (json_last_error() !== JSON_ERROR_NONE) {
            Logger::log(json_last_error_msg(), LOG_ERR);
        }

        $this->setStatus($statusCode);
        ResponseHelper::setDebugHeaders([]);
        return $this->output($data, "application/json");
    }

    /**
     * @param mixed $response
     * @throws GeneratorException
     */
    public function jsonp($response)
    {
        $data = json_encode($response, JSON_UNESCAPED_UNICODE);
        $this->output($data, "application/javascript");
    }

    /**
     * @param $response
     */
    private function decodeJsonResponse(&$response)
    {
        if (Config::getParam('json.encodeUTF8', false)) {
            $response = I18nHelper::utf8Encode($response);
        }

        if ($response instanceof JsonResponse) {
            $response = $response->toArray();
        }
    }
}
