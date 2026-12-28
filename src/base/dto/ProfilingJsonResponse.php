<?php

namespace PSFS\base\dto;

use PSFS\base\types\helpers\SensitiveDataHelper;

class ProfilingJsonResponse extends JsonResponse
{
    public $profiling = [];

    public function setProfile(array $profiling)
    {
        // A map must be redacted as a whole because its keys can identify secrets.
        $expected = 0;
        foreach ($profiling as $key => $_) {
            if ($key !== $expected++) {
                $this->profiling = SensitiveDataHelper::redact($profiling);
                return;
            }
        }
        // Preserve the Inspector entry count independently of the per-context redaction budget.
        $this->profiling = array_map(SensitiveDataHelper::redact(...), $profiling);
    }

    /**
     * @param JsonResponse $jsonResponse
     * @param array $data
     * @return array|ProfilingJsonResponse
     */
    public static function createFromPrevious(JsonResponse $jsonResponse, array $data)
    {
        $profiling = new ProfilingJsonResponse(
            $jsonResponse->data,
            $jsonResponse->success,
            $jsonResponse->total,
            $jsonResponse->pages,
            $jsonResponse->message
        );
        $profiling->setProfile($data);
        return $profiling;
    }
}
