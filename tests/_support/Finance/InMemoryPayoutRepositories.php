<?php

declare(strict_types=1);

namespace Tests\Support\Finance;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Finance\Domain\Contracts\PayoutRequestRepositoryInterface;
use Modules\Finance\Domain\Entities\PayoutRequest;

/**
 * In-memory payout REQUEST store for Finance unit lanes (FIN-004). The
 * sibling payout stores (payout_transactions, reconciliation items,
 * creator_statements) are exercised through the SQLite integration lane
 * (FinanceRepositoryTest) instead — PHP forbids one fake class
 * implementing several repository interfaces whose insert()/find()
 * signatures collide, so only the request store (the unit-lane surface:
 * RequestPayout/ApprovePayout wiring) is faked here.
 */
final class InMemoryPayoutRepositories implements PayoutRequestRepositoryInterface
{
    /** @var array<int, PayoutRequest> */
    public array $requests = [];

    private int $sequence = 1;

    public function find(int $id): ?PayoutRequest
    {
        return $this->requests[$id] ?? null;
    }

    public function findByRef(string $payoutRef): ?PayoutRequest
    {
        foreach ($this->requests as $request) {
            if ($request->payoutRef === $payoutRef) {
                return $request;
            }
        }

        return null;
    }

    public function insert(PayoutRequest $request): int
    {
        $id = $this->sequence++;

        $this->requests[$id] = new PayoutRequest(
            $id,
            $request->payoutRef,
            $request->creatorId,
            $request->amountMinor,
            $request->currency,
            $request->status,
            $request->requestedBy,
            $request->approvedBy,
            $request->reason,
            $request->providerRef,
            $request->createdAt,
            $request->updatedAt,
            $request->processedAt,
        );

        return $id;
    }

    public function updateStatus(PayoutRequest $request, string $expectedStatus): bool
    {
        // FIN-001 (wave 3): conditional transition — compare-and-set.
        if (! isset($this->requests[$request->id])
            || $this->requests[$request->id]->status !== $expectedStatus
        ) {
            return false;
        }

        $this->requests[$request->id] = $request;

        return true;
    }

    /**
     * F-05 (financial P0 wave): the ACTIVE payout reservations of a
     * (creator_id, currency) pair — requested|approved SUM.
     */
    public function activeReservedMinorFor(int $creatorId, string $currency): int
    {
        $reserved = 0;

        foreach ($this->requests as $request) {
            if ((int) $request->creatorId === $creatorId
                && $request->currency === $currency
                && in_array($request->status, ['requested', 'approved'], true)) {
                $reserved += (int) $request->amountMinor;
            }
        }

        return $reserved;
    }

    public function lockForUpdate(int $payoutRequestId): ?PayoutRequest
    {
        return $this->find($payoutRequestId);
    }

    public function listForCreator(int $creatorId, PageRequest $page): PageResult
    {
        $filtered = array_values(array_filter(
            $this->requests,
            static fn (PayoutRequest $request): bool => $request->creatorId === $creatorId,
        ));

        return new PageResult(
            array_slice($filtered, $page->offset(), $page->perPage),
            $page->page,
            $page->perPage,
            count($filtered),
        );
    }

    public function listByStatus(?string $status, PageRequest $page): PageResult
    {
        $filtered = array_values(array_filter(
            $this->requests,
            static fn (PayoutRequest $request): bool => $status === null || $status === '' || $request->status === $status,
        ));

        return new PageResult(
            array_slice($filtered, $page->offset(), $page->perPage),
            $page->page,
            $page->perPage,
            count($filtered),
        );
    }
}
