<?php

declare(strict_types=1);

namespace Modules\Engagement\Presentation;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Pagination\PageRequest;
use Modules\Engagement\Config\EngagementRules;
use Modules\Engagement\Config\Services as EngagementServices;
use Modules\Engagement\Domain\Exceptions\DuplicateReview;
use Modules\Engagement\Domain\Exceptions\DuplicateReviewReport;
use Modules\Engagement\Domain\Exceptions\ReviewNotEligible;
use Modules\Engagement\Domain\Exceptions\ReviewNotFound;
use Throwable;

/**
 * Buyer review surface (PRD v2.2 §6.11 ENG; ADR-0026): the public
 * per-product review listing + rating summary, the verified-purchase
 * submission lane, the own-review edit/delete window and the report
 * lane.
 *
 * Presentation responsibilities only (PRD §27.1/§27.6): validate input
 * shape, resolve the authenticated actor, call exactly ONE application
 * service per action, then render ViewModel arrays or redirect — no
 * SQL, no state math. Domain exceptions translate to SAFE buyer
 * messages (buyer safety: no internals, no entitlement specifics beyond
 * the policy statement).
 *
 * @covers ENG-001 ENG-002 ENG-003
 */
final class ReviewController extends Controller
{
    /**
     * Public review list + rating summary for one published product
     * (slug-addressed storefront surface; PRD §11.2 route shape).
     */
    public function index(string $slug): ResponseInterface|string
    {
        $product = $this->publishedProduct($slug);

        if ($product === null) {
            return $this->response
                ->setStatusCode(404)
                ->setBody(view('storefront/pages/404', ['title' => 'Product not found']));
        }

        try {
            $page = PageRequest::fromQuery((array) $this->request->getGet(), ['newest'], 'newest');
        } catch (\InvalidArgumentException) {
            $page = PageRequest::of(1, EngagementRules::REVIEWS_PAGE_SIZE, 'newest');
        }

        try {
            $reviews = EngagementServices::reviewQuery()->listPublicForProduct(
                (int) $product['id'],
                $page,
            );
            $summary = EngagementServices::reviewQuery()->ratingSummary((int) $product['id']);
        } catch (Throwable $failure) {
            log_message('error', '[engagement] review list failed: {msg}', ['msg' => $failure->getMessage()]);

            // PM-RIDER-03 (PM4-ENG-04 / PM3-SRC-02): an infrastructure
            // failure is a 503, never a 200 "Loading … failed" mask — a
            // real outage must be visible to clients, caches and
            // status-code monitoring.
            return service('response')->setStatusCode(503)->setBody(view('storefront/catalog/reviews', $this->viewModel([
                'product'  => $product,
                'reviews'  => null,
                'summary'  => null,
                'own'      => null,
                'flags'    => $this->capabilityFlags($product),
            ], 'Loading reviews failed. Please try again.')));
        }

        return view('storefront/catalog/reviews', $this->viewModel([
            'product'  => $product,
            'reviews'  => [
                'rows'        => array_map(
                    static fn ($view): array => $view->toArray(),
                    $reviews->items,
                ),
                'page'        => $reviews->page,
                'totalPages'  => $reviews->totalPages(),
                'total'       => $reviews->total,
            ],
            'summary'  => $summary->toArray(),
            'own'      => $this->ownReviewFor((int) $product['id']),
            'flags'    => $this->capabilityFlags($product),
        ], null));
    }

