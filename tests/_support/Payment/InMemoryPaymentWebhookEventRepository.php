<?php

declare(strict_types=1);

namespace Tests\Support\Payment;

use Closure;
use Modules\Payment\Domain\Contracts\PaymentWebhookEventRepositoryInterface;
use Modules\Payment\Domain\Entities\PaymentWebhookEvent;

/**
 * In-memory webhook event record repository (Payment module test
 * lanes): array storage satisfying the domain repository contract; the
 * UNIQUE provider_event_id anchor is honored through findByProviderEventId
 * (the physical DB constraint backs it on the integration lane).
 *
 * PAY-006 lane support: lockForUpdate can carry a scripted stamp hook —
 * when set, it fires between the lock and the returned re-read,
 * simulating the parallel delivery COMMITTING its processed_at stamp
 * exactly at the lock boundary (the race the post-lock re-check closes).
 */
final class InMemoryPaymentWebhookEventRepository implements PaymentWebhookEventRepositoryInterface
{
    /** @var array<int, PaymentWebhookEvent> webhook event id => row */
    public array $rows = [];

    /** @var Closure|null id => void; fires between "lock" and re-read */
    public $onLockHook = null;

    /** PAY-006 lane support: when true, the NEXT insert throws (the
     * duplicate-key race the physical UNIQUE fires under a parallel
     * delivery); auto-resets after one throw. */
    public bool $failNextInsert = false;

    /** PAY-006 lane support: when true, the NEXT findByProviderEventId
     * call misses (simulating the parallel delivery not yet committed at
     * the early read); auto-resets after one miss. */
    public bool $missNextFindByProviderEventId = false;

    private int $nextId = 1;

    public function insert(PaymentWebhookEvent $event): int
    {
        if ($this->failNextInsert) {
            $this->failNextInsert = false;

            throw new \RuntimeException('simulated duplicate-key insert violation (parallel delivery won)');
        }

        $id = $this->nextId++;

        $this->rows[$id] = PaymentWebhookEvent::fromRow(
            $event->toInsertRow() + ['id' => $id],
        );

        return $id;
    }

    public function find(int $webhookEventId): ?PaymentWebhookEvent
    {
        return $this->rows[$webhookEventId] ?? null;
    }

    public function findByProviderEventId(string $provider, string $providerEventId): ?PaymentWebhookEvent
    {
        if ($this->missNextFindByProviderEventId) {
            $this->missNextFindByProviderEventId = false;

            return null;
        }

        foreach ($this->rows as $event) {
            if ($event->provider === $provider && $event->providerEventId === $providerEventId) {
                return $event;
            }
        }

        return null;
    }

    public function markProcessed(int $webhookEventId, string $processedAt): void
    {
        $event = $this->rows[$webhookEventId] ?? null;

        if ($event === null) {
            return;
        }

        $this->rows[$webhookEventId] = $event->withProcessedAt($processedAt);
    }

    public function lockForUpdate(int $webhookEventId): ?PaymentWebhookEvent
    {
        if ($this->onLockHook !== null) {
            ($this->onLockHook)($webhookEventId);
        }

        return $this->rows[$webhookEventId] ?? null;
    }
}
