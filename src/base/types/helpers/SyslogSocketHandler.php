<?php

namespace PSFS\base\types\helpers;

use DateTimeInterface;
use Monolog\Formatter\FormatterInterface;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\SocketHandler;
use Monolog\Level;
use Monolog\LogRecord;

/**
 * Sends records to a remote syslog server over UDP (one datagram per record) or TCP (RFC 6587
 * non-transparent framing: one message per LF), formatted as RFC3164 or RFC5424.
 * Plain PHP streams are used, so ext-sockets (needed by Monolog's SyslogUdpHandler) is not required.
 */
class SyslogSocketHandler extends SocketHandler
{
    public const RFC3164 = 3164;
    public const RFC5424 = 5424;

    private const SEVERITY = [
        Level::Debug->value => LOG_DEBUG,
        Level::Info->value => LOG_INFO,
        Level::Notice->value => LOG_NOTICE,
        Level::Warning->value => LOG_WARNING,
        Level::Error->value => LOG_ERR,
        Level::Critical->value => LOG_CRIT,
        Level::Alert->value => LOG_ALERT,
        Level::Emergency->value => LOG_EMERG,
    ];

    private string $framing;
    private string $hostname;
    private string $pid;
    /** Timestamp until which records are dropped after a failure (circuit breaker) */
    private float $retryAt = 0.0;

    public function __construct(
        string $host,
        int $port,
        string $protocol = 'udp',
        private int $facility = LOG_USER,
        private string $ident = 'php',
        private int $rfc = self::RFC5424,
        Level $level = Level::Debug,
        float $connectionTimeout = 2.0,
        float $writingTimeout = 2.0,
        private int $retryAfter = 30
    ) {
        parent::__construct(
            sprintf('%s://%s:%d', $protocol, $host, $port),
            $level,
            true,
            true,
            0.0,
            $writingTimeout,
            $connectionTimeout
        );
        // The socket handler may also be used without the PSFS logger.
        $this->pushProcessor(SensitiveDataHelper::record(...));
        $this->framing = 'tcp' === $protocol ? "\n" : '';
        $this->ident = SensitiveDataHelper::text($this->ident);
        $this->hostname = (string)(gethostname() ?: '-');
        $this->pid = (string)(getmypid() ?: '-');
    }

    /**
     * After a failed connection or write the handler stays silent for $retryAfter seconds instead of blocking
     * every record for the connection/write timeout. 0 disables the breaker (every record is attempted).
     */
    protected function write(LogRecord $record): void
    {
        if ($this->retryAfter > 0 && microtime(true) < $this->retryAt) {
            return;
        }
        try {
            parent::write($record);
        } catch (\Throwable $exception) {
            $this->retryAt = microtime(true) + $this->retryAfter;
            throw $exception;
        }
    }

    protected function generateDataStream(LogRecord $record): string
    {
        $message = trim(str_replace(["\r\n", "\r", "\n"], ' ', (string)$record->formatted));
        return $this->buildHeader($record) . $message . $this->framing;
    }

    protected function getDefaultFormatter(): FormatterInterface
    {
        return new LineFormatter('%channel%.%level_name%: %message% %context% %extra%', null, true, true);
    }

    private function buildHeader(LogRecord $record): string
    {
        $priority = $this->facility + self::SEVERITY[$record->level->value];
        if (self::RFC3164 === $this->rfc) {
            return sprintf(
                '<%d>%s %s %s[%s]: ',
                $priority,
                $this->formatDate($record->datetime, 'M d H:i:s'),
                $this->hostname,
                $this->ident,
                $this->pid
            );
        }
        return sprintf(
            '<%d>1 %s %s %s %s - - ',
            $priority,
            $this->formatDate($record->datetime, DateTimeInterface::RFC3339),
            $this->hostname,
            $this->ident,
            $this->pid
        );
    }

    private function formatDate(DateTimeInterface $date, string $format): string
    {
        if (self::RFC3164 === $this->rfc) {
            $date = \DateTimeImmutable::createFromInterface($date)->setTimezone(new \DateTimeZone('UTC'));
        }
        return $date->format($format);
    }
}
