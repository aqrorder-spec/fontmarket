<?php

declare(strict_types=1);

namespace Modules\Admin\Application\DTO;

/**
 * One users-monitor row (read-only projection over Shield's `users` table).
 *
 * PROJECTION RECONCILIATION (constants-reconciled single file; Search/Cart
 * precedent): this is the ONLY file reading the `users` table directly.
 * Shield 1.2's exact users columns are not fully pinned down in this repo
 * (see the NEEDS_REVIEW @todo on users.id in the Identity user_profiles
 * migration, ADR-0014) — the minimal documented projection is
 * `id, email, active, created_at`. If the deployed Shield schema moves
 * email (e.g. onto auth_identities) or renames a column, re-point THIS
 * projection only; no other file touches the users table.
 *
 * @covers ADM (users monitor projection row)
 */
final class UserMonitorRow
{
    public function __construct(
        public readonly int $id,
        public readonly string $email,
        public readonly int $active,
        public readonly string $createdAt,
    ) {
    }

    /**
     * @param array<string, mixed> $row users-table projection row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) ($row['id'] ?? 0),
            (string) ($row['email'] ?? ''),
            (int) ($row['active'] ?? 0),
            (string) ($row['created_at'] ?? ''),
        );
    }

    /** @return array<string, mixed> ViewModel-safe payload */
    public function toArray(): array
    {
        return [
            'id'         => $this->id,
            'email'      => $this->email,
            'active'     => $this->active,
            'created_at' => $this->createdAt,
        ];
    }
}
