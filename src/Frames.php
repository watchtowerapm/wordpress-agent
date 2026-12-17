<?php

namespace Watchtower\WordPress;

/**
 * A stack trace as the panel reads it: a JSON list of {file, source, code}, where file is
 * `path:line` from the WordPress root and code is a few lines around it, only for plugin, theme and
 * must-use plugin files, never core, wp-config.php or ours.
 */
final class Frames
{
    public const MAX_FRAMES = 60;
    public const MAX_CODE_FRAMES = 10;
    public const CONTEXT = 5;

    /** @param list<array<string, mixed>> $frames */
    public static function serialize(string $file, int $line, array $frames, bool $code): string
    {
        $codeFrames = 0;
        $out = [[
            'file' => ($file !== '' ? Attribution::relative($file) : '[unknown file]') . ($line > 0 ? ':' . $line : ''),
            'source' => '',
            'code' => $code ? self::code($file, $line, $codeFrames) : null,
        ]];

        foreach (array_slice($frames, 0, self::MAX_FRAMES) as $frame) {
            $frameFile = isset($frame['file']) && is_string($frame['file']) ? $frame['file'] : '';
            $frameLine = isset($frame['line']) && is_int($frame['line']) ? $frame['line'] : 0;

            if ($frameFile !== '' && Attribution::component($frameFile) === 'watchtower') {
                continue;
            }

            $source = (isset($frame['class']) && is_string($frame['class']) ? $frame['class'] : '')
                . (isset($frame['type']) && is_string($frame['type']) ? $frame['type'] : '')
                . (isset($frame['function']) && is_string($frame['function']) ? $frame['function'] : '');

            $args = [];

            if (isset($frame['args']) && is_array($frame['args'])) {
                foreach (array_slice($frame['args'], 0, 10) as $arg) {
                    $args[] = is_object($arg) ? get_class($arg) : str_replace(['integer', 'double', 'boolean', 'NULL'], ['int', 'float', 'bool', 'null'], gettype($arg));
                }
            }

            $out[] = [
                'file' => ($frameFile !== '' ? Attribution::relative($frameFile) : '[internal function]') . ($frameLine > 0 ? ':' . $frameLine : ''),
                'source' => $source . '(' . implode(', ', $args) . ')',
                'code' => $code ? self::code($frameFile, $frameLine, $codeFrames) : null,
            ];
        }

        $json = json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR | (defined('JSON_INVALID_UTF8_SUBSTITUTE') ? JSON_INVALID_UTF8_SUBSTITUTE : 0));

        return is_string($json) ? substr($json, 0, 1000000) : '[]';
    }

    /** @return array<string, string>|null line number => code */
    private static function code(string $file, int $line, int &$count): ?array
    {
        if ($file === '' || $line < 1 || $count >= self::MAX_CODE_FRAMES || basename($file) === 'wp-config.php') {
            return null;
        }

        $component = Attribution::component($file);

        if ($component === 'core' || $component === 'watchtower' || ! is_readable($file)) {
            return null;
        }

        try {
            $object = new \SplFileObject($file);
            $object->seek(max(0, $line - 1 - self::CONTEXT));
            $lines = [];

            while (! $object->eof() && $object->key() <= $line - 1 + self::CONTEXT) {
                $lines[(string) ($object->key() + 1)] = Redactor::text(rtrim((string) $object->current(), "\r\n"), 500);
                $object->next();
            }

            $count++;

            return $lines ?: null;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
