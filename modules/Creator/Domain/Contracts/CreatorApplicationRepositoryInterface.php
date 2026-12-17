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
    public function update(CreatorApplication $application): void;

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
