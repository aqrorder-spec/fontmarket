<?php

declare(strict_types=1);

namespace Tests\Support\Notification;

use DateTimeImmutable;
use Modules\Notification\Domain\Contracts\OutboxEventRepositoryInterface;
use Modules\Notification\Domain\Entities\OutboxEvent;
use Modules\Notification\Domain\Enums\OutboxStatus;
use Modules\Notification\Domain\Exceptions\OutboxRowNotFound;

/**
 * In-memory outbox_events repository (unit lane; mirrors the SQL semantics
 * of the production repository, including the drain due-window logic).
 */
final class InMemoryOutboxEventRepository implements OutboxEventRepositoryInterface
{
    /** @var array<int, array<string, mixed>> */
    private array $rows = [];

    private int $sequence = 0;

    public function insert(OutboxEvent $event): int
    {
        $id = ++$this->sequence;

        $row            = $event->toArray();
        $row['id']      = $id;
        $row['created_at'] = $row['updated_at'] = '2026-12-18 12:00:00';

        $this->rows[$id] = $row;

        return $id;
    }

    public function findById(int $id): ?OutboxEvent
    {
        return isset($this->rows[$id]) ? OutboxEvent::fromRow($this->rows[$id]) : null;
    }

    public function findByEventId(string $eventId): ?OutboxEvent
    {
        foreach ($this->rows as $row) {
            if ((string) ($row['event_id'] ?? '') === $eventId) {
                return OutboxEvent::fromRow($row);
            }
        }

        return null;
    }

    public function findDue(int $limit, DateTimeImmutable $now): array
    {
        $nowString = $now->format('Y-m-d H:i:s');
        $due       = [];

        foreach ($this->rows as $row) {
            if (! in_array($row['status'], [OutboxStatus::Pending->value, OutboxStatus::Processing->value], true)) {
                continue;
            }

            $nextAttemptAt = $row['next_attempt_at'] ?? null;

            if ($nextAttemptAt !== null && (string) $nextAttemptAt > $nowString) {
                continue;
            }

            $due[] = OutboxEvent::fromRow($row);

            if (count($due) >= $limit) {
                break;
            }
        }

        return $due;
    }

    public function claim(int $id, DateTimeImmutable $now, DateTimeImmutable $leaseUntil): bool
    {
        // OUT-001 (wave 3): mirrors the SQL conditional claim.
        if (! isset($this->rows[$id])) {
            return false;
        }

        $row       = $this->rows[$id];
        $nowString = $now->format('Y-m-d H:i:s');

        $claimable = $row['status'] === OutboxStatus::Pending->value
            || (
                $row['status'] === OutboxStatus::Processing->value
                && (($row['next_attempt_at'] ?? null) === null || (string) $row['next_attempt_at'] <= $nowString)
            );

        if (! $claimable) {
            return false;
        }

        // PM-RIDER-03 (PM5-NOT-04): attempts-in-claim (mirrors the SQL).
        $this->rows[$id]['status']          = OutboxStatus::Processing->value;
        $this->rows[$id]['next_attempt_at'] = $leaseUntil->format('Y-m-d H:i:s');
        $this->rows[$id]['updated_at']      = $nowString;
        $this->rows[$id]['attempts']        = (int) ($this->rows[$id]['attempts'] ?? 0) + 1;

        return true;
    }

    public function claimForReplay(int $id, DateTimeImmutable $now, DateTimeImmutable $leaseUntil): bool
    {
        if (! isset($this->rows[$id])) {
            return false;
        }

        $row       = $this->rows[$id];
        $nowString = $now->format('Y-m-d H:i:s');

        // Mirrors the SQL: everything is claimable EXCEPT an active
        // foreign lease (processing with an un-elapsed lease).
        $unclaimable = $row['status'] === OutboxStatus::Processing->value
            && ($row['next_attempt_at'] ?? null) !== null
            && (string) $row['next_attempt_at'] > $nowString;

        if ($unclaimable) {
            return false;
        }

        $this->rows[$id]['status']          = OutboxStatus::Processing->value;
        $this->rows[$id]['next_attempt_at'] = $leaseUntil->format('Y-m-d H:i:s');
        $this->rows[$id]['updated_at']      = $nowString;
        $this->rows[$id]['attempts']        = (int) ($this->rows[$id]['attempts'] ?? 0) + 1;

        return true;
    }

    public function markProcessed(int $id, DateTimeImmutable $lease): bool
    {
        return $this->mutate($id, [
            'status'          => OutboxStatus::Processed->value,
            'next_attempt_at' => null,
        ], $lease);
    }

    public function markFailed(int $id, int $attempts, string $lastError, DateTimeImmutable $lease): bool
    {
        return $this->mutate($id, [
            'status'          => OutboxStatus::Failed->value,
            'attempts'        => $attempts,
            'next_attempt_at' => null,
            'last_error'      => mb_substr($lastError, 0, 500),
        ], $lease);
    }

    public function reschedule(int $id, int $attempts, DateTimeImmutable $nextAttemptAt, string $lastError, DateTimeImmutable $lease): bool
    {
        return $this->mutate($id, [
            'status'          => OutboxStatus::Pending->value,
            'attempts'        => $attempts,
            'next_attempt_at' => $nextAttemptAt->format('Y-m-d H:i:s'),
            'last_error'      => mb_substr($lastError, 0, 500),
        ], $lease);
    }

    /**
     * PM5-REM-02 (PM5-NOT-02b): the fenced conditional — the write lands
     * only while the row still holds THIS claimant's lease (status
     * 'processing' + next_attempt_at = the lease), mirroring the SQL
     * predicate. A missing row still throws OutboxRowNotFound.
     *
     * @param array<string, mixed> $changes
     */
    private function mutate(int $id, array $changes, DateTimeImmutable $lease): bool
    {
        if (! isset($this->rows[$id])) {
            throw OutboxRowNotFound::forId($id);
        }

        $row = $this->rows[$id];

        $fencedOut = ($row['status'] ?? null) !== OutboxStatus::Processing->value
            || ($row['next_attempt_at'] ?? null) !== $lease->format('Y-m-d H:i:s');

        if ($fencedOut) {
            return false;
        }

        $this->rows[$id] = array_merge($row, $changes);

        return true;
    }
}
