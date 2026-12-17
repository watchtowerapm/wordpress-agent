<?php
/**
 * php tests/run.php — exits non-zero on any failure.
 */

require __DIR__ . '/bootstrap.php';

use Watchtower\WordPress\Attribution;
use Watchtower\WordPress\Buffer;
use Watchtower\WordPress\Execution;
use Watchtower\WordPress\Redactor;
use Watchtower\WordPress\Route;
use Watchtower\WordPress\Sender;
use Watchtower\WordPress\Settings;

foreach (glob(__DIR__ . '/unit/*.php') as $file) {
    require $file;
}

// ---------------------------------------------------------------- SQL

test('sql: literals, comments and lists', function () {
    T::same('SELECT * FROM wp_users WHERE user_login = ? OR user_email=? OR ID IN (...?)',
        Redactor::sql("SELECT * FROM wp_users WHERE user_login = \"0912O'x\" OR user_email='it''s\\'a@b.test' OR ID IN (1,2,3) -- 09120000008"), 'mixed literals');
    T::same('SELECT ?', Redactor::sql('SELECT /* buyer9@example.test */ 1'), 'block comment');
    T::same('SELECT a FROM t WHERE b=?', Redactor::sql("SELECT a FROM t WHERE b=1 # 0912 000 0000"), 'hash comment');
    T::same('SELECT * FROM wp_2_posts WHERE id IN (...?) AND p=?', Redactor::sql('SELECT * FROM wp_2_posts WHERE id IN (1, 2,3) AND p=1.5e3'), 'table names keep digits');
    T::same('INSERT INTO t VALUES (...?), …', Redactor::sql("INSERT INTO t VALUES (1,'x',2.5),(2,'y',3),(3,'z',4)"), 'bulk insert');
    T::same("SELECT * FROM t WHERE a = ?", Redactor::sql("SELECT * FROM t WHERE a = '0912000000"), 'broken literal swallowed');
    T::same("SELECT * FROM t WHERE a = ?", Redactor::sql("SELECT * FROM t WHERE a = 'x -- not a comment' "), 'comment marker inside a string');
    T::same('SELECT ? FROM t', Redactor::sql("SELECT 0xDEADBEEF FROM t"), 'hex');
});

test('sql: no leaks in random cut and broken SQL', function () {
    mt_srand(11);
    $fragments = ["\\'", '\\\\', "''", '"', '/*', '*/', '-- ', '#', "\n", ' ', 'SECRET', 'é', '%', '\\', '1'];
    $leaks = 0;
    $slowest = 0.0;

    for ($i = 0; $i < 20000; $i++) {
        $sql = 'SELECT a FROM wp_t WHERE ';

        for ($k = mt_rand(1, 4); $k--;) {
            $value = '';

            for ($j = mt_rand(0, 7); $j--;) {
                $value .= $fragments[array_rand($fragments)];
            }

            $quote = mt_rand(0, 3) ? "'" : '"';
            $sql .= " c=$quote" . addslashes($value) . "$quote " . ['AND', '/* SECRET */ OR', "-- SECRET\n OR", 'OR x=5 AND'][mt_rand(0, 3)];
        }

        $sql = mt_rand(0, 1) ? $sql : substr($sql, 0, mt_rand(1, strlen($sql)));
        $start = microtime(true);
        $out = Redactor::sql($sql);
        $slowest = max($slowest, microtime(true) - $start);
        $leaks += strpos($out, 'SECRET') !== false ? 1 : 0;
    }

    T::same(0, $leaks, 'leaks');
    T::ok($slowest < 0.05, 'slowest under 50 ms');
});

test('sql: huge input is cut first and stays fast', function () {
    foreach (["a\\'b1 ", '\\\\', "'' ", 'x'] as $piece) {
        $sql = "SELECT '" . str_repeat($piece, (int) (8000000 / strlen($piece)));
        $start = microtime(true);
        $out = Redactor::sql($sql);
        T::ok(microtime(true) - $start < 0.2, 'fast for ' . json_encode($piece));
        T::same('SELECT ?', $out, 'swallowed for ' . json_encode($piece));
    }
});

// ---------------------------------------------------------------- Text, URLs, headers, fields

