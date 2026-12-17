<?php
/**
 * Unit tests run without WordPress: the few functions the tested classes call are stood in for
 * here, with options kept in memory.
 */

define('WATCHTOWER_TESTS', true);
define('ABSPATH', '/var/www/html/');
define('WATCHTOWER_APM_VERSION', 'test');
define('WATCHTOWER_APM_FILE', dirname(__DIR__) . '/watchtower-apm.php');
define('WATCHTOWER_APM_DIR', dirname(__DIR__));

require dirname(__DIR__) . '/src/autoload.php';

$GLOBALS['wt_options'] = [];

function get_site_option($name, $default = false) { return $GLOBALS['wt_options'][$name] ?? $default; }
function update_site_option($name, $value) { $GLOBALS['wt_options'][$name] = $value; return true; }
function delete_site_option($name) { unset($GLOBALS['wt_options'][$name]); return true; }
function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags | JSON_UNESCAPED_SLASHES); }
function sanitize_text_field($value) { return trim(strip_tags((string) $value)); }
function is_multisite() { return false; }
function did_action($hook) { return 0; }
function has_filter($hook) { return false; }

final class T
{
    public static $passed = 0;
    public static $failed = [];
    public static $test = '';

    public static function ok($condition, string $what): void
    {
        if ($condition) {
            self::$passed++;
        } else {
            self::$failed[] = self::$test . ': ' . $what;
        }
    }

    public static function same($expected, $actual, string $what): void
    {
        self::ok($expected === $actual, $what . ' (expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . ')');
    }

    public static function tmp(): string
    {
        $dir = sys_get_temp_dir() . '/wt-test-' . bin2hex(random_bytes(4));
        mkdir($dir);

        return $dir;
    }
}

function test(string $name, callable $body): void
{
    T::$test = $name;
    $GLOBALS['wt_options'] = [];
    \Watchtower\WordPress\Settings::flush();

    try {
        $body();
    } catch (\Throwable $e) {
        T::$failed[] = $name . ': threw ' . get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine();
    }
}
