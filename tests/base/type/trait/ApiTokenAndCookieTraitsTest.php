<?php

namespace PSFS\tests\base\type\trait;

use PHPUnit\Framework\TestCase;
use PSFS\base\types\traits\Helper\ApiTokenTrait;
use PSFS\base\types\traits\Helper\SetCookieParserTrait;
use PSFS\base\types\traits\Helper\SetCookieRenderTrait;

class ApiTokenAndCookieTraitsTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv('PSFS_API_TOKEN_FORMAT');
        putenv('PSFS_API_TOKEN_LEGACY');
    }

    private function tokens(): object
    {
        return new class {
            use ApiTokenTrait;

            public const RAND_SEP = '?!.:,()[]+{}#|_-=';
            public const SIGNED_TOKEN_PREFIX = 'psfs2.';
            public const TOKEN_WINDOW = 300;

            public function signed(string $secret, string $module, ?int $ts = null): string
            {
                return self::generateSignedToken($secret, $module, $ts);
            }

            public function legacy(string $secret, string $module): string
            {
                return self::legacyToken($secret, $module);
            }

            public function check(string $token, string $secret, string $module = 'PSFS'): bool
            {
                return self::checkToken($token, $secret, $module);
            }

            public function split(string $part): array
            {
                return self::extractTs($part);
            }
        };
    }

    public function testASignedTokenIsAcceptedForItsSecretAndModuleOnly(): void
    {
        $subject = $this->tokens();
        $token = $subject->signed('secret', 'Mod');

        $this->assertStringStartsWith('psfs2.', $token);
        $this->assertTrue($subject->check($token, 'secret', 'mod'));
        $this->assertFalse($subject->check($token, 'other', 'mod'));
        $this->assertFalse($subject->check($token, 'secret', 'another'));
    }

    public function testAnExpiredSignedTokenIsRejected(): void
    {
        $subject = $this->tokens();

        $this->assertFalse($subject->check($subject->signed('secret', 'PSFS', time() - 1000), 'secret'));
    }

    public function testAMalformedSignedTokenIsRejected(): void
    {
        $subject = $this->tokens();

        $this->assertFalse($subject->check('psfs2.abc.def', 'secret'));
        $this->assertFalse($subject->check('psfs2.1.2', 'secret'));
        $this->assertFalse($subject->check('', 'secret'));
        $this->assertFalse($subject->check('psfs2.1.zz.sig', ''));
    }

    public function testALegacyTokenIsAcceptedUntilTheSwitchRejectsIt(): void
    {
        $subject = $this->tokens();
        $token = $subject->legacy('secret', 'PSFS');

        $this->assertTrue($subject->check($token, 'secret'));

        putenv('PSFS_API_TOKEN_LEGACY=false');
        $this->assertFalse($subject->check($token, 'secret'));
    }

    public function testTheTimestampIsRecoveredFromTheInterleavedPart(): void
    {
        [$partToken, $timestamp] = $this->tokens()->split(strrev('1a2b3c'));

        $this->assertSame('abc', $partToken);
        $this->assertSame(123, $timestamp);
    }

    private function cookies(): object
    {
        return new class {
            use SetCookieParserTrait;
            use SetCookieRenderTrait;

            public static function normalizeSameSite(?string $sameSite): string
            {
                return \PSFS\base\types\helpers\ResponseCookieHelper::normalizeSameSite($sameSite);
            }

            public function render(array $payload): string
            {
                return self::renderSetCookieHeaderValue($payload);
            }

            public function parse(string $line): ?array
            {
                return self::parseSetCookieHeaderValue($line);
            }

            public function session(string $name, string $id, array $params): string
            {
                return self::buildSessionCookieHeaderValue($name, $id, $params);
            }
        };
    }

    public function testACookieIsRenderedWithItsAttributesAndParsedBack(): void
    {
        $subject = $this->cookies();
        $line = $subject->render([
            'name' => 'sid',
            'value' => 'a b',
            'options' => ['expires' => 1893456000, 'path' => '/app', 'domain' => 'example.com', 'secure' => true, 'httponly' => true, 'samesite' => 'Strict'],
        ]);
        $parsed = $subject->parse($line);

        $this->assertStringContainsString('sid=a%20b', $line);
        $this->assertSame('a b', $parsed['value']);
        $this->assertSame('/app', $parsed['path']);
        $this->assertSame('example.com', $parsed['domain']);
        $this->assertTrue($parsed['secure']);
        $this->assertTrue($parsed['httponly']);
        $this->assertSame('Strict', $parsed['samesite']);
        $this->assertSame(1893456000, $parsed['expires']);
    }

    public function testALineWithoutANameValuePairIsNotACookie(): void
    {
        $this->assertNull($this->cookies()->parse('Secure; HttpOnly'));
        $this->assertNull($this->cookies()->parse('=value'));
    }

    public function testTheSessionCookieCarriesItsLifetime(): void
    {
        $line = $this->cookies()->session('PHPSESSID', 'abc', ['lifetime' => 600, 'httponly' => true, 'samesite' => 'none']);

        $this->assertStringContainsString('PHPSESSID=abc', $line);
        $this->assertStringContainsString('Max-Age=600', $line);
        $this->assertStringContainsString('SameSite=None', $line);
        $this->assertStringContainsString('HttpOnly', $line);
    }
}
