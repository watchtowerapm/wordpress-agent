<?php

namespace Watchtower\WordPress\Sensors;

use Watchtower\WordPress\Execution;
use Watchtower\WordPress\Plugin;
use Watchtower\WordPress\Recorder;

/**
 * WP-Cron runs. Each due hook gets a callback before all others and one after all others; each run
 * is its own execution with its own trace, so its queries, calls and errors belong to it. A run
 * that never reaches its end (an exception, a fatal error, a time limit) is reported as failed.
 * Event arguments are never sent.
 */
final class Cron
{
    /** @var array<string, array{schedule: string, interval: int}> */
    private static $due = [];

    /** @var list<array{hook: string, execution: Execution, skipped: bool}> */
    private static $running = [];

    public static function register(): void
    {
        add_action('wp_loaded', [self::class, 'wrap'], PHP_INT_MAX, 0);
    }

    public static function wrap(): void
    {
        try {
            $ready = function_exists('wp_get_ready_cron_jobs') ? wp_get_ready_cron_jobs() : [];

            foreach ($ready as $hooks) {
                foreach ((array) $hooks as $hook => $events) {
                    $hook = (string) $hook;

                    if ($hook === Plugin::CRON_HOOK || isset(self::$due[$hook])) {
                        continue;
                    }

                    $event = is_array($events) ? reset($events) : null;
                    self::$due[$hook] = [
                        'schedule' => is_array($event) && is_string($event['schedule'] ?? null) ? $event['schedule'] : '',
                        'interval' => is_array($event) ? (int) ($event['interval'] ?? 0) : 0,
                    ];

                    add_action($hook, [self::class, 'begin'], PHP_INT_MIN, 0);
                    add_action($hook, [self::class, 'end'], PHP_INT_MAX, 0);
                }
            }
        } catch (\Throwable $e) {
            Recorder::failed($e);
        }
    }

    public static function begin(): void
    {
        try {
            $hook = (string) current_filter();
            $execution = new Execution('schedule');
            $execution->preview = substr($hook, 0, 255);
            $execution->stage = 'action';

            global $wp_filter;
            $callbacks = 0;

            if (isset($wp_filter[$hook]) && is_object($wp_filter[$hook]) && isset($wp_filter[$hook]->callbacks)) {
                foreach ($wp_filter[$hook]->callbacks as $list) {
                    $callbacks += count($list);
                }
            }

            self::$running[] = ['hook' => $hook, 'execution' => $execution, 'skipped' => $callbacks <= 2];
            Recorder::enter($execution);
        } catch (\Throwable $e) {
            Recorder::failed($e);
        }
    }

    public static function end(): void
    {
        try {
            $run = array_pop(self::$running);

            if ($run !== null) {
                self::report($run, $run['execution']->failed ? 'failed' : ($run['skipped'] ? 'skipped' : 'processed'));
            }

            $outer = end(self::$running);
            Recorder::enter($outer ? $outer['execution'] : Recorder::$root);
        } catch (\Throwable $e) {
            Recorder::failed($e);
        }
    }

    /** At the very end: runs that never finished failed. */
    public static function shutdown(): void
    {
        while (($run = array_pop(self::$running)) !== null) {
            self::report($run, 'failed');
        }

        Recorder::leave();
    }

    /** @param array{hook: string, execution: Execution, skipped: bool} $run */
    private static function report(array $run, string $status): void
    {
        $execution = $run['execution'];
        $hook = $run['hook'];
        $due = self::$due[$hook] ?? ['schedule' => '', 'interval' => 0];
        $timezone = function_exists('wp_timezone_string') ? wp_timezone_string() : 'UTC';
        $cron = $due['schedule'] !== '' ? $due['schedule'] : 'once';

        Recorder::add(Recorder::base('scheduled-task', 1, md5($hook . ',' . $cron . ',' . $timezone), $execution->start, $execution) + [
            'name' => substr($hook, 0, 255),
            'cron' => $cron,
            'timezone' => $timezone,
            'repeat_seconds' => $due['interval'],
            'without_overlapping' => false,
            'on_one_server' => false,
            'run_in_background' => false,
            'even_in_maintenance_mode' => false,
            'status' => $status,
            'duration' => $status === 'skipped' ? 0 : max(0, (int) round((microtime(true) - $execution->start) * 1e6)),
            'exceptions' => $execution->counts['exceptions'],
            'logs' => $execution->counts['logs'],
            'queries' => $execution->counts['queries'],
            'lazy_loads' => 0,
            'jobs_queued' => 0,
            'mail' => $execution->counts['mail'],
            'notifications' => 0,
            'outgoing_requests' => $execution->counts['outgoing_requests'],
            'files_read' => 0,
            'files_written' => 0,
            'cache_events' => 0,
            'hydrated_models' => 0,
            'peak_memory_usage' => memory_get_peak_usage(),
            'exception_preview' => $execution->exceptionPreview,
        ]);
    }

    public static function reset(): void
    {
        self::$due = [];
        self::$running = [];
    }
}
