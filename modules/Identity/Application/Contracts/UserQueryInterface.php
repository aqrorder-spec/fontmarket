<?php

declare(strict_types=1);

namespace Modules\Identity\Application\Contracts;

use Modules\Identity\Application\Queries\UserSummary;

/**
 * Cross-module read contract for user data (PRD §8.3: other modules MUST NOT
 * read Identity-owned tables directly; they consume this query contract).
 *
 * Returns a PII-minimal summary: id, email, Shield group names. Email is
 * exposed to server-side modules only — never into public ViewModels.
 */
interface UserQueryInterface
{
    /**
     * @covers PRD AUTH-004 (server-side identity data for permission-aware consumers)
     */
    public function find(int $id): ?UserSummary;
}
