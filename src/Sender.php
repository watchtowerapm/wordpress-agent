<?php

namespace Watchtower\WordPress;

/**
 * Signs in with the environment token, then sends buffered records to ingest.
 *
 * Runs only after the visitor has the response (fastcgi_finish_request, litespeed_finish_request),
 * in WP-Cron, or on the command line, and never more than one at a time.
 */
final class Sender
{
    public const BATCH_BYTES = 1048576;
    public const BATCHES_PER_RUN = 3;
    public const CONNECT_TIMEOUT = 1;
    public const CALL_TIMEOUT = 3;
    public const RUN_SECONDS = 5;

    /** Header that marks our own calls, so the outgoing-request sensor skips them. */
    public const INTERNAL_HEADER = 'X-Watchtower-Internal';

    /** @var Buffer */
    private $buffer;

    /** @var float */
    private $started = 0.0;

    /** @var callable|null for tests: fn(string $method, string $url, array $headers, string $body): array{status:int, headers:array<string,string>, body:string}|null */
    private $transport;

    public function __construct(Buffer $buffer, ?callable $transport = null)
    {
        $this->buffer = $buffer;
        $this->transport = $transport;
    }

    /**
     * Send what is due. Returns a short word for logs and the settings screen: sent, idle, busy,
     * waiting, paused, failed, unauthorized.
     */
    public function run(bool $force = false): string
    {
        $lock = $this->buffer->lock('send');

        if ($lock === null) {
            return 'busy';
        }

        try {
            return $this->runLocked($force);
        } finally {
            $this->buffer->unlock($lock);
        }
    }

    private function runLocked(bool $force): string
    {
        $this->started = microtime(true);
        $state = $this->backoff();

        if (! $force && $state['next_at'] > time()) {
            return 'waiting';
        }

        if (! $force && ! $this->buffer->due()) {
            return 'idle';
        }

        $this->buffer->rotate();
        $session = $this->session(false);

        if (! is_array($session)) {
            return is_string($session) ? $session : 'failed';
        }

        $sent = 0;
        $retriedAuth = false;

        foreach ($this->buffer->segments() as $segment) {
            $batches = self::batches($this->buffer->read($segment));
            $done = true;

            foreach ($batches as $i => $lines) {
                if ($sent >= self::BATCHES_PER_RUN || microtime(true) - $this->started > self::RUN_SECONDS - self::CALL_TIMEOUT) {
                    $this->keep($segment, $batches, $i);
                    $done = false;
                    break 2;
                }

                $result = $this->ingest($session['ingest_url'], $session['token'], $lines);

                if ($result === 'unauthorized' && ! $retriedAuth) {
                    $retriedAuth = true;
                    $session = $this->session(true);

                    $result = is_array($session) ? $this->ingest($session['ingest_url'], $session['token'], $lines) : 'retry';
                }

                if ($result === 'paused') {
                    return 'paused';
                }

                if ($result === 'retry' || $result === 'unauthorized') {
                    $this->keep($segment, $batches, $i);
                    $this->failed();

                    return 'failed';
                }

                $sent++;
            }

            if ($done) {
                @unlink($segment);
            }
        }

        $this->succeeded();

        if ($sent > 0 && ! empty(Settings::state()['last_error'])) {
            Settings::updateState(['last_error' => null, 'last_error_at' => null]);
        }

        return $sent > 0 ? 'sent' : 'idle';
    }

    /**
     * Lines grouped into batches of at most 1 MB; a single larger line goes alone.
     *
     * @param list<string> $lines
     * @return list<list<string>>
     */
    public static function batches(array $lines): array
    {
        $batches = [];
        $batch = [];
        $size = 0;

        foreach ($lines as $line) {
            $length = strlen($line);

            if ($batch !== [] && $size + $length > self::BATCH_BYTES) {
                $batches[] = $batch;
                $batch = [];
                $size = 0;
            }

            $batch[] = $line;
            $size += $length;
        }

        if ($batch !== []) {
            $batches[] = $batch;
        }

        return $batches;
    }

    /** @param list<string> $lines each a JSON array */
    public static function body(array $lines): string
    {
        $inner = [];

        foreach ($lines as $line) {
            $records = substr($line, 1, -1);

            if ($records !== '') {
                $inner[] = $records;
            }
        }

        return '{"records":[' . implode(',', $inner) . ']}';
    }

