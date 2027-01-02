<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\Contracts;

use Modules\Settings\Domain\OperatingMode\ModeTransition;

/**
 * Persistence port for the mode-transition state machine (MOM-05/06),
 * implemented by Infrastructure/Marketplace. Status moves are
 * compare-and-set keyed on the CURRENT status — a raced move answers
 * false and the caller fails loud.
 */
interface ModeTransitionRepositoryInterface
{
    public function find(int $id): ?ModeTransition;

    public function findByIdempotencyKey(string $key): ?ModeTransition;

    /** The open (non-terminal) transition for a settings scope, if any. */
    public function findOpenForSetting(int $marketplaceSettingId): ?ModeTransition;

    /**
     * @param array<string, mixed> $row the insert payload (id excluded)
     *
     * @return int the new transition id
     */
    public function create(array $row): int;

    /**
     * Compare-and-set status move: updates the given fields ONLY when the
     * row's current status equals $fromStatus. Returns false when the row
     * raced past the expected state.
     *
     * @param array<string, mixed> $fields
     */
    public function moveStatus(int $id, string $fromStatus, string $toStatus, array $fields): bool;

    /**
     * The admin surface's bounded history read (D28-MOM-SURFACE-01):
     * the newest transitions for a settings scope, id DESC, LIMIT-bounded
     * (the A4 posture — the full history lives in the audit trail).
     *
     * @return list<ModeTransition>
     */
    public function listRecentForSetting(int $marketplaceSettingId, int $limit): array;
}
