<?php

declare(strict_types=1);

namespace Modules\Creator\Domain\Entities;

use Modules\Creator\Domain\Enums\ApplicationStatus;

/**
 * Creator application aggregate root (CRT-001).
 *
 * Carries the decision history columns (decided_by/decided_at/decision_note)
 * required by the CRT-001 acceptance criteria; the audit trail supplements
 * them through Common\Contracts\AuditWriterInterface.
 *
 * @covers CRT-001
 */
final class CreatorApplication
{
    public function __construct(
        public readonly ?int $id,
        public readonly int $userId,
        public readonly string $displayName,
        public readonly ?string $portfolioUrl,
        public readonly ?string $motivation,
        public readonly ApplicationStatus $status,
        public readonly string $submittedAt,
        public readonly ?int $decidedBy,
        public readonly ?string $decidedAt,
        public readonly ?string $decisionNote,
        public readonly ?string $createdAt,
        public readonly ?string $updatedAt,
    ) {
    }

    /**
     * Named constructor from a repository row (CONVENTIONS: ::fromRow).
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: isset($row['id']) ? (int) $row['id'] : null,
            userId: (int) $row['user_id'],
            displayName: (string) $row['display_name'],
            portfolioUrl: isset($row['portfolio_url']) && $row['portfolio_url'] !== null ? (string) $row['portfolio_url'] : null,
            motivation: isset($row['motivation']) && $row['motivation'] !== null ? (string) $row['motivation'] : null,
            status: ApplicationStatus::from((string) $row['status']),
            submittedAt: (string) $row['submitted_at'],
            decidedBy: isset($row['decided_by']) && $row['decided_by'] !== null ? (int) $row['decided_by'] : null,
            decidedAt: isset($row['decided_at']) && $row['decided_at'] !== null ? (string) $row['decided_at'] : null,
            decisionNote: isset($row['decision_note']) && $row['decision_note'] !== null ? (string) $row['decision_note'] : null,
            createdAt: $row['created_at'] ?? null,
            updatedAt: $row['updated_at'] ?? null,
        );
    }

    /**
     * Static hydration seam for CI4 DataConverter (model $returnType binding).
     *
     * @param array<string, mixed> $row
     */
    public static function reconstruct(array $row): self
    {
        return self::fromRow($row);
    }

    /**
     * Immutable state change through a validated transition (PRD §6.3 note:
     * transitions run through a domain use case which calls TransitionGuard
     * BEFORE invoking this method).
     */
    public function withDecision(
        ApplicationStatus $to,
        int $decidedBy,
        string $decidedAt,
        ?string $decisionNote = null,
    ): self {
        return new self(
            id: $this->id,
            userId: $this->userId,
            displayName: $this->displayName,
            portfolioUrl: $this->portfolioUrl,
            motivation: $this->motivation,
            status: $to,
            submittedAt: $this->submittedAt,
            decidedBy: $decidedBy,
            decidedAt: $decidedAt,
            decisionNote: $decisionNote,
            createdAt: $this->createdAt,
            updatedAt: $this->updatedAt,
        );
    }

    /**
     * Status machine helpers (pure reads; guard lives in the use case).
     */
    public function statusValue(): string
    {
        return $this->status->value;
    }

    public function isPending(): bool
    {
        return $this->status === ApplicationStatus::SUBMITTED || $this->status === ApplicationStatus::UNDER_REVIEW;
    }

    /**
     * @return array<string, mixed> ViewModel-safe array (no secrets exist on this entity).
     */
    public function toArray(): array
    {
        return [
            'id'            => $this->id,
            'user_id'       => $this->userId,
            'display_name'  => $this->displayName,
            'portfolio_url' => $this->portfolioUrl,
            // PM-RIDER-01 (§3.4): motivation rides the serialization so the
            // reviewer finally sees what the applicant wrote (bounded at
            // collection, max_length[2000]).
            'motivation'    => $this->motivation,
            'status'        => $this->status->value,
            'submitted_at'  => $this->submittedAt,
            'decided_by'    => $this->decidedBy,
            'decided_at'    => $this->decidedAt,
            'decision_note' => $this->decisionNote,
        ];
    }

    /**
     * Blocks duplicate submissions while an application is already in flight
     * or the user is already an approved creator (PRD silent - minimal policy;
     * rejected applicants may submit a new application row, history preserved).
     *
     * @covers CRT-001
     */
    public function blocksNewSubmission(): bool
    {
        return $this->isPending() || $this->status === ApplicationStatus::APPROVED;
    }

    /**
     * Approved applications keep the creator eligible; suspended ones do not
     * (public status follows approval/policy - CRT-002).
     *
     * @covers CRT-002
     */
    public function grantsPublicStoreVisibility(): bool
    {
        return $this->status === ApplicationStatus::APPROVED;
    }
}