    /**
     * One batch to ingest. Returns ok, dropped, retry, unauthorized or paused.
     *
     * @param list<string> $lines
     */
    private function ingest(string $url, string $token, array $lines): string
    {
        $body = gzencode(self::body($lines), 6);

        if ($body === false) {
            return 'dropped';
        }

        $response = $this->call('POST', $url, [
            'Authorization' => 'Bearer ' . $token,
            'Content-Type' => 'application/json',
            'Content-Encoding' => 'gzip',
        ], $body);

        if ($response === null) {
            Settings::updateState(['last_error' => 'network', 'last_error_at' => time()]);

            return 'retry';
        }

        $status = $response['status'];

        if ($status >= 200 && $status < 300) {
            return 'ok';
        }

        if ($status === 401) {
            return 'unauthorized';
        }

        if ($status === 402 || $status === 403) {
            $this->pause($response);

            return 'paused';
        }

        if ($status === 413) {
            if (count($lines) < 2) {
                return 'dropped';
            }

            $half = (int) ceil(count($lines) / 2);

            foreach ([array_slice($lines, 0, $half), array_slice($lines, $half)] as $part) {
                $result = $this->ingest($url, $token, $part);

                if ($result !== 'ok' && $result !== 'dropped') {
                    return $result;
                }
            }

            return 'ok';
        }

        if ($status === 400 || $status === 422) {
            return 'dropped';
        }

        $retryAfter = (int) ($response['headers']['retry-after'] ?? 0);

        if ($retryAfter > 0) {
            $this->setBackoff(time() + min($retryAfter, 600), $this->backoff()['delay']);
        }

        return 'retry';
    }

    /**
     * The saved ingest session, signing in when there is none, it is due for renewal, or $renew.
     * Returns the session, or a word saying why there is none.
     *
     * @return array{token: string, ingest_url: string, refresh_at: int}|string
     */
    public function session(bool $renew)
    {
        $session = get_site_option(Settings::OPTION_SESSION, []);

        if (! $renew && is_array($session) && ! empty($session['token']) && ! empty($session['ingest_url']) && (int) ($session['refresh_at'] ?? 0) > time()) {
            return $session;
        }

        return $this->signIn();
    }

    /**
     * POST /api/agent-auth with the environment token. Also used by "Test connection" and
     * "Sync now". Returns the new session or a word: unauthorized, paused, failed, no-token.
     *
     * @return array{token: string, ingest_url: string, refresh_at: int}|string
     */
    public function signIn()
    {
        $token = (string) Settings::get('token');

        if ($token === '') {
            return 'no-token';
        }

        $response = $this->call('POST', Settings::get('base_url') . '/api/agent-auth', [
            'Authorization' => 'Bearer ' . $token,
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ], (string) wp_json_encode(SiteReport::forSignIn()));

        if ($response === null) {
            Settings::updateState(['last_error' => 'network', 'last_error_at' => time()]);
            $this->failed();

            return 'failed';
        }

        $answer = json_decode($response['body'], true);
        $answer = is_array($answer) ? $answer : [];

        if ($response['status'] === 200 && ! empty($answer['token']) && ! empty($answer['ingest_url'])) {
            $refresh = max(60, min((int) ($answer['refresh_in'] ?? 3300), 86400));
            $session = [
                'token' => (string) $answer['token'],
                'ingest_url' => (string) $answer['ingest_url'],
                'refresh_at' => time() + $refresh,
            ];
            update_site_option(Settings::OPTION_SESSION, $session);

            $changes = [
                'connected_at' => time(),
                'last_error' => null,
                'last_error_at' => null,
                'paused_until' => null,
                'paused_message' => null,
                'unauthorized_until' => null,
            ];

            // A response without settings keeps the ones we already have.
            if (array_key_exists('settings', $answer)) {
                $changes['remote'] = is_array($answer['settings']) ? $answer['settings'] : [];
            }

            if (isset($answer['browser']['key']) && is_string($answer['browser']['key'])) {
                $changes['browser_key'] = substr(trim($answer['browser']['key']), 0, 100);
            }

            // Where the browser script loads from, when the platform says (self-hosted, local); empty: our default.
            if (isset($answer['browser']) && is_array($answer['browser'])) {
                $url = isset($answer['browser']['url']) && is_string($answer['browser']['url']) ? rtrim(trim($answer['browser']['url']), '/') : '';
                $changes['browser_url'] = preg_match('#^https?://[^\s"\'<>]+$#i', $url) ? substr($url, 0, 200) : '';
            }

            Settings::updateState($changes);

            return $session;
        }

        if ($response['status'] === 401) {
            delete_site_option(Settings::OPTION_SESSION);
            $stop = ! empty($answer['stop']);
            Settings::updateState([
                'last_error' => 'unauthorized',
                'last_error_at' => time(),
                // A token the platform doesn't know: ask again in an hour, not on every request.
                'unauthorized_until' => $stop ? time() + 3600 : null,
            ]);

            return 'unauthorized';
        }

        if ($response['status'] === 402 || $response['status'] === 403) {
            $this->pause($response);

            return 'paused';
        }

        Settings::updateState(['last_error' => 'http-' . $response['status'], 'last_error_at' => time()]);
        $this->failed();

        return 'failed';
    }

