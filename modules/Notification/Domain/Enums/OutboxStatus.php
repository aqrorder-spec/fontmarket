<?php

declare(strict_types=1);

namespace Modules\Notification\Domain\Enums;

/**
 * Lifecycle of an outbox_events row (ADR-0011; PRD §8.3 invariant 15).
 *
 *   pending    → processing                   (drain picks the row up)
 *   processing → processed | failed | pending (failure retries with backoff)
 *   processed / failed are terminal.
 *
 * 'failed' is terminal only after OUTBOX_MAX_ATTEMPTS delivery tries — that
 * guard lives in the application OutboxProcessor, not in this enum.
 */
enum OutboxStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Processed = 'processed';
    case Failed = 'failed';

    /**
     * @return list<self> states this row may legally move to next
     */
    public function allowedTargets(): array
    {
        return match ($this) {
            self::Pending    => [self::Processing],
            self::Processing => [self::Processed, self::Failed, self::Pending],
            self::Processed, self::Failed => [],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->allowedTargets(), true);
    }

    public function isTerminal(): bool
    {
        return $this->allowedTargets() === [];
    }
}
