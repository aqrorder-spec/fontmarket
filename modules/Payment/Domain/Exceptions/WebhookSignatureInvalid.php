<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Exceptions;

use RuntimeException;

/**
 * Webhook signature verification failed (PAY-003): missing header,
 * hash mismatch, or an unparsable body. The caller records the webhook
 * row with signature_valid=0 and replies 401 — the payload is never
 * echoed and the secret is never logged.
 *
 * @covers PAY-003
 */
final class WebhookSignatureInvalid extends RuntimeException
{
    public static function forMissingHeader(string $header): self
    {
        return new self(sprintf('Webhook signature header "%s" is absent.', $header));
    }

    public static function forProvider(string $provider): self
    {
        return new self(sprintf('Webhook signature verification failed for provider "%s".', $provider));
    }

    public static function forMalformedPayload(string $provider): self
    {
        return new self(sprintf(
            'Webhook payload from provider "%s" could not be parsed for verification.',
            $provider,
        ));
    }
}
