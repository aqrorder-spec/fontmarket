<?php

declare(strict_types=1);

namespace Modules\Payment\Infrastructure\Repositories;

use Common\Time\Clock;
use Modules\Payment\Domain\Contracts\PaymentWebhookEventRepositoryInterface;
use Modules\Payment\Domain\Entities\PaymentWebhookEvent;
use Modules\Payment\Infrastructure\Models\PaymentWebhookEventModel;

/**
 * CI4 implementation of the webhook event record repository
 * (PAY-003/PAY-004/PAY-005; PRD §10.7 payment_webhook_events).
 *
 * Explicit projections everywhere; the ONLY post-insert write is the
 * processed_at disposition marker. The UNIQUE provider_event_id column
 * backs findByProviderEventId (idempotency anchor, invariant 6) and
 * physically rejects racing duplicate inserts.
 *
 * lockForUpdate (audit PAY-006, wave 3): the webhook-row serialization
 * seam — a FOR UPDATE re-read inside the effect transaction that a
 * parallel delivery of the SAME event must wait for; the post-lock
 * processed_at re-check turns a racing re-delivery into a duplicate
 * close with ZERO effects (the same discipline the settlement
 * protocol applies to payment_attempts).
 *
 * @covers PAY-003 PAY-004 PAY-005 PAY-006
 */
final class DatabasePaymentWebhookEventRepository implements PaymentWebhookEventRepositoryInterface
{
    /** Entity-hydration projection (full row; payload stays the redacted copy). */
    private const PROJECTION = 'id, provider, provider_event_id, event_type, payload_redacted, '
        . 'signature_valid, received_at, processed_at';

    public function __construct(
        private readonly PaymentWebhookEventModel $model,
        private readonly Clock $clock,
    ) {
    }

    public function insert(PaymentWebhookEvent $event): int
    {
        $row = $event->toInsertRow();
        $row['received_at'] = $event->receivedAt ?? $this->clock->nowString();

        $this->model->insert($row);

        return (int) $this->model->getInsertID();
    }

    public function find(int $webhookEventId): ?PaymentWebhookEvent
    {
        return $this->hydrate(
            $this->builder()->select(self::PROJECTION)->where('id', $webhookEventId)->limit(1)->get()->getRowArray(),
        );
    }

    public function findByProviderEventId(string $provider, string $providerEventId): ?PaymentWebhookEvent
    {
        return $this->hydrate(
            $this->builder()
                ->select(self::PROJECTION)
                ->where('provider', $provider)
                ->where('provider_event_id', $providerEventId)
                ->limit(1)
                ->get()
                ->getRowArray(),
        );
    }

    public function markProcessed(int $webhookEventId, string $processedAt): void
    {
        $this->model->update($webhookEventId, ['processed_at' => $processedAt]);
    }

    /**
     * Webhook-row serialization point (audit PAY-006, wave 3): re-read
     * the event row LOCKED FOR UPDATE inside the CALLER'S open database
     * transaction — on MySQL/InnoDB a parallel delivery of the same
     * event blocks here until the first request commits (its processed_at
     * stamp lands inside that same boundary), so the post-lock
     * processed_at re-check is race-free. The SQLite lane degrades to a
     * plain re-read inside the caller's transaction (storage-level
     * serialization already holds there) — the settlement protocol's
     * lockForUpdate discipline verbatim.
     *
     * MUST be called inside an open transaction; returns null when the
     * row vanished.
     */
    public function lockForUpdate(int $webhookEventId): ?PaymentWebhookEvent
    {
        $db = $this->model->db();

        if ($db->DBDriver !== 'MySQLi') {
            return $this->find($webhookEventId);
        }

        $compiled = $this->builder()
            ->select(self::PROJECTION)
            ->where('id', $webhookEventId)
            ->limit(1)
            ->getCompiledSelect();

        $row = $db->query($compiled . ' FOR UPDATE')->getRowArray();

        return $row === null ? null : PaymentWebhookEvent::fromRow($row);
    }

    // ------------------------------------------------------------------
    // Shared query helpers
    // ------------------------------------------------------------------

    /**
     * Fresh query builder off the model (no shared state between calls).
     */
    private function builder(): \CodeIgniter\Database\BaseBuilder
    {
        return $this->model->builder();
    }

    /**
     * @param array<string, mixed>|null $row
     */
    private function hydrate(?array $row): ?PaymentWebhookEvent
    {
        return $row === null ? null : PaymentWebhookEvent::fromRow($row);
    }
}
