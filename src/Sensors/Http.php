<?php

namespace Watchtower\WordPress\Sensors;

use Watchtower\WordPress\Attribution;
use Watchtower\WordPress\Recorder;
use Watchtower\WordPress\Redactor;
use Watchtower\WordPress\Sender;

/**
 * Outgoing calls through the WordPress HTTP API, paired by a key we add to the call's arguments.
 * Calls answered by a `pre_http_request` filter (mocked or cached) never reach the network and are
 * not recorded; neither are our own calls to Watchtower.
 */
final class Http
{
    /** @var array<string, array{start: float, caller: array{component: string, file: string, line: int}, execution: \Watchtower\WordPress\Execution}> */
    private static $pending = [];

    public static function register(): void
    {
        add_filter('http_request_args', [self::class, 'before'], PHP_INT_MAX, 2);
        add_action('http_api_debug', [self::class, 'after'], PHP_INT_MAX, 5);
    }

    /**
     * @param mixed $args
     * @param mixed $url
     * @return mixed
     */
    public static function before($args, $url)
    {
        try {
            if (is_array($args) && ! isset($args['headers'][Sender::INTERNAL_HEADER]) && count(self::$pending) < Recorder::MAX_HTTP) {
                $key = bin2hex(random_bytes(6));
                $args['_watchtower'] = $key;
                self::$pending[$key] = ['start' => microtime(true), 'caller' => Attribution::caller(), 'execution' => Recorder::$current];
            }
        } catch (\Throwable $e) {
            Recorder::failed($e);
        }

        return $args;
    }

    /**
     * @param mixed $response
     * @param mixed $context
     * @param mixed $class
     * @param mixed $args
     * @param mixed $url
     */
    public static function after($response, $context, $class, $args, $url): void
    {
        try {
            $key = is_array($args) && isset($args['_watchtower']) ? (string) $args['_watchtower'] : '';

            if ($context !== 'response' || ! isset(self::$pending[$key])) {
                return;
            }

            $call = self::$pending[$key];
            unset(self::$pending[$key]);

            $execution = $call['execution'];

            if (Recorder::ignored($call['caller']['component']) || $execution->counts['outgoing_requests'] >= Recorder::MAX_HTTP) {
                return;
            }

            $host = strtolower((string) parse_url((string) $url, PHP_URL_HOST));
            $body = is_array($args) && isset($args['body']) ? $args['body'] : '';
            $status = 0;
            $size = 0;

            if (is_array($response) && ! is_wp_error($response)) {
                $status = (int) wp_remote_retrieve_response_code($response);
                $size = strlen((string) wp_remote_retrieve_body($response));
            }

            $execution->counts['outgoing_requests']++;

            Recorder::add(Recorder::base('outgoing-request', 1, md5($host), $call['start'], $execution) + [
                'host' => substr($host, 0, 255),
                'method' => strtoupper(is_array($args) && isset($args['method']) ? (string) $args['method'] : 'GET'),
                'url' => Redactor::url((string) $url),
                'duration' => max(0, (int) round((microtime(true) - $call['start']) * 1e6)),
                'request_size' => is_string($body) ? strlen($body) : (is_array($body) ? strlen(http_build_query($body)) : 0),
                'response_size' => $size,
                'status_code' => $status,
                'component' => $call['caller']['component'],
            ]);
        } catch (\Throwable $e) {
            Recorder::failed($e);
        }
    }

    public static function reset(): void
    {
        self::$pending = [];
    }
}
