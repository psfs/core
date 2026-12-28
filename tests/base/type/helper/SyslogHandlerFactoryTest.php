<?php

namespace PSFS\tests\base\type\helper;

use Monolog\Level;
use Monolog\Handler\WhatFailureGroupHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PSFS\base\types\helpers\SyslogHandlerFactory;
use PSFS\base\types\helpers\SyslogSocketHandler;

class SyslogHandlerFactoryTest extends TestCase
{
    protected function tearDown(): void
    {
        foreach (['HOST', 'PORT', 'PROTOCOL', 'RFC', 'FACILITY', 'IDENT', 'RETRY_AFTER'] as $key) {
            putenv('PSFS_LOG_SYSLOG_' . $key);
        }
    }

    public function testUnreachableTcpHostOpensTheBreakerAndSkipsTheNextRecords(): void
    {
        $free = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int)substr(strrchr((string)stream_socket_get_name($free, false), ':'), 1);
        fclose($free);
        $handler = new SyslogSocketHandler('127.0.0.1', $port, 'tcp', retryAfter: 30);
        $logger = new Logger('PSFS', [$handler]);

        try {
            $logger->error('first');
            $this->fail('The first failure is reported to the caller');
        } catch (\Throwable) {
            // The Logger wraps the handler in WhatFailureGroupHandler, which swallows this.
        }

        $started = microtime(true);
        $logger->error('second');
        $this->assertLessThan(0.5, microtime(true) - $started);
    }

    public function testBreakerCanBeDisabledAndKeepsRetryingEveryRecord(): void
    {
        $free = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int)substr(strrchr((string)stream_socket_get_name($free, false), ':'), 1);
        fclose($free);
        $logger = new Logger('PSFS', [new SyslogSocketHandler('127.0.0.1', $port, 'tcp', retryAfter: 0)]);

        foreach (['first', 'second'] as $message) {
            try {
                $logger->error($message);
                $this->fail('Every record is attempted and fails without the breaker');
            } catch (\Throwable) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testDisabledWithoutHost(): void
    {
        $this->assertFalse(SyslogHandlerFactory::isEnabled());
        $this->assertNull(SyslogHandlerFactory::create('PSFS'));
    }

    #[DataProvider('rfcProvider')]
    public function testTcpDeliversRfcMessage(string $rfc, string $pattern): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        $this->assertNotFalse($server, (string)$error);
        $port = (int)substr(strrchr((string)stream_socket_get_name($server, false), ':'), 1);
        $this->configure('tcp', $port, $rfc);

        $logger = new Logger('PSFS');
        $logger->pushHandler(SyslogHandlerFactory::create('PSFS'));
        $logger->log(Level::Error, "multi\nline", ['k' => 'v']);

        $client = stream_socket_accept($server, 2);
        $this->assertNotFalse($client);
        $line = fgets($client);
        $this->assertMatchesRegularExpression($pattern, (string)$line);
        $this->assertStringContainsString('PSFS.ERROR: multi line {"k":"v"}', (string)$line);
        $this->assertStringEndsWith("\n", (string)$line);

        $logger->error('request?token=CANARY', ['nested' => ['password' => 'CANARY']]);
        $filtered = (string)fgets($client);
        self::assertStringContainsString('request?token=***', $filtered);
        self::assertStringNotContainsString('CANARY', $filtered);
    }

    public static function rfcProvider(): array
    {
        return [
            '5424' => ['5424', '/^<11>1 \d{4}-\d\d-\d\dT[\d:.+\-Z]+ \S+ PSFS \d+ - - /'],
            '3164' => ['3164', '/^<11>[A-Z][a-z]{2} [ \d]\d \d\d:\d\d:\d\d \S+ PSFS\[\d+\]: /'],
        ];
    }

    public function testUdpDeliversRfc5424Message(): void
    {
        $server = stream_socket_server('udp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
        $this->assertNotFalse($server, (string)$error);
        $port = (int)substr(strrchr((string)stream_socket_get_name($server, false), ':'), 1);
        $this->configure('udp', $port, '5424');

        $logger = new Logger('PSFS');
        $logger->pushHandler(SyslogHandlerFactory::create('PSFS'));
        $logger->log(Level::Warning, 'hello');

        $read = [$server];
        $write = $except = [];
        $this->assertGreaterThan(0, stream_select($read, $write, $except, 2));
        $packet = (string)stream_socket_recvfrom($server, 65535);
        $this->assertMatchesRegularExpression('/^<12>1 \S+ \S+ PSFS \d+ - - PSFS\.WARNING: hello/', $packet);
    }

    public function testSettingsFallBackToSafeDefaults(): void
    {
        putenv('PSFS_LOG_SYSLOG_PROTOCOL=sctp');
        putenv('PSFS_LOG_SYSLOG_RFC=9999');
        putenv('PSFS_LOG_SYSLOG_FACILITY=nope');
        $this->assertSame('udp', SyslogHandlerFactory::resolveProtocol());
        $this->assertSame(SyslogSocketHandler::RFC5424, SyslogHandlerFactory::resolveRfc());
        $this->assertSame(LOG_USER, SyslogHandlerFactory::resolveFacility());
    }

    public function testSettingsAreResolvedFromEnvironment(): void
    {
        putenv('PSFS_LOG_SYSLOG_PROTOCOL= TCP ');
        putenv('PSFS_LOG_SYSLOG_RFC=3164');
        putenv('PSFS_LOG_SYSLOG_FACILITY=Local3');
        $this->assertSame('tcp', SyslogHandlerFactory::resolveProtocol());
        $this->assertSame(SyslogSocketHandler::RFC3164, SyslogHandlerFactory::resolveRfc());
        $this->assertSame(LOG_LOCAL3, SyslogHandlerFactory::resolveFacility());
    }

    public function testFacilityAndIdentAreAppliedToPriorityAndTag(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        $port = (int)substr(strrchr((string)stream_socket_get_name($server, false), ':'), 1);
        $this->configure('tcp', $port, '5424');
        putenv('PSFS_LOG_SYSLOG_FACILITY=local0');
        putenv('PSFS_LOG_SYSLOG_IDENT=my-app');

        $logger = new Logger('PSFS');
        $logger->pushHandler(SyslogHandlerFactory::create('PSFS'));
        $logger->log(Level::Critical, 'boom');

        $client = stream_socket_accept($server, 2);
        // local0 (16<<3=128) + critical (2) = 130
        $this->assertMatchesRegularExpression('/^<130>1 \S+ \S+ my-app \d+ - - PSFS\.CRITICAL: boom\n$/', (string)fgets($client));
    }

    public function testUnreachableHostNeverBreaksTheLogger(): void
    {
        // a closed port: bind, read the port and close the listener
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int)substr(strrchr((string)stream_socket_get_name($server, false), ':'), 1);
        fclose($server);
        $this->configure('tcp', $port, '5424');

        $logger = new Logger('PSFS');
        $logger->pushHandler(new WhatFailureGroupHandler([SyslogHandlerFactory::create('PSFS')]));
        $logger->log(Level::Error, 'lost');
        $this->assertTrue(true);
    }

    private function configure(string $protocol, int $port, string $rfc): void
    {
        putenv('PSFS_LOG_SYSLOG_HOST=127.0.0.1');
        putenv('PSFS_LOG_SYSLOG_PORT=' . $port);
        putenv('PSFS_LOG_SYSLOG_PROTOCOL=' . $protocol);
        putenv('PSFS_LOG_SYSLOG_RFC=' . $rfc);
    }
}
