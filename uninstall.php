<?php
/**
 * Removes everything the plugin stored: settings, state, the saved session, the buffer folder, the
 * must-use loader and the cron event.
 */

if (! defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

if (! defined('WATCHTOWER_APM_FILE')) {
    define('WATCHTOWER_APM_VERSION', 'uninstall');
    define('WATCHTOWER_APM_FILE', __DIR__ . '/watchtower-apm.php');
    define('WATCHTOWER_APM_DIR', __DIR__);
}

require_once __DIR__ . '/src/autoload.php';

\Watchtower\WordPress\Lifecycle::uninstall();
