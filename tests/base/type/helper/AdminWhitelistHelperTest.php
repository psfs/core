<?php

namespace PSFS\tests\base\type\helper;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PSFS\base\types\helpers\AdminWhitelistHelper;

class AdminWhitelistHelperTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv('PSFS_ADMIN_WHITELIST_TRUSTED_PROXIES');
    }

    #[DataProvider('adminPathProvider')]
    public function testAdminPathMatchingIgnoresCase(string $uri): void
    {
        $server = ['REMOTE_ADDR' => '203.0.113.9'];
        $this->assertFalse(AdminWhitelistHelper::isRequestAllowed($uri, '10.0.0.1', $server));
    }

    public static function adminPathProvider(): array
    {
        return [['/admin/config'], ['/ADMIN/config'], ['/Admin'], ['/aDmIn/users?x=1']];
    }

    public function testNonAdminPathsAreNotAffected(): void
    {
        $this->assertTrue(AdminWhitelistHelper::isRequestAllowed('/administrator', '10.0.0.1', ['REMOTE_ADDR' => '203.0.113.9']));
    }

    public function testForwardingHeadersAreTrustedWhenNoProxyIsConfigured(): void
    {
        $server = ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_REAL_IP' => '10.0.0.1'];
        $this->assertTrue(AdminWhitelistHelper::isRequestAllowed('/admin', '10.0.0.1', $server), 'legacy behaviour');
    }

    public function testForwardingHeadersAreIgnoredWhenTheClientIsNotATrustedProxy(): void
    {
        putenv('PSFS_ADMIN_WHITELIST_TRUSTED_PROXIES=192.0.2.10');
        $spoofed = ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_REAL_IP' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '10.0.0.1'];
        $this->assertFalse(AdminWhitelistHelper::isRequestAllowed('/admin', '10.0.0.1', $spoofed));
    }

    public function testForwardingHeadersAreHonouredFromATrustedProxy(): void
    {
        putenv('PSFS_ADMIN_WHITELIST_TRUSTED_PROXIES=192.0.2.10, 192.0.2.11');
        $viaProxy = ['REMOTE_ADDR' => '192.0.2.11', 'HTTP_X_FORWARDED_FOR' => '10.0.0.1'];
        $this->assertTrue(AdminWhitelistHelper::isRequestAllowed('/admin', '10.0.0.1', $viaProxy));
        $unlisted = ['REMOTE_ADDR' => '192.0.2.11', 'HTTP_X_FORWARDED_FOR' => '198.51.100.7'];
        $this->assertFalse(AdminWhitelistHelper::isRequestAllowed('/admin', '10.0.0.1', $unlisted));
    }

    public function testDirectWhitelistedClientPassesWithTrustedProxiesConfigured(): void
    {
        putenv('PSFS_ADMIN_WHITELIST_TRUSTED_PROXIES=192.0.2.10');
        $this->assertTrue(AdminWhitelistHelper::isRequestAllowed('/admin', '10.0.0.1', ['REMOTE_ADDR' => '10.0.0.1']));
    }

    public function testTrustedProxiesAcceptCidrRangesForAnAlbWithoutFixedAddress(): void
    {
        putenv('PSFS_ADMIN_WHITELIST_TRUSTED_PROXIES=10.0.0.0/16');
        $viaAlb = ['REMOTE_ADDR' => '10.0.42.7', 'HTTP_X_FORWARDED_FOR' => '198.51.100.1, 10.0.0.1'];
        $this->assertTrue(AdminWhitelistHelper::isRequestAllowed('/admin', '10.0.0.1', $viaAlb));

        $outside = ['REMOTE_ADDR' => '10.1.0.7', 'HTTP_X_FORWARDED_FOR' => '10.0.0.1'];
        $this->assertFalse(AdminWhitelistHelper::isRequestAllowed('/admin', '10.0.0.1', $outside));
    }

    public function testCidrPrefixesThatAreNotByteAligned(): void
    {
        putenv('PSFS_ADMIN_WHITELIST_TRUSTED_PROXIES=192.0.2.64/26');
        $inside = ['REMOTE_ADDR' => '192.0.2.127', 'HTTP_X_REAL_IP' => '10.0.0.1'];
        $this->assertTrue(AdminWhitelistHelper::isRequestAllowed('/admin', '10.0.0.1', $inside));
        $outside = ['REMOTE_ADDR' => '192.0.2.128', 'HTTP_X_REAL_IP' => '10.0.0.1'];
        $this->assertFalse(AdminWhitelistHelper::isRequestAllowed('/admin', '10.0.0.1', $outside));
    }

    public function testIpv6RangesAndMismatchedFamiliesAreHandled(): void
    {
        putenv('PSFS_ADMIN_WHITELIST_TRUSTED_PROXIES=2001:db8::/32');
        $v6 = ['REMOTE_ADDR' => '2001:db8:1::5', 'HTTP_X_FORWARDED_FOR' => '10.0.0.1'];
        $this->assertTrue(AdminWhitelistHelper::isRequestAllowed('/admin', '10.0.0.1', $v6));
        $v4 = ['REMOTE_ADDR' => '192.0.2.5', 'HTTP_X_FORWARDED_FOR' => '10.0.0.1'];
        $this->assertFalse(AdminWhitelistHelper::isRequestAllowed('/admin', '10.0.0.1', $v4));
    }

    public function testInvalidTrustedProxyEntriesAreDiscardedAndFailClosed(): void
    {
        putenv('PSFS_ADMIN_WHITELIST_TRUSTED_PROXIES=not-an-ip, 10.0.0.0/99, 10.0.0.0/x');
        $server = ['REMOTE_ADDR' => '10.0.0.9', 'HTTP_X_FORWARDED_FOR' => '10.0.0.1'];
        $this->assertFalse(AdminWhitelistHelper::isRequestAllowed('/admin', '10.0.0.1', $server));
    }
}
