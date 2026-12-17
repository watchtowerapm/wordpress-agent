<?php

namespace Watchtower\WordPress;

/**
 * Removes personal data and secrets before anything is stored. Every function here fails closed:
 * when a pattern can't be applied (bad UTF-8, a PCRE limit), it returns a placeholder instead of
 * the original text.
 */
final class Redactor
{
    public const UNREADABLE = '[unreadable]';

    /** SQL longer than this is cut before it is cleaned. */
    public const SQL_MAX = 100000;

    /** Headers whose values are kept; every other header is listed with its value hidden. */
    private const SAFE_HEADERS = [
        'accept', 'accept-encoding', 'accept-language', 'cache-control', 'content-length', 'content-type',
        'host', 'origin', 'pragma', 'referer', 'sec-fetch-dest', 'sec-fetch-mode', 'sec-fetch-site',
        'user-agent', 'x-requested-with', 'x-forwarded-proto',
    ];

    /**
     * SQL with every literal value replaced: strings, numbers and comments, in one pass so a
     * comment marker inside a string is never taken for a comment. A string cut short (by the
     * length cap, or broken SQL) is swallowed to the end.
     */
    public static function sql(string $sql): string
    {
        if (strlen($sql) > self::SQL_MAX) {
            $sql = substr($sql, 0, self::SQL_MAX);
        }

        $sql = preg_replace_callback(
            '~\'(?:[^\'\\\\]++|\\\\(?:.|\z)|\'\')*+(?:\'|\z)'
            . '|"(?:[^"\\\\]++|\\\\(?:.|\z)|"")*+(?:"|\z)'
            . '|/\*.*?(?:\*/|\z)'
            . '|(?:--(?=\s|\z)|\#)[^\n]*+~s',
            static function (array $m): string {
                $c = $m[0][0];

                return ($c === "'" || $c === '"') ? '?' : ' ';
            },
            $sql
        );

        if (! is_string($sql)) {
            return self::UNREADABLE;
        }

        $sql = preg_replace(
            [
                '/\b(?:0x[0-9a-f]+|\d+(?:\.\d+)?(?:e[+-]?\d+)?)\b/i',
                '/\(\s*\?(?:\s*,\s*\?)++\s*\)/',
                '/\s+/',
                '/\(\.\.\.\?\)(?:\s*,\s*\(\.\.\.\?\))++/',
            ],
            ['?', '(...?)', ' ', '(...?), …'],
            $sql
        );

        return is_string($sql) ? trim($sql) : self::UNREADABLE;
    }

    /**
     * Free text (messages, subjects, paths): emails, phone and card numbers and things that look
     * like secrets are masked. Persian and Arabic digits count as digits.
     */
    public static function text(string $text, int $max = 65535): string
    {
        if ($text === '') {
            return '';
        }

        if (strlen($text) > $max) {
            $text = substr($text, 0, $max);
        }

        if (function_exists('mb_scrub')) {
            $text = mb_scrub($text, 'UTF-8');
        }

        $text = preg_replace(
            [
                '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/u',
                '/\b\d{6,}:[A-Za-z0-9_\-]{20,}/u',
                '/(?<![A-Za-z0-9_])(?=[A-Za-z0-9_\-]*\d)(?=[A-Za-z0-9_\-]*[A-Za-z])[A-Za-z0-9_\-]{32,}/u',
                '/(?<![0-9۰-۹٠-٩])\+?[0-9۰-۹٠-٩](?:[\s\-]?[0-9۰-۹٠-٩]){9,}(?![0-9۰-۹٠-٩])/u',
            ],
            ['[email]', '[secret]', '[secret]', '[number]'],
            $text
        );

        return is_string($text) ? $text : self::UNREADABLE;
    }

    /**
     * A URL without credentials, fragment or query values: `?a=1&b=2` becomes `?a=?&b=?`. The
     * path goes through text(), so tokens and numbers in it are masked too.
     */
    public static function url(string $url): string
    {
        $parts = parse_url($url);

        if (! is_array($parts)) {
            return self::UNREADABLE;
        }

        $out = '';

        if (isset($parts['host'])) {
            $out = (isset($parts['scheme']) ? $parts['scheme'] . '://' : '//') . $parts['host'];
            $out .= isset($parts['port']) ? ':' . $parts['port'] : '';
        }

        $out .= self::text($parts['path'] ?? '', 2000);

        if (isset($parts['query']) && $parts['query'] !== '') {
            $out .= '?' . self::queryNames($parts['query']);
        }

        return $out;
    }

