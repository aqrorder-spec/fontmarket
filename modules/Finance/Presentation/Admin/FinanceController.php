<?php

declare(strict_types=1);

namespace Modules\Finance\Presentation\Admin;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\RedirectResponse;
use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Money\Money;
use Common\Pagination\PageRequest;
use Modules\Finance\Application\DTO\FinanceTotals;
use Modules\Finance\Config\Services as FinanceServices;
use Modules\Finance\Domain\Entities\PayoutRequest;
use Modules\Finance\Domain\Enums\PayoutRequestStatus;
use Modules\Finance\Domain\Exceptions\PayoutRequestNotFound;
use Throwable;

/**
 * Admin finance surface (FIN-003..006): overview, payouts workflow,
 * reconciliation — behind the `session` filter.
 *
 * Presentation responsibilities only (PRD §27.1/§27.6): validate input, call
 * exactly ONE application service per action, render ViewModel arrays. No
 * SQL, no state math. Reads gate FINANCE_LEDGER_READ (finance/admin
 * groups); workflow actions gate FINANCE_PAYOUTS_APPROVE inside the use
 * cases; denied actors get a 403 denied state, never a data leak.
 *
 * @covers FIN-003 FIN-004 FIN-005 FIN-006
 */
final class FinanceController extends Controller
{
    private const SORTS = ['newest'];

    /** Status filter allowlist for the payouts listing. */
    private const STATUS_FILTERS = [
        'all',
        PayoutRequestStatus::Requested->value,
        PayoutRequestStatus::Approved->value,
        PayoutRequestStatus::Processed->value,
        PayoutRequestStatus::Rejected->value,
        PayoutRequestStatus::Failed->value,
    ];

    public function overview(): string
    {
        if (! $this->canReadLedger()) {
            return $this->renderDenied('admin/finance/overview', 'Finance overview');
        }

        try {
            $pageRequest = $this->pageRequest();
            $now         = service('clock')->now();
            $periodStart = $now->modify('-30 days');
            $periodEnd   = $now;

            $totals = FinanceServices::financeOverviewQuery()->totalsByPeriod($periodStart, $periodEnd);

            $transactions = FinanceServices::financeOverviewQuery()->listAll(
                $pageRequest,
                $this->filterKind(),
                $this->filterOrderId(),
                $this->filterPayoutRef(),
            );

            return view('admin/finance/overview', $this->overviewViewModel(
                $this->totalsRows($totals),
                $this->transactionRows($transactions->items),
                $this->pagination($transactions),
            ));
        } catch (Throwable $failure) {
            log_message('error', '[finance] admin overview failed: {msg}', ['msg' => $failure->getMessage()]);

            return view('admin/finance/overview', $this->overviewViewModel(
                [],
                [],
                $this->emptyPagination(),
                'The finance overview is temporarily unavailable. Please try again shortly.',
            ));
        }
    }

    public function payouts(): string
    {
        if (! $this->canReadLedger()) {
            return $this->renderDenied('admin/finance/payouts', 'Payout requests');
        }

        $status = $this->statusFilter();

        try {
            $page = FinanceServices::payoutRequestRepository()->listByStatus(
                $status === 'all' ? null : $status,
                $this->pageRequest(),
            );

            return view('admin/finance/payouts', $this->payoutsViewModel(
                $this->payoutRows($page->items),
                $this->pagination($page),
                $status,
            ));
        } catch (Throwable $failure) {
            log_message('error', '[finance] admin payouts listing failed: {msg}', ['msg' => $failure->getMessage()]);

            return view('admin/finance/payouts', $this->payoutsViewModel(
                [],
                $this->emptyPagination(),
                $status,
                'The payout list is temporarily unavailable. Please try again shortly.',
            ));
        }
    }

    public function approve(int $payoutRequestId): string|RedirectResponse
    {
        $actor = $this->actor();

        if ($actor === null) {
            return redirect()->route('auth-login');
        }

        try {
            FinanceServices::approvePayout()->handle($actor, $payoutRequestId);
        } catch (AuthorizationDeniedException) {
            return $this->renderDeniedRedirect('You do not have permission to approve payouts.');
        } catch (PayoutRequestNotFound $exception) {
            return $this->redirectError($exception->getMessage());
        } catch (\Common\State\InvalidTransitionException $exception) {
            return $this->redirectError($exception->getMessage());
        } catch (Throwable $failure) {
            log_message('error', '[finance] payout approval failed: {msg}', ['msg' => $failure->getMessage()]);

            return $this->redirectError('The payout could not be approved. Please try again shortly.');
        }

        return redirect()->to('admin/finance/payouts')->with(
            'financeAdminNotice',
            sprintf('Payout request #%d approved.', $payoutRequestId),
        );
    }

