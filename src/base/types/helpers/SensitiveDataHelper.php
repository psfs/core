<?php

namespace PSFS\base\types\helpers;

use Monolog\LogRecord;

/** Only for diagnostic copies. Never pass the result to persistence or business serialization. */
class SensitiveDataHelper
{
    private const MASK = '***';
    private const MAX_DEPTH = 12;
    private const MAX_ITEMS = 2048;

    /** Fixed labels are also the only field identifiers emitted by the optional audit. */
    public static function classify(string $key): ?string
    {
        $key = strtolower(rawurldecode($key));
        $compact = str_replace(['-', '.', '_', ' '], '', $key);
        return match (true) {
            str_contains($compact, 'password'), str_contains($compact, 'passwd'), str_contains($compact, 'passphrase'),
            preg_match('/(?:^|[.\-_\[])(?:pass|pwd|pin|otp|userpwd)(?:$|[.\-_\]])/', $key) === 1 => 'credential',
            str_contains($compact, 'cookie'), str_contains($compact, 'sessionid'),
            str_contains($compact, 'phpsessid'), $compact === 'session' => 'state',
            str_contains($compact, 'token'), str_contains($compact, 'authorization'),
            str_contains($compact, 'bearer'), str_contains($compact, 'jwt'),
            str_contains($compact, 'csrf'), in_array($compact, ['auth', 'xauth', 'phpauthpw', 'httpauth', 'xpsfssec'], true) => 'authentication',
            str_contains($compact, 'secret'), str_contains($compact, 'apikey'),
            str_contains($compact, 'privatekey'), str_contains($compact, 'accesskey'),
            str_contains($compact, 'signature'), str_contains($compact, 'slackhook'),
            str_contains($compact, 'webhook'), str_contains($compact, 'hash'),
            str_contains($compact, 'credentials'), str_contains($compact, 'signingkey'), $compact === 'key' => 'key_material',
            default => null,
        };
    }

    public static function redact(mixed $data): mixed
    {
        $remaining = self::MAX_ITEMS;
        return self::copy($data, 0, $remaining);
    }

    private static function copy(mixed $data, int $depth, int &$remaining): mixed
    {
        if ($depth >= self::MAX_DEPTH || --$remaining < 0) {
            return self::MASK;
        }
        if (is_string($data)) {
            return self::text($data);
        }
        if ($data instanceof \Throwable) {
            // Never stringify the exception: traces can contain unlabelled arguments.
            return ['class' => $data::class, 'message' => self::text($data->getMessage()), 'code' => self::redact($data->getCode())];
        }
        if (is_object($data)) {
            // Do not invoke application serialization, getters or __toString().
            $data = get_object_vars($data);
        }
        if (!is_array($data)) {
            return $data;
        }
        $result = [];
        // Header and form rows may store a field's label separately from its contents.
        $label = $data['name'] ?? $data['key'] ?? $data['label'] ?? null;
        $sensitiveRow = is_string($label) && self::classify($label) !== null;
        // The extra configuration form uses parallel label[] and value[] arrays.
        if (is_array($label) && isset($data['value'])) {
            $sensitiveRow = true;
        }
        foreach ($data as $key => $value) {
            if ($remaining <= 0) {
                $result['...'] = self::MASK;
                break;
            }
            if (is_string($key) && (self::classify($key) !== null || ($sensitiveRow && $key === 'value'))) {
                --$remaining;
                $result[self::text($key)] = self::MASK;
                continue;
            }
            $result[is_string($key) ? self::text($key) : $key] = self::copy($value, $depth + 1, $remaining);
        }
        return $result;
    }

    public static function text(string $text): string
    {
        if (strlen($text) > 65536) {
            return self::MASK;
        }
        if (strpbrk($text, ":= \t./") === false) {
            return $text;
        }
        $text = preg_replace([
            '~\b((?:set-)?cookie|(?:proxy-)?authorization)\h*:\h*[^\r\n]*~i',
            '~\b(Bearer|Basic)\h+(?!auth\b)[a-z0-9._+/=-]+~i',
            '~(://)[^/\s?#@]+@~',
            '~([?&](?:code|sig|auth|key|state)=)[^&\s#"\']+~i',
            '~((?:https?://hooks\.slack(?:-gov)?\.com)?/services/)[^/\s]+/[^/\s]+/[^\s"\']+~i',
            '~\b(?:eyJ[\w-]+\.[\w-]+\.[\w-]+|tk1\.[^\s",;]+|v2:[a-z0-9+/=_-]+)~i',
        ], ['$1: ***', '$1 ***', '$1***@', '$1***', '$1***', self::MASK], $text);
        if ($text === null) {
            return self::MASK;
        }
        return self::assignments($text);
    }

    private static function assignments(string $text): string
    {
        // Scan labels independently, so a prefix such as "url: https://..." cannot swallow a query field.
        $label = <<<'REGEX'
~(?<![\w.%+-])["']?([\w.%+\[\]-]++)["']?\h*(?:=>|[:=])\h*~
REGEX;
        $value = <<<'REGEX'
~\G(?:"(?:\\.|[^"\\]++)*"|'(?:\\.|[^'\\]++)*'|[^\s,;&"'<>]+)~
REGEX;
        $offset = $start = 0;
        $result = '';
        while (($found = preg_match($label, $text, $match, PREG_OFFSET_CAPTURE, $offset)) === 1) {
            $offset = $match[0][1] + strlen($match[0][0]);
            if (self::classify($match[1][0]) === null) {
                continue;
            }
            $result .= substr($text, $start, $offset - $start) . self::MASK;
            // Do not guess where a compound or malformed secret ends.
            if (in_array($text[$offset] ?? '', ['[', '{'], true) || preg_match($value, $text, $part, 0, $offset) !== 1) {
                return $result;
            }
            $offset += strlen($part[0]);
            $start = $offset;
        }
        return $found === false ? self::MASK : $result . substr($text, $start);
    }

    /** Format only frame metadata, regardless of zend.exception_ignore_args. */
    public static function trace(\Throwable $error): string
    {
        $frames = [];
        foreach ($error->getTrace() as $i => $frame) {
            $frames[] = sprintf('#%d %s(%d): %s%s%s()', $i, $frame['file'] ?? '[internal]',
                $frame['line'] ?? 0, $frame['class'] ?? '', $frame['type'] ?? '', $frame['function'] ?? '');
        }
        return self::text(implode("\n", $frames));
    }

    public static function record(LogRecord $record): LogRecord
    {
        return $record->with(
            channel: self::text($record->channel),
            message: self::text($record->message),
            context: self::redact($record->context),
            extra: self::redact($record->extra),
        );
    }
}
