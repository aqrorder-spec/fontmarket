<?php

declare(strict_types=1);

namespace Tests\Support\License;

use DateTimeImmutable;
use Modules\Order\Application\Contracts\OrderStatusMutationInterface;

/**
 * Test double for the FROZEN Order module command seam
 * (OrderStatusMutationInterface): records every call (method + args) so
 * License issuance tests can assert "markFulfilled called once" without
 * the Order module's own state machine (same-wave sibling).
 *
 * $rejectMarkFulfilled simulates the Order seam's
 * Common\State\InvalidTransitionException for an already-fulfilled order
 * (paid->fulfilled vs fulfilled->fulfilled self-transition).
 */
final class FakeOrderStatusMutation implements OrderStatusMutationInterface
{
    /** @var list<array{method: string, orderId: int, args: array<string, mixed>}> */
    public array $calls = [];

    public bool $rejectMarkFulfilled = false;

    /** @return list<int> order ids whose markFulfilled was invoked */
    public function fulfilledOrderIds(): array
    {
        $ids = [];

        foreach ($this->calls as $call) {
            if ($call['method'] === 'markFulfilled') {
                $ids[] = $call['orderId'];
            }
        }

        return $ids;
    }

    public function markPaid(int $orderId, string $providerReference, ?DateTimeImmutable $paidAt = null): void
    {
        $this->record('markPaid', $orderId, ['providerReference' => $providerReference, 'paidAt' => $paidAt?->format('Y-m-d H:i:s')]);
    }

    public function markPaymentFailed(int $orderId, string $reason): void
    {
        $this->record('markPaymentFailed', $orderId, ['reason' => $reason]);
    }

    public function markCancelled(int $orderId, ?int $actorId, string $reason): void
    {
        $this->record('markCancelled', $orderId, ['actorId' => $actorId, 'reason' => $reason]);
    }

    public function markExpired(int $orderId): void
    {
        $this->record('markExpired', $orderId, []);
    }

    public function markRefundPartial(int $orderId, string $reason): void
    {
        $this->record('markRefundPartial', $orderId, ['reason' => $reason]);
    }

    public function markRefundFull(int $orderId, string $reason): void
    {
        $this->record('markRefundFull', $orderId, ['reason' => $reason]);
    }

    public function markDisputed(int $orderId, string $reason): void
    {
        $this->record('markDisputed', $orderId, ['reason' => $reason]);
    }

    public function markFulfilled(int $orderId): void
    {
        $this->record('markFulfilled', $orderId, []);

        if ($this->rejectMarkFulfilled) {
            throw new \Common\State\InvalidTransitionException('fulfilled', 'fulfilled', 'order', 'self-transition');
        }
    }

    public function markCompleted(int $orderId): void
    {
        $this->record('markCompleted', $orderId, []);
    }

    /**
     * @param array<string, mixed> $args
     */
    private function record(string $method, int $orderId, array $args): void
    {
        $this->calls[] = ['method' => $method, 'orderId' => $orderId, 'args' => $args];
    }
}
