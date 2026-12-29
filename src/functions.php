<?php

use PSFS\base\types\helpers\SecurityProfile;
use PSFS\base\extension\CustomTranslateExtension;
use PSFS\base\types\helpers\SensitiveDataHelper;
use Symfony\Component\Finder\Finder;

// Load PRE development helper function in memory
if (!function_exists('pre')) {
    /**
     * @param mixed $var
     * @param boolean $die
     * @return void
     */
    function pre(mixed $var, bool $die = false): void
    {
        if (!SecurityProfile::allowsDebugOutput()) {
            if ($die) {
                die;
            }
            return;
        }
        $html = '<pre style="padding:10px;margin:0;display:block;background: #EEE; box-shadow: inset 0 0 3px 3px #DDD; color: #666; text-shadow: 1px 1px 1px #CCC;border-radius: 5px;">';
        $html .= is_null($var) ? '<b>NULL</b>' : htmlspecialchars((string)print_r(SensitiveDataHelper::redact($var), true), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html .= '</pre>';
        echo $html;
        if ($die) {
            die;
        }
    }
}

if (!defined('PSFS_MODULES_AUTOLOADED') && file_exists(CORE_DIR)) {
    $loaded_files = [];
    // Modules autoload
    $finder = new Finder();
    $finder->files()->in(CORE_DIR)->name('autoload.php');
    /* @var $file SplFileInfo */
    foreach ($finder as $file) {
        $path = $file->getRealPath();
        if (!in_array($path, $loaded_files, true) && file_exists($path)) {
            $loaded_files[] = $path;
            require_once($path);
        }
    }
}

if (!function_exists('t')) {
    function t($message, $key = null, $reload = false)
    {
        return CustomTranslateExtension::_($message, $key, $reload);
    }
}
