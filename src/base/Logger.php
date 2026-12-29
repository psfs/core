<?php

namespace PSFS\base;

use Monolog\Formatter\FormatterInterface;
use Monolog\Formatter\JsonFormatter;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\StreamHandler;
use Monolog\Handler\WhatFailureGroupHandler;
use Monolog\Processor\UidProcessor;
use PSFS\base\config\Config;
use PSFS\base\exception\ConfigException;
use PSFS\base\exception\GeneratorException;
use PSFS\base\types\helpers\GeneratorHelper;
use PSFS\base\types\helpers\Inspector;
use PSFS\base\types\helpers\CompatHelper;
use PSFS\base\types\helpers\LogHelper;
use PSFS\base\types\helpers\SecurityProfileAudit;
use PSFS\base\types\helpers\ApiPolicyAudit;
use PSFS\base\types\helpers\SensitiveDataHelper;
use PSFS\base\types\helpers\SensitiveFieldAudit;
use PSFS\base\types\helpers\SlackHelper;
use PSFS\base\types\helpers\SyslogHandlerFactory;
use PSFS\base\types\traits\SingletonTrait;


if (!defined('LOG_DIR')) {
    define('LOG_DIR', BASE_DIR . DIRECTORY_SEPARATOR . 'logs');
}

/**
 * @package PSFS\base
 */
class Logger
{
    const DEFAULT_NAMESPACE = 'PSFS';
    private const OUTPUT_FILE = 'file';
    private const OUTPUT_STDOUT = 'stdout';
    private const OUTPUT_STDERR = 'stderr';
    private const FORMAT_JSON = 'json';

    use SingletonTrait;

    /**
     * @var \Monolog\Logger
     */
    protected \Monolog\Logger $logger;
    /**
     * @var resource
     */
    private $stream;
    /**
     * @var UidProcessor
     */
    private $uuid;
    private ?StreamHandler $streamHandler = null;
    /** Day (Ymd) of the file the stream points to, only tracked while writing to a daily file */
    private string $streamDay = '';
    /**
     * @var string
     */
    protected string $logLevel;
    private bool $closeStreamOnDestruct = true;

    /**
     * @throws GeneratorException
     * @throws ConfigException
     * @throws \Exception
     */
    public function __construct()
    {
        $args = func_get_args();
        list($logger, $debug, $target, $closeStreamOnDestruct) = $this->setup($args);
        $this->closeStreamOnDestruct = $closeStreamOnDestruct;
        $this->stream = fopen($target, 'ab+');
        $this->streamDay = $closeStreamOnDestruct ? date('Ymd') : '';
        if (false !== $this->stream && is_resource($this->stream)) {
            $this->addPushLogger($logger, $debug);
        } else {
            throw new ConfigException(t('Error creating logger'));
        }
        $this->logLevel = LogHelper::resolveChannelLevel();
    }

    public function __destruct()
    {
        if ($this->closeStreamOnDestruct && is_resource($this->stream)) {
            fclose($this->stream);
        }
    }

    /**
     * @param string $logger
     * @param boolean $debug
     * @throws \Exception
     */
    private function addPushLogger($logger, $debug)
    {
        $this->logger = new \Monolog\Logger(strtoupper($logger));
        $this->logger->pushHandler($this->addDefaultStreamHandler($debug));
        $this->pushSyslogHandler();
        $this->uuid = new UidProcessor();
        $this->logger->pushProcessor($this->uuid);
        $this->logger->pushProcessor(SensitiveDataHelper::record(...));
    }

    /**
     * Optional remote syslog channel (log.syslog.host). A network failure must never break the request,
     * so the handler is wrapped to swallow its own exceptions.
     */
    private function pushSyslogHandler(): void
    {
        $handler = SyslogHandlerFactory::create($this->setLoggerName());
        if (null !== $handler) {
            $this->logger->pushHandler(new WhatFailureGroupHandler([$handler]));
        }
    }

    /**
     * @param array $args
     * @return array
     * @throws exception\GeneratorException
     */
    private function setup(array $args = [])
    {
        $args = $args ?? [];
        $debug = Config::getParam('debug');
        $namespace = self::DEFAULT_NAMESPACE;
        if (0 !== count($args)) {
            $namespace = $args[0][0] ?? 'PSFS';
            $debug = $args[0][1] ?? true;
        }
        [$target, $closeStreamOnDestruct] = $this->resolveLogOutputTarget();
        return [LogHelper::cleanLoggerName($namespace), $debug, $target, $closeStreamOnDestruct];
    }

    /**
     * @return array{0:string,1:bool}
     * @throws GeneratorException
     */
    private function resolveLogOutputTarget(): array
    {
        $output = strtolower(trim((string)LogHelper::setting('log.output', self::OUTPUT_FILE)));
        if ($output === self::OUTPUT_STDOUT) {
            return ['php://stdout', false];
        }
        if ($output === self::OUTPUT_STDERR) {
            return ['php://stderr', false];
        }

        $path = $this->createLoggerPath();
        return [$path . DIRECTORY_SEPARATOR . date('Ymd') . '.log', true];
    }

    /**
     * @return string
     */
    private function setLoggerName(): string
    {
        $logger = Config::getParam('platform.name', self::DEFAULT_NAMESPACE);
        return LogHelper::cleanLoggerName($logger);
    }

