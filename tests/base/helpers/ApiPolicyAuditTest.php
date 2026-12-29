<?php

namespace PSFS\tests\base\helpers;

use Monolog\Handler\TestHandler;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Propel\Runtime\Map\TableMap;
use PSFS\base\config\Config;
use PSFS\base\Logger;
use PSFS\base\types\Api;
use PSFS\base\types\helpers\ApiPolicyAudit;
use PSFS\base\types\helpers\ApiPropertyPolicy;

#[RunTestsInSeparateProcesses]
final class ApiPolicyAuditTest extends TestCase
{
    private TestHandler $sink;
    private TableMap $map;
    private Api $api;

    protected function setUp(): void
    {
        foreach (['SECURITY_PROFILE', 'SECURITY_API_POLICY_MODE', 'SECURITY_AUDIT_FIELDS', 'LOG_LEVEL_SECURITY_API_POLICY'] as $name) {
            putenv('PSFS_' . $name);
        }
        $this->map = new TableMap('ACCOUNT');
        $this->map->addColumn('USER_ID', 'UserId', 'INTEGER');
        $this->map->addColumn('SUMMARY', 'Summary', 'VARCHAR');
        $this->api = new class extends Api {
            public function init(): void
            {
            }

            public function getModelTableMap()
            {
                return null;
            }

            public function getDomain(): string
            {
                return 'Demo';
            }

            public function getApi(): string
            {
                return 'Account';
            }
        };
        $this->sink = new TestHandler();
        $logger = (new \ReflectionProperty(Logger::class, 'logger'))->getValue(Logger::getInstance());
        $logger->setHandlers([$this->sink]);
        $this->configure([]);
    }

    private function configure(array $settings): void
    {
        (new \ReflectionProperty(Config::class, 'config'))->setValue(Config::getInstance(), $settings);
    }

    private function events(): array
    {
        $events = [];
        foreach ($this->sink->getRecords() as $record) {
            if (($record->context['channel'] ?? '') === ApiPolicyAudit::CHANNEL) {
                $events[] = $record->context;
            }
        }
        return $events;
    }

    public function testAliasesAndInvalidRules(): void
    {
        $policy = ApiPropertyPolicy::compile($this->map, 'USER_ID');
        self::assertNotNull($policy);
        foreach (['UserId', 'userId', 'user_id', 'ACCOUNT.USER_ID'] as $name) {
            self::assertSame('allowed', $policy->decision($name));
        }
        self::assertSame('would_deny', $policy->decision('Summary'));
        self::assertSame('unmapped', $policy->decision('User.*'));
        self::assertSame('unmapped', $policy->decision(0));
        self::assertSame('would_deny', ApiPropertyPolicy::compile($this->map, [])->decision('UserId'));
        foreach ([false, 'UserId,', 'UserId,*', ['unknown'], ['Summary' => true], ['UserId', []], "Summary\n", str_repeat('a', 4100)] as $bad) {
            self::assertNull(ApiPropertyPolicy::compile($this->map, $bad));
        }
        $this->map->addColumn('USERID', 'OtherName', 'INTEGER');
        self::assertNull(ApiPropertyPolicy::compile($this->map, 'UserId'));
    }

    public function testNoImplicitActivationAndNoMetadataWithoutPolicy(): void
    {
        $visits = 0;
        $metadata = function () use (&$visits) {
            ++$visits;
            return $this->map;
        };
        putenv('PSFS_SECURITY_PROFILE=production');
        putenv('PSFS_SECURITY_AUDIT_FIELDS=1');
        $this->configure(['security.api.policy.demo.account.read' => 'UserId']);
        foreach ([null, '', 'legacy', 'enforce', 'unknown'] as $mode) {
            putenv($mode === null ? 'PSFS_SECURITY_API_POLICY_MODE' : 'PSFS_SECURITY_API_POLICY_MODE=' . $mode);
            ApiPolicyAudit::observe($this->api, $metadata, 'read', 'output', ['Summary' => 'value']);
        }
        putenv('PSFS_SECURITY_API_POLICY_MODE=audit');
        $this->configure(['security.api.policy.other.account.read' => 'UserId']);
        ApiPolicyAudit::observe($this->api, $metadata, 'read', 'output', []);
        self::assertSame(0, $visits);
        self::assertSame([], $this->events());
    }

