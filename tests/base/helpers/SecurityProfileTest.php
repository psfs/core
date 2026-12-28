<?php

namespace PSFS\tests\base\helpers;

use Monolog\Handler\TestHandler;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use PSFS\base\config\Config;
use PSFS\base\config\FileConfigRepository;
use PSFS\base\Logger;
use PSFS\base\Request;
use PSFS\base\SingletonRegistry;
use PSFS\base\types\CustomApi;
use PSFS\base\types\helpers\Inspector;
use PSFS\base\types\helpers\RequestHelper;
use PSFS\base\types\helpers\ResponseHelper;
use PSFS\base\types\helpers\SecurityProfile;
use PSFS\base\types\helpers\SecurityProfileAudit;
use PSFS\base\types\helpers\SensitiveFieldAudit;

#[RunTestsInSeparateProcesses]
final class SecurityProfileTest extends TestCase
{
    private TestHandler $sink;

    protected function setUp(): void
    {
        foreach (['SECURITY_PROFILE', 'SECURITY_AUDIT_FIELDS', 'CORS_WILDCARD_CREDENTIALS',
            'API_AUTH_ALLOW_UNCONFIGURED', 'AUTH_THROTTLE_ENABLED', 'API_LIMIT_UNBOUNDED',
            'LOG_LEVEL_SECURITY_PROFILE', 'LOG_LEVEL_SECURITY_AUDIT'] as $setting) {
            putenv('PSFS_' . $setting);
        }
        ini_set('display_errors', '0');
        ResponseHelper::setTest(true);
        $this->sink = new TestHandler();
        $this->configure(['debug' => false]);
    }

    private function configure(array $settings): void
    {
        $config = Config::getInstance();
        (new \ReflectionProperty(Config::class, 'config'))->setValue($config, $settings);
        $logger = (new \ReflectionProperty(Logger::class, 'logger'))->getValue(Logger::getInstance());
        $logger->setHandlers([$this->sink]);
    }

    private function reports(string $channel = SecurityProfileAudit::CHANNEL): array
    {
        $reports = [];
        foreach ($this->sink->getRecords() as $record) {
            if (($record->context['channel'] ?? '') === $channel) {
                $reports[] = $record->context;
            }
        }
        return $reports;
    }

    public function testLegacyFallbackIsSilentEvenWithUnsafeSettings(): void
    {
        $this->configure(['debug' => true, 'cors.enabled' => '*', 'security.profile' => 'production']);
        foreach ([null, '', '  ', 'legacy', 'production-CANARY'] as $input) {
            putenv(null === $input ? 'PSFS_SECURITY_PROFILE' : 'PSFS_SECURITY_PROFILE=' . $input);
            self::assertSame(SecurityProfile::Legacy, SecurityProfile::current());
            Config::initialize();
        }
        self::assertSame([], $this->sink->getRecords());
    }

    public static function profiles(): array
    {
        return [['audit'], ['production']];
    }

    #[DataProvider('profiles')]
    public function testOnlyFixedChecksAreLoggedAndFieldAuditIsIndependent(string $profile): void
    {
        $_SERVER['REQUEST_URI'] = '/admin/CANARY';
        $_SERVER['HTTP_X_PSFS_UID'] = 'CANARY';
        putenv('PSFS_SECURITY_PROFILE=' . $profile);
        putenv('PSFS_CORS_WILDCARD_CREDENTIALS=on');
        putenv('PSFS_API_LIMIT_UNBOUNDED=0');
        ini_set('display_errors', '1');
        $settings = [
            'debug' => true, 'profiling.enable' => true, 'auth.cookie.secret' => 'CANARY',
            'cors.enabled' => '*', 'cors.wildcard.credentials' => false, 'api.limit.unbounded' => true,
            'api.auth.allow_unconfigured' => true, 'api.query_token.compat' => true,
            'auth.throttle.enabled' => false, 'curl.sslVerifyPeer' => false, 'curl.sslVerifyHost' => 0,
        ];
        $this->configure($settings);
        self::assertSame($profile, SecurityProfile::current()->value);
        Config::initialize();
        Config::initialize();
        self::assertSame([[
            'checks' => [
                'public_debug_headers', 'api_error_details', 'public_profiling', 'php_display_errors',
                'api_unconfigured_access', 'api_query_credentials', 'login_throttle_disabled',
                'tls_peer_verification', 'tls_host_verification', 'cors_any_origin', 'cors_any_origin_credentials',
            ],
            'channel' => 'security.profile',
        ]], $this->reports());
        self::assertSame([], $this->reports(SensitiveFieldAudit::CHANNEL));
        self::assertStringNotContainsString('CANARY', json_encode($this->sink->getRecords(), JSON_THROW_ON_ERROR));
        self::assertSame($settings, Config::getInstance()->dumpConfig());
        self::assertSame('1', ini_get('display_errors'));
        putenv('PSFS_SECURITY_AUDIT_FIELDS=1');
        Config::initialize();
        self::assertCount(1, $this->reports(SensitiveFieldAudit::CHANNEL));
        self::assertCount(1, $this->reports());
    }

