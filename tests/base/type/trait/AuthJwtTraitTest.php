<?php

namespace PSFS\tests\base\type\trait;

use PHPUnit\Framework\TestCase;
use PSFS\base\exception\SecurityException;
use PSFS\base\types\traits\Helper\AuthFlowTrait;
use PSFS\base\types\traits\Helper\AuthJwtTrait;
use PSFS\base\types\traits\Helper\AuthTelemetryTrait;

class AuthJwtTraitTest extends TestCase
{
    private function harness(): object
    {
        return new class {
            use AuthFlowTrait;
            use AuthJwtTrait;
            use AuthTelemetryTrait;

            public function failure(?array $payload, array $admins): ?string
            {
                return self::jwtPayloadFailure($payload, $admins);
            }

            public function current(array $decoded): void
            {
                self::assertJwtIsCurrent($decoded);
            }

            public function reject(string $reason): array
            {
                return self::rejectJwt($reason);
            }
        };
    }

    public function testAPayloadWithoutSubjectIsRejected(): void
    {
        $this->assertSame('jwt_missing_subject', $this->harness()->failure(null, []));
        $this->assertSame('jwt_missing_subject', $this->harness()->failure(['iat' => 1], []));
    }

    public function testAnUnknownSubjectIsRejected(): void
    {
        $this->assertSame('jwt_subject_not_found', $this->harness()->failure(['sub' => 'ghost'], ['admin' => ['hash' => 'x']]));
    }

    public function testAnAdminWithoutHashIsRejected(): void
    {
        $this->assertSame('jwt_hash_missing', $this->harness()->failure(['sub' => 'admin'], ['admin' => ['hash' => '']]));
        $this->assertSame('jwt_hash_missing', $this->harness()->failure(['sub' => 'admin'], ['admin' => []]));
    }

    public function testAKnownAdminWithHashPassesThePayloadCheck(): void
    {
        $this->assertNull($this->harness()->failure(['sub' => 'admin'], ['admin' => ['hash' => 'abc']]));
    }

    public function testATokenInsideItsWindowIsAccepted(): void
    {
        $this->harness()->current(['iat' => time() - 10, 'exp' => time() + 60]);
        $this->addToAssertionCount(1);
    }

    public function testATokenNotValidYetIsRejected(): void
    {
        $this->expectException(SecurityException::class);
        $this->harness()->current(['iat' => time() + 600, 'exp' => time() + 1200]);
    }

    public function testAnExpiredTokenIsRejected(): void
    {
        $this->expectException(SecurityException::class);
        $this->harness()->current(['iat' => time() - 600, 'exp' => time() - 10]);
    }

    public function testARejectionReturnsTheEmptyCredentials(): void
    {
        $this->assertSame([null, null], $this->harness()->reject('jwt_throttled'));
    }
}