    public function testAggregateOnlyAndIndependentPerOperation(): void
    {
        putenv('PSFS_SECURITY_AUDIT_FIELDS=0');
        $_SERVER['REQUEST_URI'] = '/CANARY';
        $_SERVER['HTTP_X_REQUEST_ID'] = 'CANARY';
        $this->configure([
            'security.api.policy.mode' => 'audit',
            'security.api.policy.demo.account.read' => 'UserId',
            'security.api.policy.demo.account.create' => ['Summary'],
            'security.api.policy.demo.account.update' => [],
        ]);
        $row = ['Summary' => 'CANARY', 'UserId' => 42, 'CANARY' => ['Summary' => 'nested']];
        $metadata = fn() => $this->map;
        ApiPolicyAudit::observe($this->api, $metadata, 'list', 'selection', 'UserId,Summary,CANARY');
        ApiPolicyAudit::observe($this->api, $metadata, 'list', 'output', [$row, $row]);
        ApiPolicyAudit::observe($this->api, $metadata, 'bulk', 'input', [$row, $row]);
        ApiPolicyAudit::observe($this->api, $metadata, 'create', 'input', ['Summary' => null]);
        ApiPolicyAudit::observe($this->api, $metadata, 'update', 'input', $row);
        ApiPolicyAudit::observe($this->api, $metadata, 'update', 'output', $row);
        putenv('PSFS_SECURITY_API_POLICY_MODE=legacy');
        ApiPolicyAudit::observe($this->api, $metadata, 'read', 'output', $row);
        $events = $this->events();
        self::assertCount(6, $events);
        self::assertSame([1, 2, 2, 0, 2, 1], array_column(array_column($events, 'counts'), 'would_deny'));
        self::assertSame([1, 2, 2, 0, 1, 1], array_column(array_column($events, 'counts'), 'unmapped'));
        self::assertSame('CANARY', $row['Summary']);
        self::assertSame(['resource_id', 'action', 'source', 'counts', 'channel'], array_keys($events[0]));
        self::assertDoesNotMatchRegularExpression('/CANARY|Summary|UserId|demo|account/i', json_encode($events, JSON_THROW_ON_ERROR));
    }

    public function testInvalidRulesAndMetadataFailuresRemainDiagnostic(): void
    {
        putenv('PSFS_SECURITY_API_POLICY_MODE=audit');
        $this->configure(['security.api.policy.demo.account.read' => 'CANARY']);
        ApiPolicyAudit::observe($this->api, fn() => $this->map, 'read', 'output', []);
        ApiPolicyAudit::observe($this->api, static fn() => null, 'read', 'output', []);
        ApiPolicyAudit::observe($this->api, static fn() => throw new \RuntimeException('CANARY'), 'read', 'output', []);
        $this->configure(['security.api.policy.demo.account.read' => 'Summary']);
        ApiPolicyAudit::observe($this->api, fn() => $this->map, 'read', 'output', ['Summary' => 'CANARY']);
        $events = $this->events();
        self::assertSame(['invalid_policy' => true], $events[0]['counts']);
        self::assertSame(['metadata_unavailable' => true], $events[1]['counts']);
        self::assertSame(1, $events[2]['counts']['allowed']);
        self::assertStringNotContainsString('CANARY', json_encode($events, JSON_THROW_ON_ERROR));
    }

    public function testFailedLogDeliveryDoesNotInterruptTheCaller(): void
    {
        putenv('PSFS_SECURITY_API_POLICY_MODE=audit');
        $this->configure(['security.api.policy.demo.account.read' => 'Summary']);
        $logger = (new \ReflectionProperty(Logger::class, 'logger'))->getValue(Logger::getInstance());
        $attempts = 0;
        $logger->pushProcessor(static function (\Monolog\LogRecord $record) use (&$attempts) {
            if (($record->context['channel'] ?? '') === ApiPolicyAudit::CHANNEL) {
                ++$attempts;
                throw new \RuntimeException('Sink unavailable');
            }
            return $record;
        });
        ApiPolicyAudit::observe($this->api, fn() => $this->map, 'read', 'output', ['Summary' => 'CANARY']);
        self::assertSame(1, $attempts);
        self::assertSame([], $this->events());
    }

    public function testBoundedInspectionDoesNotInvokeSerializers(): void
    {
        $policy = ApiPropertyPolicy::compile($this->map, 'UserId');
        self::assertNotNull($policy);
        $object = new class implements \JsonSerializable {
            public function jsonSerialize(): mixed
            {
                throw new \RuntimeException();
            }
        };
        self::assertSame(1, $policy->summarize([$object])['unsupported_rows']);
        self::assertTrue($policy->summarize(array_fill(0, 5000, []))['truncated']);
        self::assertTrue($policy->summarize([range(1, 5000)])['truncated']);
        self::assertTrue($policy->selection(str_repeat('x', 5000))['unsupported_selection']);
    }
}
