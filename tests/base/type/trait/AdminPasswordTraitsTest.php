<?php

namespace PSFS\tests\base\type\trait;

use PHPUnit\Framework\TestCase;
use PSFS\base\types\traits\Helper\AdminPasswordChangeTrait;
use PSFS\base\types\traits\Helper\AdminPasswordRulesTrait;

class AdminPasswordTraitsTest extends TestCase
{
    private function harness(): object
    {
        return new class {
            use AdminPasswordRulesTrait;
            use AdminPasswordChangeTrait;

            public function credential(array $admins, $user, $password)
            {
                return self::credentialError($admins, $user, $password);
            }

            public function confirmation($current, $new, $confirmation)
            {
                return self::confirmationError($current, $new, $confirmation);
            }

            public function validate($password)
            {
                return self::validateNewPassword($password);
            }

            public function rules()
            {
                return self::characterRules();
            }

            public function verify($user, $password, $hash)
            {
                return self::verifyPassword($user, $password, $hash);
            }

            public static function getAdmins()
            {
                return [];
            }
        };
    }

    public function testAStrongPasswordHasNoErrors(): void
    {
        $this->assertSame([], $this->harness()->validate('Str0ng!Passw0rd'));
    }

    public function testEveryMissingCharacterClassIsReported(): void
    {
        $subject = $this->harness();

        $this->assertCount(4, $subject->validate('short'));
        $this->assertCount(1, $subject->validate('longenough1!a'));
        $this->assertCount(1, $subject->validate('LONGENOUGH1!A'));
        $this->assertCount(1, $subject->validate('Longenough!!a'));
        $this->assertCount(1, $subject->validate('Longenough11a'));
        $this->assertCount(4, $subject->rules());
    }

    public function testANonStringPasswordIsInvalid(): void
    {
        $this->assertCount(1, $this->harness()->validate(['x']));
    }

    public function testTheAccountAndItsCurrentPasswordAreChecked(): void
    {
        $subject = $this->harness();
        $hash = password_hash('root' . 'Secret1!', PASSWORD_DEFAULT);
        $admins = ['root' => ['hash' => $hash]];

        $this->assertNotNull($subject->credential($admins, 'ghost', 'x'));
        $this->assertNotNull($subject->credential($admins, null, 'x'));
        $this->assertNotNull($subject->credential($admins, 'root', 'wrong'));
        $this->assertNotNull($subject->credential($admins, 'root', ['x']));
        $this->assertNull($subject->credential($admins, 'root', 'Secret1!'));
    }

    public function testTheConfirmationMustMatchAndDifferFromTheCurrentPassword(): void
    {
        $subject = $this->harness();

        $this->assertNotNull($subject->confirmation('old', 'new', 'other'));
        $this->assertNotNull($subject->confirmation('old', 'new', null));
        $this->assertNotNull($subject->confirmation('same', 'same', 'same'));
        $this->assertNull($subject->confirmation('old', 'new', 'new'));
    }

    public function testLegacySha1HashesStillVerify(): void
    {
        $subject = $this->harness();

        $this->assertTrue($subject->verify('root', 'pw', sha1('rootpw')));
        $this->assertFalse($subject->verify('root', 'pw', ''));
        $this->assertFalse($subject->verify('root', 'bad', sha1('rootpw')));
    }
}
