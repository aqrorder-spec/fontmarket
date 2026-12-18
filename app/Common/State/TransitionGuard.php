<?php

declare(strict_types=1);

namespace Common\State;

use BackedEnum;
use InvalidArgumentException;
use Stringable;
use UnitEnum;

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
     * @param Stringable|string|UnitEnum|null $context label for error messages
     */
    public static function assert(
        Stringable|string|UnitEnum $from,
        Stringable|string|UnitEnum $to,
        array $allowedMap,
        Stringable|string|UnitEnum|null $context = null,
    ): void {
        $fromKey  = self::keyOf($from);
        $toKey    = self::keyOf($to);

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
    public static function canTransition(Stringable|string|UnitEnum $from, Stringable|string|UnitEnum $to, array $allowedMap): bool
    {
        try {
            self::assert($from, $to, $allowedMap);
        } catch (InvalidTransitionException) {
            return false;
        }

        return true;
    }

    /**
     * Normalizes a state value to its map key: string as-is; string-backed
     * enum -> ->value; pure enum -> ->name; Stringable -> __toString().
     */
    private static function keyOf(Stringable|string|UnitEnum $state): string
    {
        return match (true) {
            is_string($state) => $state,
            $state instanceof BackedEnum => (string) $state->value,
            $state instanceof UnitEnum => $state->name,
            $state instanceof Stringable => (string) $state,
        };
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
