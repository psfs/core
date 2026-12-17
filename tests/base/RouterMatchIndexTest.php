<?php

namespace PSFS\tests\base;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PSFS\base\Router;

/**
 * The indexed matcher has to pick exactly the route the regular-expression matcher picks.
 */
class RouterMatchIndexTest extends TestCase
{
    private const ROUTES = [
        'GET#|#/' => 'home',
        'ALL#|#/health' => 'health',
        'GET#|#/health/' => 'health-slash',
        'POST#|#/api/users' => 'users-create',
        'GET#|#/api/users' => 'users-list',
        'GET#|#/api/users/{id}' => 'users-get',
        'ALL#|#/api/{resource}' => 'api-any',
        'GET#|#/{module}/api/{entity}s' => 'module-api',
        'ALL#|#/admin/config' => 'admin-config',
        'GET#|#/Admin/Mixed' => 'mixed-case',
        '/legacy/no-method' => 'legacy',
    ];

    protected function tearDown(): void
    {
        putenv('PSFS_ROUTER_MATCH_INDEXED');
    }

    public static function requestProvider(): array
    {
        $cases = [];
        foreach (['GET', 'POST', 'PUT'] as $method) {
            foreach ([
                '/', '/health', '/health/', '/HEALTH', '/api/users', '/api/users/', '/api/users/7', '/api/users/7/',
                '/api/other', '/shop/api/orders', '/admin/config', '/admin/mixed', '/legacy/no-method', '/unknown',
                '//api//users', '/api/users//', '/a/b/c/d',
            ] as $path) {
                $cases[$method . ' ' . $path] = [$method, $path];
            }
        }
        return $cases;
    }

    #[DataProvider('requestProvider')]
    public function testIndexedMatchEqualsTheRegexMatch(string $method, string $path): void
    {
        $router = Router::getInstance();
        $routing = new \ReflectionProperty(Router::class, 'routing');
        $original = $routing->getValue($router);
        $routing->setValue($router, self::ROUTES);
        $find = new \ReflectionMethod(Router::class, 'findMatchingRoute');

        try {
            $indexed = $find->invoke($router, $path, $method);
            putenv('PSFS_ROUTER_MATCH_INDEXED=false');
            $legacy = $find->invoke($router, $path, $method);
        } finally {
            $routing->setValue($router, $original);
        }

        $this->assertSame($legacy, $indexed);
    }

    public function testIndexIsRebuiltWhenTheRoutingTableChanges(): void
    {
        $router = Router::getInstance();
        $routing = new \ReflectionProperty(Router::class, 'routing');
        $original = $routing->getValue($router);
        $find = new \ReflectionMethod(Router::class, 'findMatchingRoute');

        try {
            $routing->setValue($router, ['GET#|#/one' => 'first']);
            $this->assertSame(['GET#|#/one', 'first'], $find->invoke($router, '/one', 'GET'));
            $routing->setValue($router, ['GET#|#/two' => 'second']);
            $this->assertNull($find->invoke($router, '/one', 'GET'));
            $this->assertSame(['GET#|#/two', 'second'], $find->invoke($router, '/two', 'GET'));
        } finally {
            $routing->setValue($router, $original);
        }
    }
}