test('text: emails, numbers, secrets', function () {
    T::same('Order by [email] failed', Redactor::text('Order by buyer7@example.test failed'), 'email');
    T::same('Call [number] now', Redactor::text('Call 0912 000 0007 now'), 'phone with spaces');
    T::same('Call [number] now', Redactor::text('Call ۰۹۱۲۰۰۰۰۰۰۷ now'), 'Persian digits');
    T::same('card [number]', Redactor::text('card 4111-1111-1111-1111'), 'card');
    T::same('key [secret] end', Redactor::text('key ' . 'sk_' . 'live_' . str_repeat('Xy7Kq2Lm', 3) . ' end'), 'long token');
    T::same('order 12345 of 2026', Redactor::text('order 12345 of 2026'), 'short numbers stay');
    T::same('bot [secret]', Redactor::text('bot ' . '123456789' . ':AA' . str_repeat('xY3kQ9Lm', 4) . 'Ab'), 'telegram token');
});

test('url: values hidden, names kept', function () {
    T::same('https://example.test/checkout?key=?&order=?&flag', Redactor::url('https://user:pass@example.test/checkout?key=wc_order_abc&order=12&flag#top'), 'query and credentials');
    T::same('/wp-json/wc/v3/orders', Redactor::url('/wp-json/wc/v3/orders'), 'path only');
    T::same('https://api.test/v1/send/[number]', Redactor::url('https://api.test/v1/send/09120000007'), 'number in path');
});

test('headers: only known headers keep values', function () {
    $out = Redactor::headers(['cookie' => 'wordpress_logged_in=x', 'authorization' => 'Bearer x', 'user-agent' => 'Mozilla', 'referer' => 'https://shop.test/cart?coupon=FREE', 'x-wp-nonce' => 'abc']);
    T::same('[hidden]', $out['cookie'], 'cookie');
    T::same('[hidden]', $out['authorization'], 'authorization');
    T::same('[hidden]', $out['x-wp-nonce'], 'nonce');
    T::same('Mozilla', $out['user-agent'], 'user agent');
    T::same('https://shop.test/cart?coupon=?', $out['referer'], 'referer cleaned');
});

test('fields: sensitive keys hidden, nested', function () {
    $out = Redactor::fields(['user_login' => 'ali', 'pwd' => 'hunter2', 'billing' => ['phone' => '0912000', 'city' => 'Tabriz'], 'note' => 'mail me at a@b.test'], ['pwd', 'phone']);
    T::same('ali', $out['user_login'], 'plain');
    T::same('[7 bytes hidden]', $out['pwd'], 'password');
    T::same('[7 bytes hidden]', $out['billing']['phone'], 'nested');
    T::same('Tabriz', $out['billing']['city'], 'nested plain');
    T::same('mail me at [email]', $out['note'], 'text cleaned');
});

test('ip and database errors', function () {
    T::same('192.168.10.0', Redactor::ip('192.168.10.77', 'network'), 'v4 network');
    T::same('2001:db8:85a3::', Redactor::ip('2001:db8:85a3:1:2:3:4:5', 'network'), 'v6 network');
    T::same('', Redactor::ip('192.168.10.77', 'none'), 'none');
    T::same('', Redactor::ip('not an ip', 'full'), 'invalid');
    T::same("Duplicate entry ? for key 'user_email'", Redactor::dbError("Duplicate entry 'buyer@example.test' for key 'user_email'"), 'duplicate entry');
    T::same("You have an error in your SQL syntax; check the manual near ? at line 1", Redactor::dbError("You have an error in your SQL syntax; check the manual near ''buyer@x.test' AND name='Ali Rezaei'' at line 1"), 'syntax error fragment');
    T::same("Table 'wp.wp_missing' doesn't exist", Redactor::dbError("Table 'wp.wp_missing' doesn't exist"), 'table name kept');
    T::same("Unknown column 'foo' in ?", Redactor::dbError("Unknown column 'foo' in 'where clause'"), 'column kept');
});

// ---------------------------------------------------------------- Settings

test('settings: order of strength', function () {
    [$values, $sources] = Settings::merge(['sample_requests' => 0.5, 'ignore_queries' => true], ['sampling' => ['requests' => 0.2]], ['ignore_queries' => 'false']);
    T::same(0.2, $values['sample_requests'], 'panel beats site');
    T::same('panel', $sources['sample_requests'], 'source panel');
    T::same(false, $values['ignore_queries'], 'constant beats site');
    T::same('constant', $sources['ignore_queries'], 'source constant');
    T::same(1.0, $values['sample_exceptions'], 'default');
});

