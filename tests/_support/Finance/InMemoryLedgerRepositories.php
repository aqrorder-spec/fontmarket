<?php

declare(strict_types=1);

namespace Tests\Support\Finance;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Finance\Domain\Contracts\LedgerAccountRepositoryInterface;
use Modules\Finance\Domain\Contracts\LedgerEntryRepositoryInterface;
use Modules\Finance\Domain\Contracts\LedgerTransactionRepositoryInterface;
use Modules\Finance\Domain\Entities\LedgerAccount;
use Modules\Finance\Domain\Entities\LedgerEntry;
use Modules\Finance\Domain\Entities\LedgerTransaction;

/**
 * In-memory ledger persistence fake for Finance unit lanes (accounts +
 * transactions + entries combined — the trio shares no colliding method
 * signatures, so one fake class is implementable; the commission-rule fake
 * lives separately because its list()/insert() signatures collide).
 *
 * APPEND-ONLY by construction: no update/delete methods exist for ledger
 * rows; transactions and entries only accumulate. Aggregations mirror the
 * database repository's single-query semantics.
 */
final class InMemoryLedgerRepositories implements
    LedgerAccountRepositoryInterface,
    LedgerTransactionRepositoryInterface,
    LedgerEntryRepositoryInterface
{
    /** @var array<int, LedgerAccount> */
    public array $accounts = [];

    /** @var array<int, LedgerTransaction> */
    public array $transactions = [];

    /** @var array<int, LedgerEntry> */
    public array $entries = [];

    private int $accountSequence     = 1;
    private int $transactionSequence = 1;
    private int $entrySequence       = 1;

    // ------------------------------------------------------------------
    // LedgerAccountRepositoryInterface
    // ------------------------------------------------------------------

    public function findOrCreateCreatorAccount(int $creatorId, string $currency): LedgerAccount
    {
        foreach ($this->accounts as $account) {
            if ($account->isCreator() && $account->creatorId === $creatorId && $account->currency === $currency) {
                return $account;
            }
        }

        $account = new LedgerAccount($this->accountSequence++, LedgerAccount::OWNER_CREATOR, $creatorId, $currency, null, null);
        $this->accounts[$account->id] = $account;

        return $account;
    }

    public function findOrCreatePlatformAccount(string $currency): LedgerAccount
    {
        foreach ($this->accounts as $account) {
            if ($account->isPlatform() && $account->currency === $currency) {
                return $account;
            }
        }

        $account = new LedgerAccount($this->accountSequence++, LedgerAccount::OWNER_PLATFORM, null, $currency, null, null);
        $this->accounts[$account->id] = $account;

        return $account;
    }

    public function find(int $id): ?LedgerAccount
    {
        return $this->accounts[$id] ?? null;
    }

    public function listForCreator(int $creatorId): array
    {
        return array_values(array_filter(
            $this->accounts,
            static fn (LedgerAccount $account): bool => $account->isCreator() && $account->creatorId === $creatorId,
        ));
    }

    /**
     * F-05 lane support: no physical row lock exists in-memory — the
     * re-read inside the caller's transaction is the whole protocol
     * here (the Database repository takes the real InnoDB FOR UPDATE).
     */
    public function lockForUpdate(int $accountId): ?LedgerAccount
    {
        return $this->find($accountId);
    }

    /**
     * F-06 lane support (run 51433194636 feedback): the identity lookup
     * — same shape as findOrCreateCreatorAccount's read arm, NULL when
     * absent so the caller exercises its cold-create fallback. The
     * InnoDB snapshot semantics the Database arm exists for do not
     * exist here; the ordering contract (first read of the boundary) is
     * what the in-memory lanes keep honest.
     */
    public function lockCreatorAccountForUpdate(int $creatorId, string $currency): ?LedgerAccount
    {
        foreach ($this->accounts as $account) {
            if ($account->isCreator() && $account->creatorId === $creatorId && $account->currency === $currency) {
                return $account;
            }
        }

        return null;
    }

    /**
     * P1-RF-01 lane support: the platform identity lookup (same shape as
     * findOrCreatePlatformAccount's read arm, NULL when absent — the
     * caller's cold-create fallback).
     */
    public function lockPlatformAccountForUpdate(string $currency): ?LedgerAccount
    {
        foreach ($this->accounts as $account) {
            if ($account->isPlatform() && $account->currency === $currency) {
                return $account;
            }
        }

        return null;
    }

    // ------------------------------------------------------------------
    // LedgerTransactionRepositoryInterface (append-only)
    // ------------------------------------------------------------------

    public function appendTransaction(LedgerTransaction $transaction, array $entries): int
    {
        $id = $this->transactionSequence++;

        $this->transactions[$id] = new LedgerTransaction(
            $id,
            $transaction->txnRef,
            $transaction->kind,
            $transaction->orderId,
            $transaction->refundRef,
            $transaction->payoutRef,
            $transaction->currency,
            $transaction->commissionConfigSnapshot,
            $transaction->createdAt,
        );

        foreach ($entries as $entry) {
            $this->entries[$this->entrySequence++] = $entry->withTransactionId($id);
        }

        return $id;
    }

    public function findByOrderAndKind(int $orderId, string $kind): ?LedgerTransaction
    {
        foreach ($this->transactions as $transaction) {
            if ($transaction->orderId === $orderId && $transaction->kind === $kind) {
                return $transaction;
            }
        }

        return null;
    }

    public function findByRefAndKind(string $refundRef, string $kind): ?LedgerTransaction
    {
        foreach ($this->transactions as $transaction) {
            if ($transaction->refundRef === $refundRef && $transaction->kind === $kind) {
                return $transaction;
            }
        }

        return null;
    }

    public function findByRef(string $txnRef): ?LedgerTransaction
    {
        foreach ($this->transactions as $transaction) {
            if ($transaction->txnRef === $txnRef) {
                return $transaction;
            }
        }

        return null;
    }

    public function list(PageRequest $page, ?string $kind = null, ?int $orderId = null, ?string $payoutRef = null): PageResult
    {
        $filtered = array_values(array_filter(
            $this->transactions,
            static function (LedgerTransaction $transaction) use ($kind, $orderId, $payoutRef): bool {
                if ($kind !== null && $kind !== '' && $transaction->kind !== $kind) {
                    return false;
                }

                if ($orderId !== null && $orderId > 0 && $transaction->orderId !== $orderId) {
                    return false;
                }

                if ($payoutRef !== null && $payoutRef !== '' && $transaction->payoutRef !== $payoutRef) {
                    return false;
                }

                return true;
            },
        ));

        return new PageResult(
            array_slice($filtered, $page->offset(), $page->perPage),
            $page->page,
            $page->perPage,
            count($filtered),
        );
    }

    public function appliedTaxLiabilityReversalMinor(int $orderId): int
    {
        // D17-BUILD-01: the in-memory twin — Σ tax_liability debits over
        // the order's transactions (the entries carry their transaction
        // ids through withTransactionId in appendTransaction).
        $sum = 0;

        foreach ($this->transactions as $transactionId => $transaction) {
            if ($transaction->orderId !== $orderId) {
                continue;
            }

            foreach ($this->entries as $entry) {
                if (
                    $entry->ledgerTransactionId === $transactionId
                    && $entry->category === \Modules\Finance\Domain\Enums\LedgerEntryCategory::TAX_LIABILITY
                    && $entry->direction === LedgerEntry::DIRECTION_DEBIT
                ) {
                    $sum += $entry->amountMinor;
                }
            }
        }

        return $sum;
    }

    // ------------------------------------------------------------------
    // LedgerEntryRepositoryInterface (append-only + aggregations)
    // ------------------------------------------------------------------

    public function insertMany(array $entries): void
    {
        foreach ($entries as $entry) {
            $this->entries[$this->entrySequence++] = $entry;
        }
    }

    public function listForTransaction(int $ledgerTransactionId): array
    {
        return array_values(array_filter(
            $this->entries,
            static fn (LedgerEntry $entry): bool => $entry->ledgerTransactionId === $ledgerTransactionId,
        ));
    }

    public function netMinorForCreator(int $creatorId, string $currency): int
    {
        $net = 0;

        foreach ($this->entries as $entry) {
            $account = $this->accounts[$entry->ledgerAccountId] ?? null;

            if ($account === null || ! $account->isCreator() || $account->creatorId !== $creatorId || $account->currency !== $currency) {
                continue;
            }

            $net += $entry->isCredit() ? $entry->amountMinor : -$entry->amountMinor;
        }

        return $net;
    }

    public function totalsForCreatorPeriod(int $creatorId, string $periodStart, string $periodEnd): array
    {
        return $this->totals(function (LedgerAccount $account) use ($creatorId): bool {
            return $account->isCreator() && $account->creatorId === $creatorId;
        }, $periodStart, $periodEnd);
    }

    public function totalsForPeriod(string $periodStart, string $periodEnd): array
    {
        return $this->totals(static fn (LedgerAccount $account): bool => $account->isCreator(), $periodStart, $periodEnd);
    }

    // ------------------------------------------------------------------
    // Test helpers
    // ------------------------------------------------------------------

    /**
     * @return list<LedgerEntry>
     */
    public function entriesForAccount(int $accountId): array
    {
        return array_values(array_filter(
            $this->entries,
            static fn (LedgerEntry $entry): bool => $entry->ledgerAccountId === $accountId,
        ));
    }

    /**
     * @param callable(LedgerAccount): bool $accountFilter
     *
     * @return list<array{currency: string, gross_minor: int, fee_minor: int, refund_minor: int, adjustment_minor: int, payout_minor: int}>
     */
    private function totals(callable $accountFilter, string $periodStart, string $periodEnd): array
    {
        $buckets = [];

        foreach ($this->entries as $entry) {
            $account = $this->accounts[$entry->ledgerAccountId] ?? null;

            if ($account === null || ! $accountFilter($account)) {
                continue;
            }

            $created = $entry->createdAt?->format('Y-m-d H:i:s') ?? $periodStart;

            if ($created < $periodStart || $created > $periodEnd) {
                continue;
            }

            $bucket = $buckets[$entry->currency] ?? [
                'currency'        => $entry->currency,
                'gross_minor'     => 0,
                'fee_minor'       => 0,
                'refund_minor'    => 0,
                'adjustment_minor' => 0,
                'payout_minor'    => 0,
            ];

            $bucket[$this->categoryKey($entry)] += $entry->amountMinor;
            $buckets[$entry->currency] = $bucket;
        }

        return array_values($buckets);
    }

    private function categoryKey(LedgerEntry $entry): string
    {
        return match ($entry->category) {
            'gross_sales'  => 'gross_minor',
            'platform_fee' => 'fee_minor',
            'refund'       => 'refund_minor',
            'adjustment'   => 'adjustment_minor',
            'payout'       => 'payout_minor',
            default        => 'adjustment_minor',
        };
    }
}
