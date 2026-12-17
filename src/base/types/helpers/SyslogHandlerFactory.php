<?php

namespace PSFS\base\types\helpers;

use Monolog\Handler\HandlerInterface;
use Monolog\Level;

/**
 * Builds the optional remote syslog handler from the log.syslog.* settings.
 * The channel is disabled unless log.syslog.host is set.
 */
class SyslogHandlerFactory
{
    public const PROTOCOL_UDP = 'udp';
    public const PROTOCOL_TCP = 'tcp';
    private const DEFAULT_PORT = 514;
    private const DEFAULT_RETRY_AFTER = 30;
    private const FACILITIES = [
        'kern' => LOG_KERN, 'user' => LOG_USER, 'mail' => LOG_MAIL, 'daemon' => LOG_DAEMON,
        'auth' => LOG_AUTH, 'syslog' => LOG_SYSLOG, 'lpr' => LOG_LPR, 'news' => LOG_NEWS,
        'uucp' => LOG_UUCP, 'cron' => LOG_CRON, 'authpriv' => LOG_AUTHPRIV,
        'local0' => LOG_LOCAL0, 'local1' => LOG_LOCAL1, 'local2' => LOG_LOCAL2, 'local3' => LOG_LOCAL3,
        'local4' => LOG_LOCAL4, 'local5' => LOG_LOCAL5, 'local6' => LOG_LOCAL6, 'local7' => LOG_LOCAL7,
    ];

    public static function isEnabled(): bool
    {
        return '' !== (string)LogHelper::setting('log.syslog.host', '');
    }

    public static function create(string $ident): ?HandlerInterface
    {
        if (!self::isEnabled()) {
            return null;
        }
        $host = trim((string)LogHelper::setting('log.syslog.host'));
        $port = (int)LogHelper::setting('log.syslog.port', (string)self::DEFAULT_PORT);
        $facility = self::resolveFacility();
        $rfc = self::resolveRfc();
        $ident = LogHelper::setting('log.syslog.ident', $ident) ?? $ident;
        return new SyslogSocketHandler($host, $port, self::resolveProtocol(), $facility, $ident, $rfc, Level::Debug,
            2.0, 2.0, max(0, CompatHelper::int('log.syslog.retry_after', self::DEFAULT_RETRY_AFTER)));
    }

    public static function resolveProtocol(): string
    {
        $protocol = strtolower(trim((string)LogHelper::setting('log.syslog.protocol', self::PROTOCOL_UDP)));
        return self::PROTOCOL_TCP === $protocol ? self::PROTOCOL_TCP : self::PROTOCOL_UDP;
    }

    public static function resolveRfc(): int
    {
        $rfc = (string)LogHelper::setting('log.syslog.rfc', '5424');
        return '3164' === trim($rfc) ? SyslogSocketHandler::RFC3164 : SyslogSocketHandler::RFC5424;
    }

    public static function resolveFacility(): int
    {
        $facility = strtolower(trim((string)LogHelper::setting('log.syslog.facility', 'user')));
        return self::FACILITIES[$facility] ?? LOG_USER;
    }
}
