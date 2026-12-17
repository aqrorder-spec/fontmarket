<?php

declare(strict_types=1);

namespace Modules\Identity\Application\Queries;

/**
 * Readonly DTO returned by the cross-module UserQuery contract
 * (PRD §8.3). PII note: contains the account email — consumed by
 * server-side modules only, never rendered into public views.
 */
final class UserSummary
{
    /**
     * @param list<string> $groups Shield group names
     */
    public function __construct(
        public readonly int $id,
        public readonly string $email,
        public readonly array $groups,
    ) {
    }
}
