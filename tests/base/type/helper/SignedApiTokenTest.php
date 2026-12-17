<?php

namespace PSFS\tests\base\type\helper;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PSFS\base\types\helpers\SecurityHelper;

class SignedApiTokenTest extends TestCase
{
    private const SECRET = 'a-shared-secret';

    protected function tearDown(): void
    {
        putenv('PSFS_API_TOKEN_LEGACY');
        putenv('PSFS_API_TOKEN_FORMAT');
    }

    public function testSignedTokenIsAcceptedForItsModuleOnly(): void
    {
        $token = SecurityHelper::generateSignedToken(self::SECRET, 'Billing');
        $this->assertStringStartsWith('psfs2.', $token);
        $this->assertTrue(SecurityHelper::checkToken($token, self::SECRET, 'billing'));
        $this->assertFalse(SecurityHelper::checkToken($token, self::SECRET, 'other'));
        $this->assertFalse(SecurityHelper::checkToken($token, 'wrong-secret', 'billing'));
    }

    public function testEveryTokenIsDifferent(): void
    {
        $this->assertNotSame(
            SecurityHelper::generateSignedToken(self::SECRET, 'psfs'),
            SecurityHelper::generateSignedToken(self::SECRET, 'psfs')
        );
    }

    public function testCapturedTokenCannotBeReusedWithAnotherTimestamp(): void
    {
        [, $timestamp, $nonce, $signature] = explode('.', SecurityHelper::generateSignedToken(self::SECRET, 'psfs'));
        $forged = 'psfs2.' . (time() + 1) . '.' . $nonce . '.' . $signature;
        $this->assertFalse(SecurityHelper::checkToken($forged, self::SECRET, 'psfs'));
    }

    public function testExpiredAndFutureTokensAreRejected(): void
    {
        $old = SecurityHelper::generateSignedToken(self::SECRET, 'psfs', time() - 301);
        $future = SecurityHelper::generateSignedToken(self::SECRET, 'psfs', time() + 301);
        $this->assertFalse(SecurityHelper::checkToken($old, self::SECRET, 'psfs'));
        $this->assertFalse(SecurityHelper::checkToken($future, self::SECRET, 'psfs'));
        $recent = SecurityHelper::generateSignedToken(self::SECRET, 'psfs', time() - 120);
        $this->assertTrue(SecurityHelper::checkToken($recent, self::SECRET, 'psfs'));
    }

    #[DataProvider('malformedProvider')]
    public function testMalformedSignedTokensAreRejected(string $token): void
    {
        $this->assertFalse(SecurityHelper::checkToken($token, self::SECRET, 'psfs'));
    }

    public static function malformedProvider(): array
    {
        return [['psfs2.'], ['psfs2.abc.def.ghi'], ['psfs2.1.2'], ['psfs2.1.zz.3'], ['psfs2.' . time() . '.00.00.00']];
    }

    public function testLegacyTokensAreAcceptedByDefaultAndRejectedWithTheSwitch(): void
    {
        $legacy = SecurityHelper::generateToken(self::SECRET, 'psfs');
        $this->assertStringNotContainsString('psfs2.', $legacy);
        $this->assertTrue(SecurityHelper::checkToken($legacy, self::SECRET, 'psfs'));

        putenv('PSFS_API_TOKEN_LEGACY=false');
        $this->assertFalse(SecurityHelper::checkToken($legacy, self::SECRET, 'psfs'));
        $signed = SecurityHelper::generateSignedToken(self::SECRET, 'psfs');
        $this->assertTrue(SecurityHelper::checkToken($signed, self::SECRET, 'psfs'));
    }

    public function testClientsCanBeSwitchedToSignedTokens(): void
    {
        putenv('PSFS_API_TOKEN_FORMAT=signed');
        $token = SecurityHelper::generateToken(self::SECRET, 'psfs');
        $this->assertStringStartsWith('psfs2.', $token);
        $this->assertTrue(SecurityHelper::checkToken($token, self::SECRET, 'psfs'));
    }
}