    /**
     * Verified-purchase review submission (session filter; eligibility
     * re-checked server-side inside the command).
     */
    public function store(string $slug): RedirectResponse
    {
        $actor = $this->currentActor();
        $product = $this->publishedProduct($slug);

        // The route group carries NO session filter (only the ratelimit), so
        // this redirect is the guest floor: the actor context filter hands a
        // GUEST context (not null) to a signed-out request — treat it as
        // such (PM4-REM-01, PM4-COV-01; found by the first HTTP lane).
        if ($actor === null || $actor->isGuest() || $product === null) {
            return redirect()->to('/login');
        }

        // PM-RIDER-01 (PM-AUD-04 PM4-ENG-02): the shape validates at the
        // presentation edge FIRST (mirroring the entity bounds from
        // EngagementRules — no second hand-copied policy), so an invalid
        // submission never reaches the command's queries.
        if (! $this->validate([
            'rating' => 'required|integer|in_list[' . implode(',', range(EngagementRules::RATING_MIN, EngagementRules::RATING_MAX)) . ']',
            'title'  => 'permit_empty|max_length[' . EngagementRules::REVIEW_TITLE_MAX_LENGTH . ']',
            'body'   => 'required|min_length[' . EngagementRules::REVIEW_BODY_MIN_LENGTH . ']|max_length[' . EngagementRules::REVIEW_BODY_MAX_LENGTH . ']',
        ])) {
            return $this->backWith($slug, implode(' ', $this->validator->getErrors()));
        }

        $rating = (int) ($this->request->getPost('rating') ?? 0);
        $title  = trim((string) ($this->request->getPost('title') ?? ''));
        $body   = trim((string) ($this->request->getPost('body') ?? ''));

        try {
            EngagementServices::submitReview()->handle(
                $actor,
                (int) $product['id'],
                $rating,
                $title === '' ? null : $title,
                $body,
            );
        } catch (AuthorizationDeniedException $refused) {
            return $this->backWith($slug, $refused->getMessage());
        } catch (ReviewNotEligible $ineligible) {
            return $this->backWith(
                $slug,
                'Only buyers who completed a purchase of this font can review it.',
            );
        } catch (DuplicateReview $conflict) {
            return $this->backWith($slug, 'You already reviewed this font.');
        } catch (\InvalidArgumentException $invalid) {
            return $this->backWith($slug, $invalid->getMessage());
        } catch (Throwable $failure) {
            log_message('error', '[engagement] review submit failed: {msg}', ['msg' => $failure->getMessage()]);

            return $this->backWith($slug, 'Submitting the review failed. Please try again.');
        }

        return $this->backWith($slug, 'Review submitted — it will appear after moderation.');
    }

    /**
     * Owner edit of a pending review (content fields only; ownership and
     * the edit window are enforced inside the command).
     */
    public function update(int $reviewId): RedirectResponse
    {
        $actor = $this->currentActor();

        if ($actor === null) {
            return redirect()->to('/login');
        }

        // PM-RIDER-01 (PM4-ENG-02): shape-first at the presentation edge.
        if (! $this->validate([
            'rating' => 'required|integer|in_list[' . implode(',', range(EngagementRules::RATING_MIN, EngagementRules::RATING_MAX)) . ']',
            'title'  => 'permit_empty|max_length[' . EngagementRules::REVIEW_TITLE_MAX_LENGTH . ']',
            'body'   => 'required|min_length[' . EngagementRules::REVIEW_BODY_MIN_LENGTH . ']|max_length[' . EngagementRules::REVIEW_BODY_MAX_LENGTH . ']',
        ])) {
            return $this->backWithProduct($this->productOf($reviewId), implode(' ', $this->validator->getErrors()));
        }

        $rating = (int) ($this->request->getPost('rating') ?? 0);
        $title  = trim((string) ($this->request->getPost('title') ?? ''));
        $body   = trim((string) ($this->request->getPost('body') ?? ''));

        try {
            $productId = EngagementServices::updateOwnReview()->handle(
                $actor,
                $reviewId,
                $rating,
                $title === '' ? null : $title,
                $body,
            );
        } catch (AuthorizationDeniedException|ReviewNotFound $refused) {
            return $this->notFound();
        } catch (\Modules\Engagement\Domain\Exceptions\InvalidReviewStatus $closed) {
            return $this->backWithProduct($this->productOf($reviewId), $closed->getMessage());
        } catch (\InvalidArgumentException $invalid) {
            return $this->backWithProduct($this->productOf($reviewId), $invalid->getMessage());
        } catch (Throwable $failure) {
            log_message('error', '[engagement] review update failed: {msg}', ['msg' => $failure->getMessage()]);

            return $this->backWithProduct($this->productOf($reviewId), 'Updating the review failed. Please try again.');
        }

        return $this->backWithProduct($productId, 'Review updated.');
    }

    /**
     * Owner soft delete (the row survives as moderation evidence; public
     * queries stop rendering it immediately).
     */
    public function delete(int $reviewId): RedirectResponse
    {
        $actor = $this->currentActor();

        if ($actor === null) {
            return redirect()->to('/login');
        }

        try {
            $productId = EngagementServices::deleteOwnReview()->handle($actor, $reviewId);
        } catch (AuthorizationDeniedException|ReviewNotFound $refused) {
            return $this->notFound();
        } catch (Throwable $failure) {
            log_message('error', '[engagement] review delete failed: {msg}', ['msg' => $failure->getMessage()]);

            return $this->backWithProduct($this->productOf($reviewId), 'Deleting the review failed. Please try again.');
        }

        return $this->backWithProduct($productId, 'Review deleted.');
    }

