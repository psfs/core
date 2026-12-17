<?php

namespace PSFS\tests\base;

use PHPUnit\Framework\TestCase;
use PSFS\base\Request;

class RequestTest extends TestCase
{
    private array $serverBackup = [];
    private array $getBackup = [];
    private array $requestBackup = [];
    private array $cookieBackup = [];
    private array $filesBackup = [];

    protected function setUp(): void
    {
        $this->serverBackup = $_SERVER;
        $this->getBackup = $_GET;
        $this->requestBackup = $_REQUEST;
        $this->cookieBackup = $_COOKIE;
        $this->filesBackup = $_FILES;
        $this->bootstrapRequest();
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->serverBackup;
        $_GET = $this->getBackup;
        $_REQUEST = $this->requestBackup;
        $_COOKIE = $this->cookieBackup;
        $_FILES = $this->filesBackup;
        Request::dropInstance();
    }

    public function testHeaderResolutionFromMapQueryAndServer(): void
    {
        $request = Request::getInstance();
        $this->assertSame('Bearer base', $request->getHeader('AUTHORIZATION'));
        $this->assertSame('from-query', $request->getHeader('X-CUSTOM'));
        $this->assertSame('fallback', $request->getHeader('X-MISSING', 'fallback'));
        $this->assertSame('Bearer direct', $request->getHeader('X-API-SEC-TOKEN'));
    }

    public function testHasHeaderAndHeaderDefaultFallback(): void
    {
        $request = Request::getInstance();
        $this->assertTrue($request->hasHeader('AUTHORIZATION'));
        $this->assertFalse($request->hasHeader('X-NOT-EXISTS'));
        $this->assertSame('default-value', $request->getHeader('X-NOT-EXISTS', 'default-value'));
    }

    public function testAuthorizationHeaderFallsBackToQueryOnlyWhenServerHeaderMissing(): void
    {
        $request = Request::getInstance();
        $request->setServer(['HTTP_AUTHORIZATION' => '']);
        $queryProperty = new \ReflectionProperty($request, 'query');
        $queryProperty->setValue($request, [
            'h_authorization' => 'Bearer query-fallback',
        ]);

        $this->assertNull($request->getHeader('Authorization'), 'credentials in the query string are ignored by default');

        putenv('PSFS_REQUEST_HEADER_QUERY_SENSITIVE=true');
        try {
            $this->assertSame('Bearer query-fallback', $request->getHeader('Authorization'));
        } finally {
            putenv('PSFS_REQUEST_HEADER_QUERY_SENSITIVE');
        }
    }

    public function testNonSensitiveHeadersKeepTheQueryFallback(): void
    {
        $request = Request::getInstance();
        $request->setServer([]);
        $queryProperty = new \ReflectionProperty($request, 'query');
        $queryProperty->setValue($request, ['h_x-api-lang' => 'es_ES', 'h_x-forwarded-for' => '10.0.0.1', 'h_referer' => 'https://evil.test/']);

        $this->assertSame('es_ES', $request->getHeader('X-API-LANG'));
        $this->assertNull($request->getHeader('X-Forwarded-For'));
        $this->assertNull($request->getHeader('Referer'));
    }

    public function testRequestDataExtractionAndCollections(): void
    {
        $request = Request::getInstance();
        $this->assertTrue($request->hasCookies());
        $this->assertTrue($request->hasUpload());
        $this->assertSame('a', $request->get('alpha'));
        $this->assertSame('x', $request->getQuery('q'));
        $this->assertNull($request->getQuery('missing'));
        $this->assertSame('cookie-v', $request->getCookie('token'));
        $this->assertSame(['tmp_name' => '/tmp/php-file', 'name' => 'test.txt'], $request->getFile('upload'));
        $this->assertSame([], $request->getFile('unknown'));
        $this->assertSame('x', $request->getData()['q'] ?? null);
    }

    public function testRootUrlAndPortResolutionUsesHostPortWhenPresent(): void
    {
        $request = Request::getInstance();
        $request->setServer([
            'SERVER_PORT' => 8080,
            'HTTP_HOST' => 'example.org:9443',
            'SERVER_NAME' => 'example.org',
            'REQUEST_SCHEME' => 'http',
            'HTTPS' => '',
        ]);
        $this->assertSame('http://example.org:9443', $request->getRootUrl());
        $this->assertSame('//example.org:9443', $request->getRootUrl(false));
    }

