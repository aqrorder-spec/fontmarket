<?php

declare(strict_types=1);

namespace Modules\Finance\Presentation\Creator;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\RedirectResponse;
use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Money\Money;
use Common\Pagination\PageRequest;
use Modules\Finance\Application\DTO\PayableView;
use Modules\Finance\Application\DTO\PayoutView;
use Modules\Finance\Application\DTO\StatementSummary;
use Modules\Finance\Config\FinanceRules;
use Modules\Finance\Config\Services as FinanceServices;
use Common\Money\SupportedCurrencies;
use Modules\Finance\Domain\Exceptions\InsufficientPayable;
use Modules\Finance\Domain\Exceptions\PayoutExceedsPayable;
use Throwable;

/**
 * Creator sales surface (FIN-003/004; PRD creator area "sales" pages):
 * GET /creator/sales + POST /creator/sales/payouts, behind the `session`
 * filter.
 *
 * Presentation responsibilities only (PRD §27.1/§27.6): validate input, call
 * application services (creatorStatementQuery / payableQuery /
 * payoutRequestRepository / requestPayout), render ViewModel arrays. No
 * SQL, no state math.
 *
 * Creator scoping (IDOR discipline): the creator id resolves from the
 * actor's OWN user id — a client-supplied creator id never enters the
 * flow. Authorization: CREATOR_SELF_READ for reads; FINANCE_PAYOUTS_REQUEST
 * for the payout request (already granted to the creator group in
 * Permissions::GROUP_MATRIX — buyers lack it, so they cannot request
 * payouts; the command itself re-gates with permission-or-ownership).
 *
 * Payout currency selection is TBD (DEC-011); the form offers the platform
 * default currency list only.
 *
 * @covers FIN-003 FIN-004
 */
final class SalesController extends Controller
{
    /** Sort allowlist for the creator listings (newest first only). */
    private const SORTS = ['newest'];

    /**
     * PM-RIDER-01 (PM-AUD-06 §2.4d, 2026-12-30): the payout form's offered
     * currencies DERIVE from the closed marketplace allowlist — the same
     * authority the command's `SupportedCurrencies::assertSupported`
     * enforces — instead of a hand-copied subset (the display-only
     * duplication the audit flagged; the copy had already drifted to
     * USD-only against ALL = ['IDR','USD']). DEC-011's payout-currency
     * narrowing stays an owner decision; when it lands, the form narrows
     * with the derivation intact, never by re-copying.
     */
    private const PAYOUT_CURRENCIES = SupportedCurrencies::ALL;

    public function index(): string|RedirectResponse
    {
        $actor = $this->actor();

        if ($actor === null) {
            return redirect()->route('auth-login');
        }

        $creatorId = (int) $actor->userId;

        try {
            Authorizer::forActor($actor)->requirePermission(Permissions::CREATOR_SELF_READ);
        } catch (AuthorizationDeniedException) {
            return view('creator/sales/index', $this->viewModel(
                [],
                [],
                [],
                [],
                $this->emptyPagination(),
                null,
                'You do not have access to your sales area.',
            ));
        }

        try {
            $statements = FinanceServices::creatorStatementQuery()
                ->listForCreator($creatorId, new PageRequest(1, 10, 'newest'));

            $payouts = FinanceServices::payoutRequestRepository()
                ->listForCreator($creatorId, new PageRequest(1, 10, 'newest'));

            $payables = $this->payableRows($creatorId);

            return view('creator/sales/index', $this->viewModel(
                $this->statementRows($statements->items),
                $this->payables,
                $this->payoutRows($payouts->items),
                self::PAYOUT_CURRENCIES,
                $this->pagination($statements),
                null,
                null,
            ));
        } catch (Throwable $failure) {
            log_message(
                'error',
                '[finance] creator sales listing failed for user#{id}: {msg}',
                ['id' => $creatorId, 'msg' => $failure->getMessage()],
            );

            return view('creator/sales/index', $this->viewModel(
                [],
                [],
                [],
                [],
                $this->emptyPagination(),
                null,
                'Your sales area is temporarily unavailable. Please try again shortly.',
            ));
        }
    }

