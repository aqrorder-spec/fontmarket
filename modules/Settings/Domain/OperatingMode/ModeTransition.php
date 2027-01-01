<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\OperatingMode;

use Common\Marketplace\OperatingMode;

/**
 * One marketplace mode-transition record (MOM-05/06 — the durable row of
 * the §8.1 state machine; the MOM-02 table). Terminal states are
 * immutable; correction requires a new record.
 *
 * @covers MOM-05 MOM-06
 */
final class ModeTransition
{
    public function __construct(
        public readonly int $id,
        public readonly int $marketplaceSettingId,
        public readonly OperatingMode $fromMode,
        public readonly OperatingMode $toMode,
        public readonly ModeTransitionStatus $status,
        public readonly ?string $preflightResult,
        public readonly ?string $impactSummary,
        public readonly ?int $requestedBy,
        public readonly ?int $approvedBy,
        public readonly ?int $executedBy,
        public readonly string $idempotencyKey,
        public readonly ?string $failureCode,
        public readonly ?string $failureDetail,
        public readonly ?string $requestedAt,
        public readonly ?string $approvedAt,
        public readonly ?string $startedAt,
        public readonly ?string $completedAt,
    ) {
    }

    public function isOpen(): bool
    {
        return in_array($this->status->value, ModeTransitionStatus::openStatuses(), true);
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['id'],
            (int) $row['marketplace_setting_id'],
            OperatingMode::fromStored((string) $row['from_mode']),
            OperatingMode::fromStored((string) $row['to_mode']),
            ModeTransitionStatus::from((string) $row['status']),
            isset($row['preflight_result']) && $row['preflight_result'] !== null ? (string) $row['preflight_result'] : null,
            isset($row['impact_summary']) && $row['impact_summary'] !== null ? (string) $row['impact_summary'] : null,
            isset($row['requested_by']) && $row['requested_by'] !== null ? (int) $row['requested_by'] : null,
            isset($row['approved_by']) && $row['approved_by'] !== null ? (int) $row['approved_by'] : null,
            isset($row['executed_by']) && $row['executed_by'] !== null ? (int) $row['executed_by'] : null,
            (string) $row['idempotency_key'],
            isset($row['failure_code']) && $row['failure_code'] !== null ? (string) $row['failure_code'] : null,
            isset($row['failure_detail']) && $row['failure_detail'] !== null ? (string) $row['failure_detail'] : null,
            $row['requested_at'] ?? null,
            $row['approved_at'] ?? null,
            $row['started_at'] ?? null,
            $row['completed_at'] ?? null,
        );
    }
}
