<?php

namespace PSFS\base\extension\traits;

use PSFS\base\Logger;
use PSFS\base\types\helpers\CompatHelper;

/**
 * Reads the translation catalogs from disk, decoding each file once per version, and keeps their state.
 */
trait TranslationCatalogTrait
{
    /**
     * @var array
     */
    protected static $translations = [];

    /**
     * @var array
     */
    protected static $translationsKeys = [];

    /**
     * @var string
     */
    protected static $filename = '';

    /** @var array<string,array{0:string,1:array}> */
    private static array $catalogMemo = [];

    /**
     * @return array|mixed
     */
    protected static function extractBaseTranslations($locale = null)
    {
        $locale = $locale ?? self::$locale;
        // Gather always the base translations
        $standardTranslations = [];
        self::$filename = implode(DIRECTORY_SEPARATOR, [LOCALE_DIR, 'custom', $locale . '.json']);
        if (file_exists(self::$filename)) {
            $standardTranslations = self::decodeCatalog(self::$filename);
        }
        return $standardTranslations;
    }

    /**
     * @param string $locale
     * @return void
     */
    protected static function generateTranslationsKeys($locale)
    {
        self::$translationsKeys[$locale] = [];
        foreach (self::$translations[$locale] as $key => $value) {
            $tKey = mb_convert_case($key, MB_CASE_LOWER, "UTF-8");
            self::$translationsKeys[$locale][$tKey] = $key;
        }
    }

    /**
     * i18n.catalog.in_session=true keeps the previous behaviour: the whole catalog is serialized into the session
     * and read back from it. By default catalogs are decoded once per process and file version instead.
     */
    protected static function catalogInSession(): bool
    {
        return CompatHelper::legacyEnabled(
            'i18n.catalog.in_session',
            false,
            'i18n.catalog.in_session=true stores the translation catalog in every session; this setting will be removed'
        );
    }

    /**
     * Catalog files are decoded again only when their mtime or size change. The memo outlives resetRuntimeState(),
     * so Swoole workers do not parse the same JSON on every request.
     */
    protected static function decodeCatalog(string $file): array
    {
        clearstatcache(true, $file);
        $mtime = @filemtime($file);
        $size = @filesize($file);
        $stamp = $mtime . ':' . $size;
        if (isset(self::$catalogMemo[$file]) && self::$catalogMemo[$file][0] === $stamp) {
            return self::$catalogMemo[$file][1];
        }
        $decoded = json_decode((string)file_get_contents($file), true);
        $decoded = is_array($decoded) ? $decoded : [];
        if (false !== $mtime && time() - $mtime >= 2) {
            if (count(self::$catalogMemo) >= self::catalogMemoMaxFiles()) {
                array_shift(self::$catalogMemo);
            }
            self::$catalogMemo[$file] = [$stamp, $decoded];
        }
        return $decoded;
    }

    protected static function setCustomCatalogFilename(string $locale, ?string $customKey): void
    {
        if (null !== $customKey) {
            Logger::log('[' . self::class . '] Custom key detected: ' . $customKey, LOG_INFO);
            self::$filename = implode(DIRECTORY_SEPARATOR, [LOCALE_DIR, 'custom', $customKey, $locale . '.json']);
            return;
        }
        self::$filename = implode(DIRECTORY_SEPARATOR, [LOCALE_DIR, 'custom', $locale . '.json']);
    }

    private static function catalogMemoMaxFiles(): int
    {
        return 16;
    }
}
