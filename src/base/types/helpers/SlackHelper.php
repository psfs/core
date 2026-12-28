<?php

namespace PSFS\base\types\helpers;

use PSFS\base\config\Config;
use PSFS\base\Request;
use PSFS\base\Service;

/**
 * @package PSFS\base\types\helpers
 */
class SlackHelper extends Service
{
    /**
     * @var string
     */
    private static $hookUrl;

    public function __construct()
    {
        self::$hookUrl = Config::getParam('log.slack.hook');
        parent::__construct();
    }

    public function trace($message, $file, $line, $info = []): void
    {
        $this->setUrl(self::$hookUrl);
        $this->setIsJson();
        $this->setType(Request::VERB_POST);
        $request = Request::getInstance();
        $this->setParams([
            'text' => 'PSFS Error notifier',
            'attachments' => [
                [
                    "author_name" => SensitiveDataHelper::text((string)$request->getRootUrl(true)),
                    "text" => SensitiveDataHelper::text($file . ($line !== '' ? ' [' . $line . ']' : '')),
                    "color" => Config::getParam('debug', true) ? 'warning' : "danger",
                    "title" => SensitiveDataHelper::text($message instanceof \Throwable ? $message->getMessage() : (string)$message),
                    'fallback' => 'PSFS Error notifier',
                    "fields" => [
                        [
                            "title" => "Url",
                            "value" => SensitiveDataHelper::text((string)$request->getRequestUri()),
                            "short" => false
                        ],
                        [
                            "title" => "Method",
                            "value" => SensitiveDataHelper::text((string)$request->getMethod()),
                            "short" => false
                        ],
                        [
                            "title" => "Payload",
                            "value" => json_encode(
                                SensitiveDataHelper::redact($request->getData()),
                                JSON_UNESCAPED_UNICODE
                            ),
                            "short" => false
                        ],
                        [
                            "title" => "ExtraInfo",
                            "value" => json_encode(
                                SensitiveDataHelper::redact($info),
                                JSON_UNESCAPED_UNICODE
                            ),
                            "short" => false
                        ]
                    ],
                    "ts" => time(),
                ]
            ]
        ]);
        $this->callSrv();
    }
}
