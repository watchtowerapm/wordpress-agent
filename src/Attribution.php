<?php

namespace Watchtower\WordPress;

/**
 * Which plugin, theme or must-use plugin a piece of code belongs to, from its file path.
 *
 * Walking a stack from the inside out, the first frame outside core and outside wpdb (and its
 * subclasses, such as Query Monitor's db.php) names the caller.
 */
final class Attribution
{
    /** @var array<string, array{0: string, 1: string}> */
    private static $cache = [];

    /** @var list<array{0: string, 1: string}>|null prefix => kind */
    private static $roots;

    /** @param list<array{0: string, 1: string}>|null $roots for tests */
    public static function setRoots(?array $roots): void
    {
        self::$roots = $roots;
        self::$cache = [];
        self::$dbFiles = null;
    }

    /**
     * The component for a file: `plugin:woocommerce`, `mu-plugin:foo`, `theme:storefront` or `core`.
     * Our own files are `watchtower`.
     */
    public static function component(string $file): string
    {
        return self::describe($file)[0];
    }

    /** The file relative to the WordPress root, for display. */
    public static function relative(string $file): string
    {
        return self::describe($file)[1];
    }

    /** @return array{0: string, 1: string} component, relative path */
    private static function describe(string $file): array
    {
        if (isset(self::$cache[$file])) {
            return self::$cache[$file];
        }

        if (count(self::$cache) > 2000) {
            self::$cache = [];
        }

        $path = str_replace('\\', '/', $file);
        $component = 'core';

        if (defined('WATCHTOWER_APM_DIR') && strpos($path, str_replace('\\', '/', WATCHTOWER_APM_DIR) . '/') === 0) {
            $component = 'watchtower';
        } else {
            foreach (self::roots() as [$prefix, $kind]) {
                if (strpos($path, $prefix) === 0) {
                    $rest = substr($path, strlen($prefix));
                    $slug = strstr($rest, '/', true);
                    // A single-file plugin or must-use plugin is named after its file.
                    $slug = $slug === false ? preg_replace('/\.php$/', '', $rest) : $slug;
                    $component = $kind . ':' . $slug;
                    break;
                }
            }
        }

        $root = defined('ABSPATH') ? str_replace('\\', '/', ABSPATH) : '';
        $relative = $root !== '' && strpos($path, $root) === 0 ? substr($path, strlen($root)) : $path;

        if ($root === '' || strpos($path, $root) !== 0) {
            // Outside the WordPress folder (content moved elsewhere): keep from wp-content on.
            $at = strpos($path, '/wp-content/');
            $relative = $at === false ? basename($path) : substr($path, $at + 1);
        }

        return self::$cache[$file] = [$component, $relative];
    }

    /** @return list<array{0: string, 1: string}> */
    private static function roots(): array
    {
        if (self::$roots !== null) {
            return self::$roots;
        }

        $roots = [];
        $add = static function ($dir, string $kind) use (&$roots): void {
            if (is_string($dir) && $dir !== '') {
                $roots[] = [rtrim(str_replace('\\', '/', $dir), '/') . '/', $kind];
                $real = realpath($dir);

                if ($real !== false && $real !== $dir) {
                    $roots[] = [rtrim(str_replace('\\', '/', $real), '/') . '/', $kind];
                }
            }
        };

        $add(defined('WPMU_PLUGIN_DIR') ? WPMU_PLUGIN_DIR : null, 'mu-plugin');
        $add(defined('WP_PLUGIN_DIR') ? WP_PLUGIN_DIR : null, 'plugin');

        if (function_exists('get_theme_root')) {
            $add(get_theme_root(), 'theme');
        } elseif (defined('WP_CONTENT_DIR')) {
            $add(WP_CONTENT_DIR . '/themes', 'theme');
        }

        // Longest first, so a plugins folder inside another root still wins.
        usort($roots, static function (array $a, array $b): int {
            return strlen($b[0]) <=> strlen($a[0]);
        });

        // Theme root can depend on filters that are not ready yet: don't keep the result too early.
        if (function_exists('get_theme_root') && did_action('setup_theme')) {
            self::$roots = $roots;
        }

        return $roots;
    }

    /** @var array<string, true>|null */
    private static $dbFiles;

    /** @return array<string, true> files of the classes between wpdb and the active database object */
    private static function dbFiles(): array
    {
        if (self::$dbFiles !== null) {
            return self::$dbFiles;
        }

        $files = [];
        $db = $GLOBALS['wpdb'] ?? null;

        if (is_object($db)) {
            try {
                for ($class = new \ReflectionClass($db); $class !== false && $class->getName() !== 'wpdb'; $class = $class->getParentClass()) {
                    if (is_string($file = $class->getFileName())) {
                        $files[$file] = true;
                    }
                }
            } catch (\Throwable $e) {
                // Nothing to skip.
            }

            self::$dbFiles = $files;
        }

        return $files;
    }

    /**
     * The caller of the code running now: the first frame, from the inside out, that is not core,
     * not ours and not inside wpdb.
     *
     * @param list<array<string, mixed>>|null $frames for tests; defaults to the current stack
     * @return array{component: string, file: string, line: int}
     */
    public static function caller(?array $frames = null): array
    {
        $frames = $frames ?? debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 60);
        $fallback = null;

        foreach ($frames as $frame) {
            if (empty($frame['file'])) {
                continue;
            }

            // A db.php drop-in that extends wpdb (Query Monitor, caching plugins) is not the caller.
            if (isset(self::dbFiles()[(string) $frame['file']])) {
                continue;
            }

            $component = self::component((string) $frame['file']);

            if ($component === 'watchtower') {
                continue;
            }

            if ($component === 'core') {
                $fallback = $fallback ?? $frame;
                continue;
            }

            return ['component' => $component, 'file' => self::relative((string) $frame['file']), 'line' => (int) ($frame['line'] ?? 0)];
        }

        return ['component' => 'core', 'file' => '', 'line' => 0];
    }
}
