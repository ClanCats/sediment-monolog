<?php

declare(strict_types=1);

namespace Sediment\Monolog;

/**
 * The id of the request (or job) being handled: the trace every record carries, so sediment shows
 * all logs of one request together. It comes from the `X-Request-Id` header when the request has
 * a usable one (nginx's `$request_id`, a load balancer, the browser), else it is made here, and it
 * goes back to the client as the `X-Request-Id` response header, so whoever saw a failure can look
 * its logs up.
 *
 * Under PHP-FPM one id lives for the request. A long-running worker calls `begin()` for each job
 * (and may pass the job's own id), or `reset()` between jobs.
 */
final class RequestId
{
    public const HEADER = 'X-Request-Id';

    private static ?string $id = null;

    /**
     * Starts a request or job with id `$id` when it is a usable one (1 to 128 of letters, digits,
     * `.`, `_`, `-` and `:`), else with a new one; sends it as a response header when it still can.
     */
    public static function begin(?string $id = null): string
    {
        self::$id = self::usable($id) ? $id : self::fresh();
        self::announce();
        return self::$id;
    }

    /**
     * The current id: the one `begin()` set, else the request's `X-Request-Id`, else a new one.
     */
    public static function current(): string
    {
        if (self::$id === null) {
            $given = $_SERVER['HTTP_X_REQUEST_ID'] ?? null;
            return self::begin(is_string($given) ? $given : null);
        }
        return self::$id;
    }

    /**
     * Forgets the id, so the next record starts a new one.
     */
    public static function reset(): void
    {
        self::$id = null;
    }

    public static function usable(?string $id): bool
    {
        return $id !== null && preg_match('/^[A-Za-z0-9._:-]{1,128}$/', $id) === 1;
    }

    private static function fresh(): string
    {
        return bin2hex(random_bytes(8));
    }

    private static function announce(): void
    {
        if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg' && !headers_sent()) {
            header(self::HEADER . ': ' . self::$id);
        }
    }
}
