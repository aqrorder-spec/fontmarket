<?php

declare(strict_types=1);

namespace Modules\License\Presentation\Account;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\RedirectResponse;
use Common\Authorization\ActorContext;
use Common\Authorization\Permissions;
use Common\Money\Money;
use Common\Pagination\PageRequest;
use Modules\License\Config\Services as LicenseServices;

/**
 * Buyer purchase library (LIC-004 + LIC-006): GET /account/library{,/{id},/{id}/receipt}.
 *
 * Presentation responsibilities only (PRD §27.1/27.6): the authoritative
 * ENTITLEMENTS_SELF_READ check fires here at the boundary; buyer scope
 * comes from the request-scoped ActorContext userId (never from input),
 * and the queries are buyer-scoped by construction — unknown or
 * not-owned ids render 404 (IDOR-safe LIC-004: only the buyer's own
 * entitlements ever surface, permission-matrix row "library").
 *
 * ViewModel arrays only: Money value objects for prices, DTO->toArray()
 * shapes for rows, pagination envelope for the list. No SQL, no state
 * transitions, no permission math in views.
 *
 * @covers LIC-004 LIC-006
 */
final class LibraryController extends Controller
{
    /** Sort allowlist for the library listing (bounded + deterministic). */
    private const SORTS = ['id'];

    public function index(): string|RedirectResponse
    {
        $actor = $this->actor();

        if ($actor === null) {
            return redirect()->route('auth-login');
        }

        if (! $this->canReadLibrary()) {
            return $this->renderDenied();
        }

        $pageRequest = $this->pageRequest();
        $page        = LicenseServices::entitlementQuery()->listForBuyer(
            (int) $actor->userId,
            $pageRequest,
        );

        $items = [];

        foreach ($page->items as $row) {
            $items[] = $row->toArray();
        }

        return view('account/library/index', $this->viewModelBase() + [
            'items'      => $items,
            'pagination' => [
                'page'        => $page->page,
                'perPage'     => $page->perPage,
                'total'       => $page->total,
                'totalPages' => $page->totalPages(),
                'hasPrevious' => $page->hasPrevious(),
                'hasNext'     => $page->hasNext(),
            ],
        ]);
    }

    public function detail(int $id): string|RedirectResponse
    {
        $actor = $this->actor();

        if ($actor === null) {
            return redirect()->route('auth-login');
        }

        if (! $this->canReadLibrary()) {
            return $this->renderDenied();
        }

        $detail = LicenseServices::entitlementQuery()->findForBuyer((int) $actor->userId, $id);

        // Buyer-scoped lookup: absent/not-owned renders 404 (LIC-004).
        if ($detail === null) {
            return $this->renderNotFound();
        }

        $viewModel         = $detail->toArray();
        $viewModel['price'] = $detail->priceMinor > 0
            ? Money::fromMinor($detail->priceMinor, $detail->currency)
            : null;

        return view('account/library/detail', $this->viewModelBase() + [
            'entitlement' => $viewModel,
        ]);
    }

    public function receipt(int $id): string|RedirectResponse
    {
        $actor = $this->actor();

        if ($actor === null) {
            return redirect()->route('auth-login');
        }

        if (! $this->canReadLibrary()) {
            return $this->renderDenied();
        }

        $receipt = LicenseServices::licenseReceiptQuery()->receiptFor((int) $actor->userId, $id);

        // Receipts are buyer-scoped evidence: not owned -> 404 (LIC-004/006).
        if ($receipt === null) {
            return $this->renderNotFound();
        }

        return view('account/library/receipt', $this->viewModelBase() + [
            'receipt'     => $receipt,
            'orderTotal'  => Money::fromMinor((int) $receipt['order']['total_minor'], (string) $receipt['order']['currency']),
            'itemTotal'   => Money::fromMinor((int) $receipt['item']['item_total_minor'], (string) $receipt['order']['currency']),
            'unitPrice'   => Money::fromMinor((int) $receipt['item']['unit_price_minor'], (string) $receipt['order']['currency']),
            'licensePrice' => Money::fromMinor((int) $receipt['license']['price_minor'], (string) $receipt['license']['currency']),
        ]);
    }

    // --------------------------------------------------------------------
    // ViewModel helpers (PRD §27.6: explicit view data contracts)
    // --------------------------------------------------------------------

    private function canReadLibrary(): bool
    {
        return service('authorizer')->can(Permissions::ENTITLEMENTS_SELF_READ);
    }

    /**
     * Request-scoped actor snapshot (built once by the ActorContextFilter —
     * RBAC-REQ-01). Null is possible only when the session filter did not
     * run; treat as guest -> login.
     */
    private function actor(): ?ActorContext
    {
        $actor = service('actorContext');

        if ($actor === null || $actor->userId === null) {
            return null;
        }

        return $actor;
    }

    /**
     * @return array<string, mixed>
     */
    private function viewModelBase(): array
    {
        return [
            'title' => 'Your purchase library',
        ];
    }

    /** 403 denied state for logged-in actors without ENTITLEMENTS_SELF_READ. */
    private function renderDenied(): string
    {
        $this->response->setStatusCode(403);

        return view('account/library/index', $this->viewModelBase() + [
            'permissionDenied' => true,
            'items'            => [],
            'pagination'       => [
                'page'        => 1,
                'perPage'     => 0,
                'total'       => 0,
                'totalPages'  => 1,
                'hasPrevious' => false,
                'hasNext'     => false,
            ],
        ]);
    }

    /** 404 for absent/not-owned entitlements (never a leak, never an exception). */
    private function renderNotFound(): string
    {
        $this->response->setStatusCode(404);

        return view('account/library/index', $this->viewModelBase() + [
            'notFound'   => true,
            'items'      => [],
            'pagination' => [
                'page'        => 1,
                'perPage'     => 0,
                'total'       => 0,
                'totalPages'  => 1,
                'hasPrevious' => false,
                'hasNext'     => false,
            ],
        ]);
    }

    private function pageRequest(): PageRequest
    {
        try {
            return PageRequest::fromQuery($this->request->getGet(), self::SORTS, 'id');
        } catch (\InvalidArgumentException) {
            // Unknown sort falls back to the default rather than a 500.
            return PageRequest::fromQuery([], self::SORTS, 'id');
        }
    }
}
