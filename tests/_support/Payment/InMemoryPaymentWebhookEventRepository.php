<?php

declare(strict_types=1);

namespace Tests\Support\Payment;

use Modules\Payment\Domain\Contracts\PaymentWebhookEventRepositoryInterface;
use Modules\Payment\Domain\Entities\PaymentWebhookEvent;

/**
 * In-memory webhook event record repository (Payment module test
 * lanes): array storage satisfying the domain repository contract; the
 * UNIQUE provider_event_id anchor is honored through findByProviderEventId
 * (the physical DB constraint backs it on the integration lane).
 */
final class InMemoryPaymentWebhookEventRepository implements PaymentWebhookEventRepositoryInterface
{
    /** @var array<int, PaymentWebhookEvent> webhook event id => row */
    public array $rows = [];

    private int $nextId = 1;

    public function insert(PaymentWebhookEvent $event): int
    {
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
}
