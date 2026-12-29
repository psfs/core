<?php

namespace PSFS\tests\base\type\helper;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use PSFS\base\config\Config;
use PSFS\base\Request;
use PSFS\base\types\helpers\ProductionHeaders;
use PSFS\base\types\helpers\ResponseHelper;
use PSFS\base\types\helpers\SecurityHeadersHelper;
use PSFS\runtime\swoole\SwooleRequestHydrator;
use PSFS\runtime\swoole\SwooleResponseEmitter;
use PSFS\runtime\swoole\SwooleStaticAssetServer;

#[RunTestsInSeparateProcesses]
final class ProductionHeadersTest extends TestCase
{
    private function configure(array $settings): Config
    {
        $config = Config::getInstance();
        $values = [];
        foreach ($settings as $key => $value) {
            $values['security.headers.production.' . $key] = $value;
        }
        (new \ReflectionProperty(Config::class, 'config'))->setValue($config, $values);
        return $config;
    }

    protected function setUp(): void
    {
        putenv('PSFS_SECURITY_PROFILE=production');
        foreach (['SECURITY_HEADERS', 'SECURITY_HEADERS_FRAME_OPTIONS', 'SECURITY_CSP', 'SECURITY_HSTS_MAX_AGE'] as $name) {
            putenv('PSFS_' . $name);
        }
        foreach (['CONTENT_TYPE_OPTIONS', 'FRAME_OPTIONS', 'REFERRER_POLICY', 'CSP', 'CSP_REPORT_ONLY',
            'PERMISSIONS_POLICY', 'HSTS_MAX_AGE', 'TRUSTED_PROXIES'] as $name) {
            putenv('PSFS_SECURITY_HEADERS_PRODUCTION_' . $name);
        }
        ResponseHelper::$headers_sent = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $this->configure([]);
    }

    public function testDefaultsAndProfiles(): void
    {
        $defaults = [
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'X-Frame-Options' => 'SAMEORIGIN',
        ];
        self::assertSame($defaults, SecurityHeadersHelper::resolve(true));
        self::assertSame([], SecurityHeadersHelper::additional([]));
        $config = $this->configure(['frame_options' => 'deny', 'csp_report_only' => "default-src 'self'"]);
        foreach ([null, '', 'unknown', 'legacy', 'audit'] as $profile) {
            putenv($profile === null ? 'PSFS_SECURITY_PROFILE' : 'PSFS_SECURITY_PROFILE=' . $profile);
            self::assertSame($defaults, SecurityHeadersHelper::resolve(true));
            self::assertSame([], SecurityHeadersHelper::additional([]));
        }
        self::assertSame(['headers_configured_frame_options', 'headers_configured_csp_report_only'], ProductionHeaders::findings($config));
        putenv('PSFS_SECURITY_PROFILE=production');
        self::assertSame('DENY', SecurityHeadersHelper::resolve(false)['X-Frame-Options']);
        self::assertArrayNotHasKey('Content-Security-Policy', SecurityHeadersHelper::resolve(false));
        putenv('PSFS_SECURITY_HEADERS_PRODUCTION_FRAME_OPTIONS=off');
        self::assertArrayNotHasKey('X-Frame-Options', SecurityHeadersHelper::resolve(false));
        putenv('PSFS_SECURITY_HEADERS=false');
        self::assertSame([], SecurityHeadersHelper::resolve(true));
        self::assertSame([], SecurityHeadersHelper::additional([]));
    }

    public function testNamedOverridesAndApplicationPrecedence(): void
    {
        $this->configure([
            'content_type_options' => 'off',
            'referrer_policy' => 'no-referrer',
            'csp' => "default-src 'self'; img-src https: data:",
            'csp_report_only' => "object-src 'none'; report-uri /reports",
            'permissions_policy' => 'camera=(), microphone=(self "https://example.test")',
            'X-Injected' => 'ignored',
        ]);
        $headers = SecurityHeadersHelper::resolve(false);
        self::assertArrayNotHasKey('X-Content-Type-Options', $headers);
        self::assertArrayNotHasKey('X-Injected', $headers);
        self::assertSame('no-referrer', $headers['Referrer-Policy']);
        self::assertSame("default-src 'self'; img-src https: data:", $headers['Content-Security-Policy']);
        self::assertSame("object-src 'none'; report-uri /reports", $headers['Content-Security-Policy-Report-Only']);
        self::assertSame('camera=(), microphone=(self "https://example.test")', $headers['Permissions-Policy']);
        ResponseHelper::$headers_sent = ['ReFeRrEr-Policy' => 'origin', 'set-cookie' => ['a=1', 'b=2']];
        SecurityHeadersHelper::apply(false);
        self::assertArrayNotHasKey('referrer-policy', ResponseHelper::$headers_sent);
        self::assertSame('origin', ResponseHelper::$headers_sent['ReFeRrEr-Policy']);
        self::assertSame(['a=1', 'b=2'], ResponseHelper::$headers_sent['set-cookie']);
    }

