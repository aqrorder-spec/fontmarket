<?php

declare(strict_types=1);

namespace Modules\Payment\Infrastructure\Adapters\PayPal;

/**
 * PayPal HTTP response envelope (adapter-internal DTO).
 *
 * Body stays a string — the adapter parses provider JSON itself and
 * NEVER hands raw provider payloads across the module seam (PAY-005
 * redaction rule applies to every provider, PayPal included).
 */
final class PayPalHttpResponse
{
    public function __construct(
        public readonly int $status,
        public readonly string $body,
    ) {
    }

    /** Parsed JSON body (null when the body is not valid JSON). */
    public function json(): ?array
    {
        $decoded = json_decode($this->body, true);

        return is_array($decoded) ? $decoded : null;
    }

    public function ok(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }
}
