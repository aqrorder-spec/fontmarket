<?php

declare(strict_types=1);

namespace Modules\Admin\Domain\Contracts;

use Common\Pagination\PageRequest;

/**
 * Documented read-only projection over Shield's users table for the admin
 * users monitor (PRD §6.14 ADM).
 *
 * ERN-5 layering: the SQL belongs to Infrastructure
 * (DatabaseUsersMonitorRead); the Application query orchestrates only.
 *
 * PROJECTION RECONCILIATION (constants-reconciled): the Admin module owns
 * the ONLY direct read of the users table (the Identity seam exposes
 * find(int) only — no list). Minimal documented columns: id, email,
 * active, created_at; the users.id type carries a NEEDS_REVIEW @todo in
 * the Identity user_profiles migration (ADR-0014). If the deployed Shield
 * schema moves email (e.g. onto auth_identities) or renames a column,
 * re-point the Infrastructure implementation only.
 *
 * @covers ADM (users monitor read contract)
 */
interface UsersMonitorReadInterface
{
    /**
     * Newest-first user projection rows for the monitor page.
     *
     * @return list<array<string, string|int|null>> rows carrying the
     *                                              explicit id, email, active, created_at projection
     */
    public function listRows(PageRequest $page): array;

    /** Total user rows. */
    public function count(): int;
}
