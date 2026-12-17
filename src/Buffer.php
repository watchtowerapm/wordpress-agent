<?php

namespace Watchtower\WordPress;

/**
 * Records waiting to be sent, on disk, so a request never waits for the network.
 *
 * Each request appends one line: a JSON array of its records. Lines go into `current.ndjson`; once
 * that holds 256 KB or is 10 seconds old, it is renamed to a segment, which the sender reads and
 * deletes. Writers lock the file and check it wasn't renamed under them, so no line is lost or
 * split. The folder holds only cleaned records, never a token, and refuses web access.
 */
final class Buffer
{
    public const SEGMENT_BYTES = 262144;
    public const SEGMENT_SECONDS = 10;
    public const ROTATE_BYTES = 1048576;
    public const LINE_MAX = 8388608;

    /** @var string */
    private $dir;

    /** @var int */
    private $maxBytes;

    /** @var int */
    private $maxAge;

    public function __construct(string $dir, int $maxMegabytes = 10, int $maxHours = 6)
    {
        $this->dir = rtrim($dir, '/\\');
        $this->maxBytes = max(1, $maxMegabytes) * 1048576;
        $this->maxAge = max(1, $maxHours) * 3600;
    }

    public static function forSite(): ?self
    {
        $dir = self::directory();

        return $dir === null ? null : new self($dir, (int) Settings::get('buffer_max_mb'), (int) Settings::get('buffer_max_hours'));
    }

    /**
     * The buffer folder: WATCHTOWER_BUFFER_PATH, or a folder with a random name in uploads, made
     * once and remembered.
     */
    public static function directory(): ?string
    {
        if (defined('WATCHTOWER_BUFFER_PATH') && is_string(WATCHTOWER_BUFFER_PATH) && WATCHTOWER_BUFFER_PATH !== '') {
            return rtrim(WATCHTOWER_BUFFER_PATH, '/\\');
        }

        $state = Settings::state();

        if (! empty($state['buffer_dir']) && is_string($state['buffer_dir'])) {
            return $state['buffer_dir'];
        }

        if (! function_exists('wp_upload_dir')) {
            return null;
        }

        $base = is_multisite() && function_exists('get_main_site_id') && get_current_blog_id() !== get_main_site_id()
            ? null
            : wp_upload_dir(null, false);

        if (! is_array($base) || empty($base['basedir'])) {
            return null;
        }

        $dir = rtrim($base['basedir'], '/\\') . '/watchtower-' . bin2hex(random_bytes(8));
        Settings::updateState(['buffer_dir' => $dir]);

        return $dir;
    }

    public function path(): string
    {
        return $this->dir;
    }

    /** Make the folder and its guards. False when it can't be written. */
    public function prepare(): bool
    {
        if (! is_dir($this->dir) && ! @mkdir($this->dir, 0755, true) && ! is_dir($this->dir)) {
            return false;
        }

        $guards = [
            '.htaccess' => "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
            'web.config' => '<?xml version="1.0"?><configuration><system.webServer><authorization><deny users="*" /></authorization></system.webServer></configuration>' . "\n",
            'index.php' => "<?php\n// Silence.\n",
        ];

        foreach ($guards as $name => $content) {
            if (! is_file($this->dir . '/' . $name)) {
                @file_put_contents($this->dir . '/' . $name, $content);
            }
        }

        return is_writable($this->dir);
    }

