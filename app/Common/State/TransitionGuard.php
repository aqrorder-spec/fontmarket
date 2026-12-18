<?php

declare(strict_types=1);

namespace Common\State;

use InvalidArgumentException;
use Stringable;

/**
 * Enum-driven state transition guard (PRD §6.3: every transition runs through
 * a domain use case validating actor, current state, and reason; invariant 12).
 *
 * Usage:
 *   TransitionGuard::assert(ProductStatus::DRAFT, ProductStatus::SUBMITTED, ProductStatus::MAP, 'submit');
 */
final class TransitionGuard
{
    /**
     * @param array<string, list<string>> $allowedMap from-status => [to-status]
     * @phpstan-param array<string, list<string>> $allowedMap
     * @param Stringable|string|null $context label for error messages
     */
    public static function assert(
        Stringable|string $from,
        Stringable|string $to,
        array $allowedMap,
        Stringable|string|null $context = null,
    ): void {
        $fromKey  = is_string($from) ? $from : (string) $from;
        $toKey    = is_string($to) ? $to : (string) $to;

        $targets = $allowedMap[$fromKey] ?? null;

        if ($targets === null) {
            throw new InvalidTransitionException($fromKey, $toKey, $context, 'source state is not mapped');
        }

        if (! in_array($toKey, $targets, true)) {
            throw new InvalidTransitionException($fromKey, $toKey, $context);
        }

        if ($fromKey === $toKey) {
            throw new InvalidTransitionException($fromKey, $toKey, $context, 'self-transition');
        }
    }

    /**
     * @param array<string, list<string>> $allowedMap
     */
    public static function canTransition(Stringable|string $from, Stringable|string $to, array $allowedMap): bool
    {
        try {
            self::assert($from, $to, $allowedMap);
        } catch (InvalidTransitionException) {
            return false;
        }

        return true;
    }

    /**
     * Prevents value objects being fed with unmapped enum cases.
     *
     * @param list<string> $cases
     */
    public static function assertValidCase(string $value, array $cases): void
    {
        if (! in_array($value, $cases, true)) {
            throw new InvalidArgumentException(sprintf('Unknown state "%s".', $value));
        }
    }
}
