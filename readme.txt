=== Watchtower APM ===
Contributors: watchtower
Tags: performance, monitoring, woocommerce, errors, cron
Requires at least: 6.2
Tested up to: 7.0
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Server monitoring for WordPress and WooCommerce: slow pages, database queries, errors, outgoing calls and cron, each traced to the plugin or theme behind it.

== Description ==

Watchtower APM sends what happens inside each PHP request to [Watchtower](https://watchtowers.cloud), where you see:

* Which pages, REST routes and admin screens are slow, and where their time goes.
* Every database query with its time and the plugin or theme that ran it.
* Fatal errors, uncaught exceptions and database errors, with their stack trace.
* PHP warnings and deprecations, merged per file and line.
* Outgoing HTTP calls made through WordPress (payment gateways, shipping, APIs).
* WP-Cron runs: which hooks ran, how long they took, and which failed.

It works on shared hosting: no server software to install, nothing to run in the background.

= What is sent, and what is not =

Nothing is sent until you enter an environment token from the Watchtower panel.

Before anything leaves your site:

* Every value in SQL is replaced with `?`, so customer data in queries is never sent.
* URL query strings keep their names but not their values.
* Emails, phone numbers (Persian digits included), card numbers and things that look like secrets are removed from messages.
* Cookies, authorization and nonce headers are hidden; form data is not sent unless you turn it on.
* Logged-in users are sent as ID and role by default. You can send nothing, or more.
* The visitor's IP address is sent without its last part by default.

Data goes to the Watchtower service (api.watchtowers.cloud and its ingest). See the [terms](https://watchtowers.cloud/terms) and [privacy policy](https://watchtowers.cloud/privacy).

= Settings =

Every setting can be changed in three places: in the Watchtower panel, on Settings → Watchtower, or with a constant in `wp-config.php`. A constant wins over everything; the panel wins over this screen, except that it can only make privacy settings stricter. Turn the panel off with `define('WATCHTOWER_REMOTE_SETTINGS', false);`.

Constants: `WATCHTOWER_TOKEN`, `WATCHTOWER_REQUEST_SAMPLE_RATE`, `WATCHTOWER_EXCEPTION_SAMPLE_RATE`, `WATCHTOWER_SCHEDULED_TASK_SAMPLE_RATE` (0 to 1), `WATCHTOWER_IGNORE_QUERIES`, `WATCHTOWER_IGNORE_OUTGOING_REQUESTS`, `WATCHTOWER_IGNORE_WARNINGS`, `WATCHTOWER_IGNORE_HEARTBEAT`, `WATCHTOWER_IGNORE_PATHS`, `WATCHTOWER_IGNORE_PLUGINS`, `WATCHTOWER_QUERY_LIMIT`, `WATCHTOWER_USER_DETAILS` (none, id, id_role, name, full), `WATCHTOWER_IP` (none, network, full), `WATCHTOWER_REQUEST_BODIES`, `WATCHTOWER_CAPTURE_SOURCE_CODE`, `WATCHTOWER_HIDDEN_FIELDS`, `WATCHTOWER_TRACE_HEADER`, `WATCHTOWER_BROWSER_SCRIPT`, `WATCHTOWER_BROWSER_KEY`, `WATCHTOWER_BROWSER_URL`, `WATCHTOWER_BUFFER_PATH`, `WATCHTOWER_BUFFER_MAX_MB`, `WATCHTOWER_BUFFER_MAX_HOURS`, `WATCHTOWER_SERVER`, `WATCHTOWER_DEPLOY`. `define('WATCHTOWER_DISABLED', true);` stops the plugin completely.

= For developers =

* `watchtower_record` filter: change or drop any record before it is stored (return anything but an array to drop it).
* `watchtower_sample` filter: decide per request whether to record it. It runs before other plugins load, so add it in a must-use plugin.
* `watchtower_user_name` filter: the label sent for the logged-in user.

== Installation ==

1. Install and activate the plugin.
2. In the Watchtower panel, create a WordPress application and copy the environment token.
3. Paste it on Settings → Watchtower (Network Admin → Settings on multisite) and save.

On activation the plugin writes a small file, `wp-content/mu-plugins/0-watchtower-apm.php`, so it starts before other plugins and sees their queries and errors. It is removed on deactivation and does nothing if the plugin is missing.

== Frequently Asked Questions ==

= Will it slow my site down? =

On a WooCommerce test store, a fully recorded page took 2 to 4 ms longer and a request left out by sampling under 0.5 ms. Requests only write to a local file; sending happens after the visitor has the page, or in WP-Cron.

= Why don't I see every page view? =

Pages served by a page cache (WP Rocket, LiteSpeed Cache, a CDN) never reach PHP. Turn on the browser script on the settings screen to see real page views and load times, cached pages included.

= What if Watchtower is unreachable? =

Data waits on your site, up to 10 MB or 6 hours, and is sent once the connection works. Your site is not affected.

= Does it work with Query Monitor? =

Yes. Both can run together.

== Changelog ==

= 1.0.0 =
* First stable release.
* Requests, REST routes, admin screens and admin-ajax calls, with readable route names and time per stage.
* Database queries with their duration and the plugin or theme that ran them, without a db.php drop-in.
* Fatal errors, uncaught exceptions and database errors with stack traces; PHP warnings and deprecations as logs.
* Outgoing HTTP calls and WP-Cron runs, each traced to the plugin behind it.
* Optional browser script for real page views, load times and JavaScript errors, cached pages included.
* Sampling, privacy and filtering settings on the settings screen, in the Watchtower panel or in wp-config.php.
* Site Health check, and safe behaviour when Watchtower can't be reached: data waits on the site and is sent later.

= 1.0.0-beta.1 =
* First beta.
