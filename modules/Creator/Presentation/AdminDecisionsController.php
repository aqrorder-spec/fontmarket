<?php

declare(strict_types=1);

namespace Modules\Creator\Presentation;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Permissions;
use Common\Pagination\PageRequest;
use Modules\Creator\Domain\Entities\CreatorApplication;
use Modules\Creator\Domain\Enums\ApplicationStatus;
use Modules\Creator\Domain\Exceptions\InvalidApplicationState;
use Modules\Creator\Domain\Exceptions\CreatorNotFound;
use Modules\Creator\Domain\State\ApplicationTransitions;

/**
 * Admin/moderator creator application decisions (CRT-003).
 *
 * GET  /admin/creators/applications                    decision queue (session)
 * POST /admin/creators/applications/{id}/decision      decide (session)
 *
 * The AUTHORITATIVE creator.applications.decide permission check lives in
 * the DecideApplication use case (RBAC-REQ-03); the read path below
 * applies the same snapshot check once before rendering (no per-row
 * permission lookups — PRD §27.5 rules 3-4). Every decision is audited
 * with actor, target, action, outcome, timestamp (invariant 13).
 *
 * @covers CRT-001 CRT-003
 */
final class AdminDecisionsController extends Controller
{
    /**
     * Presentation-only status labels (no permission logic in views).
     */
    private const STATUS_LABELS = [
        'submitted'    => 'Submitted',
        'under_review' => 'Under review',
        'approved'     => 'Approved',
        'rejected'     => 'Rejected',
        'suspended'    => 'Suspended',
    ];

    /**
     * @return ResponseInterface|string
     */
    public function index(): ResponseInterface | string
    {
        $actor = service('actorContext');

        if ($actor === null || $actor->isGuest()) {
            return redirect()->to('/login');
        }

        try {
            // One snapshot check before rendering; queue rows carry no
            // permission resolution (RBAC-REQ-01/02).
            service('authorizer')->requirePermission(Permissions::CREATOR_APPLICATIONS_DECIDE);
        } catch (AuthorizationDeniedException) {
            return $this->response
                ->setStatusCode(403)
                ->setBody(view('admin/creator_applications', [
                    'title'             => 'Creator applications',
                    'permissionDenied'  => true,
                    'applications'      => [],
                    'pagination'        => null,
                    'decisionTargets'   => [],
                    'errors'            => [],
                    'success'           => null,
                ]));
        }

        $page = PageRequest::fromQuery(
            (array) $this->request->getGet(),
            ['submitted_at', 'id'],
            'submitted_at',
        );

        $result = service('creatorApplicationRepository')->listPending($page);

        $rows = array_map(
            function (array $application): array {
                $application['status_label'] = self::STATUS_LABELS[$application['status']] ?? $application['status'];

                return $application;
            },
            array_map(
                static fn (CreatorApplication $application): array => $application->toArray(),
                $result->items,
            ),
        );

        return view('admin/creator_applications', [
            'title'           => 'Creator applications',
            'permissionDenied' => false,
            'applications'     => $rows,
            'pagination'       => [
                'page'        => $result->page,
                'perPage'     => $result->perPage,
                'total'       => $result->total,
                'totalPages'  => $result->totalPages(),
                'hasPrevious' => $result->hasPrevious(),
                'hasNext'     => $result->hasNext(),
            ],
            'decisionTargets' => array_combine(
                ApplicationTransitions::decisionTargets(),
                array_map(
                    static fn (string $target): string => self::STATUS_LABELS[$target] ?? $target,
                    ApplicationTransitions::decisionTargets(),
                ),
            ),
            'errors'   => session()->getFlashdata('errors') ?? [],
            'success'  => session()->getFlashdata('success') ?? null,
        ]);
    }

    /**
     * @return ResponseInterface
     */
    public function decide(int $applicationId): ResponseInterface
    {
        $actor = service('actorContext');

        if ($actor === null || $actor->isGuest()) {
            return redirect()->to('/login');
        }

        // PM-RIDER-01 (§3.4, the PRO-04(d) recipe): the permission gate runs
        // BEFORE form validation — an under-privileged operator POSTing
        // garbage gets the DENIAL, never validation feedback about a form
        // they are not allowed to drive (the command re-gates as the
        // authoritative check either way).
        try {
            \Common\Authorization\Authorizer::forActor($actor)
                ->requirePermission(\Common\Authorization\Permissions::CREATOR_APPLICATIONS_DECIDE);
        } catch (\Common\Authorization\AuthorizationDeniedException $refused) {
            return redirect()->to('/admin/creators/applications')
                ->with('errors', [$refused->getMessage()]);
        }

        $rules = [
            'status' => ['required', 'in_list[' . implode(',', ApplicationTransitions::decisionTargets()) . ']'],
            'note'   => ['permit_empty', 'max_length[2000]'],
        ];

        if (! $this->validate($rules)) {
            return redirect()->to('/admin/creators/applications')
                ->with('errors', $this->validator->getErrors());
        }

        $target = ApplicationStatus::from((string) $this->request->getPost('status'));
        $note   = (string) $this->request->getPost('note');

        try {
            $decided = service('decideApplication')->handle($actor, $applicationId, $target, $note);
        } catch (AuthorizationDeniedException $exception) {
            // Authoritative use-case denial (RBAC-REQ-03): surface 403 semantics.
            return redirect()->to('/admin/creators/applications')
                ->with('errors', [$exception->getMessage()]);
        } catch (InvalidApplicationState | CreatorNotFound $exception) {
            return redirect()->to('/admin/creators/applications')
                ->with('errors', [$exception->getMessage()]);
        }

        return redirect()->to('/admin/creators/applications')
            ->with('success', sprintf(
                'Application #%d moved to "%s".',
                $decided->id ?? $applicationId,
                $decided->status->value,
            ));
    }
}
