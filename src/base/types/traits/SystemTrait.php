<?php

namespace PSFS\base\types\traits;

use PSFS\base\config\Config;
use PSFS\base\runtime\RuntimeMode;
use PSFS\base\types\helpers\CompatHelper;
use PSFS\base\Logger;
use PSFS\base\types\helpers\Inspector;
use PSFS\base\types\helpers\LogHelper;
use PSFS\base\types\helpers\ServerHelper;
use PSFS\base\types\helpers\SlackHelper;

/**
 * @package PSFS\base\types\traits
 */
trait SystemTrait
{
    use BoostrapTrait;
    private static bool $shutdownHandlerBound = false;
    /** Long running servers: the last Dispatcher, weakly held so the first one is not retained for the whole worker life */
    private static ?\WeakReference $shutdownTarget = null;

    /**
     * @var integer
     */
    protected $ts;
    /**
     * @var integer
     */
    protected $mem;

    /**
     *
     * @param $unit string
     *
     * @return int
     */
    public function getMem($unit = "Bytes")
    {
        // Keep same mode as bootstrap baseline (PSFS_START_MEM uses memory_get_usage(true)).
        $use = memory_get_usage(true) - $this->mem;
        switch ($unit) {
            case "KBytes":
                $use /= 1024;
                break;
            case "MBytes":
                $use /= (1024 * 1024);
                break;
            case "Bytes":
            default:
        }

        return $use;
    }

    /**
     * @return double
     */
    public function getTs()
    {
        return microtime(true) - $this->ts;
    }


    protected function bindWarningAsExceptions()
    {
	    Inspector::stats('[SystemTrait] Added handlers for errors', Inspector::SCOPE_DEBUG);

	    if (Config::getParam('debug')) {
		    ini_set('display_errors', 1);
	    }

	    // Warning & Notice handler. A long-running worker (Swoole) builds the Dispatcher again for every request:
	    // the handler is a static method, so it retains no request, and it is not stacked when it is already set
	    $previous = set_error_handler([self::class, 'handleError'], E_ALL);
	    if ([self::class, 'handleError'] === $previous) {
		    restore_error_handler();
	    }

	    $retain = !RuntimeMode::isLongRunningServer() || CompatHelper::legacyEnabled(
		    'runtime.shutdown.retain_dispatcher',
		    false,
		    'runtime.shutdown.retain_dispatcher=true keeps the first Dispatcher of a long running worker alive until it exits; this setting will be removed'
	    );
	    if (!$retain) {
		    self::$shutdownTarget = \WeakReference::create($this);
	    }
	    if (!self::$shutdownHandlerBound) {
		    self::$shutdownHandlerBound = true;
		    register_shutdown_function($retain ? [$this, 'handleShutdown'] : [self::class, 'handleWorkerShutdown']);
	    }
    }

	/**
	 * Shutdown of a long running worker: it reports the last error and, while the last Dispatcher is still alive,
	 * the slow endpoint check. It holds no Dispatcher itself.
	 */
	public static function handleWorkerShutdown(): void
	{
		$target = self::$shutdownTarget?->get();
		if (null !== $target) {
			$target->handleShutdown();
			return;
		}
		self::reportLastError();
	}

	/**
	 * Error handler for warnings, notices and deprecations: they are logged in their channel and never shown
	 */
	public static function handleError(int $errno, string $errstr, string $errfile = '', int $errline = 0): bool
	{
		if (!(error_reporting() & $errno)) {
			return true;
		}

		LogHelper::reportPhpError($errno, $errstr, $errfile, $errline);

		return true;
	}

	public function handleShutdown(): void
	{
		self::reportLastError();

		// Notify about slow service endpoints
		if ($this->getTs() > 10 && null !== Config::getParam('log.slack.hook')) {
			SlackHelper::getInstance()->trace('Slow service endpoint', '', '', [
				'time' => round($this->getTs(), 3) . ' secs',
				'memory' => round($this->getMem('MBytes'), 3) . ' Mb',
			]);
		}
	}

	private static function reportLastError(): void
	{
		$error = error_get_last();

		// Normalize errors while preserving the original fallback order
		if ($error === null && json_last_error() !== JSON_ERROR_NONE) {
			$error = [
				'type' => E_WARNING,
				'file' => '',
				'line' => 0,
				'message' => json_last_error_msg()
			];
		}

		if ($error === null && preg_last_error() !== PREG_NO_ERROR) {
			$error = [
				'type' => E_WARNING,
				'file' => '',
				'line' => 0,
				'message' => preg_last_error_msg()
			];
		}

		if ($error === null) {
			$dateErrors = \DateTime::getLastErrors();

			if ($dateErrors !== false &&
				($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0)) {
				$error = [
					'type' => E_WARNING,
					'file' => '',
					'line' => 0,
					'message' => 'DateTime errors detected'
				];
			}
		}

		// Log errors respecting the configured error_reporting level
		if ($error !== null && (error_reporting() & $error['type'])) {
			$errno = $error['type'];
			$errfile = $error['file'];
			$errline = $error['line'];
			$errstr = $error['message'];

			$level = LogHelper::reportPhpError($errno, (string)$errstr, (string)$errfile, (int)$errline);

			// Slack only for real failures, not for PHP warnings, notices or deprecations
			if (null !== Config::getParam('log.slack.hook') && \Monolog\Level::Critical === $level) {
				SlackHelper::getInstance()->trace(
					$errstr,
					$errfile,
					$errline,
					$error
				);
			}
		}
	}


    protected function initiateStats(): void
    {
        Inspector::stats('[SystemTrait] Initializing stats (mem + ts)');
        if (ServerHelper::hasServerValue('REQUEST_TIME_FLOAT')) {
            $this->ts = (float)ServerHelper::getServerValue('REQUEST_TIME_FLOAT');
        } else {
            $this->ts = PSFS_START_TS;
        }
        $this->mem = PSFS_START_MEM;
    }
}
