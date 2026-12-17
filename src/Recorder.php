<?php

namespace Watchtower\WordPress;

use Watchtower\WordPress\Sensors\Cron;
use Watchtower\WordPress\Sensors\Errors;
use Watchtower\WordPress\Sensors\Http;
use Watchtower\WordPress\Sensors\Queries;

/**
 * Holds what this PHP request records and writes it to the buffer at the very end.
 *
 * A sampled request records everything. A request left out by sampling still reports a fatal
 * error, an uncaught exception or a database error, under the exceptions rate, with only its
 * request record around it.
 */
final class Recorder
{
    public const MAX_EXCEPTIONS = 20;
    public const MAX_HTTP = 500;

    /** @var bool */
    public static $active = false;

    /** @var bool */
    public static $sampled = false;

    /** @var bool|null decided at the first failure on an unsampled request */
    private static $exceptionSampled;

    /** @var bool */
    public static $cron = false;

    /** @var Execution the request, or wp-cron.php itself */
    public static $root;

    /** @var Execution the execution events belong to now (a cron run, or the root) */
    public static $current;

    /** @var list<array<string, mixed>> */
    private static $records = [];

    /** @var array<string, float> stage name => when it started */
    private static $stages = [];

    /** @var string|null kept free for a memory-exhausted shutdown */
    private static $reserve;

    /** @var int internal failures in this request */
    public static $failures = 0;

    /** @var bool */
    private static $finished = false;

    /** @var string|null */
    private static $server;

    public static function start(bool $sampled, bool $cron): void
    {
        $start = isset($_SERVER['REQUEST_TIME_FLOAT']) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime(true);
        $trace = null;

        if (! $cron && Settings::get('trace_header')) {
            $trace = Execution::traceFromHeader($_SERVER['HTTP_TRACEPARENT'] ?? null);
        }

        self::$active = true;
        self::$sampled = $sampled;
        self::$cron = $cron;
        self::$root = new Execution($cron ? 'schedule' : 'request', $trace, $start);
        self::$root->preview = $cron ? 'wp-cron.php' : '';
        self::$current = self::$root;
        self::$stages = ['bootstrap' => $start];
        self::$reserve = str_repeat(' ', 32768);

        if (! $cron) {
            self::stageAt('muplugins_loaded', 'before_middleware');
            self::stageAt('wp_loaded', 'action');
            self::stageAt('template_redirect', 'render');
            self::stageAt('admin_head', 'render');
            self::stageAt('rest_pre_echo_response', 'render', true);
            self::stageAt('shutdown', 'terminating');
        }

        Errors::register();

        if ($sampled) {
            if (! Settings::get('ignore_queries')) {
                Queries::register();
            }

            if (! Settings::get('ignore_outgoing_requests')) {
                Http::register();
            }

            if ($cron) {
                Cron::register();
            }

            add_filter('template_include', [self::class, 'template'], PHP_INT_MAX);
            add_filter('rest_dispatch_request', [self::class, 'restRoute'], PHP_INT_MAX, 4);
        }

        // Registered from inside a shutdown function, so it runs after every other one,
        // WordPress's fatal error handler included.
        register_shutdown_function(static function (): void {
            register_shutdown_function([self::class, 'finish']);
        });
    }

    private static function stageAt(string $hook, string $stage, bool $filter = false): void
    {
        $mark = static function ($value = null) use ($stage) {
            if (! isset(self::$stages[$stage])) {
                self::$stages[$stage] = microtime(true);

                if (self::$current === self::$root) {
                    self::$root->stage = $stage;
                }
            }

            return $value;
        };

        $filter ? add_filter($hook, $mark, PHP_INT_MIN) : add_action($hook, $mark, PHP_INT_MIN, 0);
    }

    /** @param mixed $template */
    public static function template($template)
    {
        if (is_string($template)) {
            Route::$template = $template;
        }

        return $template;
    }

    /**
     * @param mixed $result
     * @param mixed $request
     * @param mixed $route
     * @param mixed $handler
     * @return mixed
     */
    public static function restRoute($result, $request, $route, $handler)
    {
        try {
            if (is_string($route)) {
                Route::$restPattern = $route;
            }

            $callback = is_array($handler) ? ($handler['callback'] ?? null) : null;

            if (is_array($callback) && count($callback) === 2) {
                Route::$restHandler = (is_object($callback[0]) ? get_class($callback[0]) : (string) $callback[0]) . '::' . (string) $callback[1];
            } elseif (is_string($callback)) {
                Route::$restHandler = $callback;
            }
        } catch (\Throwable $e) {
            self::failed($e);
        }

        return $result;
    }