test('settings: remote off ignores the panel', function () {
    [$values] = Settings::merge(['remote_settings' => false], ['sampling' => ['requests' => 0.2]], []);
    T::same(1.0, $values['sample_requests'], 'site switch');
    [$values] = Settings::merge([], ['sampling' => ['requests' => 0.2]], ['remote_settings' => '0']);
    T::same(1.0, $values['sample_requests'], 'constant switch');
});

test('settings: panel only makes privacy stricter', function () {
    [$values, $sources] = Settings::merge(['user_details' => 'id_role', 'ip' => 'none'], ['privacy' => ['user_details' => 'full', 'ip' => 'full']], []);
    T::same('id_role', $values['user_details'], 'looser user details refused');
    T::same('none', $values['ip'], 'looser ip refused');
    T::same('site', $sources['user_details'], 'source stays site');
    [$values] = Settings::merge(['user_details' => 'full', 'request_bodies' => true], ['privacy' => ['user_details' => 'none', 'request_bodies' => false]], []);
    T::same('none', $values['user_details'], 'stricter accepted');
    T::same(false, $values['request_bodies'], 'stricter bodies accepted');
    [$values] = Settings::merge([], ['privacy' => ['user_details' => 'hacked']], []);
    T::same('id_role', $values['user_details'], 'unknown value ignored');
});

test('settings: casting', function () {
    T::same(null, Settings::cast('sample_requests', 1.5), 'rate above 1');
    T::same(0.25, Settings::cast('sample_requests', '0.25'), 'rate from string');
    T::same(['/wp-json/ping', '/healthz'], Settings::cast('ignore_paths', "/wp-json/ping\n/healthz, /healthz"), 'list from text');
    T::same(null, Settings::cast('base_url', 'javascript:alert(1)'), 'bad url');
    T::same('https://api.example.test', Settings::cast('base_url', 'https://api.example.test/'), 'url trimmed');
    T::same(true, Settings::cast('ignore_queries', 'yes'), 'bool from yes');
    T::same(null, Settings::cast('ignore_queries', 'maybe'), 'bool from junk');
});

// ---------------------------------------------------------------- Routes, traces, attribution

test('route: REST patterns', function () {
    T::same('/wc/v3/products/{id}', Route::restPattern('/wc/v3/products/(?P<id>[\d]+)'), 'named group');
    T::same('/wc/v3/orders/{order_id}/notes/{id}', Route::restPattern('/wc/v3/orders/(?P<order_id>[\d]+)/notes/(?P<id>[\d]+)'), 'two groups');
    T::same('/wp/v2/posts/{parent}/revisions', Route::restPattern('/wp/v2/posts/(?P<parent>[\d]+)/revisions'), 'core route');
    T::same('/wp/v2/templates/{id}', Route::restPattern('/wp/v2/templates/(?P<id>([^\/:<>\*\?"\|]+(?:\/[^\/:<>\*\?"\|]+)?)[\/\w%-]+)'), 'nested groups');
    T::same('/wc/store/v1/cart', Route::restPattern('/wc/store/v1/cart'), 'plain');
});