    /** `a=1&b[]=2&c` → `a=?&b[]=?&c`. */
    public static function queryNames(string $query): string
    {
        $names = [];

        foreach (explode('&', $query) as $pair) {
            if ($pair === '') {
                continue;
            }

            $name = explode('=', $pair, 2)[0];
            $name = self::text(rawurldecode($name), 100);
            $names[] = strpos($pair, '=') === false ? $name : $name . '=?';

            if (count($names) >= 30) {
                $names[] = '…';
                break;
            }
        }

        return implode('&', $names);
    }

    /**
     * Request headers as JSON-ready pairs: known-safe headers keep their value (the referer is
     * cleaned like any URL), every other header is listed with its value hidden.
     *
     * @param array<string, string> $headers lowercase name => value
     * @return array<string, string>
     */
    public static function headers(array $headers): array
    {
        $out = [];

        foreach ($headers as $name => $value) {
            $name = strtolower((string) $name);

            if ($name === 'referer' || $name === 'origin') {
                $out[$name] = self::url((string) $value);
            } elseif (in_array($name, self::SAFE_HEADERS, true)) {
                $out[$name] = self::text((string) $value, 1000);
            } else {
                $out[$name] = '[hidden]';
            }
        }

        return $out;
    }

    /**
     * Form fields with the values of sensitive keys hidden, nested arrays included.
     *
     * @param array<mixed> $fields
     * @param list<string> $keys lowercase key names, matched as substrings (`pass` hides `user_pass`)
     * @return array<mixed>
     */
    public static function fields(array $fields, array $keys, int $depth = 0): array
    {
        $out = [];

        foreach ($fields as $key => $value) {
            if ($depth > 5 || count($out) >= 100) {
                $out['…'] = '…';
                break;
            }

            $hide = false;

            foreach ($keys as $needle) {
                if ($needle !== '' && stripos((string) $key, $needle) !== false) {
                    $hide = true;
                    break;
                }
            }

            if (is_array($value)) {
                $out[$key] = $hide ? '[hidden]' : self::fields($value, $keys, $depth + 1);
            } elseif ($hide) {
                $out[$key] = '[' . strlen((string) $value) . ' bytes hidden]';
            } else {
                $out[$key] = self::text(is_scalar($value) ? (string) $value : gettype($value), 500);
            }
        }

        return $out;
    }

    /**
     * A MySQL error with values removed, keeping the names that help: tables, columns and keys.
     * `near '...' at line 1` quotes part of the query, values included, so it goes whole.
     */
    public static function dbError(string $message): string
    {
        $message = substr($message, 0, 4000);
        $message = (string) preg_replace("/\\bnear '.*' at line (\\d+)/s", 'near ? at line $1', $message);

        $message = preg_replace_callback(
            "/(\\b(?:Table|Unknown column|Unknown table|column|table|key|database|function|procedure)\\s+)?'([^'\\n]{0,200})'/i",
            static function (array $m): string {
                $keep = $m[1] !== '' && preg_match('/^[A-Za-z0-9_.\\-]+$/', $m[2]);

                return $m[1] . ($keep ? "'" . $m[2] . "'" : '?');
            },
            $message
        );

        return is_string($message) ? self::text($message, 2000) : self::UNREADABLE;
    }

    /** The visitor's address: none, the network only (last part zeroed), or full. */
    public static function ip(string $ip, string $mode): string
    {
        if ($mode === 'none' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return '';
        }

        if ($mode === 'full') {
            return $ip;
        }

        if (strpos($ip, ':') !== false) {
            $packed = inet_pton($ip);

            return $packed === false ? '' : (string) inet_ntop(substr($packed, 0, 6) . str_repeat("\0", 10));
        }

        return (string) preg_replace('/\.\d+$/', '.0', $ip);
    }
}
