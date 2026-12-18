<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Contracts\Gateway;

/**
 * Payment session creation result (PAY-002; PRD §12.2 seam VO).
 *
 * @param string      $reference         provider-side session reference (statusFor key)
 * @param string|null $redirectUrl       provider-hosted payment page; NULL when the
 *                                       method needs no browser redirect (never null
 *                                       with the fake adapter)
 * @param string      $rawStatus         provider vocabulary, unmapped (adapters translate)
 * @param int         $expiresAtSeconds  provider-side session expiry (unix seconds)
 */
final class PaymentGatewayResult
{
    public function __construct(
        public readonly string $reference,
        public readonly ?string $redirectUrl,
        public readonly string $rawStatus,
        public readonly int $expiresAtSeconds,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'reference'          => $this->reference,
            'redirect_url'       => $this->redirectUrl,
            'raw_status'         => $this->rawStatus,
            'expires_at_seconds' => $this->expiresAtSeconds,
        ];
    }
}
