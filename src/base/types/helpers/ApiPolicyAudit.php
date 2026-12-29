<?php

namespace PSFS\base\types\helpers;

use Closure;
use Monolog\Level;
use Propel\Runtime\Map\TableMap;
use PSFS\base\config\Config;
use PSFS\base\Logger;
use PSFS\base\types\Api;

/** Audit only. No decisions are returned to callers in the CRUD flow. */
final class ApiPolicyAudit
{
    public const CHANNEL = 'security.api.policy';

    private static function enabled(): bool
    {
        $mode = getenv('PSFS_SECURITY_API_POLICY_MODE');
        if ($mode === false || $mode === '') {
            $mode = Config::getParam('security.api.policy.mode');
        }
        return $mode === 'audit';
    }

    /** @param Closure(): ?TableMap $metadata */
    public static function observe(Api $api, Closure $metadata, string $action, string $source, mixed $data): void
    {
        try {
            if ($data === null || !self::enabled()) {
                return;
            }
            $operation = self::operation($action, $source);
            if ($operation === null) {
                return;
            }
            $scope = self::scope($api);
            if ($scope === null) {
                return;
            }
            $rule = Config::getParam('security.api.policy.' . $scope . '.' . $operation);
            if ($rule === null) {
                return;
            }
            $counts = self::evaluate($metadata(), $rule, $action, $source, $data);
            Logger::getInstance()->addLog('API property policy audit', Level::Notice, [
                'resource_id' => substr(hash('sha256', $scope), 0, 16),
                'action' => $action,
                'source' => $source,
                'counts' => $counts,
            ], false, self::CHANNEL);
        } catch (\Throwable) {
            // Metadata, configuration and logging failures must never affect the business operation.
        }
    }

    private static function scope(Api $api): ?string
    {
        $domain = $api->getDomain();
        $resource = $api->getApi();
        foreach ([$domain, $resource] as $part) {
            if (!is_string($part) || !preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $part)) {
                return null;
            }
        }
        return strtolower($domain . '.' . $resource);
    }

    private static function operation(string $action, string $source): ?string
    {
        if (!in_array($action, [Api::API_ACTION_LIST, Api::API_ACTION_GET, Api::API_ACTION_POST,
            Api::API_ACTION_PUT, Api::API_ACTION_BULK], true)) {
            return null;
        }
        if ($source === 'output' || ($source === 'selection' && $action === Api::API_ACTION_LIST)) {
            return 'read';
        }
        if ($source !== 'input') {
            return null;
        }
        if ($action === Api::API_ACTION_PUT) {
            return 'update';
        }
        return in_array($action, [Api::API_ACTION_POST, Api::API_ACTION_BULK], true) ? 'create' : null;
    }

    private static function evaluate(?TableMap $map, mixed $rule, string $action, string $source, mixed $data): array
    {
        if ($map === null) {
            return ['metadata_unavailable' => true];
        }
        $policy = ApiPropertyPolicy::compile($map, $rule);
        if ($policy === null) {
            return ['invalid_policy' => true];
        }
        if ($source === 'selection') {
            return $policy->selection($data);
        }
        $many = in_array($action, [Api::API_ACTION_LIST, Api::API_ACTION_BULK], true);
        return $policy->summarize($many && is_array($data) ? $data : [$data]);
    }
}