    public function process(int $payoutRequestId): string|RedirectResponse
    {
        $actor = $this->actor();

        if ($actor === null) {
            return redirect()->route('auth-login');
        }

        // PM5-REM-02 (PM-AUD-05 PM5-ADM-04): the workflow gate moved INTO
        // ProcessPayout::handle — the controller's duplicate check is gone;
        // the command gates FINANCE_PAYOUTS_APPROVE from THIS actor before
        // any read or write.
        if (! $this->validate(['provider_ref' => ['label' => 'Provider reference', 'rules' => 'permit_empty|max_length[191]']])) {
            return $this->redirectError('Please check the provider reference and try again.');
        }

        $providerRef = trim((string) ($this->request->getPost('provider_ref') ?? ''));
        $providerRef = $providerRef === '' ? null : $providerRef;

        try {
            FinanceServices::processPayout()->handle($actor, $payoutRequestId, $providerRef);
        } catch (AuthorizationDeniedException) {
            // PM6-REM-01 (PM-AUD-06 PM6-PAY-03): the denial renders its own
            // message (the approve() sibling's arm) — never the generic
            // "try again shortly" error. The gate itself is the command's
            // (PM5-REM-02); this is the denial UX only.
            return $this->renderDeniedRedirect('You do not have permission to process payouts.');
        } catch (PayoutRequestNotFound $exception) {
            return $this->redirectError($exception->getMessage());
        } catch (\Common\State\InvalidTransitionException $exception) {
            return $this->redirectError($exception->getMessage());
        } catch (Throwable $failure) {
            log_message('error', '[finance] payout processing failed: {msg}', ['msg' => $failure->getMessage()]);

            return $this->redirectError('The payout could not be processed. Please try again shortly.');
        }

        return redirect()->to('admin/finance/payouts')->with(
            'financeAdminNotice',
            sprintf('Payout request #%d processed (transfer recorded; provider execution is TBD DEC-006).', $payoutRequestId),
        );
    }

    public function reconciliation(): string
    {
        if (! $this->canReadLedger()) {
            return $this->renderDenied('admin/finance/reconciliation', 'Payout reconciliation');
        }

        try {
            $page = FinanceServices::payoutReconciliationItemRepository()->listAll($this->pageRequest());

            return view('admin/finance/reconciliation', $this->reconciliationViewModel(
                $this->reconciliationRows($page->items),
                $this->pagination($page),
            ));
        } catch (Throwable $failure) {
            log_message('error', '[finance] admin reconciliation listing failed: {msg}', ['msg' => $failure->getMessage()]);

            return view('admin/finance/reconciliation', $this->reconciliationViewModel(
                [],
                $this->emptyPagination(),
                'The reconciliation list is temporarily unavailable. Please try again shortly.',
            ));
        }
    }

    // --------------------------------------------------------------------
    // ViewModel helpers (PRD §27.6: explicit view data contracts)
    // --------------------------------------------------------------------

    private function canReadLedger(): bool
    {
        $actor = $this->actor();

        if ($actor === null) {
            return false;
        }

        return Authorizer::forActor($actor)->can(Permissions::FINANCE_LEDGER_READ);
    }

