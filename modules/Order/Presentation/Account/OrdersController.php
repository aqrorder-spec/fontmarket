<?php

declare(strict_types=1);

namespace Modules\Order\Presentation\Account;

use CodeIgniter\Controller;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Money\Money;
use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Order\Application\DTO\OrderDetail;
use Modules\Order\Application\DTO\OrderSummary;
use Modules\Order\Config\Services as OrderServices;
use Throwable;

/**
 * Buyer account orders surface (PAY-001; CHK-003 read side) —
 * GET /account/orders and GET /account/orders/{orderNumber}, behind the
 * `session` filter.
 *
 * Presentation responsibilities only (PRD §27.1/§27.6): validate input,
 * call exactly ONE application service (OrderQuery), render ViewModel
 * arrays. No SQL, no state math. Authorization: ORDERS_SELF_READ on the
 * request-scoped actor; buyer scope uses the actor's OWN user id — a
 * client-supplied buyer id never enters the flow (IDOR). Unknown or
 * foreign order numbers render 404 (no data leak).
 *
 * @covers PAY-001 CHK-003
 */
final class OrdersController extends Controller
{
    /** Sort allowlist for the buyer listing (newest only by design). */
    private const SORTS = ['newest'];

    // ----------------------------------------------------------------
    // GET /account/orders — orders index
    // ----------------------------------------------------------------

    public function index(): string|RedirectResponse
    {
        $actor = $this->actor();

        if ($actor === null) {
            return redirect()->route('auth-login');
        }

        try {
            Authorizer::forActor($actor)->requirePermission(Permissions::ORDERS_SELF_READ);
        } catch (AuthorizationDeniedException) {
            return view('account/orders/index', $this->viewModel(
                [],
                $this->emptyPagination(),
                null,
                'You do not have access to your orders area.',
            ));
        }

        if (! $this->validate($this->listRules())) {
            return view('account/orders/index', $this->viewModel(
                [],
                $this->emptyPagination(),
                null,
                'Please check your pagination parameters and try again.',
            ));
        }

        try {
            $page = PageRequest::fromQuery($this->request->getGet(), self::SORTS, 'newest');

            $result = OrderServices::orderQuery()->listForBuyer((int) $actor->userId, $page);

            return view('account/orders/index', $this->viewModel(
                $this->rows($result),
                $this->pagination($result),
                $page->page,
                null,
            ));
        } catch (Throwable $failure) {
            // Infrastructure failure: log internally, render the generic
            // error state — never leak SQL/stack to the client (PRD §11.3).
            log_message(
                'error',
                '[order] buyer orders listing failed: {msg}',
                ['msg' => $failure->getMessage()],
            );

            return view('account/orders/index', $this->viewModel(
                [],
                $this->emptyPagination(),
                null,
                'Your orders are temporarily unavailable. Please try again shortly.',
            ));
        }
    }

    // ----------------------------------------------------------------
    // GET /account/orders/{orderNumber} — order detail
    // ----------------------------------------------------------------

    /**
     * @throws PageNotFoundException unknown/foreign order number (404)
     */
    public function detail(string $orderNumber): string|RedirectResponse
    {
        $actor = $this->actor();

        if ($actor === null) {
            return redirect()->route('auth-login');
        }

        try {
            Authorizer::forActor($actor)->requirePermission(Permissions::ORDERS_SELF_READ);
        } catch (AuthorizationDeniedException) {
            throw PageNotFoundException::forPageNotFound();
        }

        try {
            $order = OrderServices::orderQuery()->findForBuyerByNumber(
                (int) $actor->userId,
                $orderNumber,
            );
        } catch (Throwable $failure) {
            log_message(
                'error',
                '[order] order detail lookup failed for {number}: {msg}',
                ['number' => $orderNumber, 'msg' => $failure->getMessage()],
            );

            return view('account/orders/detail', $this->detailViewModel(
                null,
                'Your order detail is temporarily unavailable. Please try again shortly.',
            ));
        }

        // Unknown or FOREIGN order numbers are indistinguishable: 404.
        if ($order === null) {
            throw PageNotFoundException::forPageNotFound();
        }

        return view('account/orders/detail', $this->detailViewModelFor($order));
    }

    // ----------------------------------------------------------------
    // ViewModel helpers (PRD §27.6: explicit view data contracts)
    // ----------------------------------------------------------------

    /**
     * @return array<string, array{label: string, rules: string}>
     */
    private function listRules(): array
    {
        return [
            'page'    => ['label' => 'Page', 'rules' => 'permit_empty|is_natural'],
            'perPage' => ['label' => 'Per page', 'rules' => 'permit_empty|is_natural'],
            'sort'    => [
                'label' => 'Sort',
                'rules' => 'permit_empty|in_list[' . implode(',', self::SORTS) . ']',
            ],
        ];
    }

