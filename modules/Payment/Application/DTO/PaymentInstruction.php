<?php

declare(strict_types=1);

namespace Modules\Payment\Application\DTO;

/**
 * Issued payment instruction returned to Checkout (PAY-002).
 * `redirectUrl` is the provider-hosted payment page (or a local sandbox
 * page in the fake adapter posture); NULL when the provider flow needs
 * no browser redirect (offline/direct methods — MVP: never null with the
 * fake adapter).
 *
 * @covers PAY-002
 */
final class PaymentInstruction
{
    public function __construct(
        /** Selected provider id (config-driven, DEC-006 TBD; 'fake' default). */
        public readonly string $provider,
        /** Public attempt reference (opaque, server-generated). */
        public readonly string $attemptReference,
        public readonly ?string $redirectUrl,
        public readonly string $status,
        /** Attempt expiry as DB datetime string. */
        public readonly string $expiresAt,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'provider'          => $this->provider,
            'attempt_reference' => $this->attemptReference,
            'redirect_url'      => $this->redirectUrl,
            'status'            => $this->status,
            'expires_at'        => $this->expiresAt,
        ];
    }
}
