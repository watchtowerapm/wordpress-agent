<?php

namespace Watchtower\WordPress;

/**
 * What the plugin tells the platform at each sign-in: its own settings (shown in the panel beside
 * the panel's), and the site's versions, plugins and cron state. No content, no users.
 */
final class SiteReport
{
    /** @return array<string, mixed> */
    public static function forSignIn(): array
    {
        $settings = Settings::all();

        return [
            'app_settings' => [
                'remote_settings' => (bool) $settings['remote_settings'],
                'sampling' => [
                    'requests' => (float) $settings['sample_requests'],
                    'exceptions' => (float) $settings['sample_exceptions'],
                    'scheduled_tasks' => (float) $settings['sample_scheduled_tasks'],
                ],
                'filtering' => [
                    'ignore_queries' => (bool) $settings['ignore_queries'],
                    'ignore_outgoing_requests' => (bool) $settings['ignore_outgoing_requests'],
                ],
            ],
            'wordpress' => self::site(),
        ];
    }

    /** @return array<string, mixed> */
    public static function site(): array
    {
        $plugins = [];

        if (! function_exists('get_plugins') && defined('ABSPATH')) {
            @include_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        if (function_exists('get_plugins')) {
            $active = (array) get_option('active_plugins', []);
            $network = is_multisite() ? array_keys((array) get_site_option('active_sitewide_plugins', [])) : [];

            foreach (array_slice(get_plugins(), 0, 300, true) as $file => $data) {
                $plugins[] = [
                    'slug' => (string) (strpos($file, '/') !== false ? strstr($file, '/', true) : preg_replace('/\.php$/', '', $file)),
                    'name' => substr((string) ($data['Name'] ?? ''), 0, 100),
                    'version' => substr((string) ($data['Version'] ?? ''), 0, 40),
                    'active' => in_array($file, $active, true) || in_array($file, $network, true),
                ];
            }
        }

        $theme = function_exists('wp_get_theme') ? wp_get_theme() : null;
        $overdue = 0;
        $crons = function_exists('_get_cron_array') ? _get_cron_array() : [];

        foreach (is_array($crons) ? $crons : [] as $timestamp => $hooks) {
            if ((int) $timestamp < time() - 600) {
                $overdue += is_array($hooks) ? count($hooks) : 0;
            }
        }

        return [
            // So the platform can allow this site's own domain for the browser script.
            'home_url' => function_exists('home_url') ? (string) home_url('/') : '',
            'plugin_version' => WATCHTOWER_APM_VERSION,
            'wordpress_version' => isset($GLOBALS['wp_version']) ? (string) $GLOBALS['wp_version'] : '',
            'php_version' => PHP_VERSION,
            'multisite' => is_multisite(),
            'woocommerce_version' => defined('WC_VERSION') ? (string) WC_VERSION : '',
            'theme' => $theme ? ['slug' => (string) $theme->get_stylesheet(), 'version' => (string) $theme->get('Version')] : null,
            'plugins' => $plugins,
            'cron' => [
                'disabled' => defined('DISABLE_WP_CRON') && DISABLE_WP_CRON,
                'overdue_hooks' => $overdue,
            ],
            'queries' => ! \Watchtower\WordPress\Sensors\Queries::savedQueriesOff(),
            'loader' => function_exists('plugin_basename') ? Lifecycle::loaderStatus() : 'unknown',
            'finish_request' => function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request'),
        ];
    }
}
