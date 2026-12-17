<?php

declare(strict_types=1);

namespace Sediment\Monolog;

/**
 * A Monolog record (as Monolog 2's array or Monolog 3's `LogRecord::toArray()`) as a sediment
 * event: `t`, `level`, `msg`, `trace` and `attrs`. The channel, the context and the extra become
 * attributes (the context's win over the extra's), an exception becomes `exception.class`,
 * `exception.message`, `exception.code`, `exception.file`, `exception.line`, `exception.trace`
 * and `exception.previous`, and the first of `trace`, `trace_id`, `request_id`, `req` (or the
 * UidProcessor's `uid` in extra) becomes the trace.
 */
final class Event
{
    private const TRACE_KEYS = ['trace', 'trace_id', 'request_id', 'req'];
    private const DEPTH = 8;
    private const ITEMS = 500;

    /**
     * @param array<string, mixed> $record
     * @param array<string, mixed> $resource what every event says besides its own: `instance`
     *                                       fills the instance, other keys are attributes the
     *                                       event lacks (for the TCP intake, which has no batch)
     * @return array<string, mixed>
     */
    public static function fromRecord(array $record, Filter $filter, array $resource = []): array
    {
        $time = $record['datetime'] ?? null;
        $event = [
            't' => $time instanceof \DateTimeInterface ? $time->format('Y-m-d\TH:i:s.uP') : (new \DateTimeImmutable())->format('Y-m-d\TH:i:s.uP'),
            'level' => strtolower((string) ($record['level_name'] ?? 'info')),
            'msg' => $filter->text((string) ($record['message'] ?? '')),
        ];
        $attrs = ['channel' => (string) ($record['channel'] ?? '')];
        $trace = null;
        foreach (['context', 'extra'] as $part) {
            foreach ((array) ($record[$part] ?? []) as $key => $value) {
                if ($trace === null && is_scalar($value) && (in_array($key, self::TRACE_KEYS, true) || ($part === 'extra' && $key === 'uid'))) {
                    $trace = (string) $value;
                    continue;
                }
                if ($value instanceof \Throwable) {
                    foreach (self::exception($value) as $k => $v) {
                        $name = $key === 'exception' ? $k : $key . substr($k, 9);
                        $attrs[$name] ??= $filter->value($name, $v);
                    }
                    continue;
                }
                if (array_key_exists((string) $key, $attrs)) {
                    continue;
                }
                $attrs[(string) $key] = $filter->value($key, self::normalize($value, 0));
            }
        }
        if ($trace !== null) {
            $event['trace'] = $trace;
        }
        foreach ($resource as $key => $value) {
            if ($key === 'instance') {
                $event['instance'] = (string) $value;
            } elseif (!array_key_exists((string) $key, $attrs)) {
                $attrs[(string) $key] = $value;
            }
        }
        $event['attrs'] = $attrs;
        return $event;
    }

    /**
     * @return array<string, mixed>
     */
    public static function exception(\Throwable $e): array
    {
        $out = [
            'exception.class' => get_class($e),
            'exception.message' => $e->getMessage(),
            'exception.code' => $e->getCode(),
            'exception.file' => $e->getFile(),
            'exception.line' => $e->getLine(),
            'exception.trace' => $e->getTraceAsString(),
        ];
        $previous = [];
        for ($p = $e->getPrevious(); $p !== null && count($previous) < 10; $p = $p->getPrevious()) {
            $previous[] = get_class($p) . ': ' . $p->getMessage() . ' at ' . $p->getFile() . ':' . $p->getLine();
        }
        if ($previous !== []) {
            $out['exception.previous'] = $previous;
        }
        return $out;
    }

    /**
     * A context value as JSON can hold it: scalars as they are, dates as text, objects as what
     * they serialize to or their class, at most 8 levels and 500 items deep.
     */
    public static function normalize(mixed $value, int $depth): mixed
    {
        if ($value === null || is_scalar($value)) {
            if (is_float($value) && !is_finite($value)) {
                // written out: newer PHP warns when NAN is cast, and a logger must never warn
                return is_nan($value) ? 'NAN' : ($value > 0 ? 'INF' : '-INF');
            }
            return $value;
        }
        if ($depth >= self::DEPTH) {
            return '[too deep]';
        }
        if (is_array($value)) {
            $out = [];
            $n = 0;
            foreach ($value as $k => $v) {
                if (++$n > self::ITEMS) {
                    $out['...'] = 'over ' . self::ITEMS . ' items, cut';
                    break;
                }
                $out[$k] = self::normalize($v, $depth + 1);
            }
            return $out;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d\TH:i:s.uP');
        }
        if ($value instanceof \Throwable) {
            return self::exception($value);
        }
        if ($value instanceof \JsonSerializable) {
            return self::normalize($value->jsonSerialize(), $depth + 1);
        }
        if ($value instanceof \Stringable) {
            return (string) $value;
        }
        if (is_object($value)) {
            return '[object ' . get_class($value) . ']';
        }
        return '[' . get_debug_type($value) . ']';
    }
}