    /** Whether failures should be recorded on this request. */
    public static function recordsFailures(): bool
    {
        if (self::$sampled) {
            return true;
        }

        if (self::$exceptionSampled === null) {
            $rate = (float) Settings::get('sample_exceptions');
            self::$exceptionSampled = $rate >= 1 || ($rate > 0 && mt_rand() / mt_getrandmax() < $rate);
        }

        return self::$exceptionSampled;
    }

    /**
     * The fields every record starts with.
     *
     * @return array<string, mixed>
     */
    public static function base(string $type, int $version, string $group, ?float $timestamp = null, ?Execution $execution = null): array
    {
        $execution = $execution ?? self::$current;

        return [
            'v' => $version,
            't' => $type,
            'timestamp' => $timestamp ?? microtime(true),
            'deploy' => self::deploy(),
            'server' => self::serverName(),
            '_group' => $group,
            'trace_id' => $execution->trace,
            'execution_source' => $execution->source,
            'execution_id' => $execution->id,
            'execution_preview' => $execution->preview,
            'execution_stage' => $execution->stage,
            'user' => '',
        ];
    }

    /** @param array<string, mixed> $record */
    public static function add(array $record): void
    {
        self::$records[] = $record;
    }

    /**
     * An exception record. $frames is a PHP trace (getTrace() or debug_backtrace()).
     *
     * @param list<array<string, mixed>> $frames
     */
    public static function exception(string $class, string $message, string $code, string $file, int $line, array $frames, bool $handled, ?string $component = null): void
    {
        $execution = self::$current;

        if ($execution->counts['exceptions'] >= self::MAX_EXCEPTIONS || ! self::recordsFailures()) {
            return;
        }

        $component = $component ?? self::componentOf($file, $frames);

        if (self::ignored($component)) {
            return;
        }

        $message = Redactor::text($message, 10000);
        $relative = $file !== '' ? Attribution::relative($file) : '';

        $execution->counts['exceptions']++;

        if (! $handled) {
            $execution->failed = true;
        }

        if ($execution->exceptionPreview === '') {
            $execution->exceptionPreview = substr($class . ': ' . $message, 0, 255);
        }

        $wpVersion = isset($GLOBALS['wp_version']) ? (string) $GLOBALS['wp_version'] : '';

        self::add(self::base('exception', 3, md5($class . ',' . $code . ',' . $relative . ',' . $line)) + [
            'class' => substr($class, 0, 255),
            'file' => $relative,
            'line' => $line,
            'message' => $message,
            'code' => substr($code, 0, 255),
            'trace' => Frames::serialize($file, $line, $frames, (bool) Settings::get('source_code')),
            'handled' => $handled,
            'php_version' => PHP_VERSION,
            'laravel_version' => $wpVersion,
            'component' => $component,
        ]);
    }

    /**
     * The component behind an exception: the file it was thrown in, or the first plugin or theme
     * in its trace when that file is core.
     *
     * @param list<array<string, mixed>> $frames
     */
    private static function componentOf(string $file, array $frames): string
    {
        $component = $file !== '' ? Attribution::component($file) : 'core';

        if ($component !== 'core') {
            return $component;
        }

        return Attribution::caller($frames)['component'];
    }

    public static function ignored(string $component): bool
    {
        $ignored = Settings::get('ignore_plugins');

        if (! is_array($ignored) || $ignored === []) {
            return false;
        }

        $slug = (string) substr((string) strstr($component, ':'), 1);

        return in_array($component, $ignored, true) || ($slug !== '' && in_array($slug, $ignored, true));
    }

    /** Switch the execution events belong to (cron runs). */
    public static function enter(Execution $execution): void
    {
        self::$current = $execution;
    }

    public static function leave(): void
    {
        self::$current = self::$root;
    }