    /** @param array{status:int, headers:array<string,string>, body:string} $response */
    private function pause(array $response): void
    {
        $answer = json_decode($response['body'], true);
        $answer = is_array($answer) ? $answer : [];
        $wait = max(60, min((int) ($answer['refresh_in'] ?? 60), 86400));

        $this->buffer->clear();
        delete_site_option(Settings::OPTION_SESSION);
        Settings::updateState([
            'paused_until' => time() + $wait,
            'paused_message' => substr(sanitize_text_field((string) ($answer['message'] ?? '')), 0, 300),
        ]);
    }

    /**
     * Keep the unsent part of a segment for next time.
     *
     * @param list<list<string>> $batches
     */
    private function keep(string $segment, array $batches, int $from): void
    {
        $rest = array_merge(...array_slice($batches, $from));
        $tmp = $segment . '.tmp';

        if (@file_put_contents($tmp, implode("\n", $rest) . "\n") !== false) {
            @rename($tmp, $segment);
        }
    }

    /** @return array{next_at: int, delay: int} */
    private function backoff(): array
    {
        $raw = @file_get_contents($this->buffer->path() . '/send.json');
        $state = is_string($raw) ? json_decode($raw, true) : null;

        return [
            'next_at' => (int) ($state['next_at'] ?? 0),
            'delay' => (int) ($state['delay'] ?? 0),
        ];
    }

    private function setBackoff(int $nextAt, int $delay): void
    {
        @file_put_contents($this->buffer->path() . '/send.json', (string) json_encode(['next_at' => $nextAt, 'delay' => $delay]));
    }

    /** 30 seconds, doubling to 10 minutes. */
    private function failed(): void
    {
        $state = $this->backoff();
        $delay = $state['delay'] > 0 ? min($state['delay'] * 2, 600) : 30;
        $this->setBackoff(max($state['next_at'], time() + $delay), $delay);
    }

    private function succeeded(): void
    {
        if ($this->backoff()['delay'] !== 0) {
            $this->setBackoff(0, 0);
        }
    }

    /**
     * @param array<string, string> $headers
     * @return array{status:int, headers:array<string,string>, body:string}|null null on a network failure
     */
    private function call(string $method, string $url, array $headers, string $body): ?array
    {
        $headers['User-Agent'] = 'WatchtowerWordPress/' . WATCHTOWER_APM_VERSION;
        $headers['Watchtower-Server'] = Recorder::serverName();
        $headers[self::INTERNAL_HEADER] = '1';

        $left = self::RUN_SECONDS - (microtime(true) - ($this->started ?: microtime(true)));
        $timeout = max(1.0, min((float) self::CALL_TIMEOUT, $left));

        if ($this->transport !== null) {
            return ($this->transport)($method, $url, $headers, $body);
        }

        $connect = static function ($handle, array $args): void {
            if (isset($args['headers'][self::INTERNAL_HEADER]) && defined('CURLOPT_CONNECTTIMEOUT')) {
                curl_setopt($handle, CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT);
            }
        };
        add_action('http_api_curl', $connect, 10, 2);

        $response = wp_remote_request($url, [
            'method' => $method,
            'headers' => $headers,
            'body' => $body,
            'timeout' => $timeout,
            'redirection' => 0,
            'blocking' => true,
            'user-agent' => $headers['User-Agent'],
            'decompress' => true,
        ]);

        remove_action('http_api_curl', $connect, 10);

        if (is_wp_error($response)) {
            return null;
        }

        $out = [];

        $received = wp_remote_retrieve_headers($response);

        if (is_array($received) || $received instanceof \Traversable) {
            foreach ($received as $name => $value) {
                $out[strtolower((string) $name)] = is_array($value) ? (string) end($value) : (string) $value;
            }
        }

        return [
            'status' => (int) wp_remote_retrieve_response_code($response),
            'headers' => $out,
            'body' => (string) wp_remote_retrieve_body($response),
        ];
    }
}
