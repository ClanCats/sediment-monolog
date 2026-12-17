<?php

declare(strict_types=1);

namespace Sediment\Monolog;

/**
 * Puts the request id (`RequestId::current()`) on every record as its trace, and in a web request
 * `http.method`, `http.path` (without the query string, which may hold secrets) and `http.ip`; in
 * the CLI `cli.command` (the script and its first argument). Works with Monolog 2 and 3.
 */
final class RequestProcessor
{
    /** @var array<string, string>|null */
    private ?array $where = null;

    /**
     * @param array<string, mixed>|\Monolog\LogRecord $record
     * @return array<string, mixed>|\Monolog\LogRecord
     */
    public function __invoke($record)
    {
        $extra = ['trace' => RequestId::current()] + $this->where();
        if (is_array($record)) {
            $record['extra'] = ($record['extra'] ?? []) + $extra;
            return $record;
        }
        $record->extra = $record->extra + $extra;
        return $record;
    }

    /**
     * @return array<string, string>
     */
    private function where(): array
    {
        if ($this->where !== null) {
            return $this->where;
        }
        $w = [];
        if (isset($_SERVER['REQUEST_METHOD'])) {
            $w['http.method'] = (string) $_SERVER['REQUEST_METHOD'];
            $w['http.path'] = (string) strtok((string) ($_SERVER['REQUEST_URI'] ?? ''), '?');
            if (isset($_SERVER['REMOTE_ADDR'])) {
                $w['http.ip'] = (string) $_SERVER['REMOTE_ADDR'];
            }
        } elseif (PHP_SAPI === 'cli') {
            $argv = $_SERVER['argv'] ?? [];
            $w['cli.command'] = trim(basename((string) ($argv[0] ?? '')) . ' ' . (string) ($argv[1] ?? ''));
        }
        return $this->where = $w;
    }
}