    public function testInvalidValuesAreRejectedBeforeTrimming(): void
    {
        foreach (["\r", "\n", "\t", "\0", "\x7f", "\x01", "\r\nX-Bad: CANARY"] as $suffix) {
            $config = $this->configure(['csp' => "default-src 'self'" . $suffix, 'frame_options' => 'DENY' . $suffix]);
            self::assertSame([], SecurityHeadersHelper::additional([]));
            self::assertSame(['headers_invalid_frame_options', 'headers_invalid_csp'], ProductionHeaders::findings($config));
        }
        $this->configure(['content_type_options' => 'bad', 'referrer_policy' => 'unknown', 'csp' => 'X: bad',
            'permissions_policy' => 'bad', 'hsts_max_age' => '1e8', 'csp_report_only' => ['bad']]);
        self::assertSame([], ProductionHeaders::merge([], true));
    }

    public function testLegacyHstsKeepsBothTransportSignalsUntilStrictMaxAgeIsSelected(): void
    {
        $_SERVER['HTTPS'] = 'off';
        $_SERVER['REMOTE_ADDR'] = '192.0.2.2';
        putenv('PSFS_SECURITY_HSTS_MAX_AGE=86400');
        foreach (['legacy', 'audit', 'production'] as $profile) {
            putenv('PSFS_SECURITY_PROFILE=' . $profile);
            foreach ([true, false] as $force) {
                $_SERVER['HTTP_X_FORWARDED_PROTO'] = $force ? '' : 'https';
                Request::getInstance()->setServer($_SERVER);
                $config = Config::getInstance();
                (new \ReflectionProperty(Config::class, 'config'))->setValue($config, [
                    'force.https' => $force,
                    'security.headers.production.referrer_policy' => 'no-referrer',
                    'security.headers.production.trusted_proxies' => '192.0.2.1',
                ]);
                self::assertTrue(ResponseHelper::isSecureRequest());
                foreach ([null, '', '60', '0', 'invalid'] as $maxAge) {
                    $key = 'PSFS_SECURITY_HEADERS_PRODUCTION_HSTS_MAX_AGE';
                    putenv($maxAge === null ? $key : $key . '=' . $maxAge);
                    ResponseHelper::$headers_sent = [];
                    SecurityHeadersHelper::apply(ResponseHelper::isSecureRequest());
                    $strict = $profile === 'production' && $maxAge !== null && $maxAge !== '';
                    self::assertSame($strict, ProductionHeaders::usesStrictHsts());
                    self::assertSame($strict ? null : 'max-age=86400',
                        ResponseHelper::$headers_sent['strict-transport-security'] ?? null);
                }
            }
        }
    }

    public function testStrictHstsReplacesLegacyOnlyWithVerifiedTransportAndRespectsApplication(): void
    {
        putenv('PSFS_SECURITY_HSTS_MAX_AGE=86400');
        $_SERVER['HTTPS'] = 'on';
        foreach ([60 => 'max-age=60', 0 => 'max-age=0', 'invalid' => null] as $age => $expected) {
            $this->configure(['hsts_max_age' => $age]);
            self::assertSame($expected, SecurityHeadersHelper::resolve(true)['Strict-Transport-Security'] ?? null);
        }
        $this->configure(['hsts_max_age' => 60]);
        ResponseHelper::setHeader('StRiCt-TrAnSpOrT-SeCuRiTy: max-age=15');
        SecurityHeadersHelper::apply(true);
        self::assertSame('max-age=15', ResponseHelper::$headers_sent['strict-transport-security']);
    }

    public function testHstsRequiresTransportEvidenceOnEveryRequest(): void
    {
        $this->configure(['hsts_max_age' => 60, 'trusted_proxies' => '192.0.2.1, 2001:db8::1']);
        $_SERVER['HTTPS'] = 'on';
        self::assertSame('max-age=60', SecurityHeadersHelper::additional([])['Strict-Transport-Security']);
        $_SERVER['HTTPS'] = 'off';
        $_SERVER['REQUEST_SCHEME'] = 'https';
        $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
        $_SERVER['REMOTE_ADDR'] = '192.0.2.2';
        self::assertSame([], SecurityHeadersHelper::additional([]));
        $_SERVER['REMOTE_ADDR'] = '192.0.2.1';
        foreach (['http', 'https,http', 'nothttps', "https\n"] as $proto) {
            $_SERVER['HTTP_X_FORWARDED_PROTO'] = $proto;
            self::assertSame([], SecurityHeadersHelper::additional([]));
        }
        $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
        self::assertTrue(ProductionHeaders::isHttps());
        putenv('PSFS_SECURITY_HEADERS_PRODUCTION_HSTS_MAX_AGE=0');
        self::assertSame('max-age=0', SecurityHeadersHelper::additional([])['Strict-Transport-Security']);
        putenv('PSFS_SECURITY_HEADERS_PRODUCTION_TRUSTED_PROXIES=192.0.2.1, bad');
        self::assertFalse(ProductionHeaders::isHttps());
    }

