# Watchtower APM for WordPress

[![CI](https://github.com/watchtowerapm/wordpress-agent/actions/workflows/ci.yml/badge.svg?branch=1.x)](https://github.com/watchtowerapm/wordpress-agent/actions/workflows/ci.yml)
[![License: GPL v2 or later](https://img.shields.io/badge/license-GPL--2.0--or--later-blue.svg)](https://www.gnu.org/licenses/gpl-2.0.html)

Application performance monitoring for WordPress and WooCommerce with [Watchtower](https://watchtowers.cloud). The plugin records what happens inside each PHP request and WP-Cron run (slow pages, database queries, errors, outgoing HTTP calls) and ties each of them to the plugin or theme responsible.

It runs entirely inside WordPress. There is no server agent to install and no background process to keep alive, so it works on shared hosting as well as on dedicated servers and containers.

- Documentation: <https://watchtowers.cloud/docs/wordpress>
- Settings reference: <https://watchtowers.cloud/docs/wordpress-settings>

## Contents

- [What it monitors](#what-it-monitors)
- [How it works](#how-it-works)
- [Requirements](#requirements)
- [Installation](#installation)
- [Configuration](#configuration)
- [Sampling](#sampling)
- [Privacy](#privacy)
- [Compatibility](#compatibility)
- [Developer hooks](#developer-hooks)
- [Turning it off](#turning-it-off)
- [Troubleshooting](#troubleshooting)
- [Uninstalling](#uninstalling)
- [Development](#development)
- [License](#license)

## What it monitors

| Area | What you get |
| --- | --- |
| **Requests** | Every front-end page, REST route, admin screen and admin-ajax call, with its duration split into stages (bootstrap, plugins loaded, main action, render). Routes get readable names such as `/product/{product}` or `/wp-json/wc/v3/products/{id}`, so similar requests are grouped. |
| **Database queries** | Each query with its duration and the plugin, theme or must-use plugin that ran it. Database errors are reported as exceptions. |
| **Errors** | Fatal errors, uncaught exceptions and database errors, with a stack trace and, optionally, a few lines of plugin or theme code around each frame. |
| **Warnings** | PHP warnings, notices and deprecations, sent as logs and merged per file and line so a noisy plugin does not drown out real problems. |
| **Outgoing HTTP** | Calls made through the WordPress HTTP API (payment gateways, shipping rates, licence checks, external APIs), with duration, status and the plugin that made them. |
| **WP-Cron** | Each hook that runs, how long it took, whether it failed, and the queries, calls and errors it caused. Event arguments are never sent. |
| **Users** | The logged-in user for each request, as much or as little as you choose (see [Privacy](#privacy)). |
| **Browser** (optional) | The Watchtower browser script adds real page views, load times, Web Vitals and JavaScript errors, including pages served from a page cache. |

## How it works

**Early start.** On activation the plugin writes a small must-use loader, `wp-content/mu-plugins/0-watchtower-apm.php`. WordPress loads must-use plugins before regular plugins, so Watchtower starts early enough to see their queries and errors. The loader only starts the plugin when it is installed and active, and it is removed on deactivation. If `mu-plugins` is not writable the plugin still works, but misses what happens before it loads; the settings screen and Site Health say so.

**Queries without a `db.php` drop-in.** On a recorded request the plugin defines `SAVEQUERIES`, which makes `wpdb` time each query and pass it through the `log_query_custom_data` filter. Watchtower keeps a compact record of each query and empties `$wpdb->queries` as it goes, so memory stays flat, unless something else asked for that list (you defined `SAVEQUERIES` yourself, or Query Monitor is active). No database drop-in is installed, so it does not conflict with object-cache, HyperDB or Query Monitor drop-ins. If `SAVEQUERIES` is set to `false` in `wp-config.php`, that choice is respected and queries are not recorded.

**Errors without replacing handlers.** The plugin installs no exception handler. Uncaught exceptions and fatal errors are read at shutdown from what PHP reports, so PHP's error log and WordPress's recovery mode behave exactly as they would without it. Its error handler passes every warning on to the handler that was there before.

**A local buffer, sent later.** A request never waits for the network. At the end of each request its records are appended to a file in a private folder (a randomly named folder in `wp-content/uploads`, protected from web access, or `WATCHTOWER_BUFFER_PATH`). The buffer is sent:

- right after the response, once the visitor already has the page, on servers that support it (PHP-FPM's `fastcgi_finish_request`, LiteSpeed's `litespeed_finish_request`); or
- from WP-Cron, about once a minute, on servers that do not.

Data is compressed and sent in batches of up to 1 MB, a few batches per run, with short timeouts. Only one sender runs at a time.

**Sign-in with the environment token.** The plugin signs in to Watchtower with the environment token you paste from the panel and receives a short-lived session for sending data. The session is renewed about once an hour; each sign-in also fetches the settings you made in the panel and reports the plugin's own settings, the WordPress, PHP and WooCommerce versions, the installed plugins and the WP-Cron health, so the panel can show them. No content and no user data is part of the sign-in.

**Back-off and pause.** If Watchtower cannot be reached, data waits on your site (up to 10 MB or 6 hours by default) and sending backs off from 30 seconds up to 10 minutes. A `Retry-After` answer is honoured. If collection is paused for the environment in the panel, the plugin stops collecting, drops what was waiting, and checks back later. If the token is refused, nothing is collected until it is replaced. If the plugin's own code fails repeatedly (10 times within 10 minutes), it switches itself off for an hour so your site is never affected.

**Overhead.** On a WooCommerce test store, a fully recorded page took 2 to 4 ms longer, and a request left out by sampling less than 0.5 ms.

## Requirements

- WordPress 6.2 or newer
- PHP 7.4 or newer (PHP 7.4 to 8.5 are tested)
- A writable `wp-content/uploads` folder, or a writable folder set with `WATCHTOWER_BUFFER_PATH`
- Outgoing HTTPS from the server to `api.watchtowers.cloud` and the ingest address it returns
- A Watchtower account with a WordPress application

## Installation

1. In the [Watchtower panel](https://app.watchtowers.cloud), create a WordPress application and copy the token of its environment.
2. In WordPress, go to **Plugins → Add New → Upload Plugin**, upload `watchtower-apm-X.Y.Z.zip` and activate it. On multisite, network-activate it.
3. Paste the token in **Settings → Watchtower** (on multisite, **Network Admin → Settings → Watchtower**) and save.
4. Click **Test connection and sync settings** to check that the site can reach Watchtower.

Nothing is collected or sent until a token is set.

To keep the token out of the database, define it in `wp-config.php` instead:

```php
define('WATCHTOWER_TOKEN', 'your-environment-token');
```

## Configuration

Every setting can be changed in up to four places. From weakest to strongest:

1. **Default**: the value the plugin ships with.
2. **Settings screen**: Settings → Watchtower on the site.
3. **Watchtower panel**: the environment's settings in Watchtower, fetched at each sign-in.
4. **Constant**: a constant in `wp-config.php`, or an environment variable of the same name.

A stronger place wins. The settings screen shows next to each setting where its value comes from, and locks fields that are set by the panel or by a constant.

Two exceptions:

- **Privacy settings from the panel can only be stricter.** For logged-in users, IP address, form data and code around errors, the panel's value is used only when it sends less than the site's own choice.
- **The panel can be turned off.** Untick *Let the Watchtower panel change these settings*, or set `WATCHTOWER_REMOTE_SETTINGS` to `false`, and only the site's screen and constants count.

### Settings

| Setting | Constant / environment variable | Default | Values | Panel |
| --- | --- | --- | --- | --- |
| Environment token | `WATCHTOWER_TOKEN` | *(empty)* | Token from the panel | – |
| Settings from the panel | `WATCHTOWER_REMOTE_SETTINGS` | `true` | `true`, `false` | – |
| Request sample rate | `WATCHTOWER_REQUEST_SAMPLE_RATE` | `1` | `0` to `1` | ✓ |
| Error sample rate (requests left out) | `WATCHTOWER_EXCEPTION_SAMPLE_RATE` | `1` | `0` to `1` | ✓ |
| Cron sample rate | `WATCHTOWER_SCHEDULED_TASK_SAMPLE_RATE` | `1` | `0` to `1` | ✓ |
| Leave out queries | `WATCHTOWER_IGNORE_QUERIES` | `false` | `true`, `false` | ✓ |
| Leave out outgoing HTTP | `WATCHTOWER_IGNORE_OUTGOING_REQUESTS` | `false` | `true`, `false` | ✓ |
| Leave out PHP warnings | `WATCHTOWER_IGNORE_WARNINGS` | `false` | `true`, `false` | ✓ |
| Leave out admin heartbeat | `WATCHTOWER_IGNORE_HEARTBEAT` | `false` | `true`, `false` | ✓ |
| Ignored paths | `WATCHTOWER_IGNORE_PATHS` | *(none)* | Path prefixes | ✓ |
| Ignored plugins and themes | `WATCHTOWER_IGNORE_PLUGINS` | *(none)* | Folder names | ✓ |
| Queries kept per request | `WATCHTOWER_QUERY_LIMIT` | `2000` | `0` to `100000` | ✓ |
| Logged-in users | `WATCHTOWER_USER_DETAILS` | `id_role` | `none`, `id`, `id_role`, `name`, `full` | ✓ stricter only |
| Visitor IP address | `WATCHTOWER_IP` | `network` | `none`, `network`, `full` | ✓ stricter only |
| Form data | `WATCHTOWER_REQUEST_BODIES` | `false` | `true`, `false` | ✓ stricter only |
| Code around errors | `WATCHTOWER_CAPTURE_SOURCE_CODE` | `true` | `true`, `false` | ✓ stricter only |
| Hidden form fields | `WATCHTOWER_HIDDEN_FIELDS` | see [Privacy](#privacy) | Name fragments | ✓ |
| Trace header | `WATCHTOWER_TRACE_HEADER` | `true` | `true`, `false` | – |
| Browser script | `WATCHTOWER_BROWSER_SCRIPT` | `false` | `true`, `false` | ✓ |
| Buffer size limit (MB) | `WATCHTOWER_BUFFER_MAX_MB` | `10` | `1` to `1000` | – |
| Buffer age limit (hours) | `WATCHTOWER_BUFFER_MAX_HOURS` | `6` | `1` to `1000` | – |
| Watchtower API address | `WATCHTOWER_BASE_URL` | `https://api.watchtowers.cloud` | `http(s)://` URL | – |

What each one does:

- **Sample rates** are fractions from `0` to `1` in constants and percentages on the settings screen. See [Sampling](#sampling).
- **Leave out queries / outgoing HTTP / warnings** stop recording that kind of data. Requests and errors are still recorded.
- **Leave out admin heartbeat** skips the `admin-ajax.php?action=heartbeat` calls that wp-admin makes every 15 to 60 seconds.
- **Ignored paths**: requests whose path starts with one of these prefixes are not recorded at all, for example `/wp-json/my-plugin/ping`.
- **Ignored plugins and themes**: queries, outgoing calls and errors attributed to these plugin or theme folders (for example `wordfence`, or `plugin:wordfence` to be specific) are not recorded.
- **Queries kept per request**: past this number, further queries on the same request are counted but not kept.
- **Trace header**: when a request arrives with a valid W3C `traceparent` header (for example from another service you monitor), it joins that trace.
- **Browser script**: adds the Watchtower browser script to the front end. The plugin asks WP Rocket, LiteSpeed Cache and SiteGround Optimizer not to delay, defer or combine it.
- **Buffer limits**: when sending is not possible, the oldest data beyond these limits is deleted.

Lists (paths, plugins, hidden fields) are separated by commas, spaces or new lines, on the screen as well as in a constant or environment variable. Booleans accept `true`, `false`, `1`, `0`, `yes`, `no`, `on` and `off`.

### Constants only

These have no field on the settings screen:

| Constant | Purpose |
| --- | --- |
| `WATCHTOWER_DISABLED` | `true` stops the plugin completely. See [Turning it off](#turning-it-off). |
| `WATCHTOWER_BUFFER_PATH` | Absolute path of a writable folder for the local buffer, instead of a folder in `wp-content/uploads`. Keep it outside the web root if you can. |
| `WATCHTOWER_SERVER` | Server name shown in Watchtower. Defaults to the host name. Also read from the environment. |
| `WATCHTOWER_DEPLOY` | Release or deploy identifier (for example a Git commit or version), so you can compare releases. Also read from the environment. |
| `WATCHTOWER_BROWSER_KEY` | Browser script key, when you do not want it taken from the panel. |
| `WATCHTOWER_BROWSER_URL` | Address the browser script is loaded from, when you do not want the default. |
| `WATCHTOWER_DEBUG` | `true` writes the plugin's own internal errors to the PHP error log. |

### Example `wp-config.php`

```php
define('WATCHTOWER_TOKEN', 'your-environment-token');
define('WATCHTOWER_REQUEST_SAMPLE_RATE', 0.2);   // record 20% of requests
define('WATCHTOWER_IGNORE_HEARTBEAT', true);
define('WATCHTOWER_IGNORE_PATHS', '/wp-json/my-plugin/ping, /healthz');
define('WATCHTOWER_USER_DETAILS', 'id');
define('WATCHTOWER_DEPLOY', '2026-12-18.1');
```

## Sampling

Each recorded event (request, query, error, log, outgoing call, cron run) counts toward your Watchtower plan. With everything turned on, a typical WooCommerce page produces about 60 to 130 events, mostly queries.

- **Request sample rate** decides what share of web requests is recorded in full.
- **Error sample rate** applies to requests that were left out by request sampling: when such a request ends in a fatal error, an uncaught exception or a database error, it is still reported at this rate, together with the request it happened on. With the default of `1`, no error is missed even at a low request sample rate.
- **Cron sample rate** decides what share of WP-Cron runs is recorded.

The decision is made once per request, before other plugins load. To decide yourself, use the [`watchtower_sample`](#watchtower_sample) filter. Lowering the request sample rate is usually better than leaving out queries, because a sampled request still shows the full picture.

## Privacy

Nothing is sent until a token is set. Data is cleaned **on your site, before it is written to the buffer**, so customer data never leaves the server:

- **SQL**: every literal value (strings, numbers, hex values, comments) is replaced with `?`, and long `IN (...)` lists and bulk inserts are collapsed.
- **URLs**: credentials and fragments are removed; query strings keep their parameter names, not their values (`?order=?&key=?`).
- **Messages, paths and subjects**: email addresses, phone numbers (including Persian and Arabic digits), card-like numbers and strings that look like secrets or API keys are masked.
- **Headers**: only a short list of harmless headers keep their values; cookies, authorization, nonces and all other headers are listed with the value hidden.
- **Form data**: not sent unless you turn on *Form data*. Even then, fields whose names contain a hidden-field fragment are never sent. The default list is `pass`, `pwd`, `token`, `secret`, `key`, `auth`, `nonce`, `card`, `cvv`, `cvc`, `iban`, `ssn`, `otp`, `code`, `mobile` and `phone`; `pass`, `pwd`, `token`, `secret`, `nonce`, `card`, `cvv` and `cvc` are always hidden, whatever the setting.
- **Logged-in users**: ID and role by default. Choose nothing, ID only, ID and display name, or ID, display name and username.
- **IP address**: sent without its last part by default. Choose not to send it, or the full address.
- **Code around errors**: a few lines of plugin, theme and must-use plugin code around each stack frame, never from WordPress core, `wp-config.php` or this plugin. Turn it off with *Code around errors*.
- **Cron**: event arguments are never sent.

Cleaning fails closed: if a value cannot be cleaned (invalid UTF-8, a regular-expression limit), a placeholder is sent instead of the original.

The buffer folder holds only cleaned records, never the token, and denies web access through `.htaccess`, `web.config` and an empty `index.php`. If your server ignores those files (nginx), set `WATCHTOWER_BUFFER_PATH` to a folder outside the web root.

Data is sent to the Watchtower service. See the [terms](https://watchtowers.cloud/terms) and the [privacy policy](https://watchtowers.cloud/privacy).

## Compatibility

- **Query Monitor**: works side by side. When Query Monitor is active, Watchtower leaves `$wpdb->queries` intact for it, and attributes queries correctly through Query Monitor's `db.php` drop-in.
- **WP Crontrol and system cron**: events started with WP Crontrol's *Run now*, by visitors, or by a system cron job calling `wp-cron.php` (with `DISABLE_WP_CRON`) are recorded like any other WP-Cron run. Commands run through WP-CLI are not recorded.
- **Page caches and CDNs** (WP Rocket, LiteSpeed Cache, W3 Total Cache, Cloudflare and others): pages served from a cache never reach PHP, so they are not server requests. Turn on the browser script to see real page views and load times, cached pages included.
- **Object caches and other drop-ins**: no drop-in is installed, so `object-cache.php`, `db.php` and `advanced-cache.php` drop-ins are left alone.
- **Multisite**: network-activate the plugin and configure it once in Network Admin. Settings and the buffer are shared by the network; each request records the site's domain.
- **Shared hosting**: no daemon, no extensions and no shell access needed. Where the server cannot send after the response, data goes out from WP-Cron about once a minute. If WP-Cron is disabled, make sure a system cron job calls `wp-cron.php`.
- **WooCommerce**: storefront, checkout, REST API, admin order screens and Action Scheduler runs through WP-Cron are all covered, and the WooCommerce version is reported to the panel.

## Developer hooks

### `watchtower_record`

Change or drop any record before it is written to the buffer. Return the record (an array) to keep it, or anything else to drop it.

```php
add_filter('watchtower_record', function ($record) {
    // Drop the queries of one plugin.
    if ($record['t'] === 'query' && ($record['component'] ?? '') === 'plugin:my-logger') {
        return null;
    }

    return $record;
});
```

Each record has a type in `t`, such as `request`, `query`, `exception`, `log`, `outgoing-request`, `scheduled-task` or `user`. Queries, outgoing requests, exceptions and logs carry the responsible code in `component`: `plugin:woocommerce`, `theme:storefront`, `mu-plugin:name` or `core`. Records are already cleaned when the filter runs.

### `watchtower_sample`

Decide per request or cron run whether it is recorded. Receives the decision made from the sample rate and the kind of execution (`request` or `schedule`).

```php
add_filter('watchtower_sample', function (bool $sampled, string $kind) {
    if ($kind === 'request' && strpos($_SERVER['REQUEST_URI'] ?? '', '/checkout') === 0) {
        return true; // always record checkout
    }

    return $sampled;
}, 10, 2);
```

The decision is made while must-use plugins load, before regular plugins and themes. Add this filter in a must-use plugin whose file name sorts before `0-watchtower-apm.php`, for example `wp-content/mu-plugins/00-watchtower-sampling.php`.

### `watchtower_user_name`

Change the label sent for the logged-in user. Receives the label chosen by the *Logged-in users* setting, the `WP_User` and the setting's value.

```php
add_filter('watchtower_user_name', function (string $name, WP_User $user, string $mode) {
    return $mode === 'none' ? '' : 'Customer #' . $user->ID;
}, 10, 3);
```

## Turning it off

To stop the plugin completely without deactivating it (for example while you investigate a problem), add this to `wp-config.php`:

```php
define('WATCHTOWER_DISABLED', true);
```

With it, nothing is recorded, sent or scheduled; only the settings screen stays available. Remove the line to turn it back on.

## Troubleshooting

Start with **Settings → Watchtower**. The status box at the top says whether the plugin is collecting and why not, and lists anything that limits what it sees. **Test connection and sync settings** signs in again, fetches the panel's settings and sends what is waiting.

The plugin also adds a test to **Tools → Site Health**:

| Site Health says | Meaning and fix |
| --- | --- |
| *Watchtower APM is not connected* | No token is set. Paste the environment token. |
| *Watchtower APM token was refused* | The token is wrong, or the environment was deleted. Copy the token again from the panel. The plugin checks again later on its own. |
| *Watchtower APM is paused* | Collection is paused in the panel, the plugin switched itself off for an hour after repeated internal errors, or `WATCHTOWER_DISABLED` is set. The message says which. |
| *Watchtower APM cannot write its buffer* | `wp-content/uploads` is not writable. Fix its permissions, or set `WATCHTOWER_BUFFER_PATH` to a writable folder. |
| *Watchtower APM cannot reach Watchtower* | Outgoing connections failed in the last hour. Data is kept and sent once the connection works. Ask your host to allow outgoing HTTPS to `api.watchtowers.cloud`. |
| *Watchtower APM misses some data* | `SAVEQUERIES` is `false` in `wp-config.php` (no queries), or the must-use loader is missing because `wp-content/mu-plugins` is not writable (plugins that load before Watchtower are not seen). |

Other common questions:

- **I don't see every page view.** Cached pages never reach PHP. Turn on the browser script.
- **Data arrives about a minute late.** Your server cannot send after the response, so data goes out from WP-Cron. If WP-Cron is disabled, set up a system cron job for `wp-cron.php`.
- **Something looks wrong with the plugin itself.** Set `WATCHTOWER_DEBUG` to `true` to log its internal errors to the PHP error log, or `WATCHTOWER_DISABLED` to `true` to switch it off.

## Uninstalling

**Deactivating** removes the must-use loader and the scheduled WP-Cron event; settings are kept.

**Deleting** the plugin from the Plugins screen also removes its settings, its saved state and session, and the buffer folder with anything still waiting in it. A folder set with `WATCHTOWER_BUFFER_PATH` is emptied but not deleted. Constants in `wp-config.php` are yours to remove.

## Development

The plugin has no dependencies beyond PHP and WordPress. The test suite runs on plain PHP, without WordPress or a database.

Run the tests with a local PHP:

```bash
php tests/run.php
```

or in Docker, on any PHP version from 7.4 to 8.5:

```bash
docker run --rm --network none -v "$PWD":/p:ro -w /p --entrypoint php php:8.2-cli tests/run.php
```

Build the distributable zip into `build/`:

```bash
bin/build-zip.sh
```

The zip contains a single `watchtower-apm/` folder with only the files that ship; what is left out is listed in [`.distignore`](.distignore).

### Repository layout

| Path | Contents |
| --- | --- |
| `watchtower-apm.php` | Plugin header and bootstrap |
| `uninstall.php` | Clean-up when the plugin is deleted |
| `src/` | Plugin classes: settings, recorder, buffer, sender, admin screen |
| `src/Sensors/` | Queries, errors, outgoing HTTP and WP-Cron |
| `tests/` | Test suite (`tests/run.php`) |
| `bin/` | Build and release scripts |
| `readme.txt` | WordPress.org readme and changelog |

### Branches and releases

Development happens on `1.x`; pull requests target it. CI lints every PHP file and runs the tests on PHP 7.4 to 8.5. Releases are tagged `vX.Y.Z`, and each [GitHub release](https://github.com/watchtowerapm/wordpress-agent/releases) has the installable `watchtower-apm-X.Y.Z.zip` attached.

### Security

Please do not report security issues in public issues. Contact Watchtower support privately instead.

## License

Watchtower APM for WordPress is free software, licensed under the [GNU General Public License v2 or later](https://www.gnu.org/licenses/gpl-2.0.html).
