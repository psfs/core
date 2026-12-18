<?php

namespace PSFS\tests\base\type\trait;

use PHPUnit\Framework\TestCase;
use PSFS\base\types\traits\Helper\ForwardedClientIpTrait;
use PSFS\base\types\traits\Helper\IpAddressTrait;

class ClientIpTraitsTest extends TestCase
{
    private function harness(): object
    {
        return new class {
            use ForwardedClientIpTrait;
            use IpAddressTrait;

            public function pack(string $ip): string|false
            {
                return self::packIp($ip);
            }

            public function range(string $entry): ?array
            {
                return self::parseRange($entry);
            }

            public function inRange(string $ip, string $network, int $bits): bool
            {
                return self::isInRange(self::packIp($ip), self::packIp($network), $bits);
            }

            public function trusted(string $ip, array $ranges): bool
            {
                return self::isTrustedProxy(self::packIp($ip), $ranges);
            }

            public function chain(string $value, string $header): array
            {
                return array_map('inet_ntop', self::readForwardedChain($value, $header));
            }

            public function port(string $candidate): string
            {
                return self::removePort($candidate);
            }

            public function client(array $server, ?array $trusted): string|false
            {
                $ip = self::resolveClientIp($server, $trusted);
                return false === $ip ? false : inet_ntop($ip);
            }
        };
    }

    public function testInvalidAddressesCannotBePacked(): void
    {
        $this->assertFalse($this->harness()->pack('not-an-ip'));
        $this->assertSame(4, strlen($this->harness()->pack('10.0.0.1')));
        $this->assertSame(16, strlen($this->harness()->pack('::1')));
    }

    public function testRangesAcceptSingleAddressesAndCidrBlocks(): void
    {
        $subject = $this->harness();

        $this->assertSame(32, $subject->range('10.0.0.1')[1]);
        $this->assertSame(24, $subject->range('10.0.0.0/24')[1]);
        $this->assertSame(128, $subject->range('::1')[1]);
        $this->assertNull($subject->range('10.0.0.0/33'));
        $this->assertNull($subject->range('10.0.0.0/x'));
        $this->assertNull($subject->range('nope'));
    }

    public function testAnAddressIsInsideItsRangeOnly(): void
    {
        $subject = $this->harness();

        $this->assertTrue($subject->inRange('10.0.0.77', '10.0.0.0', 24));
        $this->assertFalse($subject->inRange('10.0.1.77', '10.0.0.0', 24));
        $this->assertTrue($subject->inRange('10.0.3.1', '10.0.0.0', 22));
        $this->assertFalse($subject->inRange('10.0.4.1', '10.0.0.0', 22));
        $this->assertFalse($subject->inRange('::1', '10.0.0.0', 8));
    }

    public function testATrustedProxyMatchesAnyOfTheRanges(): void
    {
        $subject = $this->harness();
        $ranges = [$subject->range('10.0.0.0/24'), $subject->range('192.168.1.5')];

        $this->assertTrue($subject->trusted('192.168.1.5', $ranges));
        $this->assertFalse($subject->trusted('172.16.0.1', $ranges));
        $this->assertFalse($subject->trusted('172.16.0.1', []));
    }

    public function testTheForwardedChainKeepsTheValidAddressesInOrder(): void
    {
        $subject = $this->harness();

        $this->assertSame(['1.1.1.1', '2.2.2.2'], $subject->chain('1.1.1.1, bad, 2.2.2.2:8080', 'HTTP_X_FORWARDED_FOR'));
        $this->assertSame([], $subject->chain('  ', 'HTTP_X_FORWARDED_FOR'));
    }

    public function testTheStandardForwardedHeaderIsParsedByItsForValues(): void
    {
        $this->assertSame(
            ['1.1.1.1', '2001:db8::1'],
            $this->harness()->chain('for=1.1.1.1;proto=https, for="[2001:db8::1]:4711"', 'HTTP_FORWARDED')
        );
    }

    public function testThePortIsRemovedFromIpv4AndBracketedIpv6(): void
    {
        $subject = $this->harness();

        $this->assertSame('1.1.1.1', $subject->port('1.1.1.1:443'));
        $this->assertSame('2001:db8::1', $subject->port('[2001:db8::1]:443'));
        $this->assertSame('2001:db8::1', $subject->port('2001:db8::1'));
    }

    public function testForwardingHeadersAreIgnoredWhenTheRemoteIsNotATrustedProxy(): void
    {
        $subject = $this->harness();
        $server = ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '1.1.1.1'];

        $this->assertSame('203.0.113.9', $subject->client($server, [$subject->range('10.0.0.0/8')]));
    }

    public function testTheLastForwardedAddressWinsBehindATrustedProxy(): void
    {
        $subject = $this->harness();
        $server = ['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => '9.9.9.9, 1.1.1.1'];

        $this->assertSame('1.1.1.1', $subject->client($server, [$subject->range('10.0.0.0/8')]));
    }

    public function testWithoutConfiguredProxiesTheForwardingHeadersAreTrustedAsBefore(): void
    {
        $server = ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '1.1.1.1'];

        $this->assertSame('1.1.1.1', $this->harness()->client($server, null));
    }
}
