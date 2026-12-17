<?php

namespace Watchtower\WordPress;

/** One request or one cron run, with its trace and counters. */
final class Execution
{
    /** @var string */
    public $trace;

    /** @var string */
    public $id;

    /** @var string request or schedule */
    public $source;

    /** @var string */
    public $preview = '';

    /** @var string */
    public $stage = 'bootstrap';

    /** @var float */
    public $start;

    /** @var array<string, int> */
    public $counts = ['exceptions' => 0, 'logs' => 0, 'queries' => 0, 'outgoing_requests' => 0, 'mail' => 0];

    /** @var string */
    public $exceptionPreview = '';

    /** @var bool whether this execution has an unhandled failure */
    public $failed = false;

    /** @var int queries counted but not kept, past the limit */
    public $queriesCut = 0;

    public function __construct(string $source, ?string $trace = null, ?float $start = null)
    {
        $this->source = $source;
        $this->trace = $trace ?? self::uuid();
        $this->id = self::uuid();
        $this->start = $start ?? microtime(true);
    }

    public static function uuid(): string
    {
        $hex = bin2hex(random_bytes(16));
        $hex[12] = '4';
        $hex[16] = dechex(8 | (hexdec($hex[16]) & 3));

        return self::dashed($hex);
    }

    /** 32 hex digits as a UUID, as tracing-contract.md §2 says. */
    public static function dashed(string $hex): string
    {
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
    }

    /** The trace from a valid W3C traceparent header, or null (tracing-contract.md §1). */
    public static function traceFromHeader(?string $header): ?string
    {
        if (! is_string($header) || ! preg_match('/^00-([0-9a-f]{32})-([0-9a-f]{16})-[0-9a-f]{2}$/', trim($header), $m)) {
            return null;
        }

        if ($m[1] === str_repeat('0', 32) || $m[2] === str_repeat('0', 16)) {
            return null;
        }

        return self::dashed($m[1]);
    }
}