    /**
     * @param list<FinanceTotals> $totals
     *
     * @return list<array<string, mixed>>
     */
    private function totalsRows(array $totals): array
    {
        $rows = [];

        foreach ($totals as $totalsRow) {
            $row = $totalsRow->toArray();

            foreach (['gross', 'fee', 'refund', 'adjustment', 'payable', 'payout'] as $field) {
                $row[$field . '_display'] = money_fmt(
                    Money::fromMinor((int) $row[$field . '_minor'], $totalsRow->currency),
                );
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @param list<\Modules\Finance\Application\DTO\LedgerTxnRow> $transactions
     *
     * @return list<array<string, mixed>>
     */
    private function transactionRows(array $transactions): array
    {
        $rows = [];

        foreach ($transactions as $transaction) {
            $rows[] = $transaction->toArray();
        }

        return $rows;
    }

    /**
     * @param list<PayoutRequest> $payouts
     *
     * @return list<array<string, mixed>>
     */
    private function payoutRows(array $payouts): array
    {
        $rows = [];

        foreach ($payouts as $payout) {
            $row = $payout->toArray();

            $row['amount_display'] = money_fmt(Money::fromMinor($payout->amountMinor, $payout->currency));
            $row['status_class']   = $this->statusClass($payout->status);

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @param list<\Modules\Finance\Domain\Entities\PayoutReconciliationItem> $items
     *
     * @return list<array<string, mixed>>
     */
    private function reconciliationRows(array $items): array
    {
        $rows = [];

        foreach ($items as $item) {
            $row = $item->toArray();

            $row['expected_display'] = money_fmt(Money::fromMinor($item->expectedMinor, $item->currency));

            if ($item->observedMinor !== null) {
                $row['observed_display'] = money_fmt(Money::fromMinor($item->observedMinor, $item->currency));
            } else {
                $row['observed_display'] = null;
            }

            $row['status_class'] = match ($item->status) {
                'matched'   => 'fm-badge--ok',
                'mismatched' => 'fm-badge--error',
                default     => 'fm-badge--warn',
            };

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @param list<array<string, mixed>> $totals
     * @param list<array<string, mixed>> $transactions
     * @param array<string, int|bool>    $pagination
     *
     * @return array<string, mixed>
     */
    private function overviewViewModel(array $totals, array $transactions, array $pagination, ?string $error = null): array
    {
        return [
            'title'       => 'Finance overview',
            'totals'       => $totals,
            'transactions' => $transactions,
            'pagination'   => $pagination,
            'notice'      => $this->flashMessage('financeAdminNotice'),
            'noticeError' => $this->flashMessage('financeAdminError') ?? $error,
        ];
    }

    /**
     * @param list<array<string, mixed>> $payouts
     * @param array<string, int|bool>    $pagination
     *
     * @return array<string, mixed>
     */
    private function payoutsViewModel(array $payouts, array $pagination, string $status, ?string $error = null): array
    {
        return [
            'title'        => 'Payout requests',
            'payouts'       => $payouts,
            'pagination'    => $pagination,
            'status'        => $status,
            'statusFilters' => self::STATUS_FILTERS,
            'notice'        => $this->flashMessage('financeAdminNotice'),
            'noticeError'   => $this->flashMessage('financeAdminError') ?? $error,
        ];
    }

    /**
     * @param list<array<string, mixed>> $items
     * @param array<string, int|bool>    $pagination
     *
     * @return array<string, mixed>
     */
    private function reconciliationViewModel(array $items, array $pagination, ?string $error = null): array
    {
        return [
            'title'        => 'Payout reconciliation',
            'items'         => $items,
            'pagination'    => $pagination,
            'notice'        => $this->flashMessage('financeAdminNotice'),
            'noticeError'   => $this->flashMessage('financeAdminError') ?? $error,
        ];
    }

    /**
     * 403 denied state (data never leaves the module without the gate).
     */
    private function renderDenied(string $view, string $title): string
    {
        $this->response->setStatusCode(403);

        return view($view, [
            'title'        => $title,
            'permissionDenied' => true,
            'notice'       => null,
            'noticeError'  => null,
            'totals'       => [],
            'transactions' => [],
            'payouts'      => [],
            'items'        => [],
            'status'       => 'all',
            'statusFilters' => self::STATUS_FILTERS,
            'pagination'   => $this->emptyPagination(),
        ]);
    }

    private function renderDeniedRedirect(string $message): RedirectResponse
    {
        $this->response->setStatusCode(403);

        return redirect()->to('admin/finance/payouts')->with('financeAdminError', $message);
    }

    private function redirectError(string $message): RedirectResponse
    {
        return redirect()->to('admin/finance/payouts')->with('financeAdminError', $message);
    }

    private function statusFilter(): string
    {
        $status = (string) ($this->request->getGet('status') ?? 'all');

        if (! in_array($status, self::STATUS_FILTERS, true)) {
            return 'all';
        }

        return $status;
    }

    private function filterKind(): ?string
    {
        $kind = (string) ($this->request->getGet('kind') ?? '');

        return $kind === '' ? null : $kind;
    }

    private function filterOrderId(): ?int
    {
        $orderId = (int) ($this->request->getGet('order_id') ?? 0);

        return $orderId > 0 ? $orderId : null;
    }

    private function filterPayoutRef(): ?string
    {
        $payoutRef = (string) ($this->request->getGet('payout_ref') ?? '');

        return $payoutRef === '' ? null : $payoutRef;
    }

    private function pageRequest(): PageRequest
    {
        try {
            return PageRequest::fromQuery($this->request->getGet(), self::SORTS, 'newest');
        } catch (\InvalidArgumentException) {
            // Unknown sort falls back to the default rather than a 500.
            return PageRequest::fromQuery([], self::SORTS, 'newest');
        }
    }

    private function statusClass(string $status): string
    {
        return match ($status) {
            'processed' => 'fm-badge--ok',
            'approved'   => 'fm-badge--info',
            'requested'  => 'fm-badge--warn',
            'rejected', 'failed' => 'fm-badge--muted',
            default      => 'fm-badge',
        };
    }

    /**
     * @param \Common\Pagination\PageResult $result
     *
     * @return array<string, int|bool>
     */
    private function pagination(\Common\Pagination\PageResult $result): array
    {
        return [
            'page'        => $result->page,
            'perPage'     => $result->perPage,
            'total'       => $result->total,
            'totalPages'  => $result->totalPages(),
            'hasPrevious' => $result->hasPrevious(),
            'hasNext'     => $result->hasNext(),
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

    private function flashMessage(string $key): ?string
    {
        $message = service('session')->getFlashdata($key);

        return $message === null ? null : (string) $message;
    }

    private function actor(): ?ActorContext
    {
        $actor = service('actorContext');

        if ($actor === null || $actor->userId === null) {
            return null;
        }

        return $actor;
    }
}
