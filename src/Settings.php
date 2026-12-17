<?php

namespace Watchtower\WordPress;

/**
 * Every setting, resolved from four places in order of strength:
 *
 *   default  <  this site's screen  <  the panel  <  a constant in wp-config.php
 *
 * The panel is skipped when remote settings are switched off (WATCHTOWER_REMOTE_SETTINGS false or
 * on the screen). Privacy settings are the exception: the panel can only make them stricter, never
 * looser, than what the site chose.
 */
final class Settings
{
    public const OPTION_LOCAL = 'watchtower_apm_settings';
    public const OPTION_STATE = 'watchtower_apm_state';
    public const OPTION_SESSION = 'watchtower_apm_session';

    public const DEFAULTS = [
        'token' => '',
        'base_url' => 'https://api.watchtowers.cloud',
        'remote_settings' => true,
        'sample_requests' => 1.0,
        'sample_exceptions' => 1.0,
        'sample_scheduled_tasks' => 1.0,
        'ignore_queries' => false,
        'ignore_outgoing_requests' => false,
        'ignore_warnings' => false,
        'ignore_heartbeat' => false,
        'ignore_paths' => [],
        'ignore_plugins' => [],
        'query_limit' => 2000,
        'user_details' => 'id_role',
        'ip' => 'network',
        'request_bodies' => false,
        'source_code' => true,
        'hidden_fields' => ['pass', 'pwd', 'token', 'secret', 'key', 'auth', 'nonce', 'card', 'cvv', 'cvc', 'iban', 'ssn', 'otp', 'code', 'mobile', 'phone'],
        'trace_header' => true,
        'browser_script' => false,
        'buffer_max_mb' => 10,
        'buffer_max_hours' => 6,
    ];

    /** Constant (and environment variable) for each setting. */
    public const CONSTANTS = [
        'token' => 'WATCHTOWER_TOKEN',
        'base_url' => 'WATCHTOWER_BASE_URL',
        'remote_settings' => 'WATCHTOWER_REMOTE_SETTINGS',
        'sample_requests' => 'WATCHTOWER_REQUEST_SAMPLE_RATE',
        'sample_exceptions' => 'WATCHTOWER_EXCEPTION_SAMPLE_RATE',
        'sample_scheduled_tasks' => 'WATCHTOWER_SCHEDULED_TASK_SAMPLE_RATE',
        'ignore_queries' => 'WATCHTOWER_IGNORE_QUERIES',
        'ignore_outgoing_requests' => 'WATCHTOWER_IGNORE_OUTGOING_REQUESTS',
        'ignore_warnings' => 'WATCHTOWER_IGNORE_WARNINGS',
        'ignore_heartbeat' => 'WATCHTOWER_IGNORE_HEARTBEAT',
        'ignore_paths' => 'WATCHTOWER_IGNORE_PATHS',
        'ignore_plugins' => 'WATCHTOWER_IGNORE_PLUGINS',
        'query_limit' => 'WATCHTOWER_QUERY_LIMIT',
        'user_details' => 'WATCHTOWER_USER_DETAILS',
        'ip' => 'WATCHTOWER_IP',
        'request_bodies' => 'WATCHTOWER_REQUEST_BODIES',
        'source_code' => 'WATCHTOWER_CAPTURE_SOURCE_CODE',
        'hidden_fields' => 'WATCHTOWER_HIDDEN_FIELDS',
        'trace_header' => 'WATCHTOWER_TRACE_HEADER',
        'browser_script' => 'WATCHTOWER_BROWSER_SCRIPT',
        'buffer_max_mb' => 'WATCHTOWER_BUFFER_MAX_MB',
        'buffer_max_hours' => 'WATCHTOWER_BUFFER_MAX_HOURS',
    ];

    /** Panel keys (as the platform sends them today) → our settings. */
    private const REMOTE = [
        'sampling.requests' => 'sample_requests',
        'sampling.exceptions' => 'sample_exceptions',
        'sampling.scheduled_tasks' => 'sample_scheduled_tasks',
        'filtering.ignore_queries' => 'ignore_queries',
        'filtering.ignore_outgoing_requests' => 'ignore_outgoing_requests',
        'filtering.ignore_warnings' => 'ignore_warnings',
        'filtering.ignore_heartbeat' => 'ignore_heartbeat',
        'filtering.ignore_paths' => 'ignore_paths',
        'filtering.ignore_plugins' => 'ignore_plugins',
        'limits.queries' => 'query_limit',
        'privacy.user_details' => 'user_details',
        'privacy.ip' => 'ip',
        'privacy.request_bodies' => 'request_bodies',
        'privacy.source_code' => 'source_code',
        'privacy.hidden_fields' => 'hidden_fields',
        'browser.enabled' => 'browser_script',
    ];

    /** For these, the stricter of the site's value and the panel's wins. Order: strictest first. */
    private const PRIVACY = [
        'user_details' => ['none', 'id', 'id_role', 'name', 'full'],
        'ip' => ['none', 'network', 'full'],
        'request_bodies' => [false, true],
        'source_code' => [false, true],
    ];

    /** @var array<string, mixed>|null */
    private static $resolved;

    /** @var array<string, string> */
    private static $sources = [];

    /** @return mixed */
    public static function get(string $key)
    {
        if (self::$resolved === null) {
            self::resolve();
        }

        return self::$resolved[$key] ?? null;
    }

    /** Where a setting's value comes from: default, site, panel or constant. */
    public static function source(string $key): string
    {
        if (self::$resolved === null) {
            self::resolve();
        }

        return self::$sources[$key] ?? 'default';
    }

