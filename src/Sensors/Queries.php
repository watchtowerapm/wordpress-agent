<?php

namespace Watchtower\WordPress\Sensors;

use Watchtower\WordPress\Attribution;
use Watchtower\WordPress\Recorder;
use Watchtower\WordPress\Redactor;
use Watchtower\WordPress\Settings;

/**
 * Database queries, without a db.php drop-in.
 *
 * On a sampled request we define SAVEQUERIES, which makes wpdb time each query and pass it through
 * the `log_query_custom_data` filter. We keep a compact record per query and empty
 * `$wpdb->queries` as we go, unless someone else asked for that list (they defined SAVEQUERIES
 * themselves, or Query Monitor is active).
 *
 * Database errors are read from the `$EZSQL_ERROR` list wpdb keeps on every request.
 */
final class Queries
{
    /** @var bool whether we may empty $wpdb->queries */
    private static $trim = false;

    /** @var int how many entries of $EZSQL_ERROR were seen */
    private static $errorsSeen = 0;

    /** @var array{component: string, file: string, line: int}|null caller of the previous query */
    private static $lastCaller;

    public static function register(): void
    {
        if (defined('SAVEQUERIES')) {
            if (! SAVEQUERIES) {
                return; // turned off in wp-config.php: respect it
            }
        } else {
            define('SAVEQUERIES', true);
            self::$trim = true;
        }

        self::$errorsSeen = isset($GLOBALS['EZSQL_ERROR']) && is_array($GLOBALS['EZSQL_ERROR']) ? count($GLOBALS['EZSQL_ERROR']) : 0;

        add_filter('log_query_custom_data', [self::class, 'query'], PHP_INT_MAX, 5);
    }

    public static function savedQueriesOff(): bool
    {
        return defined('SAVEQUERIES') && ! SAVEQUERIES;
    }

    /**
     * @param mixed $data
     * @param mixed $sql
     * @param mixed $seconds
     * @param mixed $callstack
     * @param mixed $start
     * @return mixed
     */
    public static function query($data, $sql, $seconds, $callstack, $start)
    {
        try {
            self::record((string) $sql, (float) $seconds, (float) $start);
        } catch (\Throwable $e) {
            Recorder::failed($e);
        }

        return $data;
    }

    private static function record(string $sql, float $seconds, float $start): void
    {
        global $wpdb;

        // wpdb sets last_error only after this filter: the previous query's error shows up now.
        self::errors();

        if (self::$trim && is_object($wpdb) && ! class_exists('QueryMonitor', false) && ! class_exists('QM_DB', false)) {
            $wpdb->queries = [];
        }

        $execution = Recorder::$current;
        $execution->counts['queries']++;
        $caller = Attribution::caller();
        self::$lastCaller = $caller;

        if ($execution->counts['queries'] - $execution->queriesCut > (int) Settings::get('query_limit')) {
            $execution->queriesCut++;

            return;
        }

        if (Recorder::ignored($caller['component'])) {
            return;
        }

        $clean = Redactor::sql($sql);

        Recorder::add(Recorder::base('query', 1, md5('mysql,' . $clean), $start ?: microtime(true) - $seconds) + [
            'sql' => $clean,
            'file' => substr($caller['file'], 0, 255),
            'line' => $caller['line'],
            'duration' => max(0, (int) round($seconds * 1e6)),
            'connection' => 'mysql',
            'connection_type' => '',
            'component' => $caller['component'],
        ]);
    }

    /** New entries in wpdb's error list, as handled exceptions. */
    private static function errors(): void
    {
        $errors = $GLOBALS['EZSQL_ERROR'] ?? null;

        if (! is_array($errors) || count($errors) <= self::$errorsSeen) {
            return;
        }

        $new = array_slice($errors, self::$errorsSeen);
        self::$errorsSeen = count($errors);
        $caller = self::$lastCaller ?? ['component' => 'core', 'file' => '', 'line' => 0];

        foreach ($new as $error) {
            $message = is_array($error) ? (string) ($error['error_str'] ?? '') : '';

            if ($message === '') {
                continue;
            }

            $file = $caller['file'] !== '' && defined('ABSPATH') ? ABSPATH . $caller['file'] : '';
            Recorder::exception('wpdb_error', Redactor::dbError($message), '', $file, $caller['line'], [], true, $caller['component']);
        }
    }

    /** At the end, for errors after the last query, and on requests where queries are not recorded. */
    public static function shutdown(): void
    {
        try {
            self::errors();
        } catch (\Throwable $e) {
            Recorder::failed($e);
        }
    }

    public static function reset(): void
    {
        self::$trim = false;
        self::$errorsSeen = 0;
        self::$lastCaller = null;
    }
}