test('trace header', function () {
    T::same('0af76519-16cd-43dd-8448-eb211c80319c', Execution::traceFromHeader('00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01'), 'valid');
    T::same(null, Execution::traceFromHeader('01-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01'), 'version');
    T::same(null, Execution::traceFromHeader('00-00000000000000000000000000000000-b7ad6b7169203331-01'), 'zero trace');
    T::same(null, Execution::traceFromHeader('00-0AF7651916CD43DD8448EB211C80319C-b7ad6b7169203331-01'), 'uppercase');
    T::ok((bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', Execution::uuid()), 'uuid v4');
});

test('attribution', function () {
    Attribution::setRoots([
        ['/var/www/html/wp-content/mu-plugins/', 'mu-plugin'],
        ['/var/www/html/wp-content/plugins/', 'plugin'],
        ['/var/www/html/wp-content/themes/', 'theme'],
    ]);
    T::same('plugin:woocommerce', Attribution::component('/var/www/html/wp-content/plugins/woocommerce/includes/a.php'), 'plugin');
    T::same('plugin:hello', Attribution::component('/var/www/html/wp-content/plugins/hello.php'), 'single-file plugin');
    T::same('theme:storefront', Attribution::component('/var/www/html/wp-content/themes/storefront/functions.php'), 'theme');
    T::same('mu-plugin:cache', Attribution::component('/var/www/html/wp-content/mu-plugins/cache.php'), 'mu-plugin');
    T::same('core', Attribution::component('/var/www/html/wp-includes/post.php'), 'core');
    T::same('watchtower', Attribution::component(WATCHTOWER_APM_DIR . '/src/Recorder.php'), 'ours');
    T::same('wp-content/plugins/woocommerce/includes/a.php', Attribution::relative('/var/www/html/wp-content/plugins/woocommerce/includes/a.php'), 'relative');

    $caller = Attribution::caller([
        ['file' => WATCHTOWER_APM_DIR . '/src/Sensors/Queries.php', 'line' => 1],
        ['file' => '/var/www/html/wp-includes/class-wpdb.php', 'line' => 2, 'class' => 'wpdb', 'function' => 'query'],
        ['file' => '/var/www/html/wp-includes/option.php', 'line' => 3, 'class' => 'wpdb', 'function' => 'get_row'],
        ['file' => '/var/www/html/wp-content/plugins/woocommerce/includes/a.php', 'line' => 44, 'function' => 'get_option'],
        ['file' => '/var/www/html/wp-content/themes/storefront/functions.php', 'line' => 5],
    ]);
    T::same(['component' => 'plugin:woocommerce', 'file' => 'wp-content/plugins/woocommerce/includes/a.php', 'line' => 44], $caller, 'first plugin from the inside');
    T::same('core', Attribution::caller([['file' => '/var/www/html/wp-includes/a.php', 'line' => 1]])['component'], 'core only');
    Attribution::setRoots(null);
});

test('errors: PHP text trace back into frames', function () {
    $frames = \Watchtower\WordPress\Sensors\Errors::parseTrace("#0 /var/www/html/wp-includes/class-wp-hook.php(341): {closure}('')\n#1 /var/www/html/wp-includes/plugin.php(522): WP_Hook->do_action(Array)\n#2 [internal function]: Foo\\Bar::baz()\n#3 {main}\n  thrown");
    T::same(3, count($frames), 'three frames');
    T::same(['function' => '{closure}', 'file' => '/var/www/html/wp-includes/class-wp-hook.php', 'line' => 341], $frames[0], 'closure');
    T::same('WP_Hook', $frames[1]['class'] ?? null, 'class');
    T::same('->', $frames[1]['type'] ?? null, 'type');
    T::same(['function' => 'baz', 'class' => 'Foo\\Bar', 'type' => '::'], $frames[2], 'internal');
});

// ---------------------------------------------------------------- Buffer

test('buffer: append, rotate, read', function () {
    $dir = T::tmp();
    $buffer = new Buffer($dir);
    T::ok($buffer->prepare(), 'prepare');
    T::ok(is_file($dir . '/.htaccess') && is_file($dir . '/index.php') && is_file($dir . '/web.config'), 'guards');
    T::ok($buffer->append([['t' => 'query', 'sql' => 'SELECT ?']]), 'append 1');
    T::ok($buffer->append([['t' => 'request'], ['t' => 'user']]), 'append 2');
    T::ok(! $buffer->due(), 'not due right away');
    touch($dir . '/current.since', time() - 11);
    T::ok($buffer->due(), 'due after 10 s');
    $buffer->rotate();
    $segments = $buffer->segments();
    T::same(1, count($segments), 'one segment');
    $lines = $buffer->read($segments[0]);
    T::same(2, count($lines), 'two lines');
    T::same('{"records":[{"t":"query","sql":"SELECT ?"},{"t":"request"},{"t":"user"}]}', Sender::body($lines), 'body');
    $buffer->destroy();
    T::ok(! is_dir($dir), 'destroyed');
});

test('buffer: size and age limits drop the oldest', function () {
    $dir = T::tmp();
    $buffer = new Buffer($dir, 1, 1);
    $buffer->prepare();
    $big = str_repeat('x', 400000);

    for ($i = 0; $i < 4; $i++) {
        $buffer->append([['t' => 'log', 'message' => $big . $i]]);
        $buffer->rotate();
        usleep(2000);
    }

    $segments = $buffer->segments();
    T::same(2, count($segments), 'kept within 1 MB');
    T::ok(strpos(implode('', $buffer->read(end($segments))), $big . '3') !== false, 'newest kept');

    $old = sprintf('%s/segment-%015.4F-aaaaaa.ndjson', $dir, microtime(true) - 7200);
    file_put_contents($old, "[{}]\n");
    T::ok(! in_array($old, $buffer->segments(), true) && ! is_file($old), 'over 1 hour dropped');
    $buffer->destroy();
});

test('buffer: parallel writers lose nothing', function () {
    if (! function_exists('pcntl_fork')) {
        T::ok(true, 'skipped without pcntl');

        return;
    }

    $dir = T::tmp();
    $buffer = new Buffer($dir);
    $buffer->prepare();
    $children = [];

    for ($c = 0; $c < 4; $c++) {
        $pid = pcntl_fork();

        if ($pid === 0) {
            for ($i = 0; $i < 300; $i++) {
                (new Buffer($dir))->append([['t' => 'log', 'c' => $c, 'i' => $i]]);
            }
            exit(0);
        }

        $children[] = $pid;
    }

    for ($r = 0; $r < 30; $r++) {
        $buffer->rotate();
        usleep(3000);
    }

    foreach ($children as $pid) {
        pcntl_waitpid($pid, $status);
    }

    $buffer->rotate();
    $count = 0;

    foreach ($buffer->segments() as $segment) {
        foreach ($buffer->read($segment) as $line) {
            $count += json_decode($line, true) ? 1 : 0;
        }
    }

    T::same(1200, $count, 'every line once, none split');
    $buffer->destroy();
});

// ---------------------------------------------------------------- Sender

/** A fake platform and ingest. */
function fake(array &$log, array $ingest = [202], array $auth = [200]): callable
{
    return static function (string $method, string $url, array $headers, string $body) use (&$log, &$ingest, &$auth): ?array {
        $isAuth = substr($url, -15) === '/api/agent-auth';
        $log[] = ['url' => $url, 'headers' => $headers, 'body' => $isAuth ? $body : gzdecode($body)];
        $status = $isAuth ? (count($auth) > 1 ? array_shift($auth) : $auth[0]) : (count($ingest) > 1 ? array_shift($ingest) : $ingest[0]);

        if ($status === 0) {
            return null;
        }

        $answers = [
            'auth200' => ['token' => 'ingest-token', 'expires_in' => 3600, 'refresh_in' => 3300, 'ingest_url' => 'https://ingest.test/api/ingest', 'settings' => ['sampling' => ['requests' => 0.5]], 'browser' => ['key' => 'pk_test', 'url' => 'http://localhost:3005/']],
            'auth401' => ['message' => 'Unauthorized', 'stop' => true],
            'any403' => ['message' => 'Paused in the panel', 'stop' => true, 'refresh_in' => 120],
        ];
        $key = ($isAuth ? 'auth' : 'any') . $status;
        $answer = $answers[$key] ?? $answers['any' . $status] ?? ['message' => 'x'];

        return ['status' => $status, 'headers' => $status === 503 ? ['retry-after' => '60'] : [], 'body' => (string) json_encode($answer)];
    };
}

function filled(int $lines = 3): Buffer
{
    $buffer = new Buffer(T::tmp());
    $buffer->prepare();

    for ($i = 0; $i < $lines; $i++) {
        $buffer->append([['t' => 'query', 'i' => $i]]);
    }

    $buffer->rotate();

    return $buffer;
}

test('sender: signs in, sends gzip, applies panel settings', function () {
    update_site_option(Settings::OPTION_LOCAL, ['token' => 'env-token']);
    $log = [];
    $buffer = filled();
    T::same('sent', (new Sender($buffer, fake($log)))->run(), 'result');
    T::same(2, count($log), 'auth then ingest');
    T::same('Bearer env-token', $log[0]['headers']['Authorization'], 'auth with environment token');
    T::ok(strpos($log[0]['body'], '"app_settings"') !== false, 'reports its settings');
    T::same('Bearer ingest-token', $log[1]['headers']['Authorization'], 'ingest with session token');
    T::same('gzip', $log[1]['headers']['Content-Encoding'], 'gzip');
    T::same('1', $log[1]['headers'][Sender::INTERNAL_HEADER], 'marked internal');
    T::same(3, count(json_decode($log[1]['body'], true)['records']), 'all records');
    T::same([], $buffer->segments(), 'segment deleted');
    T::same(0.5, Settings::get('sample_requests'), 'panel rate applied');
    T::same('pk_test', Settings::state()['browser_key'] ?? null, 'browser key kept');
    T::same('http://localhost:3005', Settings::state()['browser_url'] ?? null, 'browser script address kept, without trailing slash');
    $buffer->destroy();
});

test('sender: 401 from ingest signs in again once', function () {
    update_site_option(Settings::OPTION_LOCAL, ['token' => 'env-token']);
    $log = [];
    $buffer = filled();
    T::same('sent', (new Sender($buffer, fake($log, [401, 202])))->run(), 'result');
    T::same(4, count($log), 'auth, ingest 401, auth, ingest');
    $buffer->destroy();
});

test('sender: unknown token stops asking for an hour', function () {
    update_site_option(Settings::OPTION_LOCAL, ['token' => 'bad']);
    $log = [];
    $buffer = filled();
    T::same('unauthorized', (new Sender($buffer, fake($log, [202], [401])))->run(), 'result');
    T::ok((int) (Settings::state()['unauthorized_until'] ?? 0) > time() + 3000, 'waits an hour');
    T::same(1, count($buffer->segments()), 'data kept');
    $buffer->destroy();
});

test('sender: paused by the panel drops the buffer', function () {
    update_site_option(Settings::OPTION_LOCAL, ['token' => 'env-token']);
    $log = [];
    $buffer = filled();
    T::same('paused', (new Sender($buffer, fake($log, [403])))->run(), 'result');
    T::same([], $buffer->segments(), 'buffer dropped');
    T::ok((int) (Settings::state()['paused_until'] ?? 0) >= time() + 119, 'paused for refresh_in');
    T::same('Paused in the panel', Settings::state()['paused_message'] ?? null, 'message');
    $buffer->destroy();
});

test('sender: 503 keeps data and backs off', function () {
    update_site_option(Settings::OPTION_LOCAL, ['token' => 'env-token']);
    $log = [];
    $buffer = filled();
    $sender = new Sender($buffer, fake($log, [503]));
    T::same('failed', $sender->run(), 'result');
    T::same(1, count($buffer->segments()), 'data kept');
    T::same('waiting', $sender->run(), 'waits');
    $state = json_decode((string) file_get_contents($buffer->path() . '/send.json'), true);
    T::ok($state['next_at'] >= time() + 55, 'Retry-After respected');
    $buffer->destroy();
});

test('sender: network failure keeps data', function () {
    update_site_option(Settings::OPTION_LOCAL, ['token' => 'env-token']);
    $log = [];
    $buffer = filled();
    T::same('failed', (new Sender($buffer, fake($log, [0])))->run(), 'result');
    T::same(1, count($buffer->segments()), 'data kept');
    $buffer->destroy();
});

test('sender: 413 splits, 422 drops', function () {
    update_site_option(Settings::OPTION_LOCAL, ['token' => 'env-token']);
    $log = [];
    $buffer = filled(4);
    T::same('sent', (new Sender($buffer, fake($log, [413, 202, 202])))->run(), '413 result');
    T::same(4, count($log), 'auth, whole, two halves');
    T::same([], $buffer->segments(), 'all sent');
    $buffer->destroy();

    $log = [];
    $buffer = filled();
    T::same('sent', (new Sender($buffer, fake($log, [422])))->run(), '422 result');
    T::same([], $buffer->segments(), 'dropped');
    $buffer->destroy();
});

test('sender: batches of 1 MB, at most 3 per run', function () {
    update_site_option(Settings::OPTION_LOCAL, ['token' => 'env-token']);
    $line = '[' . json_encode(['t' => 'log', 'm' => str_repeat('y', 600000)]) . ']';
    T::same(3, count(Sender::batches([$line, $line, $line])), 'one line per batch over 1 MB');

    $buffer = new Buffer(T::tmp(), 20);
    $buffer->prepare();

    for ($i = 0; $i < 5; $i++) {
        $buffer->append([['t' => 'log', 'm' => str_repeat('y', 600000)]]);
    }

    $buffer->rotate();
    $log = [];
    (new Sender($buffer, fake($log)))->run();
    T::same(4, count($log), 'auth and 3 batches');
    $left = 0;

    foreach ($buffer->segments() as $segment) {
        $left += count($buffer->read($segment));
    }

    T::same(2, $left, 'rest kept for next time');
    $buffer->destroy();
});

test('sender: nothing without a token', function () {
    $log = [];
    $buffer = filled();
    T::same('no-token', (new Sender($buffer, fake($log)))->run(), 'result');
    T::same(0, count($log), 'no call');
    $buffer->destroy();
});

// ----------------------------------------------------------------

echo T::$passed . ' passed, ' . count(T::$failed) . " failed\n";

foreach (T::$failed as $failure) {
    echo '  FAIL ' . $failure . "\n";
}

exit(T::$failed === [] ? 0 : 1);
