<?php

namespace PSFS\tests\base\type\trait;

use PHPUnit\Framework\TestCase;
use PSFS\base\types\traits\Form\FormCsrfFlowTrait;
use PSFS\base\types\traits\Form\FormCsrfStorageTrait;

class FormCsrfTraitsTest extends TestCase
{
    private function subject(): object
    {
        return new class {
            use FormCsrfFlowTrait;
            use FormCsrfStorageTrait;

            public function getName()
            {
                return 'login';
            }

            public function call(string $method, ...$arguments): mixed
            {
                return $this->$method(...$arguments);
            }
        };
    }

    public function testTokensAreSixtyFourHexCharacters(): void
    {
        $subject = $this->subject();

        $token = $subject->call('generateRandomToken');
        $key = $subject->call('generateTokenKey');

        $this->assertTrue($subject->call('isValidCsrfTokenValue', $token));
        $this->assertTrue($subject->call('isValidCsrfTokenKey', $key));
        $this->assertNotSame($token, $key);
        $this->assertFalse($subject->call('isValidCsrfTokenValue', 'not-a-token'));
        $this->assertFalse($subject->call('isValidCsrfTokenKey', strtoupper($key)));
    }

    public function testFormKeyIsTheNameOfTheForm(): void
    {
        $this->assertSame('login', $this->subject()->call('getCsrfFormKey'));
    }

    public function testExpiredEntriesArePurgedFromTheStorage(): void
    {
        $storage = [
            'old' => ['expires_at' => time() - 10],
            'new' => ['expires_at' => time() + 600],
        ];

        $purged = $this->subject()->call('purgeExpiredCsrfStorage', $storage);

        $this->assertSame(['new'], array_keys($purged));
        $this->assertSame([], $this->subject()->call('purgeExpiredCsrfStorage', []));
    }

    public function testExpirationHasAMinimumOfOneMinute(): void
    {
        $this->assertGreaterThanOrEqual(60, $this->subject()->call('getCsrfExpiration'));
    }

    public function testStoredEntryMustMatchTheFormKey(): void
    {
        $subject = $this->subject();

        $entry = $subject->call('buildCsrfStorageEntry', str_repeat('a', 64), 'login');

        $this->assertTrue($subject->call('isStoredTokenEntryValid', $entry, 'login'));
        $this->assertFalse($subject->call('isStoredTokenEntryValid', $entry, 'other'));
        $this->assertFalse($subject->call('isStoredTokenEntryValid', null, 'login'));
    }
}
