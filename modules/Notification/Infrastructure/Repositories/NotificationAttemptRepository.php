<?php

declare(strict_types=1);

namespace Modules\Notification\Infrastructure\Repositories;

use CodeIgniter\Database\BaseConnection;
use Common\Time\Clock;
use Modules\Notification\Domain\Contracts\NotificationAttemptRepositoryInterface;
use Modules\Notification\Domain\Entities\NotificationAttempt;
use Modules\Notification\Domain\Enums\AttemptStatus;

/**
 * Query-Builder repository for notification_attempts (insert + read-only
 * history per outbox row).
 */
final class NotificationAttemptRepository implements NotificationAttemptRepositoryInterface
{
    public function __construct(
        private readonly BaseConnection $db,
        private readonly Clock $clock,
    ) {
    }

    public function insert(NotificationAttempt $attempt): int
    {
        $row = $attempt->toArray();
        unset($row['id']);

        $row['created_at'] = $this->clock->now()->format('Y-m-d H:i:s');

        $this->db->table('notification_attempts')->insert($row);

        return (int) $this->db->insertID();
    }

    public function listForOutboxEvent(int $outboxEventId): array
    {
        $rows = $this->db->table('notification_attempts')
            ->where('outbox_event_id', $outboxEventId)
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(
            static fn (array $row): NotificationAttempt => NotificationAttempt::fromRow($row),
            $rows,
        );
    }

    /**
     * PM5-REM-02 (PM-AUD-05 PM5-NOT-02a): the email subscriber's dedupe
     * gate — one bounded existence read.
     */
    public function hasSent(int $outboxEventId): bool
    {
        return $this->db->table('notification_attempts')
            ->where('outbox_event_id', $outboxEventId)
            ->where('channel', 'email')
            ->where('status', AttemptStatus::Sent->value)
            ->limit(1)
            ->countAllResults() > 0;
    }
}