    /**
     * @return string
     * @throws exception\GeneratorException
     */
    private function createLoggerPath(): string
    {
        $logger = $this->setLoggerName();
        $path = Config::getParam(
                'default.log.path',
                LOG_DIR
            ) . DIRECTORY_SEPARATOR . $logger . DIRECTORY_SEPARATOR . date('Y') . DIRECTORY_SEPARATOR . date('m');
        GeneratorHelper::createDir($path);
        return $path;
    }

    /**
     * @param string|\Throwable $msg
     * @param \Monolog\Level $type
     * @param array $context
     * @param boolean $force
     * @return bool
     */
    public function addLog($msg, $type = \Monolog\Level::Notice, $context = [], $force = false, ?string $channel = null)
    {
        $threshold = null === $channel ? $this->logLevel : LogHelper::resolveChannelLevel($channel);
        if (!(LogHelper::checkLogLevel($threshold, $type) || $force)) {
            return true;
        }
        if (null !== $channel) {
            $context['channel'] = $channel;
        }
        $this->rotateDailyFile();
        return $this->logger->addRecord(
            $type,
            $msg instanceof \Throwable ? $msg->getMessage() : $msg,
            in_array($channel, [SensitiveFieldAudit::CHANNEL, SecurityProfileAudit::CHANNEL, ApiPolicyAudit::CHANNEL], true)
                ? $context
                : LogHelper::addMinimalContext($context)
        );
    }

    /**
     * @param string $msg
     * @param int $type
     * @param array|null $context
     * @param bool $force
     * @param string|null $channel Optional channel (php, deprecation, cache, curl, security...)
     *                             whose threshold is read from log.level.<channel>
     */
    public static function log($msg, $type = LOG_DEBUG, $context = null, $force = false, ?string $channel = null): void
    {
        if (null === $context) {
            $context = [];
        }
        $level = LogHelper::calculateLogLevel($type);
        if (!$force && !LogHelper::isEnabled($level, $channel)) {
            return;
        }
        if (Config::getParam('profiling.enable') && 'DEBUG' === (string)Config::getParam('log.level', LogHelper::DEFAULT_LEVEL)) {
            Inspector::stats($msg, Inspector::SCOPE_DEBUG);
        }
        if (in_array($level, [\Monolog\Level::Critical, \Monolog\Level::Error, \Monolog\Level::Emergency], true) &&
            strlen((string)Config::getParam('log.slack.hook', '')) > 0) {
            SlackHelper::getInstance()->trace($msg, '', '', $context);
        }
        self::getInstance()->addLog($msg, $level, $context, $force, $channel);
    }

    /**
     * A process that lives for days (Swoole worker, queue worker) keeps writing to the file of the day it started.
     * When the day changes the next record opens the file of the new day. log.rotate.daily=false keeps the file open.
     */
    private function rotateDailyFile(): void
    {
        if ('' === $this->streamDay || null === $this->streamHandler || $this->streamDay === date('Ymd')) {
            return;
        }
        if (CompatHelper::legacyEnabled(
            'log.rotate.daily',
            true,
            'log.rotate.daily=false keeps a long running process writing to the log file of the day it started; this setting will be removed'
        )) {
            return;
        }
        $this->reopenStream();
    }

    private function reopenStream(): void
    {
        try {
            [$target] = $this->resolveLogOutputTarget();
            $stream = fopen($target, 'ab+');
        } catch (\Throwable) {
            return;
        }
        if (false === $stream) {
            return;
        }
        $previous = $this->streamHandler;
        $handler = new StreamHandler($stream, \Monolog\Level::Debug);
        $handler->setFormatter($this->createFormatter());
        $handlers = array_map(static fn($h) => $h === $previous ? $handler : $h, $this->logger->getHandlers());
        $this->logger->setHandlers($handlers);
        $previous->close();
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }
        $this->stream = $stream;
        $this->streamHandler = $handler;
        $this->streamDay = date('Ymd');
    }

    /**
     * @param bool $debug
     * @return StreamHandler
     * @throws \Exception
     */
    private function addDefaultStreamHandler($debug = false): StreamHandler
    {
        // Filtering is done per channel in addLog (log.level / log.level.<channel>), so the handler accepts everything
        $stream = new StreamHandler($this->stream, \Monolog\Level::Debug);
        $stream->setFormatter($this->createFormatter());
        $this->streamHandler = $stream;
        return $stream;
    }

    /**
     * log.format=json emits one JSON object per line (what container log drivers and CloudWatch expect);
     * anything else keeps the human readable line format
     * @return FormatterInterface
     */
    private function createFormatter(): FormatterInterface
    {
        if (self::FORMAT_JSON === strtolower(trim((string)LogHelper::setting('log.format', 'line')))) {
            return new JsonFormatter(JsonFormatter::BATCH_MODE_JSON, true, true);
        }
        // the default date format is "Y-m-d H:i:s"
        $dateFormat = 'Y-m-d H:i:s.u';
        // the default output format is "[%datetime%] %channel%.%level_name%: %message% %context% %extra%\n"
        $output = "[%datetime%] [%channel%:%level_name%]\t%message%\t%context%\t%extra%\n";
        return new LineFormatter($output, $dateFormat);
    }

    /**
     * @return string
     */
    public function getLogUid()
    {
        return $this->uuid->getUid();
    }

    /**
     * @return string
     */
    public static function getUid()
    {
        return self::getInstance()->getLogUid();
    }
}