    /** @return array<string, mixed> */
    public static function all(): array
    {
        if (self::$resolved === null) {
            self::resolve();
        }

        return self::$resolved;
    }

    public static function flush(): void
    {
        self::$resolved = null;
        self::$sources = [];
    }

    /** @return array<string, mixed> */
    public static function local(): array
    {
        $local = get_site_option(self::OPTION_LOCAL, []);

        return is_array($local) ? $local : [];
    }

    /** @return array<string, mixed> */
    public static function state(): array
    {
        $state = get_site_option(self::OPTION_STATE, []);

        return is_array($state) ? $state : [];
    }

    /** @param array<string, mixed> $changes */
    public static function updateState(array $changes): void
    {
        $state = array_merge(self::state(), $changes);

        foreach ($state as $key => $value) {
            if ($value === null) {
                unset($state[$key]);
            }
        }

        update_site_option(self::OPTION_STATE, $state);
        self::flush();
    }

    /**
     * @param array<string, mixed> $local
     * @param array<string, mixed> $remote the panel's `settings` object, as the sign-in returns it
     * @param array<string, mixed> $constants
     * @return array{0: array<string, mixed>, 1: array<string, string>}
     */
    public static function merge(array $local, array $remote, array $constants): array
    {
        $values = self::DEFAULTS;
        $sources = array_fill_keys(array_keys(self::DEFAULTS), 'default');

        foreach ($local as $key => $value) {
            if (array_key_exists($key, self::DEFAULTS) && ($value = self::cast($key, $value)) !== null) {
                $values[$key] = $value;
                $sources[$key] = 'site';
            }
        }

        $remoteOn = (bool) (self::cast('remote_settings', $constants['remote_settings'] ?? null) ?? $values['remote_settings']);

        if ($remoteOn) {
            foreach (self::REMOTE as $path => $key) {
                [$group, $name] = explode('.', $path);

                if (! isset($remote[$group]) || ! is_array($remote[$group]) || ! array_key_exists($name, $remote[$group])) {
                    continue;
                }

                $value = self::cast($key, $remote[$group][$name]);

                if ($value === null) {
                    continue;
                }

                if (isset(self::PRIVACY[$key])) {
                    $order = self::PRIVACY[$key];
                    $mine = array_search($values[$key], $order, true);
                    $theirs = array_search($value, $order, true);

                    if ($theirs === false || ($mine !== false && $theirs >= $mine)) {
                        continue;
                    }
                }

                $values[$key] = $value;
                $sources[$key] = 'panel';
            }
        }

        foreach ($constants as $key => $value) {
            if (array_key_exists($key, self::DEFAULTS) && ($value = self::cast($key, $value)) !== null) {
                $values[$key] = $value;
                $sources[$key] = 'constant';
            }
        }

        return [$values, $sources];
    }

    /**
     * A value of the setting's type, or null when it can't be one.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function cast(string $key, $value)
    {
        if ($value === null || ! array_key_exists($key, self::DEFAULTS)) {
            return null;
        }

        $default = self::DEFAULTS[$key];

        if (isset(self::PRIVACY[$key]) && is_string($default)) {
            $value = is_string($value) ? strtolower(trim($value)) : null;

            return in_array($value, self::PRIVACY[$key], true) ? $value : null;
        }

        if (is_bool($default)) {
            if (is_bool($value)) {
                return $value;
            }

            if (is_int($value) || is_string($value)) {
                $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

                return $parsed;
            }

            return null;
        }

        if (is_float($default)) {
            if (! is_numeric($value)) {
                return null;
            }

            $value = (float) $value;

            return ($value >= 0 && $value <= 1) ? $value : null;
        }

        if (is_int($default)) {
            if (! is_numeric($value)) {
                return null;
            }

            return max(0, min((int) $value, $key === 'query_limit' ? 100000 : 1000));
        }

        if (is_array($default)) {
            if (is_string($value)) {
                $value = preg_split('/[\s,]+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            }

            if (! is_array($value)) {
                return null;
            }

            $list = [];

            foreach ($value as $item) {
                if (is_scalar($item) && ($item = trim((string) $item)) !== '' && strlen($item) <= 200) {
                    $list[] = $key === 'hidden_fields' ? strtolower($item) : $item;
                }
            }

            return array_values(array_unique(array_slice($list, 0, 100)));
        }

        if ($key === 'base_url') {
            $value = is_string($value) ? rtrim(trim($value), '/') : '';

            return preg_match('#^https?://[^\s/]+#i', $value) ? $value : null;
        }

        return is_scalar($value) ? trim((string) $value) : null;
    }

    private static function resolve(): void
    {
        $constants = [];

        foreach (self::CONSTANTS as $key => $name) {
            if (defined($name)) {
                $constants[$key] = constant($name);
            } elseif (($env = getenv($name)) !== false && $env !== '') {
                $constants[$key] = $env;
            }
        }

        $state = self::state();
        $remote = isset($state['remote']) && is_array($state['remote']) ? $state['remote'] : [];

        [self::$resolved, self::$sources] = self::merge(self::local(), $remote, $constants);

        // The site's own privacy keys are always hidden, whatever was chosen.
        self::$resolved['hidden_fields'] = array_values(array_unique(array_merge(
            ['pass', 'pwd', 'token', 'secret', 'nonce', 'card', 'cvv', 'cvc'],
            self::$resolved['hidden_fields']
        )));
    }
}
