<?php
/**
 * Plugin Name:       Watchtower APM
 * Plugin URI:        https://watchtowers.cloud
 * Description:       Server monitoring for WordPress and WooCommerce: slow pages, database queries, errors, outgoing calls and cron, each traced to the plugin or theme behind it.
 * Version:           1.0.0-beta.1
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Watchtower
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       watchtower-apm
 * Network:           true
 */

// This file must parse on any PHP version, so the version check comes before any modern syntax.
if (! defined('ABSPATH')) {
    exit;
}

if (defined('WATCHTOWER_APM_FILE')) {
    return;
}

define('WATCHTOWER_APM_VERSION', '1.0.0-beta.1');
define('WATCHTOWER_APM_FILE', __FILE__);
define('WATCHTOWER_APM_DIR', __DIR__);

if (version_compare(PHP_VERSION, '7.4', '<')) {
    return;
}

require_once __DIR__ . '/src/autoload.php';

\Watchtower\WordPress\Plugin::boot();
