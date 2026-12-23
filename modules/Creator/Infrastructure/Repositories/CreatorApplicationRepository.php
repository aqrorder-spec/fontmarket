<?php

declare(strict_types=1);

namespace Modules\Creator\Infrastructure\Repositories;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Common\Time\Clock;
use Modules\Creator\Domain\Contracts\CreatorApplicationRepositoryInterface;
use Modules\Creator\Domain\Entities\CreatorApplication;
use Modules\Creator\Domain\Enums\ApplicationStatus;
use Modules\Creator\Domain\Exceptions\CreatorNotFound;
use Modules\Creator\Infrastructure\Models\CreatorApplicationsModel;

/**
 * CI4 implementation of the creator application repository (CRT-001).
 *
 * Reads use explicit column projections through fresh Query Builder
 * instances (no shared-builder state, prefix-safe); writes go through the
 * model (mass-assignment allowlist + timestamps). Provisioning the
 * creator_profiles row happens here because it belongs to the onboarding
 * write path owned by this module (PRD §8.2 "Onboarding").
 *
 * @covers CRT-001 CRT-003
 */
final class CreatorApplicationRepository implements CreatorApplicationRepositoryInterface
{
    private const SELECT_COLUMNS = 'id, user_id, display_name, portfolio_url, motivation, status, submitted_at, decided_by, decided_at, decision_note, created_at, updated_at';

    /** Sort allowlist for the decision queue (deterministic tie-breaker id, PRD §27.2). */
    private const SORT_ALLOWLIST = ['submitted_at', 'id'];

    private readonly CreatorApplicationsModel $model;

    public function __construct(private readonly Clock $clock)
    {
        $this->model = new CreatorApplicationsModel();
    }

    public function insert(CreatorApplication $application): CreatorApplication
    {
        $this->model->insert([
            'user_id'       => $application->userId,
            'display_name'  => $application->displayName,
            'portfolio_url' => $application->portfolioUrl,
            'motivation'    => $application->motivation,
            'status'        => $application->status->value,
            'submitted_at'  => $application->submittedAt,
        ]);

        $insertId = $this->model->getInsertID();

        return $this->findById((int) $insertId)
            ?? throw CreatorNotFound::forApplication((int) $insertId);
    }

    public function update(CreatorApplication $application, ?string $expectedStatus = null): bool
    {
        if ($expectedStatus === null) {
            // Legacy unconditional write (no post-wave-3 caller).
            $this->model->update($application->id, [
                'status'        => $application->status->value,
                'decided_by'    => $application->decidedBy,
                'decided_at'    => $application->decidedAt,
                'decision_note' => $application->decisionNote,
            ]);

            return true;
        }

        // CRT-001 (wave 3): conditional transition — the UPDATE carries
        // `WHERE status = expected`; an application raced past the expected
        // state by a parallel decision moves NOTHING and returns false.
        db()->table('creator_applications')
            ->where('id', $application->id)
            ->where('status', $expectedStatus)
            ->update([
                'status'        => $application->status->value,
                'decided_by'    => $application->decidedBy,
                'decided_at'    => $application->decidedAt,
                'decision_note' => $application->decisionNote,
            ]);

        return db()->affectedRows() > 0;
    }

    public function lockForUpdate(int $applicationId): ?CreatorApplication
    {
        $db = db();

        if ($db->DBDriver !== 'MySQLi') {
            return $this->findById($applicationId);
        }

        $compiled = $db->table('creator_applications')
            ->select(self::SELECT_COLUMNS)
            ->where('id', $applicationId)
            ->limit(1)
            ->getCompiledSelect();

        $row = $db->query($compiled . ' FOR UPDATE')->getRowArray();

        return $row === null ? null : CreatorApplication::fromRow($row);
    }

    public function findById(int $id): ?CreatorApplication
    {
        $row = db()->table('creator_applications')
            ->select(self::SELECT_COLUMNS)
            ->where('id', $id)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : CreatorApplication::fromRow($row);
    }

    public function findLatestByUserId(int $userId): ?CreatorApplication
    {
        $row = db()->table('creator_applications')
            ->select(self::SELECT_COLUMNS)
            ->where('user_id', $userId)
            ->orderBy('id', 'DESC')
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : CreatorApplication::fromRow($row);
    }

    public function listPending(PageRequest $page): PageResult
    {
        $statuses = [
            ApplicationStatus::SUBMITTED->value,
            ApplicationStatus::UNDER_REVIEW->value,
        ];

        $total = db()->table('creator_applications')
            ->whereIn('status', $statuses)
            ->countAllResults();

        $sort = in_array($page->sort, self::SORT_ALLOWLIST, true) ? $page->sort : 'submitted_at';

        $rows = db()->table('creator_applications')
            ->select(self::SELECT_COLUMNS)
            ->whereIn('status', $statuses)
            ->orderBy($sort, 'ASC')
            ->orderBy('id', 'ASC')
            ->limit($page->perPage, $page->offset())
            ->get()
            ->getResultArray();

        $applications = array_map(
            static fn (array $row): CreatorApplication => CreatorApplication::fromRow($row),
            $rows,
        );

        return new PageResult(
            items: $applications,
            page: $page->page,
            perPage: $page->perPage,
            total: (int) $total,
        );
    }

    public function existsApprovedForUser(int $userId): bool
    {
        $row = db()->table('creator_applications')
            ->select('id')
            ->where('user_id', $userId)
            ->where('status', ApplicationStatus::APPROVED->value)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row !== null;
    }

    public function provisionProfile(int $userId, string $displayName): void
    {
        $exists = db()->table('creator_profiles')
            ->select('id')
            ->where('user_id', $userId)
            ->limit(1)
            ->get()
            ->getRowArray() !== null;

        if ($exists) {
            return;
        }

        // Idempotent INSERT-if-absent (creator_profiles owns no model on purpose:
        // single write path from the onboarding aggregate; PRD silent on other fields).
        db()->table('creator_profiles')->insert([
            'user_id'      => $userId,
            'display_name' => $displayName,
            'created_at'   => $this->clock->nowString(),
            'updated_at'   => $this->clock->nowString(),
        ]);
    }
}