    public function testRootUrlOmitsStandardPorts(): void
    {
        $request = Request::getInstance();
        $request->setServer([
            'SERVER_PORT' => 80,
            'HTTP_HOST' => 'example.org',
            'SERVER_NAME' => 'example.org',
            'REQUEST_SCHEME' => 'http',
            'HTTPS' => '',
        ]);
        $this->assertSame('http://example.org', $request->getRootUrl());

        $request->setServer([
            'SERVER_PORT' => 443,
            'HTTP_HOST' => 'secure.example.org:443',
            'SERVER_NAME' => 'secure.example.org',
            'REQUEST_SCHEME' => 'https',
            'HTTPS' => 'on',
        ]);
        $this->assertSame('https://secure.example.org', $request->getRootUrl());
    }

    public function testGetServerNamePrioritizesForwardedHeaders(): void
    {
        $request = Request::getInstance();
        $request->setServer([
            'SERVER_NAME' => 'internal.local',
            'HTTP_HOST' => 'internal.local:8080',
            'HTTP_X_FORWARDED_HOST' => 'public.example.com:443, edge.local',
        ]);

        $this->assertSame('public.example.com', $request->getServerName());
    }

    public function testGetServerNameParsesForwardedHeader(): void
    {
        $request = Request::getInstance();
        $request->setServer([
            'SERVER_NAME' => 'internal.local',
            'HTTP_HOST' => 'internal.local',
            'HTTP_FORWARDED' => 'for=203.0.113.60;proto=https;host="api.example.com:8443"',
        ]);

        $this->assertSame('api.example.com', $request->getServerName());
    }

    public function testFileDetectionAndLanguageHeaderAndTimestamp(): void
    {
        $request = Request::getInstance();
        $request->setServer(['REQUEST_URI' => '/assets/app.js']);
        $this->assertTrue($request->isFile());

        $request->setServer(['REQUEST_URI' => '/admin/config']);
        $this->assertFalse($request->isFile());

        Request::setLanguageHeader('en');
        $this->assertSame('en', Request::header('X-API-LANG'));
        $request->setServer(['REQUEST_TIME_FLOAT' => microtime(true)]);
        $this->assertNotNull(Request::getTimestamp());
    }

    public function testGetQueryParamsAndRawDataAreArrays(): void
    {
        $request = Request::getInstance();
        $query = $request->getQueryParams();
        $this->assertIsArray($query);
        $this->assertSame('x', $query['q'] ?? null);
        $this->assertIsArray($request->getRawData());
    }

    public function testRawBodyCanBeInjectedFromServerContext(): void
    {
        Request::dropInstance();
        $_SERVER['PSFS_RAW_BODY'] = '{"foo":"bar"}';
        $_REQUEST = [];
        $_GET = [];
        $_POST = [];
        $_COOKIE = [];
        $_FILES = [];

        $request = Request::getInstance();
        $request->init();

        $this->assertSame('bar', $request->getRawData()['foo'] ?? null);
    }

    private function bootstrapRequest(): void
    {
        $_SERVER = [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/admin/list',
            'REQUEST_TIME_FLOAT' => microtime(true),
            'SERVER_NAME' => 'localhost',
            'SERVER_PORT' => 8080,
            'REQUEST_SCHEME' => 'http',
            'HTTP_HOST' => 'localhost:8080',
            'HTTP_AUTHORIZATION' => 'Bearer base',
            'HTTP_X_API_SEC_TOKEN' => 'Bearer direct',
        ];
        $_GET = [
            'q' => 'x',
            'h_x-custom' => 'from-query',
        ];
        $_REQUEST = [
            'alpha' => 'a',
            'q' => 'x',
        ];
        $_COOKIE = [
            'token' => 'cookie-v',
        ];
        $_FILES = [
            'upload' => [
                'tmp_name' => '/tmp/php-file',
                'name' => 'test.txt',
            ],
        ];
        Request::dropInstance();
        Request::getInstance()->init();
    }
}
