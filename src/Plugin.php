<?php

namespace Watchtower\WordPress;

/**
 * Starts everything. Nothing is collected or sent before a token is set, while the panel has
 * paused collection, or while the plugin has switched itself off after repeated internal failures.
 */
final class Plugin
{
    public const CRON_HOOK = 'watchtower_apm_send';
    public const CRON_SCHEDULE = 'watchtower_apm_minute';
    public const BROWSER_URL = 'https://gather.watchtowers.cloud';

    /** Internal failures within FAILURE_WINDOW seconds that switch the plugin off for an hour. */
    public const FAILURE_LIMIT = 10;
    public const FAILURE_WINDOW = 600;

    /** @var bool */
    private static $booted = false;

    public static function boot(): void
    {
        if (self::$booted) {
            return;
        }

        self::$booted = true;

        register_activation_hook(WATCHTOWER_APM_FILE, [Lifecycle::class, 'activate']);
        register_deactivation_hook(WATCHTOWER_APM_FILE, [Lifecycle::class, 'deactivate']);

        if (is_admin()) {
            Admin::register();
        }

        if (defined('WATCHTOWER_DISABLED') && WATCHTOWER_DISABLED) {
            return;
        }

        add_filter('cron_schedules', [self::class, 'schedules']);
        add_action(self::CRON_HOOK, [self::class, 'cronSend']);
        add_action('wp_head', [self::class, 'browserScript'], 1);

        // Ask the common optimisers not to delay, defer or combine the browser script.
        foreach (['rocket_delay_js_exclusions', 'rocket_exclude_js', 'rocket_exclude_defer_js', 'litespeed_optm_js_defer_exc', 'litespeed_optimize_js_excludes', 'sgo_js_minify_exclude', 'sgo_javascript_combine_exclude'] as $filter) {
            add_filter($filter, [self::class, 'excludeScript']);
        }

        try {
            self::startRecording();
        } catch (\Throwable $e) {
            Recorder::failed($e);
        }
    }

    /** Why nothing is collected now, or null when collecting. */
    public static function blocked(): ?string
    {
        if (defined('WATCHTOWER_DISABLED') && WATCHTOWER_DISABLED) {
            return 'disabled';
        }

        if ((string) Settings::get('token') === '') {
            return 'no-token';
        }

        $state = Settings::state();
        $now = time();

        if ((int) ($state['paused_until'] ?? 0) > $now) {
            return 'paused';
        }

        if ((int) ($state['unauthorized_until'] ?? 0) > $now) {
            return 'unauthorized';
        }

        if ((int) ($state['disabled_until'] ?? 0) > $now) {
            return 'self-disabled';
        }

        return null;
    }

    private static function startRecording(): void
    {
        if (self::blocked() !== null || (defined('WP_CLI') && WP_CLI) || (defined('WP_INSTALLING') && WP_INSTALLING)) {
            return;
        }

        $cron = defined('DOING_CRON') && DOING_CRON;

        if (! $cron && PHP_SAPI === 'cli') {
            return;
        }

        if (! $cron && self::pathIgnored((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH))) {
            return;
        }

        $rate = (float) Settings::get($cron ? 'sample_scheduled_tasks' : 'sample_requests');
        $sampled = $rate >= 1 || ($rate > 0 && mt_rand() / mt_getrandmax() < $rate);

        /** Developers may decide sampling per request. */
        if (function_exists('has_filter') && has_filter('watchtower_sample')) {
            $sampled = (bool) apply_filters('watchtower_sample', $sampled, $cron ? 'schedule' : 'request');
        }

        Recorder::start($sampled, $cron);
    }

    public static function pathIgnored(string $path): bool
    {
        foreach ((array) Settings::get('ignore_paths') as $prefix) {
            if ($prefix !== '' && strpos($path, (string) $prefix) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * After the request's records are written: count our own failures, then send if this is a
     * moment when nobody waits for it.
     */
    public static function afterRequest(): void
    {
        try {
            if (Recorder::$failures > 0) {
                self::countFailures(Recorder::$failures);
            }

            $buffer = Buffer::forSite();

            if ($buffer === null || ! $buffer->due()) {
                return;
            }

            if (defined('DOING_CRON') && DOING_CRON) {
                (new Sender($buffer))->run();

                return;
            }

            if (PHP_SAPI === 'cli') {
                return;
            }

            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            } elseif (function_exists('litespeed_finish_request')) {
                litespeed_finish_request();
            } else {
                return; // only WP-Cron sends here
            }

            ignore_user_abort(true);
            (new Sender($buffer))->run();
        } catch (\Throwable $e) {
            Recorder::failed($e);
        }
    }

    private static function countFailures(int $count): void
    {
        $state = Settings::state();
        $now = time();
        $since = (int) ($state['failures_since'] ?? 0);
        $total = $now - $since > self::FAILURE_WINDOW ? $count : (int) ($state['failures'] ?? 0) + $count;

        Settings::updateState([
            'failures' => $total,
            'failures_since' => $now - $since > self::FAILURE_WINDOW ? $now : $since,
            'disabled_until' => $total >= self::FAILURE_LIMIT ? $now + 3600 : ($state['disabled_until'] ?? null),
        ]);
    }

    /** @param mixed $schedules */
    public static function schedules($schedules)
    {
        if (is_array($schedules)) {
            $schedules[self::CRON_SCHEDULE] = ['interval' => 60, 'display' => 'Watchtower APM: every minute'];
        }

        return $schedules;
    }

    public static function cronSend(): void
    {
        try {
            if (self::blocked() !== null) {
                return;
            }

            $buffer = Buffer::forSite();

            if ($buffer !== null) {
                (new Sender($buffer))->run();

                // Renew the session (and with it the panel's settings) about once an hour, even
                // on a quiet site with nothing to send.
                $session = get_site_option(Settings::OPTION_SESSION, []);

                if (! is_array($session) || (int) ($session['refresh_at'] ?? 0) <= time()) {
                    (new Sender($buffer))->session(true);
                }
            }
        } catch (\Throwable $e) {
            Recorder::failed($e);
        }
    }

    /**
     * @param mixed $list
     * @return mixed
     */
    public static function excludeScript($list)
    {
        if (is_array($list) && Settings::get('browser_script')) {
            $list[] = '/s.js';
            $list[] = 'data-key';
        }

        return $list;
    }

    /** The browser script's tag: real page views and Web Vitals, including cached pages. */
    public static function browserScript(): void
    {
        try {
            if (! Settings::get('browser_script') || self::blocked() !== null) {
                return;
            }

            $state = Settings::state();
            $key = defined('WATCHTOWER_BROWSER_KEY') ? (string) WATCHTOWER_BROWSER_KEY : (string) ($state['browser_key'] ?? '');

            if ($key === '') {
                return;
            }

            $url = defined('WATCHTOWER_BROWSER_URL')
                ? rtrim((string) WATCHTOWER_BROWSER_URL, '/')
                : ((string) ($state['browser_url'] ?? '') ?: self::BROWSER_URL);

            // Never a trace ID: a cached copy of this page would give every visitor the same one.
            wp_print_script_tag([
                'src' => esc_url($url . '/s.js'),
                'defer' => true,
                'crossorigin' => 'anonymous',
                'data-key' => $key,
                'data-release' => Recorder::deploy() ?: false,
                'data-no-optimize' => '1',
                'data-no-defer' => '1',
                'data-no-minify' => '1',
                'data-cfasync' => 'false',
            ]);
        } catch (\Throwable $e) {
            Recorder::failed($e);
        }
    }
}
