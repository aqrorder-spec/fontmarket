<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Contracts;

use Modules\Payment\Domain\Entities\PaymentWebhookEvent;

/**
 * Webhook event record persistence (PAY-003/PAY-004/PAY-005; PRD §10.7
 * payment_webhook_events).
 *
 * The UNIQUE provider_event_id column is invariant 6's idempotency
 * anchor: a re-delivered provider event resolves to the existing row
 * (findByProviderEventId) instead of re-running the business effect.
 * Rows store the REDACTED payload only and are never rewritten after
 * disposition except for the processed_at marker.
 *
 * @covers PAY-003 PAY-004 PAY-005
 */
interface PaymentWebhookEventRepositoryInterface
{
    /** Persist a received webhook row; returns the generated id. */
    public function insert(PaymentWebhookEvent $event): int;

    public function find(int $webhookEventId): ?PaymentWebhookEvent;

    /**
     * Idempotency lookup: the row previously recorded for this
     * provider event id (null when the event is fresh).
     */
    public function findByProviderEventId(string $provider, string $providerEventId): ?PaymentWebhookEvent;

    /**
     * Disposition marker: the event's business effect (or deliberate
     * no-op) has been committed; re-deliveries short-circuit on it.
     */
    public function markProcessed(int $webhookEventId, string $processedAt): void;
}
