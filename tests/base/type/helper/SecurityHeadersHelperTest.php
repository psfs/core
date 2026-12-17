<?php

namespace PSFS\tests\base\type\helper;

use PHPUnit\Framework\TestCase;
use PSFS\base\types\helpers\ResponseHelper;
use PSFS\base\types\helpers\SecurityHeadersHelper;

class SecurityHeadersHelperTest extends TestCase
{
    private const KEYS = ['SECURITY_HEADERS', 'SECURITY_HEADERS_FRAME_OPTIONS', 'SECURITY_HSTS_MAX_AGE', 'SECURITY_CSP'];

    protected function setUp(): void
    {
        ResponseHelper::$headers_sent = [];
    }

    protected function tearDown(): void
    {
        foreach (self::KEYS as $key) {
            putenv('PSFS_' . $key);
        }
        ResponseHelper::$headers_sent = [];
    }

    public function testSafeDefaults(): void
    {
        $headers = SecurityHeadersHelper::resolve(true);
        $this->assertSame('nosniff', $headers['X-Content-Type-Options']);
        $this->assertSame('strict-origin-when-cross-origin', $headers['Referrer-Policy']);
        $this->assertSame('SAMEORIGIN', $headers['X-Frame-Options']);
        $this->assertArrayNotHasKey('Strict-Transport-Security', $headers, 'HSTS is opt-in');
        $this->assertArrayNotHasKey('Content-Security-Policy', $headers, 'CSP is opt-in');
    }

    public function testSwitchRestoresTheLegacyResponse(): void
    {
        putenv('PSFS_SECURITY_HEADERS=false');
        $this->assertSame([], SecurityHeadersHelper::resolve(true));
    }

    public function testFrameOptionsCanBeDeniedOrDisabled(): void
    {
        putenv('PSFS_SECURITY_HEADERS_FRAME_OPTIONS=deny');
        $this->assertSame('DENY', SecurityHeadersHelper::resolve(false)['X-Frame-Options']);
        putenv('PSFS_SECURITY_HEADERS_FRAME_OPTIONS=off');
        $this->assertArrayNotHasKey('X-Frame-Options', SecurityHeadersHelper::resolve(false));
        putenv('PSFS_SECURITY_HEADERS_FRAME_OPTIONS=garbage');
        $this->assertSame('SAMEORIGIN', SecurityHeadersHelper::resolve(false)['X-Frame-Options']);
    }

    public function testHstsOnlyOnHttpsAndCspWhenConfigured(): void
    {
        putenv('PSFS_SECURITY_HSTS_MAX_AGE=31536000');
        putenv('PSFS_SECURITY_CSP=default-src \'self\'');
        $https = SecurityHeadersHelper::resolve(true);
        $this->assertSame('max-age=31536000', $https['Strict-Transport-Security']);
        $this->assertSame("default-src 'self'", $https['Content-Security-Policy']);
        $this->assertArrayNotHasKey('Strict-Transport-Security', SecurityHeadersHelper::resolve(false));
    }

    public function testApplyNeverOverwritesHeadersSetByTheApplication(): void
    {
        ResponseHelper::setHeader('X-Frame-Options: ALLOW-FROM https://partner.example');
        SecurityHeadersHelper::apply(false);
        $this->assertSame('ALLOW-FROM https://partner.example', ResponseHelper::$headers_sent['x-frame-options']);
        $this->assertSame('nosniff', ResponseHelper::$headers_sent['x-content-type-options']);
    }
}
