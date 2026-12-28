<?php

namespace PSFS\tests\base\helpers;

use PHPUnit\Framework\TestCase;
use PSFS\base\types\helpers\SensitiveDataHelper;

class SensitiveDataHelperTest extends TestCase
{
    public function testRedactMasksSensitiveKeysRecursively(): void
    {
        $input = [
            'password' => 'secret',
            'nested' => [
                'Authorization' => 'Bearer abc',
                'safe' => 'value',
                'api_key' => 'key123',
            ],
            'token_value' => 'jwt',
        ];

        $redacted = SensitiveDataHelper::redact($input);

        $this->assertSame('***', $redacted['password']);
        $this->assertSame('***', $redacted['nested']['Authorization']);
        $this->assertSame('***', $redacted['nested']['api_key']);
        $this->assertSame('***', $redacted['token_value']);
        $this->assertSame('value', $redacted['nested']['safe']);
    }

    public function testRecognizableTextAndHeaderRowsAreMaskedWithoutInvokingSerializers(): void
    {
        $object = new class implements \JsonSerializable {
            public string $apiKey = 'CANARY';
            public function jsonSerialize(): mixed
            {
                throw new \LogicException('A diagnostic must not execute business serialization');
            }
        };
        $context = [
            'object' => $object,
            'header' => ['name' => 'X-Api-Key', 'value' => 'CANARY'],
            'extra' => ['label' => ['db.password'], 'value' => ['CANARY']],
            'json' => '{"safe":42,"client_secret":"one CANARY two"}',
            'headers' => "Set-Cookie: id=CANARY; Path=/\r\nAuthorization: Bearer CANARY",
            'admin' => ['hash' => 'CANARY', 'pass' => 'CANARY'],
            'uri' => 'https://hooks.slack.com/services/TEAM/APP/CANARY',
            'callback' => '/callback?code=CANARY&state=CANARY',
            'tokenText' => 'CANARY',
            'debug' => 'prefix tk1.v2:CANARY v2:CANARY eyJabc.CANARY.payload',
        ];
        $context['self'] = &$context;
        $safe = SensitiveDataHelper::redact($context);
        self::assertStringNotContainsString('CANARY', json_encode($safe, JSON_THROW_ON_ERROR));
        self::assertSame('CANARY', $object->apiKey);
        self::assertSame('***', SensitiveDataHelper::text(str_repeat('a', 65537)));
        self::assertSame('password=***', SensitiveDataHelper::text('password="unfinished CANARY'));
    }

    public function testDebugHelperAndTraceExcludeSecrets(): void
    {
        ob_start();
        pre(['secret' => 'CANARY', 'public' => '<visible>']);
        pre(null);
        $output = ob_get_clean();
        self::assertStringContainsString('&lt;visible&gt;', $output);
        self::assertStringContainsString('<b>NULL</b>', $output);
        self::assertStringNotContainsString('CANARY', $output);
        $error = (static fn(string $arg) => new \RuntimeException('token=CANARY'))('CANARY');
        self::assertStringNotContainsString('CANARY', SensitiveDataHelper::trace($error));
    }

    public function testRedactReturnsScalarAsIs(): void
    {
        $this->assertSame('plain', SensitiveDataHelper::redact('plain'));
        $this->assertSame(10, SensitiveDataHelper::redact(10));
        $this->assertNull(SensitiveDataHelper::redact(null));
    }
}
