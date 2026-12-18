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
}
