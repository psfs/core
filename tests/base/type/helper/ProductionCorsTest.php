<?php

namespace PSFS\tests\base\type\helper;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use PSFS\base\config\Config;
use PSFS\base\exception\RequestTerminationException;
use PSFS\base\types\helpers\CorsResponse;
use PSFS\base\types\helpers\ProductionCors;
use PSFS\base\types\helpers\RequestHelper;
use PSFS\base\types\helpers\ResponseHelper;
use PSFS\runtime\swoole\SwooleRequestHydrator;
use PSFS\runtime\swoole\SwooleResponseEmitter;
use PSFS\runtime\swoole\SwooleRuntimeStateManager;

#[RunTestsInSeparateProcesses]
final class ProductionCorsTest extends TestCase
{
    private const ONE = 'https://one.example';
    private const TWO = 'https://two.example:8080';
    private const ORIGIN = 'access-control-allow-origin';
    private const CREDENTIALS = 'access-control-allow-credentials';

    protected function setUp(): void
    {
        putenv('PSFS_SECURITY_PROFILE=production');
        foreach (['ENABLED', 'ORIGINS', 'METHODS', 'ALLOW_HEADERS', 'EXPOSE_HEADERS', 'CREDENTIALS', 'MAX_AGE'] as $name) {
            putenv('PSFS_SECURITY_CORS_PRODUCTION_' . $name);
        }
        putenv('PSFS_CORS_WILDCARD_CREDENTIALS');
        ResponseHelper::setTest(false);
    }

    private function configure(array $policy): Config
    {
        $config = Config::getInstance();
        $values = ['cors.enabled' => '*', 'cors.headers' => 'X-Old', 'cors.wildcard.credentials' => true];
        foreach ($policy as $key => $value) {
            $values['security.cors.production.' . $key] = $value;
        }
        (new \ReflectionProperty(Config::class, 'config'))->setValue($config, $values);
        return $config;
    }

    private function request(array $policy, array $headers, string $method = 'GET', int $status = 200): array
    {
        $manager = new SwooleRuntimeStateManager();
        $manager->resetBeforeRequest();
        $context = (new SwooleRequestHydrator())->hydrate((object)[
            'server' => ['request_method' => $method], 'header' => $headers,
        ]);
        try {
            $this->configure($policy);
            ResponseHelper::setHeader('Vary: Accept-Encoding');
            try {
                RequestHelper::checkCORS();
                self::assertSame(200, $status);
            } catch (RequestTerminationException) {
                self::assertNotSame(200, $status);
            }
            $result = ResponseHelper::$headers_sent;
            self::assertSame($status, (new SwooleResponseEmitter())->resolveStatusCode($result, 200));
            return $result;
        } finally {
            $manager->cleanupAfterRequest($context);
        }
    }

    public function testCompatibilityAndAudit(): void
    {
        $policy = ['enabled' => true, 'origins' => self::ONE];
        $request = ['origin' => self::TWO];
        foreach (['', 'unknown', 'legacy', 'audit'] as $profile) {
            putenv('PSFS_SECURITY_PROFILE=' . $profile);
            $result = $this->request($policy, $request);
            self::assertSame(self::TWO, $result[self::ORIGIN]);
            self::assertSame('true', $result[self::CREDENTIALS]);
            self::assertStringContainsString('X-Old', $result['access-control-allow-headers']);
        }
        self::assertSame(['cors_any_origin', 'cors_production_configured'],
            ProductionCors::findings($this->configure($policy), ['cors_any_origin']));
        self::assertSame(['cors_production_invalid'],
            ProductionCors::findings($this->configure(['origins' => 'secret.invalid'] + $policy), []));
        putenv('PSFS_SECURITY_PROFILE=production');
        self::assertSame([], ProductionCors::findings($this->configure($policy), ['cors_any_origin']));
        foreach ([[], ['origins' => self::ONE], ['enabled' => false]] as $inactive) {
            $result = $this->request($inactive, $request, 'OPTIONS', 204);
            self::assertSame(self::TWO, $result[self::ORIGIN]);
            self::assertSame('true', $result[self::CREDENTIALS]);
        }
    }

