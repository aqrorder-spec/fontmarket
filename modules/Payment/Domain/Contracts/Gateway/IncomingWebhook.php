<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Contracts\Gateway;

/**
 * Inbound provider webhook envelope (PAY-003; PRD §12.2 seam VO).
 *
 * Carries the raw body + the relevant headers EXACTLY as received —
 * the adapter verifies the signature against the raw bytes; the body
 * itself never leaves the verification boundary un-redacted (PAY-005).
 *
 * @param array<string, string> $headers header name => value (case per the
 *                                       inbound request; adapters look keys up
 *                                       case-insensitively)
 */
final class IncomingWebhook
{
    public function __construct(
        public readonly string $provider,
        public readonly array $headers,
        public readonly string $rawBody,
    ) {
    }

    /**
     * Case-insensitive header lookup (returns '' when absent).
     */
    public function header(string $name): string
    {
        foreach ($this->headers as $key => $value) {
            if (strcasecmp((string) $key, $name) === 0) {
                return (string) $value;
            }
        }

        return '';
    }
}
