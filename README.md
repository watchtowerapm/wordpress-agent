# Watchtower APM for WordPress

Server monitoring for WordPress and WooCommerce. It sends requests, queries, errors, outgoing calls and WP-Cron runs straight to Watchtower's ingest, so it works on shared hosting without the Laravel agent. New code, not derived from the Laravel agent; it only speaks the same wire format (`worker-service/internal/consumer/record.go`).

`readme.txt` is the wordpress.org readme: what users see, including every setting and constant.

## How it works

| Part | File |
|---|---|
| Starts first, through a must-use loader written on activation | `src/Lifecycle.php` |
| Decides sampling, wires everything | `src/Plugin.php` |
| One execution per request or cron run; builds records | `src/Recorder.php`, `src/Execution.php` |
| Queries via `SAVEQUERIES` + `log_query_custom_data`, no `db.php` | `src/Sensors/Queries.php` |
| Warnings (as logs), fatals and uncaught exceptions (read from PHP's own fatal error at shutdown, no exception handler) | `src/Sensors/Errors.php` |
| Outgoing HTTP via `http_request_args` / `http_api_debug` | `src/Sensors/Http.php` |
| WP-Cron runs wrapped with first/last callbacks | `src/Sensors/Cron.php` |
| Plugin/theme from file paths (`component`) | `src/Attribution.php` |
| Readable routes (`/product/{product}`, REST patterns) | `src/Route.php` |
| Cleaning on the site: SQL, text, URLs, headers, fields | `src/Redactor.php` |
| Local buffer: append per request, segments, size/age limits | `src/Buffer.php` |
| Sign-in (`/api/agent-auth`), gzip batches, back-off, pause | `src/Sender.php` |
| Settings: default < screen < panel < constant; privacy only stricter from the panel | `src/Settings.php` |
| Settings screen and Site Health | `src/Admin.php` |

Records carry one field the worker doesn't know yet, `component`. The worker drops unknown keys today, so nothing breaks; the panel shows plugin names once the worker stores it (plan §8).

## Tests

```bash
docker run --rm --network none -v "$PWD":/p:ro -w /p --entrypoint php php:8.2-cli tests/run.php
```

`tests/run.php` needs nothing but PHP: unit tests for cleaning, settings, routes, traces, attribution, the buffer (including parallel writers when `pcntl` is there) and the sender against a fake platform. `tests/fake-ingest.php` is a fake platform and ingest for a real WordPress in containers (`php -S 0.0.0.0:8080 fake-ingest.php`, behaviour from `/data/mode.json`).
