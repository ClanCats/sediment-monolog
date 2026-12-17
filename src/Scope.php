<?php

declare(strict_types=1);

namespace Sediment\Monolog;

/**
 * Attributes that hold for a while, added to every record by `ScopeProcessor`: the order, campaign
 * or user being worked on, so sediment finds every log of it (`order=85492`) without each log call
 * passing them. Scopes nest: an inner one adds to the outer and goes away with `pop()`.
 *
 *   Scope::set('user', 61);                        // the rest of the request
 *   Scope::run(['campaign' => 58397], fn () => $publisher->publish($campaign));
 */
final class Scope
{
    /** @var list<array<string, mixed>> */
    private static array $frames = [[]];

    /**
     * Sets `$key` in the innermost scope.
     */
    public static function set(string $key, mixed $value): void
    {
        self::$frames[count(self::$frames) - 1][$key] = $value;
    }

    /**
     * @param array<string, mixed> $attrs
     */
    public static function push(array $attrs = []): void
    {
        self::$frames[] = $attrs;
    }

    public static function pop(): void
    {
        if (count(self::$frames) > 1) {
            array_pop(self::$frames);
        } else {
            self::$frames = [[]];
        }
    }

    /**
     * Runs `$fn` with `$attrs` in scope; they go when it returns or throws.
     *
     * @template T
     * @param array<string, mixed> $attrs
     * @param callable(): T $fn
     * @return T
     */
    public static function run(array $attrs, callable $fn): mixed
    {
        self::push($attrs);
        try {
            return $fn();
        } finally {
            self::pop();
        }
    }

    /**
     * Every attribute in scope, inner ones winning.
     *
     * @return array<string, mixed>
     */
    public static function all(): array
    {
        return array_merge(...self::$frames);
    }

    /**
     * Empties every scope (between requests or jobs in a long-running worker).
     */
    public static function clear(): void
    {
        self::$frames = [[]];
    }
}
