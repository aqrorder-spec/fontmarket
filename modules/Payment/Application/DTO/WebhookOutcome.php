<?php

declare(strict_types=1);

namespace Modules\Payment\Application\DTO;

/**
 * Webhook processing outcome envelope (PAY-003/PAY-004; the
 * WebhookController JSON reply derives from it).
 *
 *   processed=true, duplicate=false — business effect applied (or the
 *       payment state was already consistent with a CONFIRMING event);
 *   processed=false, duplicate=false — signature-valid event recorded,
 *       deliberately no state change (unknown kind / unmatched order /
 *       amount mismatch / provider-txn anomaly);
 *   processed=false, duplicate=true — re-delivered provider event:
 *       its first disposition already committed, NO business effect
 *       re-runs (PAY-004).
 *
 * @covers PAY-003 PAY-004
 */
final class WebhookOutcome
{
    public function __construct(
        public readonly bool $processed,
        public readonly bool $duplicate,
        public readonly string $eventKind,
        public readonly string $orderReference,
    ) {
    }

    /** Business effect applied for a fresh event. */
    public static function processed(string $eventKind, string $orderReference): self
    {
        return new self(true, false, $eventKind, $orderReference);
    }

    /** Recorded with NO state change (fresh, signature-valid event). */
    public static function noEffect(string $eventKind, string $orderReference): self
    {
        return new self(false, false, $eventKind, $orderReference);
    }

    /** Re-delivery of an already-dispositioned provider event. */
    public static function duplicate(string $eventKind, string $orderReference): self
    {
        return new self(false, true, $eventKind, $orderReference);
    }

    /** @return array<string, mixed> JSON reply shape (refs only, never payload/secret) */
    public function toArray(): array
    {
        return [
            'processed'       => $this->processed,
            'duplicate'       => $this->duplicate,
            'event_kind'      => $this->eventKind,
            'order_reference' => $this->orderReference,
        ];
    }
}