    public function requestPayout(): string|RedirectResponse
    {
        $actor = $this->actor();

        if ($actor === null) {
            return redirect()->route('auth-login');
        }

        if (! $this->validate($this->payoutRules())) {
            return redirect()->to('creator/sales')->withInput();
        }

        $post     = (array) $this->request->getPost();
        $currency = (string) ($post['currency'] ?? self::PAYOUT_CURRENCIES[0]);
        $amount   = (string) ($post['amount'] ?? '0');
        $reason   = (string) ($post['reason'] ?? '');

        try {
            $money = Money::fromDecimal($amount, $currency);
        } catch (\InvalidArgumentException) {
            return redirect()->to('creator/sales')->with('financeCreatorError', 'Please enter a valid payout amount.');
        }

        // Creator id resolves from the ACTOR (never client input — IDOR).
        try {
            FinanceServices::requestPayout()->handle(
                $actor,
                (int) $actor->userId,
                $money->minor,
                $currency,
                $reason,
            );
        } catch (PayoutExceedsPayable $exception) {
            return redirect()->to('creator/sales')->with('financeCreatorError', $exception->getMessage());
        } catch (InsufficientPayable $exception) {
            return redirect()->to('creator/sales')->with('financeCreatorError', $exception->getMessage());
        } catch (AuthorizationDeniedException) {
            return redirect()->to('creator/sales')->with('financeCreatorError', 'You do not have permission to request payouts.');
        } catch (Throwable $failure) {
            log_message('error', '[finance] payout request failed: {msg}', ['msg' => $failure->getMessage()]);

            return redirect()->to('creator/sales')->with('financeCreatorError', 'Your payout request could not be submitted. Please try again shortly.');
        }

        return redirect()->to('creator/sales')->with(
            'financeCreatorNotice',
            'Payout requested. It will be reviewed by the finance team.',
        );
    }

    // ----------------------------------------------------------------
    // ViewModel helpers (PRD §27.6: explicit view data contracts)
    // ----------------------------------------------------------------

    /**
     * @return array<string, array{label: string, rules: string}>
     */
    private function payoutRules(): array
    {
        return [
            'amount'   => ['label' => 'Amount', 'rules' => 'required|decimal'],
            'currency' => ['label' => 'Currency', 'rules' => 'required|in_list[' . implode(',', self::PAYOUT_CURRENCIES) . ']'],
            'reason'   => ['label' => 'Reason', 'rules' => 'permit_empty|max_length[191]'],
        ];
    }

    /**
     * Payable summary per currency bucket of the creator's ledger accounts
     * (invariant 10 display: credits - debits).
     *
     * @return list<array<string, mixed>>
     */
    private function payableRows(int $creatorId): array
    {
        $rows = [];

        try {
            foreach (FinanceServices::ledgerAccountRepository()->listForCreator($creatorId) as $account) {
                $payable = FinanceServices::payableQuery()->payableForCreator($creatorId, $account->currency);
                $view    = new PayableView($creatorId, $account->currency, $payable);
                $row     = $view->toArray();

                $row['payable_display'] = money_fmt(Money::fromMinor($payable, $account->currency));

                $rows[] = $row;
            }
        } catch (Throwable $failure) {
            log_message('error', '[finance] payable summary failed: {msg}', ['msg' => $failure->getMessage()]);
        }

        return $rows;
    }

    /**
     * @param list<StatementSummary> $statements
     *
     * @return list<array<string, mixed>>
     */
    private function statementRows(array $statements): array
    {
        $rows = [];

        foreach ($statements as $statement) {
            $row = $statement->toArray();

            $row['gross_display']   = money_fmt(Money::fromMinor($statement->grossMinor, $statement->currency));
            $row['fee_display']     = money_fmt(Money::fromMinor($statement->feeMinor, $statement->currency));
            $row['refund_display']  = money_fmt(Money::fromMinor($statement->refundMinor, $statement->currency));
            $row['payable_display'] = money_fmt(Money::fromMinor($statement->payableMinor, $statement->currency));

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @param list<PayoutView|\Modules\Finance\Domain\Entities\PayoutRequest> $payouts
     *
     * @return list<array<string, mixed>>
     */
    private function payoutRows(array $payouts): array
    {
        $rows = [];

        foreach ($payouts as $payout) {
            $row = $payout->toArray();

            $row['amount_display'] = money_fmt(Money::fromMinor((int) $row['amount_minor'], (string) $row['currency']));
            $row['status_class']    = $this->statusClass((string) $row['status']);

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @param list<array<string, mixed>>                     $statements
     * @param list<array<string, mixed>>                     $payables
     * @param list<array<string, mixed>>                     $payouts
     * @param list<string>                                   $currencies
     * @param array<string, int|bool>                        $pagination
     *
     * @return array<string, mixed>
     */
    private function viewModel(
        array $statements,
        array $payables,
        array $payouts,
        array $currencies,
        array $pagination,
        ?int $page,
        ?string $error,
    ): array {
        return [
            'title'        => 'Your sales',
            'statements'   => $statements,
            'payables'     => $payables,
            'payouts'      => $payouts,
            'currencies'   => $currencies,
            'pagination'   => $pagination,
            'page'         => $page,
            'salesError'   => $error,
            'notice'       => $this->flashMessage('financeCreatorNotice'),
            'noticeError' => $this->flashMessage('financeCreatorError'),
            'payoutMin'    => FinanceRules::PAYOUT_MIN_MINOR,
        ];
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

    private function flashMessage(string $key): ?string
    {
        $message = service('session')->getFlashdata($key);

        return $message === null ? null : (string) $message;
    }

    /**
     * Request-scoped actor snapshot (ActorContextFilter). Null only when
     * the session filter did not run; treat as guest → login.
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
