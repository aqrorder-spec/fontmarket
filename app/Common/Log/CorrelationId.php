<?php

declare(strict_types=1);

namespace Common\Log;

/**
 * Correlation ID per request / queue job (PRD §17.1, §27.5 rule 10).
 * Bound at the ActorContextFilter start; logs outbox/analytics rows carry it.
 */
final class CorrelationId
{
    private const KEY = 'fontmarket.correlation_id';

    private static ?string $current = null;

    public static function current(): string
    {
        if (self::$current === null) {
            self::$current = self::generate();
        }

        return self::$current;
    }

    public static function bind(string $id): void
    {
        self::$current = $id;
    }

    public static function clear(): void
    {
        self::$current = null;
    }

    private static function generate(): string
    {
        return 'req_' . bin2hex(random_bytes(8));
    }
}