    /**
     * The very last shutdown function: collect what is left, write the buffer, and send if this
     * is a good moment.
     */
    public static function finish(): void
    {
        if (self::$finished || ! self::$active) {
            return;
        }

        self::$finished = true;
        self::$reserve = null;

        try {
            Errors::shutdown();
            Queries::shutdown();
            Cron::shutdown();

            $records = self::collect();

            if ($records !== []) {
                $buffer = Buffer::forSite();

                if ($buffer !== null) {
                    $buffer->append($records);
                }
            }
        } catch (\Throwable $e) {
            self::failed($e);
        }

        Plugin::afterRequest();
    }

    /**
     * Every record of this request, with the request record and user, after the developer filter.
     *
     * @return list<array<string, mixed>>
     */
    public static function collect(): array
    {
        $root = self::$root;
        $user = self::user();
        $records = self::$records;

        if (! self::$cron && (self::$sampled || $root->counts['exceptions'] > 0)) {
            $request = self::request($user['id']);

            if ($request !== null) {
                $records[] = $request;
            }
        }

        foreach (Errors::logs() as $log) {
            $records[] = $log;
        }

        if ($user['record'] !== null && $records !== []) {
            $records[] = $user['record'];
        }

        $preview = $root->preview;
        $filter = function_exists('has_filter') && has_filter('watchtower_record');
        $out = [];

        foreach ($records as $record) {
            if (self::$cron && $record['execution_id'] === $root->id && in_array($record['t'], ['query', 'outgoing-request'], true)) {
                continue; // wp-cron.php's own work outside any run
            }

            if (isset($record['execution_id']) && $record['execution_id'] === $root->id) {
                $record['execution_preview'] = $preview;
            }

            if (array_key_exists('user', $record) && isset($record['execution_source']) && $record['execution_source'] === 'request') {
                $record['user'] = $user['id'];
            }

            if ($filter) {
                $record = apply_filters('watchtower_record', $record);

                if (! is_array($record) || ! isset($record['t'])) {
                    continue;
                }
            }

            $out[] = $record;
        }

        return $out;
    }

    /** @return array<string, mixed>|null */
    private static function request(string $user): ?array
    {
        $root = self::$root;
        $end = microtime(true);
        $route = Route::current();

        if ($route['kind'] === 'ajax' && Settings::get('ignore_heartbeat') && strpos($route['path'], 'action=heartbeat') !== false) {
            return null;
        }

        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $domain = is_multisite() ? (string) parse_url(home_url(), PHP_URL_HOST) : '';
        $root->preview = $method . ' ' . $route['path'];

        $order = ['bootstrap', 'before_middleware', 'action', 'render', 'terminating'];
        $durations = array_fill_keys($order, 0);
        $marks = self::$stages;

        foreach ($order as $i => $stage) {
            if (! isset($marks[$stage])) {
                continue;
            }

            $next = $end;

            foreach (array_slice($order, $i + 1) as $later) {
                if (isset($marks[$later])) {
                    $next = $marks[$later];
                    break;
                }
            }

            $durations[$stage] = max(0, (int) round(($next - $marks[$stage]) * 1e6));
        }

        $status = http_response_code();
        $context = $root->queriesCut > 0 ? (string) wp_json_encode(['watchtower' => ['queries_not_kept' => $root->queriesCut]]) : '';

        return self::base('request', 1, md5($method . ',' . $domain . ',' . $route['path']), $root->start, $root) + [
            'user' => $user,
            'method' => $method,
            'url' => Redactor::url(self::url()),
            'route_name' => '',
            'route_methods' => [$method],
            'route_domain' => $domain,
            'route_path' => $route['path'],
            'route_action' => substr($route['action'], 0, 255),
            'ip' => Redactor::ip((string) ($_SERVER['REMOTE_ADDR'] ?? ''), (string) Settings::get('ip')),
            'duration' => max(0, (int) round(($end - $root->start) * 1e6)),
            'status_code' => is_int($status) ? $status : 0,
            'request_size' => (int) ($_SERVER['CONTENT_LENGTH'] ?? 0),
            'response_size' => 0,
            'bootstrap' => $durations['bootstrap'],
            'before_middleware' => $durations['before_middleware'],
            'action' => $durations['action'],
            'render' => $durations['render'],
            'after_middleware' => 0,
            'sending' => 0,
            'terminating' => $durations['terminating'],
            'exceptions' => $root->counts['exceptions'],
            'logs' => $root->counts['logs'],
            'queries' => $root->counts['queries'],
            'lazy_loads' => 0,
            'jobs_queued' => 0,
            'mail' => $root->counts['mail'],
            'notifications' => 0,
            'outgoing_requests' => $root->counts['outgoing_requests'],
            'files_read' => 0,
            'files_written' => 0,
            'cache_events' => 0,
            'hydrated_models' => 0,
            'peak_memory_usage' => memory_get_peak_usage(),
            'exception_preview' => $root->exceptionPreview,
            'context' => $context,
            'headers' => (string) wp_json_encode((object) Redactor::headers(self::headers())),
            'payload' => self::payload($method),
        ];
    }