    /**
     * Append one request's records. Returns false when nothing was written (folder not writable,
     * buffer full); the caller then drops them.
     *
     * @param list<array<string, mixed>> $records
     */
    public function append(array $records): bool
    {
        if ($records === []) {
            return true;
        }

        $line = json_encode($records, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_PARTIAL_OUTPUT_ON_ERROR | (defined('JSON_INVALID_UTF8_SUBSTITUTE') ? JSON_INVALID_UTF8_SUBSTITUTE : 0));

        if (! is_string($line) || $line === '' || strlen($line) > self::LINE_MAX) {
            return false;
        }

        $current = $this->dir . '/current.ndjson';

        if (! is_dir($this->dir) && ! $this->prepare()) {
            return false;
        }

        for ($try = 0; $try < 3; $try++) {
            $handle = @fopen($current, 'ab');

            if ($handle === false) {
                return false;
            }

            if (! flock($handle, LOCK_EX)) {
                fclose($handle);

                return false;
            }

            // Renamed to a segment while we waited for the lock: write to the new current file.
            $mine = fstat($handle);
            clearstatcache(true, $current);
            $there = @stat($current);

            if ($mine === false || $there === false || $mine['ino'] !== $there['ino']) {
                flock($handle, LOCK_UN);
                fclose($handle);
                continue;
            }

            if ($mine['size'] === 0) {
                @touch($this->dir . '/current.since');
            }

            $written = fwrite($handle, $line . "\n");
            fflush($handle);
            $full = $mine['size'] + strlen($line) + 1 >= self::ROTATE_BYTES;
            flock($handle, LOCK_UN);
            fclose($handle);

            // Without a sender for a while (no WP-Cron, no network), segments still respect the
            // size and age limits.
            if ($full) {
                $this->rotate();
                $this->segments();
            }

            return $written === strlen($line) + 1;
        }

        return false;
    }

    /** Whether there is something worth sending now. */
    public function due(): bool
    {
        if ($this->segments() !== []) {
            return true;
        }

        $current = $this->dir . '/current.ndjson';
        clearstatcache(true, $current);
        $size = @filesize($current);

        if (! $size) {
            return false;
        }

        $since = @filemtime($this->dir . '/current.since');

        return $size >= self::SEGMENT_BYTES || $since === false || time() - $since >= self::SEGMENT_SECONDS;
    }

    /** Turn the current file into a segment, if it has anything. */
    public function rotate(): void
    {
        $current = $this->dir . '/current.ndjson';
        clearstatcache(true, $current);

        if (! @filesize($current)) {
            return;
        }

        $segment = sprintf('%s/segment-%015.4F-%s.ndjson', $this->dir, microtime(true), bin2hex(random_bytes(3)));
        @rename($current, $segment);
        @unlink($this->dir . '/current.since');
    }

    /**
     * Segments ready to send, oldest first. Over the size or age limit, the oldest are deleted.
     *
     * @return list<string>
     */
    public function segments(): array
    {
        $files = glob($this->dir . '/segment-*.ndjson') ?: [];
        sort($files);

        $total = 0;
        $keep = [];
        $now = microtime(true);

        foreach (array_reverse($files) as $file) {
            $size = (int) @filesize($file);
            $age = $now - (float) substr(basename($file), 8, 15);

            if ($total + $size > $this->maxBytes || $age > $this->maxAge) {
                @unlink($file);
                continue;
            }

            $total += $size;
            $keep[] = $file;
        }

        return array_reverse($keep);
    }

    /**
     * A segment's lines, waiting for any writer that still holds it.
     *
     * @return list<string> each a JSON array of records
     */
    public function read(string $segment): array
    {
        $handle = @fopen($segment, 'rb');

        if ($handle === false) {
            return [];
        }

        flock($handle, LOCK_EX);
        $lines = [];

        while (($line = fgets($handle)) !== false) {
            $line = rtrim($line, "\n");

            if ($line !== '' && $line[0] === '[' && substr($line, -1) === ']') {
                $lines[] = $line;
            }
        }

        flock($handle, LOCK_UN);
        fclose($handle);

        return $lines;
    }

    /** Drop everything waiting (when the panel pauses collection, or on uninstall). */
    public function clear(): void
    {
        foreach (array_merge(glob($this->dir . '/segment-*.ndjson') ?: [], [$this->dir . '/current.ndjson', $this->dir . '/current.since']) as $file) {
            @unlink($file);
        }
    }

    /** Remove the folder and everything in it. */
    public function destroy(): void
    {
        foreach (glob($this->dir . '/{,.}*', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }

        @rmdir($this->dir);
    }

    /** A lock that only one sender can hold. Returns the handle, or null when another holds it. */
    public function lock(string $name)
    {
        $handle = @fopen($this->dir . '/' . $name . '.lock', 'c');

        if ($handle === false) {
            return null;
        }

        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return null;
        }

        return $handle;
    }

    /** @param resource $handle */
    public function unlock($handle): void
    {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}