    /**
     * @param list<array<string, mixed>> $orders
     * @param array<string, int|bool|string|null> $pagination
     *
     * @return array<string, mixed>
     */
    private function viewModel(array $orders, array $pagination, ?int $page, ?string $error): array
    {
        return [
            'title'       => 'Your orders',
            'orders'      => $orders,
            'pagination'  => $pagination,
            'page'        => $page,
            'ordersError' => $error,
        ];
    }

    /**
     * @param array<string, mixed>|null $order
     *
     * @return array<string, mixed>
     */
    private function detailViewModel(?array $order, ?string $error): array
    {
        return [
            'title'       => 'Order detail',
            'order'       => $order,
            'detailError' => $error,
        ];
    }

    /**
     * Buyer rows: summary payload + display money string + status badge
     * class (presentation mapping stays OUT of the view logic).
     *
     * @param PageResult<OrderSummary> $result
     *
     * @return list<array<string, mixed>>
     */
    private function rows(PageResult $result): array
    {
        $rows = [];

        foreach ($result->items as $summary) {
            $row    = $summary->toArray();
            $row['total_display'] = money_fmt(Money::fromMinor($summary->totalMinor, $summary->currency));
            $row['status_class']  = $this->statusClass($summary->status);

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Detail ViewModel: order header (display money + badge), item rows
     * (decoded license snapshot fields surfaced flat), status timeline.
     */
    private function detailViewModelFor(OrderDetail $order): array
    {
        $data = $order->toArray();

        $data['total_display']   = money_fmt(Money::fromMinor($order->totalMinor, $order->currency));
        $data['subtotal_display'] = money_fmt(Money::fromMinor($order->subtotalMinor, $order->currency));
        $data['discount_display'] = money_fmt(Money::fromMinor($order->discountMinor, $order->currency));
        $data['fee_display']     = money_fmt(Money::fromMinor($order->feeMinor, $order->currency));
        $data['tax_display']     = money_fmt(Money::fromMinor($order->taxMinor, $order->currency));
        $data['status_class']    = $this->statusClass($order->status);

        $items = [];

        foreach ($order->items as $item) {
            $row = $item;

            $snapshot = is_array($item['license_snapshot'] ?? null) ? $item['license_snapshot'] : [];
            $row['license_template_name'] = (string) ($snapshot['template_name'] ?? $snapshot['name'] ?? '');
            $row['unit_price_display']   = money_fmt(
                Money::fromMinor((int) $item['unit_price_minor'], $order->currency),
            );
            $row['total_display']        = money_fmt(
                Money::fromMinor((int) $item['total_minor'], $order->currency),
            );

            $items[] = $row;
        }

        $data['items'] = $items;

        return $data;
    }

    /**
     * Status -> badge modifier (display only; never logic).
     */
    private function statusClass(string $status): string
    {
        return match ($status) {
            'paid', 'fulfilled', 'completed' => 'fm-badge--ok',
            'pending_payment'               => 'fm-badge--info',
            'partially_refunded', 'disputed' => 'fm-badge--warn',
            'refunded', 'expired', 'cancelled', 'payment_failed' => 'fm-badge--muted',
            default                          => 'fm-badge',
        };
    }

    /**
     * Pagination block with pre-built URLs (views never assemble query
     * strings; RBAC-REQ-02 spirit — no logic in views).
     *
     * @param PageResult<OrderSummary> $page
     *
     * @return array<string, int|bool|string|null>
     */
    private function pagination(PageResult $page): array
    {
        return [
            'page'        => $page->page,
            'perPage'     => $page->perPage,
            'total'       => $page->total,
            'totalPages'  => $page->totalPages(),
            'hasPrevious' => $page->hasPrevious(),
            'hasNext'     => $page->hasNext(),
            'prevUrl'     => $page->hasPrevious() ? $this->pageUrl($page->page - 1) : null,
            'nextUrl'     => $page->hasNext() ? $this->pageUrl($page->page + 1) : null,
        ];
    }

    /**
     * @return array<string, int|bool>
     */
    private function emptyPagination(): array
    {
        return [
            'page'        => 1,
            'perPage'     => 0,
            'total'       => 0,
            'totalPages'  => 1,
            'hasPrevious' => false,
            'hasNext'     => false,
        ];
    }

    private function pageUrl(int $page): string
    {
        return '/account/orders?page=' . $page;
    }

    /**
     * Request-scoped actor snapshot (built once by the ActorContextFilter —
     * RBAC-REQ-01). Null only when the session filter did not run; treat
     * as guest → login.
     */
    private function actor(): ?ActorContext
    {
        $actor = service('actorContext');

        if ($actor === null || $actor->userId === null) {
            return null;
        }

        return $actor;
    }
}
