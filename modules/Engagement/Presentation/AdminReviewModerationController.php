<?php

declare(strict_types=1);

namespace Modules\Engagement\Presentation;

use CodeIgniter\Controller;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Pagination\PageRequest;
use Common\State\InvalidTransitionException;
use Modules\Engagement\Config\EngagementRules;
use Modules\Engagement\Config\Services as EngagementServices;
use Modules\Engagement\Domain\Enums\ReviewReportStatus;
use Modules\Engagement\Domain\Enums\ReviewStatus;
use Modules\Engagement\Domain\Exceptions\InvalidReviewStatus;
use Modules\Engagement\Domain\Exceptions\ReviewNotFound;
use Throwable;

/**
 * Admin review moderation surface (PRD v2.2 §6.11 ENG; ADR-0026) behind
 * the `session` filter — engagement.reviews.moderate (moderator + admin
 * per docs/permission-matrix.md; every command re-checks the gate):
 *
 *   GET  /admin/reviews                     moderation queue (all statuses)
 *   GET  /admin/reviews/{id}                review detail + its reports
 *   POST /admin/reviews/{id}/moderate       review decision
 *   POST /admin/reviews/{id}/reports        report resolution
 *
 * Presentation responsibilities only (PRD §27.1/§27.6): validate input,
 * call exactly ONE application service per action, then redirect or
 * render ViewModel arrays — no SQL, no state math. Uses the existing
 * Admin authorization + audit patterns (no parallel RBAC).
 *
 * @covers ENG-002 ENG-003
 */
final class AdminReviewModerationController extends Controller
{
    /**
     * Moderation queue: newest non-deleted reviews, status-filterable and
     * paged (PM4-ENG-03).
     */
    public function index(): ResponseInterface|string
    {
        $actor = $this->currentActor();

        if ($actor === null) {
            return redirect()->to('/login');
        }

        try {
            Authorizer::forActor($actor)->requirePermission(Permissions::ENGAGEMENT_REVIEWS_MODERATE);
        } catch (AuthorizationDeniedException) {
            return redirect()->to('/admin')->with('error', 'You do not have permission to moderate reviews.');
        }

        $status = (string) ($this->request->getGet('status') ?? '');
        $filter = ReviewStatus::tryFrom($status);
        $statuses = $filter === null ? null : [$filter->value];

        // PM4-ENG-03 (PM-AUD-04): both queues page through the kernel's
        // PageRequest (page / reportsPage, bounds owned by the kernel). A
        // hardcoded page 1 left the longest-waiting pending review off every
        // page — reviews are PRE-moderated. The queue ORDER is unchanged.
        $page        = $this->pageNumber('page');
        $reportsPage = $this->pageNumber('reportsPage');

        try {
            $query = EngagementServices::adminReviewQuery();

            $queue             = $query->queue($statuses, $page, EngagementRules::MODERATION_PAGE_SIZE);
            $queueTotal        = $query->countQueue($statuses);
            $openReports       = $query->openReportQueue($reportsPage, EngagementRules::MODERATION_PAGE_SIZE);
            $openReportsTotal  = $query->countOpenReports();
        } catch (Throwable $failure) {
            log_message('error', '[engagement] moderation queue failed: {msg}', ['msg' => $failure->getMessage()]);

            // PM-RIDER-03 (PM4-ENG-04 / PM3-SRC-02): the admin queue's
            // outage is a 503, never a 200 "Loading …" mask.
            return service('response')->setStatusCode(503)->setBody(view('admin/engagement/reviews', $this->viewModel(['rows' => null, 'reports' => null], 'Loading the moderation queue failed. Please try again.')));
        }

        return view('admin/engagement/reviews', $this->viewModel([
            'rows'          => $queue,
            'reports'       => $openReports,
            'status'        => $filter?->value,
            'statuses'      => ReviewStatus::caseValues(),
            'queuePager'    => $this->pager($page, $queueTotal),
            'reportsPager'  => $this->pager($reportsPage, $openReportsTotal),
        ], null));
    }

    /** The clamped page number of one queue (PM4-ENG-03; the kernel owns the bounds). */
    private function pageNumber(string $name): int
    {
        return PageRequest::fromQuery(['page' => $this->request->getGet($name)], [], '')->page;
    }

    /**
     * @return array{page: int, total: int, totalPages: int}
     */
    private function pager(int $page, int $total): array
    {
        return [
            'page'       => $page,
            'total'      => $total,
            'totalPages' => max(1, (int) ceil($total / EngagementRules::MODERATION_PAGE_SIZE)),
        ];
    }

