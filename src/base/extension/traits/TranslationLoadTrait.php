<?php

namespace PSFS\base\extension\traits;

use PSFS\base\config\Config;
use PSFS\base\Logger;
use PSFS\base\Security;
use PSFS\base\types\helpers\I18nHelper;
use PSFS\base\types\helpers\Inspector;

/**
 * Loads the translations of the current locale from the session or from the catalogs.
 */
trait TranslationLoadTrait
{
    /**
     * @var string
     */
    protected static $locale = 'en_US';

    /**
     * @var bool
     */
    protected static $generate = false;

    /** Contract: the state is declared by TranslationCatalogTrait. */
    protected static $translations = [];

    /** @var string */
    protected static $filename = '';

    abstract public static function dropInstance();

    abstract protected static function catalogInSession(): bool;

    abstract protected static function localeCachedVersionKey(): string;

    abstract protected static function localeCachedTagKey(): string;

    abstract protected static function customLocaleSessionKey(): string;

    abstract protected static function generateTranslationsKeys($locale);

    abstract protected static function extractBaseTranslations($locale = null);

    abstract protected static function setCustomCatalogFilename(string $locale, ?string $customKey): void;

    abstract protected static function decodeCatalog(string $file): array;

    /**
     * @param string $customKey
     * @param bool $forceReload
     * @param bool $useBase
     */
    protected static function translationsCheckLoad($customKey = null, $forceReload = false, $useBase = false)
    {
        Inspector::stats('[translationsCheckLoad] Start checking translations load', Inspector::SCOPE_DEBUG);
        $session = Security::getInstance();
        $sessionLocale = $session->getSessionKey(I18nHelper::PSFS_SESSION_LOCALE_KEY) ?? $session->getSessionKey(
            I18nHelper::PSFS_SESSION_LANGUAGE_KEY
        );
        self::$locale = self::resolveLocale($sessionLocale, $forceReload);
        $locale = self::$locale;
        $version = $session->getSessionKey(static::localeCachedVersionKey());
        $configVersion = self::$locale . '_' . Config::getParam('cache.var', 'v1');
        if ($forceReload) {
            self::forceTranslationsReload($locale);
            $version = null;
        }
        $locale = self::hydrateLocaleAliasIfNeeded($locale);
        if (!self::hasTranslationsLoaded($locale)) {
            Inspector::stats('[translationsCheckLoad] Extracting translations', Inspector::SCOPE_DEBUG);
            self::$generate = (bool)Config::getParam('i18n.autogenerate', false);
            if (null !== $version && $version === $configVersion && self::catalogInSession()) {
                Inspector::stats('[translationsCheckLoad] Translations loaded from session', Inspector::SCOPE_DEBUG);
                self::$translations = $session->getSessionKey(static::localeCachedTagKey()) ?: [];
            } else {
                $effectiveCustomKey = self::resolveCustomKey($customKey, $session, $useBase);
                $loaded = self::loadTranslationsFromCatalog($locale, $effectiveCustomKey, $session, $configVersion);
                if (!$loaded && null !== $effectiveCustomKey) {
                    self::translationsCheckLoad(null, $forceReload, true);
                }
            }
        }
        Inspector::stats('[translationsCheckLoad] Translations loaded', Inspector::SCOPE_DEBUG);
    }

    protected static function resolveLocale(?string $sessionLocale, bool $forceReload): string
    {
        if ($forceReload && !empty($sessionLocale)) {
            return (string)$sessionLocale;
        }
        return I18nHelper::extractLocale($sessionLocale);
    }

    protected static function forceTranslationsReload(string $locale): void
    {
        Inspector::stats('[translationsCheckLoad] Force translations reload', Inspector::SCOPE_DEBUG);
        self::dropInstance();
        self::$translations[$locale] = [];
    }

    protected static function hasTranslationsLoaded(string $locale): bool
    {
        return array_key_exists($locale, self::$translations) && !empty(self::$translations[$locale]);
    }

    protected static function hydrateLocaleAliasIfNeeded(string $locale): string
    {
        if (self::hasTranslationsLoaded($locale) || strlen($locale) !== 2) {
            return $locale;
        }
        $expandedLocale = $locale . '_' . strtoupper($locale);
        if (array_key_exists($expandedLocale, self::$translations)) {
            self::$translations[self::$locale] = self::$translations[$expandedLocale];
            self::generateTranslationsKeys(self::$locale);
        }
        return $expandedLocale;
    }

    protected static function resolveCustomKey(?string $customKey, Security $session, bool $useBase): ?string
    {
        if ($useBase) {
            return $customKey;
        }
        return $customKey ?: $session->getSessionKey(static::customLocaleSessionKey());
    }

    protected static function loadTranslationsFromCatalog(
        string $locale,
        ?string $customKey,
        Security $session,
        string $configVersion
    ): bool {
        $standardTranslations = self::extractBaseTranslations();
        self::setCustomCatalogFilename($locale, $customKey);
        if (null === $customKey && !empty($standardTranslations)) {
            self::$translations[$locale] = $standardTranslations;
            self::generateTranslationsKeys($locale);
        }
        if (!file_exists(self::$filename)) {
            return false;
        }
        $customTranslations = self::decodeCatalog(self::$filename);
        if (!is_array($customTranslations)) {
            $customTranslations = [];
        }
        Logger::log('[' . self::class . '] Custom locale detected: ' . $customKey . ' [' . $locale . ']', LOG_INFO);
        self::$translations[$locale] = array_merge($standardTranslations, $customTranslations);
        self::generateTranslationsKeys($locale);
        if (self::catalogInSession()) {
            $session->setSessionKey(static::localeCachedTagKey(), self::$translations);
            $session->setSessionKey(static::localeCachedVersionKey(), $configVersion);
        }
        return true;
    }
}
