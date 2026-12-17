<?php

namespace PSFS\tests\base\type\helper;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PSFS\base\Request;
use PSFS\base\types\helpers\AllowedHostsHelper;
use PSFS\base\types\helpers\SettingListHelper;

class AllowedHostsHelperTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv('PSFS_ALLOWED_HOSTS');
    }

    public function testAnyHostIsAcceptedWhileTheListIsNotConfigured(): void
    {
        $this->assertSame('evil.test', AllowedHostsHelper::resolve('evil.test', 'localhost'));
    }

    #[DataProvider('hostProvider')]
    public function testHostsAgainstTheAllowList(string $host, string $expected): void
    {
        putenv('PSFS_ALLOWED_HOSTS=app.example.com, *.tenant.example.com');
        $this->assertSame($expected, AllowedHostsHelper::resolve($host, 'fallback.local'));
    }

    public static function hostProvider(): array
    {
        return [
            'exact' => ['app.example.com', 'app.example.com'],
            'case insensitive' => ['APP.Example.COM', 'APP.Example.COM'],
            'wildcard' => ['a.tenant.example.com', 'a.tenant.example.com'],
            'wildcard does not match its apex' => ['tenant.example.com', 'app.example.com'],
            'suffix trick' => ['app.example.com.evil.test', 'app.example.com'],
            'unlisted' => ['evil.test', 'app.example.com'],
        ];
    }

    public function testFallbackIsUsedWhenTheListHasOnlyWildcards(): void
    {
        putenv('PSFS_ALLOWED_HOSTS=*.example.com');
        $this->assertSame('fallback.local', AllowedHostsHelper::resolve('evil.test', 'fallback.local'));
    }

    public function testRequestServerNameIgnoresAForgedForwardedHost(): void
    {
        putenv('PSFS_ALLOWED_HOSTS=app.example.com');
        $request = Request::getInstance();
        $backup = $_SERVER;
        $request->setServer(['HTTP_HOST' => 'app.example.com', 'HTTP_X_FORWARDED_HOST' => 'evil.test']);
        try {
            $this->assertSame('app.example.com', $request->getServerName());
        } finally {
            $request->setServer($backup);
        }
    }

    public function testSettingListReadsCsvAndTrims(): void
    {
        putenv('PSFS_ALLOWED_HOSTS= a.test ,, b.test ,');
        $this->assertSame(['a.test', 'b.test'], SettingListHelper::read('allowed.hosts'));
        putenv('PSFS_ALLOWED_HOSTS');
        $this->assertSame([], SettingListHelper::read('allowed.hosts'));
    }
}
