<?php

namespace PSFS\base\types\helpers;

use Monolog\Level;
use PSFS\base\config\Config;
use PSFS\base\Logger;
use WeakMap;

final class SecurityProfileAudit
{
    public const CHANNEL = 'security.profile';

    /** @var WeakMap<Config, list<string>>|null Only fixed finding identifiers, never request or configuration data. */
    private static ?WeakMap $reported = null;

    /** Called with an initialized configuration, never from a getter or a logger processor. */
    public static function review(Config $config): void
    {
        if (SecurityProfile::current() === SecurityProfile::Legacy) {
            if (self::$reported !== null) {
                unset(self::$reported[$config]);
            }
            return;
        }

        try {
            self::$reported ??= new WeakMap();
            $findings = self::findings($config);
            $new = array_values(array_diff($findings, self::$reported[$config] ?? []));
            // Mark before logging to prevent re-entry. Resolved findings may be reported again later.
            self::$reported[$config] = $findings;
            if ($new !== []) {
                Logger::getInstance()->addLog(
                    'Review production settings (report only)',
                    Level::Warning,
                    ['checks' => $new],
                    false,
                    self::CHANNEL
                );
            }
        } catch (\Throwable) {
            // A failed diagnostic must never fail bootstrap, a request or a successful save.
        }
    }

    /**
     * @return string[]
     * @phpstan-return list<string>
     */
    private static function findings(Config $config): array
    {
        // Mirror the consumers' PHP casts and null defaults. Only compatibility switches use environment overrides.
        $debug = $config->get('debug');
        $profiling = (bool)$config->get('profiling.enable');
        $public = SecurityProfile::allowsPublicDiagnostics();
        $checks = [
            'public_debug_headers' => $public && (($debug ?? true) || $profiling),
            'api_error_details' => $public && (bool)$debug,
            'public_profiling' => $public && $profiling,
            'php_display_errors' => in_array(strtolower((string)ini_get('display_errors')), ['1', 'on', 'yes', 'true', 'stdout'], true),
            'api_unconfigured_access' => CompatHelper::flag('api.auth.allow_unconfigured'),
            'api_query_credentials' => (bool)$config->get('api.query_token.compat'),
            'api_unbounded_lists' => CompatHelper::flag('api.limit.unbounded'),
            'login_throttle_disabled' => !CompatHelper::flag('auth.throttle.enabled', true),
            'tls_peer_verification' => !(bool)($config->get('curl.sslVerifyPeer') ?? true),
            'tls_host_verification' => (int)($config->get('curl.sslVerifyHost') ?? 2) !== 2,
        ];
        $cors = ProductionCors::findings($config, self::cors($config->get('cors.enabled')));
        return array_merge(array_keys(array_filter($checks)), $cors, ProductionHeaders::findings($config));
    }

    /**
     * @return string[]
     * @phpstan-return list<string>
     */
    private static function cors(mixed $origins): array
    {
        // RequestHelper treats arrays as literal origins and only the exact string '*' as the global wildcard.
        if (!is_string($origins)) {
            return [];
        }
        if ($origins === '*') {
            return CompatHelper::flag('cors.wildcard.credentials')
                ? ['cors_any_origin', 'cors_any_origin_credentials']
                : ['cors_any_origin'];
        }
        $origins = trim($origins);
        if (str_starts_with($origins, '/') && str_ends_with($origins, '/')) {
            return ['cors_review_regex'];
        }
        return str_contains($origins, '*') ? ['cors_review_pattern'] : [];
    }
}
