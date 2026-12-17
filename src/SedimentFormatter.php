<?php

declare(strict_types=1);

namespace Sediment\Monolog;

use Monolog\Formatter\FormatterInterface;
use Monolog\LogRecord;

/**
 * Formats a record as one sediment event, one JSON line (see `Event`), with its secrets filtered.
 * `SedimentHandler` uses it; on its own it turns Monolog's stock `LogEntriesHandler` into a
 * sender for sediment's TCP intake, where `resource` names what every event shares (there is no
 * batch to carry it):
 *
 *   $tcp = new LogEntriesHandler($token, host: 'intake.logs.example.com', persistent: true);
 *   $tcp->setFormatter(new SedimentFormatter('heavy', ['instance' => gethostname(), 'env' => 'prod']));
 */
trait FormatsEvents
{
    private Filter $filter;

    /** @var array<string, mixed> */
    private array $resource;

    /**
     * @param Filter|string        $filter   a filter, or its level: `off`, `quick` or `heavy`
     * @param array<string, mixed> $resource added to every event: `instance`, and attributes
     */
    public function __construct(Filter|string $filter = 'quick', array $resource = [])
    {
        $this->filter = $filter instanceof Filter ? $filter : new Filter($filter);
        $this->resource = $resource;
    }

    /**
     * @param array<string, mixed> $record
     */
    private function line(array $record): string
    {
        $json = json_encode(Event::fromRecord($record, $this->filter, $this->resource), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        return ($json === false ? '{"msg":"a record could not be written as JSON"}' : $json) . "\n";
    }
}

if (class_exists(LogRecord::class)) {
    final class SedimentFormatter implements FormatterInterface
    {
        use FormatsEvents;

        public function format(LogRecord $record): string
        {
            return $this->line($record->toArray());
        }

        public function formatBatch(array $records): string
        {
            return implode('', array_map(fn (LogRecord $r) => $this->line($r->toArray()), $records));
        }
    }
} else {
    final class SedimentFormatter implements FormatterInterface
    {
        use FormatsEvents;

        /**
         * @param array<string, mixed> $record
         */
        public function format(array $record): string
        {
            return $this->line($record);
        }

        public function formatBatch(array $records): string
        {
            return implode('', array_map(fn (array $r) => $this->line($r), $records));
        }
    }
}
