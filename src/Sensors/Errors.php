<?php

namespace Watchtower\WordPress\Sensors;

use Watchtower\WordPress\Attribution;
use Watchtower\WordPress\Recorder;
use Watchtower\WordPress\Redactor;
use Watchtower\WordPress\Settings;

/**
 * Uncaught exceptions, fatal errors, and PHP warnings, notices and deprecations.
 *
 * There is no exception handler of ours: an uncaught exception is read at shutdown from the fatal
 * error PHP itself reports, trace included, so PHP, error logs and WordPress's recovery mode behave
 * exactly as without us. The error handler passes everything on to the one that was there before.
 * Warnings become logs, merged per file and line, so Issues isn't flooded.
 */
final class Errors
{
    public const MAX_LOGS = 100;

    private const FATAL = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;

    /** @var callable|null */
    private static $previousError;

    /** @var bool */
    private static $inside = false;

    /** @var array<string, array{level: string, message: string, file: string, line: int, count: int, timestamp: float, component: string, base: array<string, mixed>}> */
    private static $logs = [];

    /** @var array<string, true> file:line of exceptions already recorded */
    private static $seen = [];

    public static function register(): void
    {
        self::$previousError = set_error_handler([self::class, 'handleError']);
    }

    /**
     * @return bool what the previous handler said, or false so PHP's own handler runs too
     */
    public static function handleError(int $level, string $message, string $file = '', int $line = 0): bool
    {
        if (! self::$inside && (error_reporting() & $level)) {
            self::$inside = true;

            try {
                self::recordError($level, $message, $file, $line);
            } catch (\Throwable $e) {
                Recorder::failed($e);
            } finally {
                self::$inside = false;
            }
        }

        if (self::$previousError !== null) {
            return (bool) call_user_func(self::$previousError, $level, $message, $file, $line);
        }

        return false;
    }

    private static function recordError(int $level, string $message, string $file, int $line): void
    {
        if ($level & (E_USER_ERROR | E_RECOVERABLE_ERROR)) {
            self::$seen[$file . ':' . $line] = true;
            Recorder::exception('ErrorException', $message, (string) $level, $file, $line, self::trace(), false);

            return;
        }

        if (! Recorder::$sampled || Settings::get('ignore_warnings')) {
            return;
        }

        $levelName = ($level & (E_WARNING | E_USER_WARNING | E_CORE_WARNING | E_COMPILE_WARNING)) ? 'warning'
            : (($level & (E_DEPRECATED | E_USER_DEPRECATED)) ? 'info' : 'notice');
        $label = ($level & (E_DEPRECATED | E_USER_DEPRECATED)) ? 'Deprecated' : ucfirst($levelName);

        $execution = Recorder::$current;
        $key = $execution->id . '|' . $level . '|' . $file . '|' . $line;

        if (isset(self::$logs[$key])) {
            self::$logs[$key]['count']++;

            return;
        }

        if (count(self::$logs) >= self::MAX_LOGS) {
            return;
        }

        $component = Attribution::component($file);

        if ($component === 'core') {
            $component = Attribution::caller()['component'];
        }

        if (Recorder::ignored($component)) {
            return;
        }

        $execution->counts['logs']++;
        self::$logs[$key] = [
            'level' => $levelName,
            'message' => 'PHP ' . $label . ': ' . Redactor::text($message, 2000),
            'file' => Attribution::relative($file),
            'line' => $line,
            'count' => 1,
            'timestamp' => microtime(true),
            'component' => $component,
            'base' => Recorder::base('log', 1, ''),
        ];
    }

    public static function recordThrowable(\Throwable $e, bool $handled): void
    {
        $chain = [];

        for ($current = $e; $current !== null && count($chain) < 5; $current = $current->getPrevious()) {
            $chain[] = $current;
        }

        foreach ($chain as $throwable) {
            self::$seen[$throwable->getFile() . ':' . $throwable->getLine()] = true;
            Recorder::exception(get_class($throwable), $throwable->getMessage(), (string) $throwable->getCode(), $throwable->getFile(), $throwable->getLine(), $throwable->getTrace(), $handled);
            $handled = true; // only the outermost is the unhandled one
        }
    }

    /** At the very end: a fatal error that stopped the request. */
    public static function shutdown(): void
    {
        $error = error_get_last();

        if (! is_array($error) || ! ($error['type'] & self::FATAL)) {
            return;
        }

        $file = (string) $error['file'];
        $line = (int) $error['line'];

        if (isset(self::$seen[$file . ':' . $line])) {
            return;
        }

        $message = (string) $error['message'];
        $class = [E_PARSE => 'ParseError', E_COMPILE_ERROR => 'CompileError', E_CORE_ERROR => 'CoreError'][$error['type']] ?? 'FatalError';
        $frames = [];

        // "Uncaught Foo: message in /path:12\nStack trace:\n#0 ..." from an exception nobody handled.
        if (preg_match('/^Uncaught ([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)(?:: (.*?))? in ' . preg_quote($file, '/') . ':' . $line . '(?:\s*Stack trace:\s*(.*))?$/s', $message, $m)) {
            $class = $m[1];
            $message = $m[2] ?? '';
            $frames = self::parseTrace($m[3] ?? '');
        } else {
            $message = (string) preg_replace('/\s*Stack trace:.*$/s', '', $message);
        }

        // A memory or time limit: the run that was going on failed.
        Recorder::exception($class, $message, (string) $error['type'], $file, $line, $frames, false);
    }

    /** @return list<array<string, mixed>> */
    public static function logs(): array
    {
        $records = [];

        foreach (self::$logs as $log) {
            $record = $log['base'];
            $record['timestamp'] = $log['timestamp'];
            $records[] = $record + [
                'level' => $log['level'],
                'message' => $log['message'],
                'context' => (string) json_encode(['file' => $log['file'], 'line' => $log['line'], 'count' => $log['count']], JSON_UNESCAPED_SLASHES),
                'extra' => '{}',
                'component' => $log['component'],
            ];
        }

        return $records;
    }

    /**
     * PHP's text trace back into frames: `#0 /path/file.php(12): Foo->bar('x')`.
     *
     * @return list<array<string, mixed>>
     */
    public static function parseTrace(string $trace): array
    {
        $frames = [];

        foreach (explode("\n", $trace) as $row) {
            if (! preg_match('/^#\d+ (?:(.+)\((\d+)\)|\[internal function\]): (?:([A-Za-z0-9_\\\\]+)(->|::))?([^(]+)\(/', trim($row), $m)) {
                continue;
            }

            $frame = ['function' => $m[5]];

            if ($m[1] !== '') {
                $frame['file'] = $m[1];
                $frame['line'] = (int) $m[2];
            }

            if ($m[3] !== '') {
                $frame['class'] = $m[3];
                $frame['type'] = $m[4];
            }

            $frames[] = $frame;

            if (count($frames) >= 60) {
                break;
            }
        }

        return $frames;
    }

    /** @return list<array<string, mixed>> */
    private static function trace(): array
    {
        $frames = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 40);

        return array_values(array_filter($frames, static function (array $frame): bool {
            return ($frame['class'] ?? '') !== self::class;
        }));
    }

    public static function reset(): void
    {
        self::$logs = [];
        self::$seen = [];
        self::$inside = false;
    }
}