    /**
     * Review detail: the full row (moderation evidence included) plus its
     * reports.
     */
    public function detail(int $reviewId): ResponseInterface|string
    {
        $actor = $this->currentActor();

        if ($actor === null) {
            return redirect()->to('/login');
        }

        try {
            Authorizer::forActor($actor)->requirePermission(Permissions::ENGAGEMENT_REVIEWS_MODERATE);
        } catch (AuthorizationDeniedException) {
            return redirect()->to('/admin')->with('error', 'You do not have permission to moderate reviews.');
        }

        try {
            $review = EngagementServices::adminReviewQuery()->detail($reviewId);
        } catch (Throwable $failure) {
            log_message('error', '[engagement] review detail failed: {msg}', ['msg' => $failure->getMessage()]);

            $review = null;
        }

        if ($review === null) {
            throw PageNotFoundException::forPageNotFound();
        }

        try {
            $reports = EngagementServices::adminReviewQuery()->reportsForReview($reviewId);
        } catch (Throwable $failure) {
            log_message('error', '[engagement] review reports failed: {msg}', ['msg' => $failure->getMessage()]);

            $reports = null;
        }

        return view('admin/engagement/review_detail', [
            'title'    => 'Review #' . $reviewId,
            'review'   => $review->toArray(),
            'reports'  => $reports,
            'statuses' => ReviewStatus::caseValues(),
        ]);
    }

    /**
     * Review decision: approve / reject / suspend / re-instate (legal
     * transitions validated by the entity + TransitionGuard; a reason is
     * required for rejection and suspension).
     */
    public function moderate(int $reviewId): RedirectResponse
    {
        $actor = $this->currentActor();

        if ($actor === null) {
            return redirect()->to('/login');
        }

        $target = ReviewStatus::tryFrom((string) ($this->request->getPost('status') ?? ''));
        $reason = trim((string) ($this->request->getPost('reason') ?? ''));

        if ($target === null) {
            return $this->backWith($reviewId, 'Unknown moderation status.');
        }

        try {
            EngagementServices::moderateReview()->handle($actor, $reviewId, $target, $reason);
        } catch (AuthorizationDeniedException $refused) {
            return redirect()->to('/admin')->with('error', $refused->getMessage());
        } catch (ReviewNotFound $missing) {
            throw PageNotFoundException::forPageNotFound();
        } catch (InvalidTransitionException|InvalidReviewStatus $invalid) {
            return $this->backWith($reviewId, $invalid->getMessage());
        } catch (\InvalidArgumentException $invalid) {
            return $this->backWith($reviewId, $invalid->getMessage());
        } catch (Throwable $failure) {
            log_message('error', '[engagement] review moderate failed: {msg}', ['msg' => $failure->getMessage()]);

            return $this->backWith($reviewId, 'The moderation decision failed. Please try again.');
        }

        return $this->backWith($reviewId, 'Review moderation recorded.');
    }

    /**
     * Report resolution: dismiss or confirm one report of this review
     * (the review-status decision stays a separate explicit action — a
     * confirmed report never auto-suspends the review).
     */
    public function resolveReport(int $reviewId): RedirectResponse
    {
        $actor = $this->currentActor();

        if ($actor === null) {
            return redirect()->to('/login');
        }

        $reportId = (int) ($this->request->getPost('report_id') ?? 0);
        $raw      = (string) ($this->request->getPost('resolution') ?? '');
        $reason   = trim((string) ($this->request->getPost('reason') ?? ''));

        try {
            $resolution = ReviewReportStatus::from($raw);
        } catch (\ValueError $unknown) {
            return $this->backWith($reviewId, 'Unknown report resolution.');
        }

        if ($resolution === ReviewReportStatus::OPEN) {
            return $this->backWith($reviewId, 'Open is not a resolution.');
        }

        try {
            EngagementServices::moderateReviewReport()->handle($actor, $reportId, $resolution, $reason, $reviewId);
        } catch (AuthorizationDeniedException $refused) {
            return redirect()->to('/admin')->with('error', $refused->getMessage());
        } catch (ReviewNotFound $missing) {
            throw PageNotFoundException::forPageNotFound();
        } catch (InvalidTransitionException $invalid) {
            return $this->backWith($reviewId, 'That report is already resolved.');
        } catch (\InvalidArgumentException $invalid) {
            return $this->backWith($reviewId, $invalid->getMessage());
        } catch (Throwable $failure) {
            log_message('error', '[engagement] report resolution failed: {msg}', ['msg' => $failure->getMessage()]);

            return $this->backWith($reviewId, 'Resolving the report failed. Please try again.');
        }

        return $this->backWith($reviewId, 'Report resolution recorded.');
    }

    // ----------------------------------------------------------------
    // ViewModel helpers (PRD §27.6: explicit view data contracts)
    // ----------------------------------------------------------------

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function viewModel(array $extra, ?string $error): array
    {
        return [
            'title' => 'Review moderation',
            'error' => $error,
        ] + $extra;
    }

    private function backWith(int $reviewId, string $message): RedirectResponse
    {
        return redirect()->to('/admin/reviews/' . $reviewId)->with('message', $message);
    }

    /**
     * Request-scoped actor (RBAC-REQ-01; null only when the session
     * filter did not run, treated as guest → login).
     */
    private function currentActor(): ?ActorContext
    {
        $actor = service('actorContext');

        return $actor instanceof ActorContext ? $actor : null;
    }
}