    private static function url(): string
    {
        $https = (! empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
        $host = (string) ($_SERVER['HTTP_HOST'] ?? (string) parse_url(home_url(), PHP_URL_HOST));

        return ($https ? 'https' : 'http') . '://' . preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', $host) . (string) ($_SERVER['REQUEST_URI'] ?? '/');
    }

    /** @return array<string, string> */
    private static function headers(): array
    {
        $headers = [];

        foreach ($_SERVER as $key => $value) {
            if (is_string($key) && strpos($key, 'HTTP_') === 0 && is_string($value)) {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = $value;
            } elseif ($key === 'CONTENT_TYPE' || $key === 'CONTENT_LENGTH') {
                $headers[strtolower(str_replace('_', '-', $key))] = (string) $value;
            }

            if (count($headers) >= 60) {
                break;
            }
        }

        return $headers;
    }

    private static function payload(string $method): string
    {
        if (! Settings::get('request_bodies') || ! in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true) || $_POST === []) {
            return '';
        }

        return substr((string) wp_json_encode(Redactor::fields($_POST, (array) Settings::get('hidden_fields'))), 0, 65535);
    }

    /**
     * The logged-in user, without ever making WordPress check the login itself.
     *
     * @return array{id: string, record: array<string, mixed>|null}
     */
    private static function user(): array
    {
        $mode = (string) Settings::get('user_details');
        $current = $GLOBALS['current_user'] ?? null;

        if ($mode === 'none' || ! $current instanceof \WP_User || ! $current->exists()) {
            return ['id' => '', 'record' => null];
        }

        $id = (string) $current->ID;
        $name = '';
        $username = '';

        if ($mode === 'id_role') {
            $name = implode(', ', array_slice((array) $current->roles, 0, 3));
        } elseif ($mode === 'name' || $mode === 'full') {
            $name = (string) $current->display_name;
            $username = $mode === 'full' ? (string) $current->user_login : '';
        }

        $name = (string) apply_filters('watchtower_user_name', $name, $current, $mode);

        return ['id' => $id, 'record' => [
            'v' => 1,
            't' => 'user',
            'timestamp' => microtime(true),
            'id' => $id,
            'name' => substr($name, 0, 255),
            'username' => substr($username, 0, 255),
        ]];
    }

    public static function serverName(): string
    {
        if (self::$server === null) {
            $name = defined('WATCHTOWER_SERVER') ? (string) WATCHTOWER_SERVER : (string) (getenv('WATCHTOWER_SERVER') ?: gethostname());
            self::$server = substr($name !== '' ? $name : 'wordpress', 0, 100);
        }

        return self::$server;
    }

    public static function deploy(): string
    {
        return defined('WATCHTOWER_DEPLOY') ? substr((string) WATCHTOWER_DEPLOY, 0, 100) : (string) (getenv('WATCHTOWER_DEPLOY') ?: '');
    }

    /** One of our own callbacks failed: count it, never let it reach the site. */
    public static function failed(\Throwable $e): void
    {
        self::$failures++;

        if (defined('WATCHTOWER_DEBUG') && WATCHTOWER_DEBUG) {
            error_log('Watchtower APM: ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
        }
    }

    /** For tests. */
    public static function reset(): void
    {
        self::$active = false;
        self::$sampled = false;
        self::$exceptionSampled = null;
        self::$cron = false;
        self::$records = [];
        self::$stages = [];
        self::$failures = 0;
        self::$finished = false;
        self::$root = new Execution('request');
        self::$current = self::$root;
    }
}
