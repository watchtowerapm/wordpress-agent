<?php

namespace Watchtower\WordPress;

/**
 * Activation, deactivation and removal, and the small must-use loader that starts the plugin
 * before other plugins so it sees their queries and errors.
 */
final class Lifecycle
{
    public const LOADER = '0-watchtower-apm.php';
    public const LOADER_MARK = 'watchtower-apm-loader v1';

    public static function activate(): void
    {
        self::writeLoader();

        $buffer = Buffer::forSite();

        if ($buffer !== null) {
            $buffer->prepare();
        }

        self::schedule();
        Settings::updateState(['activated_at' => time()]);
    }

    public static function deactivate(): void
    {
        self::removeLoader();
        wp_clear_scheduled_hook(Plugin::CRON_HOOK);
    }

    /** Everything we stored: settings, state, session, buffer, loader and cron event. */
    public static function uninstall(): void
    {
        $buffer = Buffer::directory();

        self::removeLoader();
        wp_clear_scheduled_hook(Plugin::CRON_HOOK);

        foreach ([Settings::OPTION_LOCAL, Settings::OPTION_STATE, Settings::OPTION_SESSION] as $option) {
            delete_site_option($option);
            delete_option($option);
        }

        if ($buffer !== null && ! (defined('WATCHTOWER_BUFFER_PATH') && WATCHTOWER_BUFFER_PATH !== '')) {
            (new Buffer($buffer))->destroy();
        } elseif ($buffer !== null) {
            (new Buffer($buffer))->clear();
        }
    }

    public static function schedule(): void
    {
        if (! wp_next_scheduled(Plugin::CRON_HOOK)) {
            add_filter('cron_schedules', [Plugin::class, 'schedules']);
            wp_schedule_event(time() + 60, Plugin::CRON_SCHEDULE, Plugin::CRON_HOOK);
        }
    }

    public static function loaderPath(): string
    {
        return rtrim(WPMU_PLUGIN_DIR, '/\\') . '/' . self::LOADER;
    }

    /** ok, missing, outdated or foreign (a file of that name that isn't ours). */
    public static function loaderStatus(): string
    {
        $path = self::loaderPath();

        if (! is_file($path)) {
            return 'missing';
        }

        $content = (string) @file_get_contents($path, false, null, 0, 2000);

        if (strpos($content, 'watchtower-apm-loader') === false) {
            return 'foreign';
        }

        return $content === self::loaderSource() ? 'ok' : 'outdated';
    }

    public static function writeLoader(): bool
    {
        $status = self::loaderStatus();

        if ($status === 'ok') {
            return true;
        }

        if ($status === 'foreign') {
            return false;
        }

        if (! is_dir(WPMU_PLUGIN_DIR) && ! @mkdir(WPMU_PLUGIN_DIR, 0755, true)) {
            return false;
        }

        $path = self::loaderPath();
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';

        if (@file_put_contents($tmp, self::loaderSource()) === false) {
            return false;
        }

        if (! @rename($tmp, $path)) {
            @unlink($tmp);

            return false;
        }

        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($path, true);
        }

        return true;
    }

    public static function removeLoader(): void
    {
        $status = self::loaderStatus();

        if ($status === 'ok' || $status === 'outdated') {
            @unlink(self::loaderPath());
        }
    }

    /** The loader file, naming this plugin's own folder. */
    public static function loaderSource(): string
    {
        $basename = str_replace("'", '', plugin_basename(WATCHTOWER_APM_FILE));
        $mark = self::LOADER_MARK;

        return <<<PHP
<?php
/**
 * Plugin Name: Watchtower APM (loader)
 * Description: Starts Watchtower APM before other plugins, so it sees their queries and errors. Written by the Watchtower APM plugin and removed when it is deactivated. Does nothing if that plugin is missing or inactive.
 */
// {$mark}

if (! defined('ABSPATH')) {
    exit;
}

call_user_func(static function () {
    \$basename = '{$basename}';
    \$file = (defined('WP_PLUGIN_DIR') ? WP_PLUGIN_DIR : WP_CONTENT_DIR . '/plugins') . '/' . \$basename;

    if (! is_file(\$file)) {
        return;
    }

    \$active = in_array(\$basename, (array) get_option('active_plugins', []), true);

    if (! \$active && is_multisite()) {
        \$network = get_site_option('active_sitewide_plugins', []);
        \$active = is_array(\$network) && isset(\$network[\$basename]);
    }

    if (\$active) {
        define('WATCHTOWER_APM_LOADER', true);
        require_once \$file;
    }
});

PHP;
    }
}
