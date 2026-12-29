<?php

namespace PSFS\apitests;

use CLIENT\Models\Test\Map\TestTableMap;
use CLIENT\Models\Test\TestQuery;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use PSFS\apitests\support\ClientModuleHarness;
use PSFS\base\config\Config;
use PSFS\base\Logger;
use PSFS\base\types\Api;
use PSFS\base\types\helpers\ApiPolicyAudit;
use PSFS\base\types\helpers\ResponseHelper;

#[Group('api')]
#[Group('api-phase-c-http')]
#[Group('api-mysql')]
class ApiPhaseCHttpBridgeTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        ClientModuleHarness::acquire();
        // Register the generated Propel map even when the persistence suite has not run first.
        TestQuery::create()->findPk(1);
        TestTableMap::clearInstancePool();
    }

    public static function tearDownAfterClass(): void
    {
        ClientModuleHarness::release();
    }

    protected function setUp(): void
    {
        ClientModuleHarness::resetSeedData();
    }

    public function testApiListEndpointReturnsPersistedData(): void
    {
        $response = ClientModuleHarness::dispatch('GET', '/client/api/test');
        $decoded = json_decode($response, true);
        $this->assertIsArray($decoded);
        $this->assertArrayHasKey('success', $decoded);
        $this->assertTrue((bool)$decoded['success']);
        $this->assertArrayHasKey('data', $decoded);
        $this->assertIsArray($decoded['data']);
        $this->assertNotEmpty($decoded['data']);
    }

    public function testApiGetEndpointAndNotFoundContract(): void
    {
        $okResponse = ClientModuleHarness::dispatch('GET', '/client/api/test/1');
        $okDecoded = json_decode($okResponse, true);
        $this->assertIsArray($okDecoded);
        $this->assertTrue((bool)$okDecoded['success']);
        $this->assertArrayHasKey('data', $okDecoded);
        $this->assertIsArray($okDecoded['data']);

        $notFoundResponse = ClientModuleHarness::dispatch('GET', '/client/api/test/999999');
        $notFoundDecoded = json_decode($notFoundResponse, true);
        $this->assertIsArray($notFoundDecoded);
        $this->assertFalse((bool)$notFoundDecoded['success']);
        $this->assertSame('Requested item was not found', $notFoundDecoded['message'] ?? null);
    }

    public function testAuditDoesNotFilterResultsOrChangePersistedWrites(): void
    {
        $config = Config::getInstance();
        $property = new \ReflectionProperty(Config::class, 'config');
        $before = $config->dumpConfig();
        $logger = (new \ReflectionProperty(Logger::class, 'logger'))->getValue(Logger::getInstance());
        $handlers = $logger->getHandlers();
        $sink = new TestHandler();
        $mode = getenv('PSFS_SECURITY_API_POLICY_MODE');
        $apiTest = Api::isTest();
        $responseTest = ResponseHelper::isTest();
        $headers = ResponseHelper::$headers_sent;
        try {
            Api::setTest(true);
            ResponseHelper::setTest(true);
            $logger->setHandlers([$sink]);
            $property->setValue($config, [
                'security.api.policy.client.test.read' => 'Id',
                'security.api.policy.client.test.update' => 'Number',
            ] + $before);
            putenv('PSFS_SECURITY_API_POLICY_MODE=legacy');
            $expected = $this->modelApi()->get(1);
            putenv('PSFS_SECURITY_API_POLICY_MODE=audit');
            self::assertSame($expected, $this->modelApi()->get(1));
            $api = $this->modelApi();
            (new \ReflectionProperty(Api::class, 'data'))->setValue($api, ['Summary' => 'Preserved value']);
            $response = json_decode($api->put(1), true, flags: JSON_THROW_ON_ERROR);
            self::assertTrue($response['success']);
            self::assertSame('Preserved value', $response['data']['Summary']);
            TestTableMap::clearInstancePool();
            self::assertSame('Preserved value', TestQuery::create()->findPk(1)->getSummary());
            $events = [];
            foreach ($sink->getRecords() as $record) {
                if (($record->context['channel'] ?? '') === ApiPolicyAudit::CHANNEL) {
                    $events[] = $record->context;
                }
            }
            self::assertSame(['read', 'update', 'update'], array_column($events, 'action'));
            self::assertSame(['output', 'input', 'output'], array_column($events, 'source'));
            self::assertSame(1, $events[1]['counts']['would_deny']);
            self::assertStringNotContainsString('Preserved value', json_encode($events, JSON_THROW_ON_ERROR));
        } finally {
            $logger->setHandlers($handlers);
            $property->setValue($config, $before);
            Api::setTest($apiTest);
            ResponseHelper::setTest($responseTest);
            ResponseHelper::$headers_sent = $headers;
            putenv($mode === false ? 'PSFS_SECURITY_API_POLICY_MODE' : 'PSFS_SECURITY_API_POLICY_MODE=' . $mode);
        }
    }

    private function modelApi(): Api
    {
        return new class extends Api {
            public function getModelTableMap(): string
            {
                return TestTableMap::class;
            }
        };
    }
}

