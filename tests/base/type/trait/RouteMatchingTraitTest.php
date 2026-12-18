<?php

namespace PSFS\tests\base\type\trait;

use PHPUnit\Framework\TestCase;
use PSFS\base\types\traits\Router\RouteMatchingTrait;

class RouteMatchingTraitTest extends TestCase
{
    private function harness(array $routing = []): object
    {
        return new class($routing) {
            use RouteMatchingTrait;

            public function __construct(private array $routing)
            {
            }

            public function find(string $path, string $method): ?array
            {
                return $this->findMatchingRoute($path, $method);
            }

            public function matches(array $entry, string $path, ?string $key): bool
            {
                return $this->entryMatchesPath($entry, $path, $key);
            }

            public function keep(array $best, array $entry, string $method, int $score): array
            {
                return $this->keepBestMatch($best, $entry, $method, $score);
            }

            public function specificity(string $route): int
            {
                return $this->calculateRouteSpecificity($route);
            }

            public function segments(string $path): int
            {
                return $this->countSegments($path);
            }

            public function key(string $path): string
            {
                return $this->staticMatchKey($path);
            }

            public function index(): array
            {
                return $this->routeIndex();
            }

            public function replaceRouting(array $routing): void
            {
                $this->routing = $routing;
            }
        };
    }

    private function entry(string $method, string $pattern = 'p', string $action = 'a'): array
    {
        return ['method' => $method, 'pattern' => $pattern, 'action' => $action];
    }

    public function testKeepBestMatchKeepsTheHighestScorePerKind(): void
    {
        $subject = $this->harness();
        $best = ['exact' => null, 'fallback' => null];

        $best = $subject->keep($best, $this->entry('GET', 'low'), 'GET', 10);
        $best = $subject->keep($best, $this->entry('GET', 'high'), 'GET', 20);
        $best = $subject->keep($best, $this->entry('GET', 'lower'), 'GET', 5);
        $best = $subject->keep($best, $this->entry('ALL', 'any'), 'GET', 1);
        $best = $subject->keep($best, $this->entry('POST', 'other'), 'GET', 99);

        $this->assertSame([20, ['high', 'a']], $best['exact']);
        $this->assertSame([1, ['any', 'a']], $best['fallback']);
    }

    public function testStaticRoutesOnlyMatchTheirOwnKey(): void
    {
        $subject = $this->harness();
        $static = ['route' => '/admin/users', 'key' => '/admin/users'];
        $dynamic = ['route' => '/admin/{id}', 'key' => null];

        $this->assertTrue($subject->matches($static, '/admin/users', '/admin/users'));
        $this->assertFalse($subject->matches($static, '/admin/other', '/admin/other'));
        $this->assertTrue($subject->matches($dynamic, '/admin/7', '/admin/7'));
        $this->assertTrue($subject->matches($dynamic, '/admin/7', null));
    }

    public function testSpecificityPrefersMoreStaticSegments(): void
    {
        $subject = $this->harness();

        $this->assertSame(0, $subject->specificity('/'));
        $this->assertGreaterThan($subject->specificity('/admin/{id}'), $subject->specificity('/admin/users'));
    }

    public function testSegmentsAreCountedWithoutSurroundingSlashes(): void
    {
        $subject = $this->harness();

        $this->assertSame(0, $subject->segments('/'));
        $this->assertSame(3, $subject->segments('/a/b/c/'));
    }

    public function testTheStaticKeyIsLowerCaseWithoutTrailingSlash(): void
    {
        $this->assertSame('/admin/users', $this->harness()->key('/Admin/Users/'));
    }

    public function testTheRouteIndexFollowsTheRoutingTable(): void
    {
        $subject = $this->harness(['GET#|#/users/' => ['x' => 1], 'ALL#|#/users/{id}' => ['x' => 2]]);
        $first = $subject->index();
        $this->assertCount(2, $first);
        $this->assertSame($first, $subject->index());

        $subject->replaceRouting(['GET#|#/other/' => ['x' => 3]]);
        $this->assertCount(1, $subject->index());
    }

    public function testARequestIsMatchedToTheMostSpecificRouteOfItsMethod(): void
    {
        if (function_exists('psfs_find_route')) {
            $this->markTestSkipped('The native matcher replaces the PHP one');
        }
        $subject = $this->harness([
            'GET#|#/users/{id}' => ['name' => 'dynamic'],
            'GET#|#/users/me' => ['name' => 'static'],
            'ALL#|#/users/{id}' => ['name' => 'any'],
        ]);

        $this->assertSame(['name' => 'static'], $subject->find('/users/me', 'GET')[1]);
        $this->assertSame(['name' => 'dynamic'], $subject->find('/users/7', 'GET')[1]);
        $this->assertSame(['name' => 'any'], $subject->find('/users/7', 'POST')[1]);
        $this->assertNull($subject->find('/nothing', 'GET'));
    }
}
