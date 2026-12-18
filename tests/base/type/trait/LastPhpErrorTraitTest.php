<?php

namespace PSFS\tests\base\type\trait;

use PHPUnit\Framework\TestCase;
use PSFS\base\types\traits\LastPhpErrorTrait;
use PSFS\runtime\swoole\traits\UpstreamOriginTrait;

class LastPhpErrorTraitTest extends TestCase
{
    private function errors(): object
    {
        return new class {
            use LastPhpErrorTrait;

            public function detect(): ?array
            {
                return self::detectLastError();
            }

            public function warning(string $message): array
            {
                return self::warningError($message);
            }

            public function dateErrors(): bool
            {
                return self::hasDateTimeErrors();
            }
        };
    }

    protected function setUp(): void
    {
        error_clear_last();
        json_decode('{}');
    }

    public function testWithoutAnyFailureThereIsNoError(): void
    {
        $this->assertNull($this->errors()->detect());
    }

    public function testAPhpErrorWinsOverTheOtherSources(): void
    {
        @trigger_error('boom', E_USER_WARNING);
        json_decode('{bad');

        $error = $this->errors()->detect();

        $this->assertSame('boom', $error['message']);
        $this->assertSame(E_USER_WARNING, $error['type']);
    }

    public function testAJsonFailureIsReportedAsAWarning(): void
    {
        json_decode('{bad');

        $this->assertSame(
            ['type' => E_WARNING, 'file' => '', 'line' => 0, 'message' => json_last_error_msg()],
            $this->errors()->detect()
        );
    }

    public function testARegexFailureIsReportedWhenThereIsNothingBefore(): void
    {
        @preg_match('/(?:\D+|<\d+>)*[!?]/', 'foobar foobar foobar');

        $this->assertSame(preg_last_error_msg(), $this->errors()->detect()['message']);
    }

    public function testAWarningErrorHasTheNormalizedShape(): void
    {
        $this->assertSame(
            ['type' => E_WARNING, 'file' => '', 'line' => 0, 'message' => 'x'],
            $this->errors()->warning('x')
        );
    }

    public function testDateTimeParsingFailuresAreDetected(): void
    {
        date_create('not a date at all');

        $this->assertTrue($this->errors()->dateErrors());

        date_create('2026-01-01');
        $this->assertFalse($this->errors()->dateErrors());
    }

    public function testAnUpstreamIsOnlyAnHttpOriginWithoutCredentialsQueryOrPath(): void
    {
        $subject = new class {
            use UpstreamOriginTrait;

            public function origin(string $url): bool
            {
                return $this->isOriginOnly(parse_url($url));
            }
        };

        $this->assertTrue($subject->origin('http://localhost:5173'));
        $this->assertTrue($subject->origin('https://ui.example.com/'));
        $this->assertFalse($subject->origin('ftp://localhost'));
        $this->assertFalse($subject->origin('http://user:pass@localhost'));
        $this->assertFalse($subject->origin('http://localhost/app'));
        $this->assertFalse($subject->origin('http://localhost?x=1'));
        $this->assertFalse($subject->origin('http://localhost#top'));
        $this->assertFalse($subject->origin('/relative'));
    }
}
