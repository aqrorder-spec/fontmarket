<?php

declare(strict_types=1);

namespace Tests\Support\Payment;

use Common\State\InvalidTransitionException;
use DateTimeImmutable;
use Modules\Order\Application\Contracts\OrderStatusMutationInterface;

/**
 * Test double for the FROZEN Order module command seam
 * (OrderStatusMutationInterface): records every call (method + args) so
 * Payment webhook/refund tests can assert "markPaid called exactly
 * once" without the Order module's own state machine (same-wave
 * sibling).
 *
 * $failingMethods scripts the Order seam's
 * InvalidTransitionException per method (e.g. a second markPaid racing
 * an already-paid order) — keyed by method name, throwing on EVERY
 * call of that method while recording it.
 */
final class SpyOrderStatusMutation implements OrderStatusMutationInterface
{
    /** @var list<array{method: string, orderId: int, args: array<string, mixed>}> */
    public array $calls = [];

    /** @var array<string, bool> method name => throw InvalidTransitionException when called */
    public array $failingMethods = [];

    /**
     * F-02 race-lane hook: closure fired at markPaid ENTRY — before the
     * scripted failure — so a test can mutate the order-snapshot fake to
     * the post-race state (e.g. 'expired') exactly when the concurrent
     * expiry sweep's commit is simulated to land. @var Closure|null
     */
    public $onMarkPaidHook = null;

    /**
     * Session-19 failure-injection seam: method name => throw a HARD
     * RuntimeException (a storage outage behind the frozen seam — the
     * NOT-swallowed failure class; InvalidTransitionException stays the
     * designed race-swallow).
     *
     * @var array<string, bool>
     */
    public array $hardFailMethods = [];

    /** @return list<int> order ids whose markPaid was invoked */
    public function paidOrderIds(): array
    {
        $ids = [];

        foreach ($this->calls as $call) {
            if ($call['method'] === 'markPaid') {
                $ids[] = $call['orderId'];
            }
        }

        return $ids;
    }

    /** @return list<int> order ids whose markPaymentFailed was invoked */
    public function failedOrderIds(): array
    {
        $ids = [];

        foreach ($this->calls as $call) {
            if ($call['method'] === 'markPaymentFailed') {
                $ids[] = $call['orderId'];
            }
        }

        return $ids;
    }

    /** @return list<int> order ids whose markRefundFull was invoked */
    public function fullyRefundedOrderIds(): array
    {
        $ids = [];

        foreach ($this->calls as $call) {
            if ($call['method'] === 'markRefundFull') {
                $ids[] = $call['orderId'];
            }
        }

        return $ids;
    }

    /** @return list<int> order ids whose markRefundPartial was invoked */
    public function partiallyRefundedOrderIds(): array
    {
        $ids = [];

        foreach ($this->calls as $call) {
            if ($call['method'] === 'markRefundPartial') {
                $ids[] = $call['orderId'];
            }
        }

        return $ids;
    }

    public function markPaid(int $orderId, string $providerReference, ?DateTimeImmutable $paidAt = null): void
    {
        if ($this->onMarkPaidHook !== null) {
            ($this->onMarkPaidHook)();
        }

        $this->record('markPaid', $orderId, [
            'providerReference' => $providerReference,
            'paidAt'            => $paidAt?->format('Y-m-d H:i:s'),
        ]);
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

        if (($this->hardFailMethods[$method] ?? false) === true) {
            throw new \RuntimeException('scripted hard order-status-mutation failure');
        }

        if (($this->failingMethods[$method] ?? false) === true) {
            throw new InvalidTransitionException('paid', $method, 'order', 'scripted seam failure');
        }
    }
}
