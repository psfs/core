<?php

namespace PSFS\base\types\traits\Helper;

use PSFS\base\config\Config;
use PSFS\base\Logger;
use PSFS\base\types\helpers\CompatHelper;
use PSFS\base\types\helpers\i18n\CustomTranslationProvider;

trait I18nProviderTrait
{
    private const MISSING_DEFAULT_MAX = 1000;

    private static array $missingTranslations = [];
    /** @var array<string,array<string,true>> */
    private static array $missingTranslationIndex = [];
    private static int $missingTranslationCount = 0;

    /**
     * @param string $message
     * @param string $locale
     * @param array $catalog
     * @param array $catalogLowerMap
     * @return string
     */
    public static function translateWithProviders(
        string $message,
        string $locale,
        array $catalog = [],
        array $catalogLowerMap = []
    ): string {
        $context = [
            'catalog' => $catalog,
            'catalog_lowercase_map' => $catalogLowerMap,
        ];

        // Keep wrapper compatibility: merged catalog (base + custom override) is always the source of truth.
        $customProvider = new CustomTranslationProvider();
        $customTranslation = $customProvider->translate($message, $locale, $context);
        if (null !== $customTranslation) {
            return $customTranslation;
        }
        self::reportMissingTranslation($locale, $message);
        return $message;
    }

    public static function getMissingTranslationsReport(): array
    {
        return self::$missingTranslations;
    }

    public static function clearMissingTranslationsReport(): void
    {
        self::$missingTranslations = [];
        self::$missingTranslationIndex = [];
        self::$missingTranslationCount = 0;
    }

    /**
     * Records every missing message once. The report file is only rewritten when a new message is added, and
     * i18n.missing.max_entries (default 1000 per process, 0 = unlimited) bounds the memory it can take.
     */
    private static function reportMissingTranslation(string $locale, string $message): void
    {
        if (isset(self::$missingTranslationIndex[$locale][$message])) {
            return;
        }
        $max = CompatHelper::int('i18n.missing.max_entries', self::MISSING_DEFAULT_MAX);
        if ($max > 0 && self::$missingTranslationCount >= $max) {
            return;
        }
        self::$missingTranslationIndex[$locale][$message] = true;
        self::$missingTranslations[$locale][] = $message;
        self::$missingTranslationCount++;
        self::storeMissingTranslationsReport();
    }

    private static function storeMissingTranslationsReport(): void
    {
        $reportPath = Config::getParam(
            'i18n.missing.report.path',
            CACHE_DIR . DIRECTORY_SEPARATOR . 'i18n_missing.json'
        );
        if (@file_put_contents(
                $reportPath,
                json_encode(self::$missingTranslations, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
            ) === false) {
            Logger::log(
                '[I18nProviderTrait::reportMissingTranslation] Unable to save the file: ' . $reportPath,
                LOG_WARNING
            );
        }
    }
}
