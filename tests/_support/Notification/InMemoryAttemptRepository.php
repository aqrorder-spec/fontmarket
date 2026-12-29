<?php

declare(strict_types=1);

namespace Tests\Support\Notification;

use Modules\Notification\Domain\Contracts\NotificationAttemptRepositoryInterface;
use Modules\Notification\Domain\Entities\NotificationAttempt;

/**
 * In-memory notification_attempts repository (unit lane).
 */
final class InMemoryAttemptRepository implements NotificationAttemptRepositoryInterface
{
    /** @var list<NotificationAttempt> */
    private array $attempts = [];

    private int $sequence = 0;

    public function insert(NotificationAttempt $attempt): int
    {
        $this->attempts[] = $attempt;

        return ++$this->sequence;
    }

    /**
     * @return list<NotificationAttempt>
     */
    public function listForOutboxEvent(int $outboxEventId): array
    {
        return array_values(array_filter(
            $this->attempts,
            static fn (NotificationAttempt $attempt): bool => $attempt->outboxEventId === $outboxEventId,
        ));
    }

    /**
     * PM5-REM-02 (PM-AUD-05 PM5-NOT-02a): the dedupe gate's in-memory
     * mirror.
     */
    public function hasSent(int $outboxEventId): bool
    {
        foreach ($this->attempts as $attempt) {
            if ($attempt->outboxEventId === $outboxEventId
                && $attempt->channel === 'email'
                && $attempt->status === \Modules\Notification\Domain\Enums\AttemptStatus::Sent
            ) {
                return true;
            }
        }

        return false;
    }
}
