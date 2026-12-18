<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Entities;

use InvalidArgumentException;

/**
 * Webhook event record entity (PAY-003/PAY-004/PAY-005; PRD §10.7
 * payment_webhook_events row): the received-but-REDUCED provider event.
 *
 * payloadRedacted is the gateway adapter's whitelist-rebuilt sanitized
 * copy — never the raw body, never secrets/card data (PAY-005).
 * signatureValid=false marks a rejected-signature record kept for
 * forensics only; such rows are never processed.
 *
 * @covers PAY-003 PAY-004 PAY-005
 */
final class PaymentWebhookEvent
{
    private function __construct(
        public readonly ?int $id,
        public readonly string $provider,
        public readonly string $providerEventId,
        public readonly ?string $eventType,
        public readonly string $payloadRedacted,
        public readonly bool $signatureValid,
        public readonly ?string $receivedAt,
        public readonly ?string $processedAt,
    ) {
        if ($provider === '' || $providerEventId === '') {
            throw new InvalidArgumentException('PaymentWebhookEvent provider and provider_event_id are required.');
        }
    }

    /**
     * Received (signature-verified) webhook record at intake time.
     */
    public static function received(
        string $provider,
        string $providerEventId,
        ?string $eventType,
        string $payloadRedacted,
        bool $signatureValid,
        string $receivedAt,
    ): self {
        return new self(
            id: null,
            provider: $provider,
            providerEventId: $providerEventId,
            eventType: $eventType,
            payloadRedacted: $payloadRedacted,
            signatureValid: $signatureValid,
            receivedAt: $receivedAt,
            processedAt: null,
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: isset($row['id']) ? (int) $row['id'] : null,
            provider: (string) ($row['provider'] ?? ''),
            providerEventId: (string) ($row['provider_event_id'] ?? ''),
            eventType: isset($row['event_type']) && $row['event_type'] !== null ? (string) $row['event_type'] : null,
            payloadRedacted: (string) ($row['payload_redacted'] ?? ''),
            signatureValid: (bool) ($row['signature_valid'] ?? false),
            receivedAt: isset($row['received_at']) && $row['received_at'] !== null ? (string) $row['received_at'] : null,
            processedAt: isset($row['processed_at']) && $row['processed_at'] !== null ? (string) $row['processed_at'] : null,
        );
    }

    /**
     * Copy with the disposition marker set (business effect or
     * deliberate no-op committed).
     */
    public function withProcessedAt(string $processedAt): self
    {
        return new self(
            $this->id,
            $this->provider,
            $this->providerEventId,
            $this->eventType,
            $this->payloadRedacted,
            $this->signatureValid,
            $this->receivedAt,
            $processedAt,
        );
    }

    /** @return array<string, string|int|null|bool> persistable row */
    public function toInsertRow(): array
    {
        return [
            'provider'         => $this->provider,
            'provider_event_id' => $this->providerEventId,
            'event_type'        => $this->eventType,
            'payload_redacted'  => $this->payloadRedacted,
            'signature_valid'   => $this->signatureValid ? 1 : 0,
            'received_at'       => $this->receivedAt,
        ];
    }

    /** @return array<string, mixed> ViewModel-safe projection (redacted payload only) */
    public function toArray(): array
    {
        return [
            'id'                => $this->id,
            'provider'          => $this->provider,
            'provider_event_id' => $this->providerEventId,
            'event_type'        => $this->eventType,
            'payload_redacted'  => $this->payloadRedacted,
            'signature_valid'   => $this->signatureValid,
            'received_at'       => $this->receivedAt,
            'processed_at'      => $this->processedAt,
        ];
    }
}