    public function testEffectiveFallbacksAndCorsModesAreReevaluatedWithoutReplayingFindings(): void
    {
        putenv('PSFS_SECURITY_PROFILE=audit');
        $this->configure(['debug' => false, 'cors.enabled' => ['https://app.example.test']]);
        Config::initialize();
        self::assertSame([], $this->reports());
        $this->configure(['cors.enabled' => '/CANARY/']);
        Config::initialize();
        $this->configure(['cors.enabled' => 'https://*.example.test']);
        Config::initialize();
        $this->configure(['debug' => false, 'cors.enabled' => '*']);
        Config::initialize();
        $this->configure(['debug' => false, 'profiling.enable' => true]);
        Config::initialize();
        self::assertSame([
            ['public_debug_headers', 'cors_review_regex'],
            ['cors_review_pattern'],
            ['cors_any_origin'],
            ['public_debug_headers', 'public_profiling'],
        ], array_column($this->reports(), 'checks'));
    }

    public function testIndependentRequestContextsAndReentrantLogging(): void
    {
        putenv('PSFS_SECURITY_PROFILE=audit');
        SingletonRegistry::setWorkerClasses([]);
        foreach (['first', 'second'] as $context) {
            $_SERVER[SingletonRegistry::CONTEXT_SESSION] = $context;
            $this->configure(['debug' => true]);
            $logger = (new \ReflectionProperty(Logger::class, 'logger'))->getValue(Logger::getInstance());
            $logger->pushProcessor(static function (LogRecord $record): LogRecord {
                SecurityProfileAudit::review(Config::getInstance());
                return $record;
            });
            Config::initialize();
            Config::initialize();
        }
        self::assertCount(2, $this->reports());
        $_SERVER[SingletonRegistry::CONTEXT_SESSION] = 'first';
        Config::initialize();
        self::assertCount(2, $this->reports());
    }

    public function testWorkerReuseAndReplacementDoNotKeepRequestDataOrStaleDecisions(): void
    {
        putenv('PSFS_SECURITY_PROFILE=production');
        SingletonRegistry::setWorkerClasses([Config::class]);
        SingletonRegistry::clear();
        foreach (['first', 'second'] as $context) {
            $_SERVER[SingletonRegistry::CONTEXT_SESSION] = $context;
            $this->configure(['debug' => true]);
            Config::initialize();
            SingletonRegistry::clear();
        }
        self::assertCount(1, $this->reports());
        $previous = \WeakReference::create(Config::getInstance());
        SingletonRegistry::clearWorker();
        gc_collect_cycles();
        self::assertNull($previous->get());
        $this->configure(['debug' => true]);
        Config::initialize();
        self::assertCount(2, $this->reports());
    }

    public function testSaveOnlyPersistsOriginalSettingsAndCanSurviveLoggerFailure(): void
    {
        putenv('PSFS_SECURITY_PROFILE=audit');
        $file = tempnam(sys_get_temp_dir(), 'profile-test-');
        try {
            $config = Config::getInstance();
            $repository = new FileConfigRepository($file);
            (new \ReflectionProperty(Config::class, 'repository'))->setValue($config, $repository);
            $settings = ['debug' => false, 'profiling.enable' => true];
            self::assertTrue(Config::save($settings));
            self::assertSame($settings, $repository->read());
            self::assertSame(['public_debug_headers', 'public_profiling'], $this->reports()[0]['checks']);
            $logger = (new \ReflectionProperty(Logger::class, 'logger'))->getValue(Logger::getInstance());
            $logger->pushProcessor(static function (LogRecord $record): LogRecord {
                if (($record->context['channel'] ?? '') === SecurityProfileAudit::CHANNEL) {
                    throw new \RuntimeException('Synthetic logging failure');
                }
                return $record;
            });
            $settings['debug'] = true;
            self::assertTrue(Config::save($settings));
            self::assertSame($settings, $repository->read());
            self::assertTrue($config->getDebugMode());
        } finally {
            unlink($file);
        }
    }

    public function testProfilesPreserveApiDataErrorDetailsProfilingAndCorsHeaders(): void
    {
        $this->configure(['debug' => true, 'profiling.enable' => true, 'cors.enabled' => '*']);
        Request::getInstance()->setServer(['REQUEST_METHOD' => 'GET', 'HTTP_ORIGIN' => 'https://app.example.test']);
        $api = new ProfileResponseProbe();
        $baseline = null;
        foreach (['legacy', 'audit', 'production'] as $profile) {
            putenv('PSFS_SECURITY_PROFILE=' . $profile);
            ResponseHelper::$headers_sent = [];
            Inspector::reset();
            Config::initialize();
            RequestHelper::checkCORS();
            $response = json_decode($api->json(['token' => 'synthetic-business-value']), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('synthetic-business-value', $response['token']);
            self::assertNotEmpty($response['profiling']);
            self::assertSame('https://app.example.test', ResponseHelper::$headers_sent['access-control-allow-origin']);
            self::assertArrayNotHasKey('access-control-allow-credentials', ResponseHelper::$headers_sent);
            $response['profiling'] = array_column($response['profiling'], 'name');
            $snapshot = [$response, ResponseHelper::$headers_sent, $api->detail()];
            $baseline ??= $snapshot;
            self::assertSame($baseline, $snapshot);
        }
    }
}

final class ProfileResponseProbe extends CustomApi
{
    public function __construct() {}

    public function detail(): string
    {
        return $this->buildMutationErrorMessage('Failed', new \RuntimeException('test detail', 400), (bool)Config::getParam('debug'));
    }

    public function output($output = '', $contentType = 'text/html', array $cookies = [])
    {
        return $output;
    }
}
