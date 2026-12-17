<?php

declare(strict_types=1);

namespace Sediment\Monolog;

/**
 * Adds every attribute in `Scope` to each record (into extra; a record's own context wins).
 * Works with Monolog 2 and 3.
 */
final class ScopeProcessor
{
    /**
     * @param array<string, mixed>|\Monolog\LogRecord $record
     * @return array<string, mixed>|\Monolog\LogRecord
     */
    public function __invoke($record)
    {
        $scope = Scope::all();
        if ($scope === []) {
            return $record;
        }
        if (is_array($record)) {
            $record['extra'] = ($record['extra'] ?? []) + $scope;
            return $record;
        }
        $record->extra = $record->extra + $scope;
        return $record;
    }
}
