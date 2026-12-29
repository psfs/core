<?php

namespace PSFS\tests\base\helpers;

use Monolog\Handler\TestHandler;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use PSFS\base\config\Config;
use PSFS\base\config\FileConfigRepository;
use PSFS\base\dto\JsonResponse;
use PSFS\base\exception\ApiException;
use PSFS\base\exception\GeneratorException;
use PSFS\base\exception\RouterException;
use PSFS\base\Logger;
use PSFS\base\runtime\RuntimeMode;
use PSFS\base\Template;
use PSFS\base\types\Controller;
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

    public function testHeaderReviewLogsOnlyIdentifiersAndDoesNotRepeat(): void
    {
        putenv('PSFS_SECURITY_PROFILE=audit');
        $this->configure([
            'debug' => false,
            'security.headers.production.csp_report_only' => "default-src 'self'; report-uri /CANARY",
            'security.headers.production.referrer_policy' => "origin\r\nX-Test: CANARY",
        ]);
        Config::initialize();
        Config::initialize();
        self::assertSame([['headers_invalid_referrer_policy', 'headers_configured_csp_report_only']],
            array_column($this->reports(), 'checks'));
        self::assertStringNotContainsString('CANARY', json_encode($this->sink->getRecords(), JSON_THROW_ON_ERROR));
    }

    public function testCorsReviewReportsOnlyFixedIdentifiers(): void
    {
        putenv('PSFS_SECURITY_PROFILE=audit');
        $this->configure([
            'debug' => false,
            'cors.enabled' => '*',
            'security.cors.production.enabled' => true,
            'security.cors.production.origins' => 'https://canary.example',
        ]);
        Config::initialize();
        Config::initialize();
        putenv('PSFS_SECURITY_PROFILE=production');
        putenv('PSFS_SECURITY_CORS_PRODUCTION_ORIGINS=https://canary.example/path');
        Config::initialize();
        self::assertSame([['cors_any_origin', 'cors_production_configured'], ['cors_production_invalid']],
            array_column($this->reports(), 'checks'));
        self::assertStringNotContainsString('canary.example', json_encode($this->sink->getRecords(), JSON_THROW_ON_ERROR));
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
                ...($profile === 'audit' ? ['public_debug_headers', 'api_error_details', 'public_profiling'] : []),
                'php_display_errors',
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
            $this->configure(['debug' => true, 'cors.enabled' => '*']);
            Config::initialize();
            SingletonRegistry::clear();
        }
        self::assertCount(1, $this->reports());
        $previous = \WeakReference::create(Config::getInstance());
        SingletonRegistry::clearWorker();
        gc_collect_cycles();
        self::assertNull($previous->get());
        $this->configure(['debug' => true, 'cors.enabled' => '*']);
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

    public function testWebOutputPolicyWithWorkerReuseAndApplicationKeys(): void
    {
        $this->configure(['debug' => true, 'profiling.enable' => true]);
        putenv('PSFS_SECURITY_PROFILE=production');
        ob_start();
        pre('cli-output');
        self::assertStringContainsString('cli-output', ob_get_clean());

        RuntimeMode::enableSwoole();
        ResponseHelper::setTest(false);
        $api = new ProfileResponseProbe();
        $business = ['profiling' => 'business', '__DEBUG__' => 'data', 'trace' => 'tracking', 'sql' => 'field'];
        foreach (['audit', 'production', 'legacy'] as $profile) {
            putenv('PSFS_SECURITY_PROFILE=' . $profile);
            ResponseHelper::$headers_sent = [];
            Inspector::stats('CANARY_SQL /private/file.php');
            $vars = ResponseHelper::setDebugHeaders([]);
            $visible = $profile !== 'production';
            self::assertSame($visible, isset($vars['__DEBUG__']['includes'], $vars['__DEBUG__']['trace']));
            foreach (['ts', 'files', 'mem'] as $key) {
                self::assertSame($visible, isset(ResponseHelper::$headers_sent['x-psfs-debug-' . $key]));
            }
            ob_start();
            pre('CANARY_SQL');
            self::assertSame($visible, str_contains(ob_get_clean(), 'CANARY_SQL'));
            $dto = json_decode($api->json(new JsonResponse($business, true)), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame($business, $dto['data']);
            self::assertSame($visible, isset($dto['profiling']));
            if (!$visible) {
                self::assertSame($business, ResponseHelper::setDebugHeaders($business));
                self::assertSame($business, json_decode($api->json($business), true));
                self::assertSame('[1,2]', $api->json([1, 2]));
                self::assertSame('[]', $api->json([]));
            }
        }
    }

    public function testProductionProtectsExceptionsAndRetainsPublicValidation(): void
    {
        putenv('PSFS_SECURITY_PROFILE=production');
        RuntimeMode::enableSwoole();
        ResponseHelper::setTest(false);
        // Capture the serialized body without terminating the worker.
        Template::setTest(true);
        foreach ([new \RuntimeException('CANARY_SQL /private/path', 500),
            new ApiException('CANARY_SQL', 500), new RouterException('CANARY_SQL'),
            new ApiException('CANARY_SQL')] as $error) {
            $body = ResponseHelper::httpNotFound($error, true);
            self::assertStringNotContainsString('CANARY_SQL', $body);
            self::assertFalse(json_decode($body, true, 512, JSON_THROW_ON_ERROR)['success']);
        }
        $body = ResponseHelper::httpNotFound(new ApiException('Invalid field', 400), true);
        self::assertSame('Invalid field', json_decode($body, true)['message']);
        self::assertStringContainsString('400', Template::getInstance()->getStatusCode());
        ResponseHelper::httpNotFound(new \PDOException('CANARY_SQL', 23000), true);
        self::assertSame('HTTP/1.0 500 Internal Server Error', Template::getInstance()->getStatusCode());
        self::assertSame(0, SecurityProfile::errorStatus(new \RuntimeException()));
        self::assertSame(422, SecurityProfile::errorStatus(new ApiException('Invalid field', 422)));
        self::assertSame(t('Preconditions failed'), SecurityProfile::errorMessage(new RouterException('CANARY_SQL', 412)));
        $validation = new GeneratorException('Invalid module');
        self::assertSame('Invalid module', SecurityProfile::errorMessage($validation, true));
        self::assertNotSame('Invalid module', SecurityProfile::errorMessage($validation));
    }

    public function testTemplateProfilingIsOnlyInjectedOutsideProduction(): void
    {
        $this->configure(['debug' => true, 'profiling.enable' => true]);
        $controller = new class extends Controller {
            public function __construct() {}
        };
        $build = new \ReflectionMethod(Controller::class, 'buildTemplateVars');
        putenv('PSFS_SECURITY_PROFILE=audit');
        self::assertArrayHasKey('__profiling__', $build->invoke($controller, [], true));
        putenv('PSFS_SECURITY_PROFILE=production');
        self::assertArrayNotHasKey('__profiling__', $build->invoke($controller, [], true));
        $vars = $build->invoke($controller, ['__profiling__' => 'owned'], true);
        self::assertSame('owned', $vars['__profiling__']);
    }

    public function testProductionOnlySuppressesCoreDiagnostics(): void
    {
        $this->configure(['debug' => true, 'profiling.enable' => true, 'cors.enabled' => '*']);
        Request::getInstance()->setServer(['REQUEST_METHOD' => 'GET', 'HTTP_ORIGIN' => 'https://app.example.test']);
        $api = new ProfileResponseProbe();
        $baseline = null;
        foreach ([null, '', 'unknown', 'legacy', 'audit', 'production', 'audit'] as $profile) {
            putenv(null === $profile ? 'PSFS_SECURITY_PROFILE' : 'PSFS_SECURITY_PROFILE=' . $profile);
            ResponseHelper::$headers_sent = [];
            Inspector::reset();
            Config::initialize();
            RequestHelper::checkCORS();
            $response = json_decode($api->json(['token' => 'synthetic-business-value']), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('synthetic-business-value', $response['token']);
            self::assertTrue(Inspector::isCollecting());
            self::assertSame('https://app.example.test', ResponseHelper::$headers_sent['access-control-allow-origin']);
            self::assertArrayNotHasKey('access-control-allow-credentials', ResponseHelper::$headers_sent);
            if ($profile === 'production') {
                self::assertArrayNotHasKey('profiling', $response);
                self::assertSame(t('Failed'), $api->detail());
                self::assertNotEmpty(Inspector::getStats());
                continue;
            }
            self::assertStringContainsString('test detail', $api->detail());
            self::assertNotEmpty($response['profiling']);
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
