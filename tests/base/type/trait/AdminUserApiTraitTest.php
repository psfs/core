<?php

namespace PSFS\tests\base\type\trait;

use PHPUnit\Framework\TestCase;
use PSFS\base\config\AdminForm;
use PSFS\base\types\traits\Admin\AdminUserApiTrait;

class AdminUserApiTraitTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv('PSFS_SECURITY_PASSWORD_POLICY_ON_UPDATE');
    }

    private function harness(array $payload = [], bool $saves = true): object
    {
        return new class($payload, $saves) {
            use AdminUserApiTrait;

            public function __construct(private array $payload, private bool $saves)
            {
            }

            public function json($response, $status = 200): string
            {
                return json_encode(['status' => $status, 'body' => $response]);
            }

            protected function adminForm(): AdminForm
            {
                return new AdminForm();
            }

            protected function requestPayload(): array
            {
                return $this->payload;
            }

            protected function saveUser(array $data): bool
            {
                return $this->saves;
            }

            public function values(): ?array
            {
                return $this->userValues();
            }

            public function wrap(array $errors): ?array
            {
                return $this->passwordErrors($errors);
            }

            public function required(array $values): array
            {
                return $this->requiredFieldErrors($values);
            }

            public function onUpdate(mixed $password): array
            {
                return $this->updatedPasswordErrors($password);
            }

            public function valid(string $username): bool
            {
                return $this->isValidUsername($username);
            }

            public function record(mixed $value): bool
            {
                return $this->isRecord($value);
            }

            public function persist(): string
            {
                return $this->persistUser(new AdminForm(), 'saved');
            }

            public function invalid(): string
            {
                return $this->invalidUserPayload();
            }
        };
    }

    public function testOnlyANonEmptyValuesObjectIsAcceptedAsThePayload(): void
    {
        $this->assertSame(['username' => 'a'], $this->harness(['values' => ['username' => 'a']])->values());
        $this->assertNull($this->harness(['values' => []])->values());
        $this->assertNull($this->harness(['values' => ['a', 'b']])->values());
        $this->assertNull($this->harness([])->values());
    }

    public function testPasswordErrorsAreWrappedUnderTheirField(): void
    {
        $this->assertNull($this->harness()->wrap([]));
        $this->assertSame(['password' => ['short']], $this->harness()->wrap(['short']));
    }

    public function testMissingRequiredFieldsAreReported(): void
    {
        $errors = $this->harness()->required(['username' => 'a', 'password' => '  ']);

        $this->assertSame(['password', 'profile'], array_keys($errors));
    }

    public function testTheUpdateSkipsThePolicyForAnEmptyPasswordAndAppliesItOtherwise(): void
    {
        $subject = $this->harness();

        $this->assertSame([], $subject->onUpdate(''));
        $this->assertSame([], $subject->onUpdate(null));
        $this->assertNotSame([], $subject->onUpdate('weak'));
    }

    public function testTheUpdatePolicyCanBeDisabledWithTheCompatibilitySwitch(): void
    {
        putenv('PSFS_SECURITY_PASSWORD_POLICY_ON_UPDATE=false');

        $this->assertSame([], $this->harness()->onUpdate('weak'));
    }

    public function testUsernamesAreLimitedToSafeCharactersAndLength(): void
    {
        $subject = $this->harness();

        $this->assertTrue($subject->valid('john.doe@example-1'));
        $this->assertFalse($subject->valid('john doe'));
        $this->assertFalse($subject->valid(str_repeat('a', 121)));
        $this->assertTrue($subject->record(['a' => 1]));
        $this->assertFalse($subject->record(['a', 'b']));
        $this->assertFalse($subject->record('text'));
    }

    public function testPersistingReportsSuccessOrAFilesystemFailure(): void
    {
        $ok = json_decode($this->harness([], true)->persist(), true);
        $failed = json_decode($this->harness([], false)->persist(), true);

        $this->assertSame(200, $ok['status']);
        $this->assertSame(500, $failed['status']);
    }

    public function testAnInvalidPayloadIsAnUnprocessableEntity(): void
    {
        $this->assertSame(422, json_decode($this->harness()->invalid(), true)['status']);
    }
}