    public function testSequentialRequestsAndPreflights(): void
    {
        $policy = ['enabled' => true, 'origins' => self::ONE . ', ' . self::TWO, 'methods' => 'GET, PUT',
            'allow_headers' => 'Content-Type, X-Trace', 'expose_headers' => 'X-Count', 'max_age' => 0];
        $pre = ['origin' => self::ONE, 'access-control-request-method' => 'PUT',
            'access-control-request-headers' => 'x-TRACE, content-type'];
        foreach ([true, false] as $credentials) {
            $policy['credentials'] = $credentials;
            $result = $this->request($policy, $pre, 'OPTIONS', 204);
            self::assertSame('0', $result['access-control-max-age']);
            self::assertSame('GET, PUT', $result['access-control-allow-methods']);
            self::assertSame('Content-Type, X-Trace', $result['access-control-allow-headers']);
            self::assertSame($credentials, isset($result[self::CREDENTIALS]));
            self::assertArrayNotHasKey('access-control-expose-headers', $result);
            foreach ([['access-control-request-headers' => 'X-Old'], ['access-control-request-method' => 'POST'],
                         ['origin' => 'null'], ['access-control-request-headers' => 'X-Trace, *']] as $bad) {
                $result = $this->request($policy, $bad + $pre, 'OPTIONS', 403);
                self::assertArrayNotHasKey(self::ORIGIN, $result);
                self::assertArrayNotHasKey(self::CREDENTIALS, $result);
                self::assertSame('Accept-Encoding, Origin, Access-Control-Request-Method, Access-Control-Request-Headers', $result['vary']);
            }
            $result = $this->request($policy, ['origin' => self::TWO]);
            self::assertSame(self::TWO, $result[self::ORIGIN]);
            self::assertSame($credentials, isset($result[self::CREDENTIALS]));
            self::assertSame('X-Count', $result['access-control-expose-headers']);
            self::assertArrayNotHasKey('access-control-max-age', $result);
            self::assertSame(['vary' => 'Accept-Encoding, Origin'], $this->request($policy, []));
        }
        self::assertArrayNotHasKey(self::ORIGIN, $this->request($policy, ['origin' => self::ONE], 'OPTIONS'));
        self::assertArrayNotHasKey(self::ORIGIN, $this->request($policy, ['access-control-request-method' => 'PUT'], 'OPTIONS'));
        self::assertArrayNotHasKey(self::ORIGIN, $this->request($policy, ['origin' => self::ONE], 'POST'));
    }

    public function testRejectsInvalidSettingsAndNeverReflectsUnlistedOrigins(): void
    {
        $base = ['enabled' => 1, 'origins' => self::ONE];
        foreach (['*', 'null', 'https://*.example', self::ONE . '/', self::ONE . ':99999', 'https://user@one.example',
                     "https://one.example\r\nX-Injected: yes", 'http://127.1', 'https://bad..example', 'https://[::g]'] as $bad) {
            self::assertNull(ProductionCors::load($this->configure(['origins' => self::ONE . ',' . $bad] + $base)));
            self::assertArrayNotHasKey(self::ORIGIN, $this->request($base, ['origin' => $bad]));
        }
        foreach (['enabled' => 'maybe', 'credentials' => 2, 'methods' => 'GET, *', 'allow_headers' => "X-A\n",
                     'expose_headers' => '*', 'max_age' => '86401', 'origins' => []] as $key => $bad) {
            self::assertArrayNotHasKey(self::ORIGIN, $this->request([$key => $bad] + $base, ['origin' => self::ONE]));
        }
        putenv('PSFS_SECURITY_CORS_PRODUCTION_ORIGINS=https://[::1]:8000');
        $result = $this->request($base, ['origin' => 'https://[::1]:8000']);
        self::assertSame('https://[::1]:8000', $result[self::ORIGIN]);
        self::assertArrayNotHasKey(self::CREDENTIALS, $result);
    }

    public function testCacheAndVary(): void
    {
        $lines = ['Access-Control-Allow-Origin: https://old.example', 'ACCESS-Control-Allow-Credentials: true',
            'Access-Control-Expose-Headers: X-Old', 'Vary: Accept', 'Set-Cookie: synthetic=one', 'Set-Cookie: synthetic=two'];
        $this->configure([]);
        self::assertSame($lines, CorsResponse::cacheHeaders($lines));
        $this->configure(['enabled' => true]);
        self::assertSame(array_slice($lines, 3), CorsResponse::cacheHeaders($lines));
        $headers = (new SwooleResponseEmitter())->mergeHeaders(['vary' => 'Origin'], ['Vary: Accept', 'vary: origin, Accept-Language']);
        self::assertSame('Origin, Accept, Accept-Language', $headers['vary']);
        self::assertSame('*', CorsResponse::vary(['Origin', '*']));
    }
}
