<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Exceptions;

use RuntimeException;

/**
 * Terminal rejection of an upload/content problem (STR-004).
 *
 * Raised by the transport gate (`uploading -> failed`) and by the content
 * gates (`scanning -> rejected`, `validated -> rejected`). Carries the
 * violation list so the creator surface can render actionable reasons;
 * rejected versions can never reach the published state.
 *
 * @covers STR-004 STR-006
 */
final class AssetRejected extends RuntimeException
{
    /**
     * @param list<string> $violations
     */
    private function __construct(
        public readonly array $violations,
        string $stage,
        string $message,
    ) {
        parent::__construct(sprintf('%s: %s', $stage, $message));
    }

    /**
     * @param list<string> $violations
     */
    public static function atTransport(array $violations): self
    {
        return new self($violations, 'upload failed', implode('; ', $violations));
    }

    /**
     * @param list<string> $violations
     */
    public static function atScan(string $findings): self
    {
        return new self([$findings], 'scan rejected', $findings);
    }

    /**
     * @param list<string> $violations
     */
    public static function atContentValidation(array $violations): self
    {
        return new self($violations, 'content rejected', implode('; ', $violations));
    }
}
