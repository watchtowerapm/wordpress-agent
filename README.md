# Watchtower APM for WordPress

Server monitoring for WordPress and WooCommerce with [Watchtower](https://watchtowers.cloud): slow pages, database queries, errors, outgoing calls and WP-Cron runs, each traced to the plugin or theme behind it.

It runs inside WordPress itself, so it works on shared hosting: no server software to install and nothing running in the background.

## Install

1. Create a WordPress app in the [Watchtower panel](https://app.watchtowers.cloud) and copy its environment token.
2. Upload the plugin zip in **Plugins → Add New → Upload Plugin** and activate it.
3. Paste the token in **Settings → Watchtower**.

Settings, sampling, privacy options and `wp-config.php` constants are described in [`readme.txt`](readme.txt) and in the [documentation](https://watchtowers.cloud/docs/wordpress).

## Requirements

- WordPress 6.2 or newer
- PHP 7.4 or newer

## Privacy

Data is cleaned on your site before it is sent: values in SQL become `?`, query-string values, cookies and authorization headers are hidden, and emails, phone numbers, card numbers and secrets are removed from messages. Nothing is sent until you enter a token.

## Tests

```bash
docker run --rm --network none -v "$PWD":/p:ro -w /p --entrypoint php php:8.2-cli tests/run.php
```

## License

GPL v2 or later.
