<?php

declare(strict_types=1);

namespace Modules\Settings\Infrastructure\Marketplace;

use Modules\Settings\Domain\Contracts\ModeTransitionRepositoryInterface;
use Modules\Settings\Domain\OperatingMode\ModeTransition;

/**
 * The mode-transition persistence port (MOM-05/06) over the MOM-02 table.
 * Status moves are compare-and-set keyed on the current status — a raced
 * move answers false and the caller fails loud.
 *
 * @covers MOM-05 MOM-06
 */
final class DatabaseModeTransitionRepository implements ModeTransitionRepositoryInterface
{
    /** @var array<string, bool> */
    private const OPEN_STATUSES = [
        'PREFLIGHT' => true,
        'AWAITING_APPROVAL' => true,
        'APPROVED' => true,
        'EXECUTING' => true,
    ];

    public function find(int $id): ?ModeTransition
    {
        $row = db()->table('marketplace_mode_transitions')
            ->where('id', $id)
            ->get()
            ->getFirstRow('array');

        return $row === null ? null : ModeTransition::fromRow($row);
    }

    public function findByIdempotencyKey(string $key): ?ModeTransition
    {
        $row = db()->table('marketplace_mode_transitions')
            ->where('idempotency_key', $key)
            ->orderBy('id', 'DESC')
            ->limit(1)
            ->get()
            ->getFirstRow('array');

        return $row === null ? null : ModeTransition::fromRow($row);
    }

    public function findOpenForSetting(int $marketplaceSettingId): ?ModeTransition
    {
        $row = db()->table('marketplace_mode_transitions')
            ->where('marketplace_setting_id', $marketplaceSettingId)
            ->whereIn('status', array_keys(self::OPEN_STATUSES))
            ->orderBy('id', 'DESC')
            ->limit(1)
            ->get()
            ->getFirstRow('array');

        return $row === null ? null : ModeTransition::fromRow($row);
    }

    public function create(array $row): int
    {
        db()->table('marketplace_mode_transitions')->insert($row);

        return (int) db()->insertID();
    }

    public function listRecentForSetting(int $marketplaceSettingId, int $limit): array
    {
        // The admin surface's bounded history (the A4 posture: LIMIT-bounded,
        // id DESC — the full history lives in the audit trail).
        $rows = db()->table('marketplace_mode_transitions')
            ->where('marketplace_setting_id', $marketplaceSettingId)
            ->orderBy('id', 'DESC')
            ->limit(max(1, $limit))
            ->get()
            ->getResultArray();

        return array_map(
            static fn (array $row): ModeTransition => ModeTransition::fromRow($row),
            $rows,
        );
    }

    public function moveStatus(int $id, string $fromStatus, string $toStatus, array $fields): bool
    {
        $fields['status'] = $toStatus;

        db()->table('marketplace_mode_transitions')
            ->where('id', $id)
            ->where('status', $fromStatus)
            ->update($fields);

        return db()->affectedRows() > 0;
    }
}
