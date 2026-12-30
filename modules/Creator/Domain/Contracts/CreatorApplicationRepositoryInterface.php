<?php

declare(strict_types=1);

namespace Modules\Creator\Domain\Contracts;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Creator\Domain\Entities\CreatorApplication;
use Modules\Creator\Domain\Enums\ApplicationStatus;

/**
 * Creator application persistence contract (CRT-001).
 *
 * Implementations: Modules\Creator\Infrastructure\Repositories\CreatorApplicationRepository.
 * The onboarding aggregate write path also provisions the creator_profiles
 * row (PRD §8.2 module responsibility "Onboarding") on approval.
 */
interface CreatorApplicationRepositoryInterface
{
    /** Insert a new application row and return it with id + timestamps set. */
    public function insert(CreatorApplication $application): CreatorApplication;

    /** Persist a validated decision transition (status + decision columns). */
    /**
     * The decision write — a CONDITIONAL transition (audit CRT-001,
     * wave 3): when $expectedStatus is non-null the UPDATE carries
     * `WHERE status = expected` and succeeds only while the row still
     * holds it (compare-and-set; zero affected rows -> false, the
     * application raced past the expected state and the caller surfaces
     * the typed transition failure). PM-RIDER-01 (§3.4 dead-code rider,
     * 2026-12-30): the legacy unconditional arm (null expected status —
     * zero callers after wave 3) is DELETED; the expected state is the
     * contract, always.
     *
     * @return bool true when the row moved under this call's expected state
     */
    public function update(CreatorApplication $application, string $expectedStatus): bool;

    /**
     * Application-row serialization point (audit CRT-001, wave 3): re-read
     * the row LOCKED FOR UPDATE inside the CALLER'S open database
     * transaction — on MySQL/InnoDB a parallel decision blocks here until
     * the first boundary commits, making the post-lock re-read race-free.
     * The SQLite lane degrades to a plain re-read inside the caller's
     * transaction (storage-level serialization already holds there).
     *
     * MUST be called inside an open transaction; returns null when the
     * row vanished.
     */
    public function lockForUpdate(int $applicationId): ?CreatorApplication;

    /** Find one application by primary key. */
    public function findById(int $id): ?CreatorApplication;

    /** Newest application row for a user (application history preserved, newest first). */
    public function findLatestByUserId(int $userId): ?CreatorApplication;

    /**
     * Decision queue: applications awaiting a first decision or in review
     * (submitted + under_review), server-side paginated (PRD §27.2).
     */
    public function listPending(PageRequest $page): PageResult;

    /** True when an approved application exists for the user (creator eligibility). */
    public function existsApprovedForUser(int $userId): bool;

    /**
     * Provision the creator identity row on approval (CRT-001/CRT-003):
     * INSERT-if-absent on creator_profiles keyed by user_id, idempotent.
     */
    public function provisionProfile(int $userId, string $displayName): void;
}
