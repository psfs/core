<?php

namespace PSFS\base\extension;

use PSFS\base\types\helpers\I18nHelper;
use PSFS\base\extension\traits\TranslationCatalogTrait;
use PSFS\base\extension\traits\TranslationLoadTrait;
use PSFS\base\types\traits\SingletonTrait;
use Twig\Extension\AbstractExtension;
use Twig\TokenParser\BlockTokenParser;
use Twig\TwigFilter;

/**
 * @package PSFS\base\extension
 */
class CustomTranslateExtension extends AbstractExtension
{
    use SingletonTrait;
    use TranslationCatalogTrait;
    use TranslationLoadTrait;

    const CUSTOM_LOCALE_SESSION_KEY = '__PSFS_CUSTOM_LOCALE_KEY__';
    const LOCALE_CACHED_VERSION = '__PSFS_LOCALE_VERSION__';
    const LOCALE_CACHED_TAG = '__PSFS_TRANSLATIONS__';

    protected static function localeCachedVersionKey(): string
    {
        return self::LOCALE_CACHED_VERSION;
    }

    protected static function localeCachedTagKey(): string
    {
        return self::LOCALE_CACHED_TAG;
    }

    protected static function customLocaleSessionKey(): string
    {
        return self::CUSTOM_LOCALE_SESSION_KEY;
    }

    public static function resetRuntimeState(): void
    {
        self::dropInstance();
        self::$translations = [];
        self::$translationsKeys = [];
        self::$locale = 'en_US';
        self::$filename = '';
        self::$generate = false;
    }

    public function getTokenParsers()
    {
        return [new BlockTokenParser()];
    }

    public function getFilters()
    {
        return array(
            new TwigFilter('trans', self::_(...)),
        );
    }

    public function getName()
    {
        return 'PSFSi18n';
    }

    /**
     * @param $message
     * @param string $customKey
     * @param bool $forceReload
     * @return mixed|string
     */
    public static function _($message, $customKey = null, $forceReload = false)
    {
        if (0 === count(self::$translations) || $forceReload) {
            self::translationsCheckLoad($customKey, $forceReload);
        }
        // Set default translation to catch missing strings
        $catalog = array_key_exists(self::$locale, self::$translations) ? self::$translations[self::$locale] : [];
        $catalogKeys = array_key_exists(
            self::$locale,
            self::$translationsKeys
        ) ? self::$translationsKeys[self::$locale] : [];
        $translation = I18nHelper::translateWithProviders(
            $message,
            self::$locale,
            $catalog,
            $catalogKeys
        );
        if (self::$generate) {
            self::generate($message, $translation);
        }
        return $translation;
    }

    /**
     * @param string $message
     * @param string $translation
     */
    protected static function generate($message, $translation)
    {
        if (!array_key_exists(self::$locale, self::$translations)) {
            self::$translations[self::$locale] = [];
            self::$translationsKeys[self::$locale] = [];
        }
        if (!array_key_exists($message, self::$translations[self::$locale])) {
            self::$translations[self::$locale][$message] = $translation;
            self::$translationsKeys[self::$locale][mb_convert_case($message, MB_CASE_LOWER, "UTF-8")] = $message;
        }
        if (!self::shouldPersistGeneratedTranslation()) {
            return;
        }
        file_put_contents(
            self::$filename,
            json_encode(self::$translations[self::$locale], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
        );
    }

    private static function shouldPersistGeneratedTranslation(): bool
    {
        if (!defined('PSFS_UNIT_TESTING_EXECUTION') || true !== PSFS_UNIT_TESTING_EXECUTION) {
            return true;
        }
        $baseCatalogDir = LOCALE_DIR . DIRECTORY_SEPARATOR . 'custom';
        $filenameDir = dirname(self::$filename);
        $baseRealPath = realpath($baseCatalogDir);
        $filenameDirRealPath = realpath($filenameDir);
        if (false === $baseRealPath || false === $filenameDirRealPath) {
            return true;
        }
        return $filenameDirRealPath !== $baseRealPath;
    }
}
