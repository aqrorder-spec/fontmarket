<?php

declare(strict_types=1);

namespace Modules\Notification\Domain\Contracts;

use Modules\Notification\Domain\Entities\NotificationAttempt;

/**
 * Persistence contract for notification_attempts rows (PRD §6.13).
 *
 * Delivery log: write-only from the application's perspective (insert +
 * read by outbox event). Recipient addresses are operational delivery data.
 */
interface NotificationAttemptRepositoryInterface
{
    /** Insert an attempt record; returns the allocated id. */
    public function insert(NotificationAttempt $attempt): int;

    /**
     * Delivery history of one outbox row.
     *
     * @return list<NotificationAttempt>
     */
    public function listForOutboxEvent(int $outboxEventId): array;
}