    /**
     * Report a publicly visible review (one report per review/reporter;
     * the report joins the moderation queue and never auto-suspends).
     */
    public function report(int $reviewId): RedirectResponse
    {
        $actor = $this->currentActor();

        if ($actor === null) {
            return redirect()->to('/login');
        }

        // PM-RIDER-01 (PM4-ENG-02): shape-first at the presentation edge.
        if (! $this->validate([
            'reason'  => 'required|max_length[' . EngagementRules::REPORT_REASON_MAX_LENGTH . ']',
            'details' => 'permit_empty|max_length[' . EngagementRules::REPORT_DETAILS_MAX_LENGTH . ']',
        ])) {
            return $this->backWithProduct($this->productOf($reviewId), implode(' ', $this->validator->getErrors()));
        }

        $reason  = trim((string) ($this->request->getPost('reason') ?? ''));
        $details = trim((string) ($this->request->getPost('details') ?? ''));

        try {
            EngagementServices::reportReview()->handle(
                $actor,
                $reviewId,
                $reason,
                $details === '' ? null : $details,
            );
        } catch (AuthorizationDeniedException|ReviewNotFound $refused) {
            return $this->notFound();
        } catch (DuplicateReviewReport $conflict) {
            return $this->backWithProduct($this->productOf($reviewId), 'You already reported this review.');
        } catch (\InvalidArgumentException $invalid) {
            return $this->backWithProduct($this->productOf($reviewId), $invalid->getMessage());
        } catch (Throwable $failure) {
            log_message('error', '[engagement] review report failed: {msg}', ['msg' => $failure->getMessage()]);

            return $this->backWithProduct($this->productOf($reviewId), 'Reporting the review failed. Please try again.');
        }

        return $this->backWithProduct($this->productOf($reviewId), 'Report received — moderators will review it.');
    }

    // ----------------------------------------------------------------
    // ViewModel helpers (PRD §27.6: explicit view data contracts)
    // ----------------------------------------------------------------

    /**
     * @param array<string, mixed> $product
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function viewModel(array $extra, ?string $error): array
    {
        return [
            'title' => 'Reviews',
            'error' => $error,
        ] + $extra;
    }

    /**
     * Capability flags only (RBAC-REQ-02: views never re-compute
     * permissions; the command re-checks on submit). The eligibility
     * probe is best-effort: a wiring failure degrades the flag, never
     * the public page render.
     *
     * @param array<string, mixed> $product
     *
     * @return array<string, mixed>
     */
    private function capabilityFlags(array $product): array
    {
        $actor = $this->currentActor();

        $eligible = false;

        if ($actor !== null) {
            try {
                $eligible = EngagementServices::reviewEligibilityQuery()
                    ->check((int) $actor->userId, (int) $product['id'])
                    ->eligible;
            } catch (Throwable $probeFailure) {
                log_message('error', '[engagement] eligibility probe failed: {msg}', [
                    'msg' => $probeFailure->getMessage(),
                ]);
            }
        }

        return [
            'authenticated' => $actor !== null,
            'can_submit'    => $eligible,
            'rating_min'    => EngagementRules::RATING_MIN,
            'rating_max'    => EngagementRules::RATING_MAX,
        ];
    }

    /**
     * The viewer's own review block (edit/delete surface): pending or
     * published, never other buyers' rows.
     *
     * @return array<string, mixed>|null
     */
    private function ownReviewFor(int $productId): ?array
    {
        $actor = $this->currentActor();

        if ($actor === null) {
            return null;
        }

        return EngagementServices::reviewQuery()->findOwnReview((int) $actor->userId, $productId);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function publishedProduct(string $slug): ?array
    {
        $detail = \Modules\Catalog\Config\Services::publicCatalogQuery()->findPublishedBySlug($slug);

        return $detail?->toArray()['product'] ?? null;
    }

    /**
     * Product id of a review (redirect target resolution; read-only
     * seam, safe when the row is already gone).
     */
    private function productOf(int $reviewId): ?int
    {
        return EngagementServices::reviewQuery()->productIdOf($reviewId);
    }

    private function backWith(string $slug, string $message): RedirectResponse
    {
        return redirect()->to('/catalog/products/' . $slug . '/reviews')->with('message', $message);
    }

    private function backWithProduct(?int $productId, string $message): RedirectResponse
    {
        if ($productId === null) {
            return redirect()->to('/')->with('message', $message);
        }

        $card = \Modules\Catalog\Config\Services::publicCatalogQuery()->findPublishedCardById($productId);

        return $card === null
            ? redirect()->to('/')->with('message', $message)
            : $this->backWith($card->slug, $message);
    }

    private function notFound(): RedirectResponse
    {
        return redirect()->to('/')->with('error', 'That review is no longer available.');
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
