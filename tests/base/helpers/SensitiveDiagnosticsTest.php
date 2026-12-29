<?php

namespace PSFS\tests\base\helpers;

use Monolog\Level;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PSFS\base\config\Config;
use PSFS\base\dto\JsonResponse;
use PSFS\base\dto\ProfilingJsonResponse;
use PSFS\base\Logger;
use PSFS\base\Request;
use PSFS\base\types\CustomApi;
use PSFS\base\types\helpers\Inspector;
use PSFS\base\types\helpers\ResponseHelper;
use PSFS\base\types\helpers\SensitiveFieldAudit;

final class SensitiveDiagnosticsTest extends TestCase
{
    private array $config;
    private array $server;
    private bool $testMode;
    private string $dir;
    private string|false $audit;

    protected function setUp(): void
    {
        $this->testMode = ResponseHelper::isTest();
        ResponseHelper::setTest(true);
        $this->server = $_SERVER;
        $this->audit = getenv('PSFS_SECURITY_AUDIT_FIELDS');
        putenv('PSFS_SECURITY_AUDIT_FIELDS');
        $this->config = Config::getInstance()->dumpConfig();
        $this->dir = sys_get_temp_dir() . '/psfs-diagnostics-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
        $this->configure();
        Inspector::reset();
    }

    private function configure(array $options = []): void
    {
        Logger::dropInstance();
        (new \ReflectionProperty(Config::class, 'config'))->setValue(Config::getInstance(), $options + [
            'default.log.path' => $this->dir, 'log.format' => 'json', 'log.output' => 'file',
            'log.level' => 'DEBUG', 'debug' => true, 'log.slack.hook' => '',
            'db.password' => 'CANARY', 'auth.cookie.secret' => 'CANARY', 'platform.name' => 'synthetic',
        ]);
    }

    protected function tearDown(): void
    {
        Logger::dropInstance();
        Inspector::reset();
        Request::dropInstance();
        ResponseHelper::setTest($this->testMode);
        $_SERVER = $this->server;
        putenv(false === $this->audit ? 'PSFS_SECURITY_AUDIT_FIELDS' : 'PSFS_SECURITY_AUDIT_FIELDS=' . $this->audit);
        (new \ReflectionProperty(Config::class, 'config'))->setValue(Config::getInstance(), $this->config);
        foreach (glob($this->dir . '/*/*/*/*.log') ?: [] as $file) {
            unlink($file);
            for ($i = 1; $i <= 3; ++$i) {
                rmdir(dirname($file, $i));
            }
        }
        rmdir($this->dir);
    }

    private function records(): string
    {
        return implode('', array_map('file_get_contents', glob($this->dir . '/*/*/*/*.log') ?: []));
    }

    public static function formats(): array
    {
        return [['line'], ['json']];
    }

    #[DataProvider('formats')]
    public function testBothEntryPointsFilterTheActualFile(string $format): void
    {
        $this->configure(['log.format' => $format]);
        $_SERVER['REQUEST_URI'] = '/admin?access%5Ftoken=CANARY&view=table';
        Logger::log('admin: password="some CANARY" event-42', LOG_ERR, [
            'headers' => ['X-API-Key: CANARY', 'Cookie: a=CANARY; b=CANARY'],
            'nested' => (object)['clientSecret' => 'CANARY', 'count' => 7],
            'exception' => new \RuntimeException('key: api_key=CANARY'),
        ]);
        Logger::getInstance()->addLog('url: https://u:CANARY@example.test/?pwd=CANARY', Level::Warning, [
            'Authorization' => 'Basic CANARY', 'safe' => 'retained',
        ], true, 'security');
        Logger::getInstance()->addLog(new \RuntimeException('event-43 token=CANARY'), Level::Error);
        $records = $this->records();
        self::assertStringContainsString('event-43', $records);
        self::assertStringContainsString('event-42', $records);
        self::assertStringContainsString('retained', $records);
        self::assertStringContainsString('view=table', $records);
        self::assertStringNotContainsString('CANARY', $records);
    }

    public function testProfilePreservesListEntriesAndRedactsMapKeys(): void
    {
        $response = new ProfilingJsonResponse();
        $response->setProfile([]);
        self::assertSame([], $response->profiling);
        $response->setProfile(array_fill(0, 2050, ['token' => 'CANARY']));
        self::assertSame(array_fill(0, 2050, ['token' => '***']), $response->profiling);
        $response->setProfile([0 => 'first', 'password' => 'CANARY', 2 => 'last']);
        self::assertSame([0 => 'first', 'password' => '***', 2 => 'last'], $response->profiling);
        $response->setProfile([2 => 'first', 0 => 'last']);
        self::assertSame([2 => 'first', 0 => 'last'], $response->profiling);
    }

    public function testProfilingOnlyChangesDiagnosticCopies(): void
    {
        $this->configure(['profiling.enable' => true]);
        Inspector::stats('endpoint?token=CANARY');
        Logger::log('request Bearer CANARY', LOG_DEBUG);
        $api = new AuditProbeApi();
        $business = ['password' => 'business-value', 'id' => 27];
        foreach ([$business, new JsonResponse($business, true)] as $input) {
            $result = json_decode($api->json($input), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame($business, $result['data'] ?? array_diff_key($result, ['profiling' => true]));
            if (trim((string)getenv('PSFS_SECURITY_PROFILE')) === 'production') {
                self::assertArrayNotHasKey('profiling', $result);
            } else {
                self::assertStringContainsString('***', json_encode($result['profiling']));
            }
            self::assertStringNotContainsString('CANARY', json_encode($result));
        }
    }

    public function testAuditIsOptInAndNeverIncludesValuesNamesOrHttpContext(): void
    {
        $_SERVER['REQUEST_URI'] = '/CANARY';
        $_SERVER['HTTP_X_PSFS_UID'] = 'CANARY';
        $api = new AuditProbeApi();
        $body = ['nested' => ['CANARY_token' => 'CANARY', 'label' => 'preserved']];
        Config::initialize();
        $before = $api->json($body);
        self::assertStringNotContainsString('Sensitive field audit', $this->records());
        putenv('PSFS_SECURITY_AUDIT_FIELDS=1');
        Config::initialize();
        self::assertSame('CANARY', Config::getParam('db.password'));
        self::assertSame($body, $api->hydrate($body));
        self::assertSame($before, $api->json($body));
        self::assertSame($before, $api->json((object)$body));
        $events = [];
        foreach (explode("\n", trim($this->records())) as $line) {
            $record = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            if (($record['context']['channel'] ?? '') === SensitiveFieldAudit::CHANNEL) {
                self::assertStringNotContainsString('CANARY', $line);
                $events[$record['context']['source']] = $record['context']['counts'];
            }
        }
        self::assertSame(1, $events['config']['credential']);
        self::assertSame(1, $events['config']['state']);
        self::assertSame(1, $events['api.input']['authentication']);
        self::assertSame(1, $events['api.output']['authentication']);
    }
}

final class AuditProbeApi extends CustomApi
{
    public function __construct() {}

    public function hydrate(array $body): array
    {
        $this->data = $body;
        $this->hydrateRequestData();
        return $this->data;
    }

    public function output($output = '', $contentType = 'text/html', array $cookies = [])
    {
        return $output;
    }
}