    public function testCachedHstsIsRecomputedOnlyUnderExplicitProductionPolicy(): void
    {
        $output = new class {
            use \PSFS\base\types\traits\OutputTrait;

            public function closeRender(): void {}
        };
        $this->configure(['hsts_max_age' => 60]);
        foreach ([
            ['legacy', 'off', 'max-age=86400'],
            ['audit', 'off', 'max-age=86400'],
            ['production', 'off', null],
            ['production', 'on', 'max-age=60'],
        ] as [$profile, $https, $expected]) {
            putenv('PSFS_SECURITY_PROFILE=' . $profile);
            $_SERVER['HTTPS'] = $https;
            ResponseHelper::$headers_sent = [];
            ob_start();
            $output->renderCache('body', ['Strict-Transport-Security: max-age=86400']);
            self::assertSame('body', ob_get_clean());
            self::assertSame($expected, ResponseHelper::$headers_sent['strict-transport-security'] ?? null);
        }
    }

    public function testSwooleSyntheticHttpsAndPreflight(): void
    {
        putenv('PSFS_SECURITY_HEADERS_PRODUCTION_HSTS_MAX_AGE=120');
        putenv('PSFS_SECURITY_HEADERS_PRODUCTION_TRUSTED_PROXIES=192.0.2.1');
        putenv('PSFS_SECURITY_HEADERS_PRODUCTION_FRAME_OPTIONS=DENY');
        $emitter = new SwooleResponseEmitter();
        foreach (['192.0.2.1', '192.0.2.2'] as $ip) {
            (new SwooleRequestHydrator())->hydrate((object)[
                'server' => ['remote_addr' => $ip], 'header' => ['x-forwarded-proto' => 'https'],
            ]);
            self::assertSame('on', $_SERVER['HTTPS']);
            $response = new HeaderProbe();
            $emitter->emit($response, 302, ['x-frame-options' => 'SAMEORIGIN', 'location' => '/ok'], '');
            self::assertSame(['SAMEORIGIN'], $response->headers['x-frame-options']);
            self::assertSame($ip === '192.0.2.1', isset($response->headers['strict-transport-security']));
        }
        $_SERVER['REQUEST_METHOD'] = 'OPTIONS';
        $response = new HeaderProbe();
        $emitter->emit($response, 204, ['access-control-allow-origin' => '*'], '');
        self::assertSame(['access-control-allow-origin' => ['*']], $response->headers);
    }

    public function testNativeWorkerHeaderWinsOverBufferedPolicyWithoutChangingOtherHeaders(): void
    {
        $this->configure(['frame_options' => 'DENY']);
        $response = new HeaderProbe();
        $response->header('X-FRAME-OPTIONS', 'SAMEORIGIN');
        $emitter = new SwooleResponseEmitter();
        $emitter->emit($response, 200, ['x-frame-options' => 'DENY', 'vary' => 'Origin'], '');
        self::assertSame(['SAMEORIGIN'], $response->headers['x-frame-options']);
        self::assertSame(['Origin'], $response->headers['vary']);
        $second = new HeaderProbe();
        $emitter->emit($second, 200, [], '');
        self::assertSame(['DENY'], $second->headers['x-frame-options']);
    }

    public function testStaticHeadOnlyGetsConfiguredHeaders(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'HEAD';
        $fixtureUri = '/headers-' . bin2hex(random_bytes(6)) . '.css';
        $path = WEB_DIR . $fixtureUri;
        $_SERVER['REQUEST_URI'] = $fixtureUri;
        $this->configure(['frame_options' => 'DENY', 'referrer_policy' => 'no-referrer']);
        file_put_contents($path, 'a{}');
        try {
            $response = new HeaderProbe();
            $response->header('X-Frame-Options', 'SAMEORIGIN');
            self::assertTrue((new SwooleStaticAssetServer())->tryServe($response));
            self::assertSame(['SAMEORIGIN'], $response->headers['x-frame-options']);
            self::assertSame(['no-referrer'], $response->headers['referrer-policy']);
            self::assertArrayNotHasKey('x-content-type-options', $response->headers);
        } finally {
            unlink($path);
        }
    }
}

final class HeaderProbe
{
    public array $headers = [];

    public function header(string $name, string $value): void
    {
        $this->headers[strtolower($name)][] = $value;
    }
}
