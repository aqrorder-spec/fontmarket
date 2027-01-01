<?php

declare(strict_types=1);

namespace Modules\Notification\Infrastructure\Repositories;

use CodeIgniter\Database\BaseConnection;
use Common\Time\Clock;
use DateTimeImmutable;
use Modules\Notification\Domain\Contracts\OutboxEventRepositoryInterface;
use Modules\Notification\Domain\Entities\OutboxEvent;
use Modules\Notification\Domain\Enums\OutboxStatus;
use Modules\Notification\Domain\Exceptions\OutboxRowNotFound;

/**
 * Query-Builder repository for outbox_events (SQLite-portable; no Model
 * conventions — timestamps are explicit 'Y-m-d H:i:s' strings).
 */
final class OutboxEventRepository implements OutboxEventRepositoryInterface
{
    public function __construct(
        private readonly BaseConnection $db,
        private readonly Clock $clock,
    ) {
    }

    public function insert(OutboxEvent $event): int
    {
        $row = $event->toArray();
        unset($row['id']);

        $now = $this->clock->now()->format('Y-m-d H:i:s');
        $row['created_at'] = $now;
        $row['updated_at'] = $now;

        $this->db->table('outbox_events')->insert($row);

        return (int) $this->db->insertID();
    }

    public function findById(int $id): ?OutboxEvent
    {
        $row = $this->db->table('outbox_events')
            ->where('id', $id)
            ->get()
            ->getRowArray();

        return $row === null ? null : OutboxEvent::fromRow($row);
    }

    /**
     * PM-RIDER-03 (PM5-NOT-04 tooling half): the operator replay path's
     * lookup — by the row's public event_id ('OE-…' string), the
     * identifier a runbook, a log line, or an email audit carries.
     */
    public function findByEventId(string $eventId): ?OutboxEvent
    {
        $row = $this->db->table('outbox_events')
            ->where('event_id', $eventId)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : OutboxEvent::fromRow($row);
    }

    public function findDue(int $limit, DateTimeImmutable $now): array
    {
        $nowString = $now->format('Y-m-d H:i:s');

        $rows = $this->db->table('outbox_events')
            ->whereIn('status', [OutboxStatus::Pending->value, OutboxStatus::Processing->value])
            ->groupStart()
                ->where('next_attempt_at', null)
                ->orWhere('next_attempt_at <=', $nowString)
            ->groupEnd()
            ->orderBy('id', 'ASC')
            ->limit($limit)
            ->get()
            ->getResultArray();

        return array_map(
            static fn (array $row): OutboxEvent => OutboxEvent::fromRow($row),
            $rows,
        );
    }

    public function claim(int $id, DateTimeImmutable $now, DateTimeImmutable $leaseUntil): bool
    {
        // OUT-001 (wave 3): the ATOMIC claim — conditional on the row
        // still being due (pending, or processing with an elapsed lease),
        // exactly mirroring findDue's window; zero affected rows means
        // another drain claimed it first (or the row completed).
        //
        // PM-RIDER-01 (PM-AUD-05 §1.6b, 2026-12-30): the PENDING arm now
        // carries the same next_attempt_at window findDue applies to both
        // statuses — before this, a pending row rescheduled by another
        // drain (its backoff stamped into next_attempt_at) was claimable
        // with ZERO backoff by any drain that had scanned it earlier; the
        // "exactly mirroring findDue's window" comment is TRUE for both
        // arms now.
        $nowString = $now->format('Y-m-d H:i:s');

        // PM-RIDER-03 (PM5-NOT-04): attempts-in-claim — a claim CONSUMES the
        // row's attempts budget, so a drain that dies mid-flight leaves its
        // try counted the moment the row is re-claimable (previously the
        // budget moved only on RECORDED failures: a crashed drain's try
        // never counted, and a row repeatedly crashed stayed forever at
        // attempts=0). The failure writes below stay idempotent with this
        // value (both write pre-claim n + 1).
        $this->db->table('outbox_events')
            ->where('id', $id)
            ->groupStart()
                ->groupStart()
                    ->where('status', OutboxStatus::Pending->value)
                    ->groupStart()
                        ->where('next_attempt_at', null)
                        ->orWhere('next_attempt_at <=', $nowString)
                    ->groupEnd()
                ->groupEnd()
                ->orGroupStart()
                    ->where('status', OutboxStatus::Processing->value)
                    ->groupStart()
                        ->where('next_attempt_at', null)
                        ->orWhere('next_attempt_at <=', $nowString)
                    ->groupEnd()
                ->groupEnd()
            ->groupEnd()
            ->set('status', OutboxStatus::Processing->value)
            ->set('next_attempt_at', $leaseUntil->format('Y-m-d H:i:s'))
            ->set('updated_at', $this->clock->now()->format('Y-m-d H:i:s'))
            ->set('attempts', 'attempts + 1', false)
            ->update();

        return $this->db->affectedRows() > 0;
    }

    /**
     * PM-RIDER-03 (PM5-NOT-04 tooling half): the operator replay claim —
     * unconditional by status EXCEPT an ACTIVE foreign lease: a row in
     * 'processing' with an un-elapsed lease belongs to a live drain and
     * stays untouchable (the PM5-REM-02 fence, kept); every other row —
     * pending in backoff, processed, failed (the dead letter the replay
     * exists for) — is claimable by the operator, and consumes one
     * attempts budget like any claim.
     */
    public function claimForReplay(int $id, DateTimeImmutable $now, DateTimeImmutable $leaseUntil): bool
    {
        $nowString = $now->format('Y-m-d H:i:s');

        $this->db->table('outbox_events')
            ->where('id', $id)
            ->groupStart()
                ->where('status !=', OutboxStatus::Processing->value)
                ->orGroupStart()
                    ->where('status', OutboxStatus::Processing->value)
                    ->groupStart()
                        ->where('next_attempt_at', null)
                        ->orWhere('next_attempt_at <=', $nowString)
                    ->groupEnd()
                ->groupEnd()
            ->groupEnd()
            ->set('status', OutboxStatus::Processing->value)
            ->set('next_attempt_at', $leaseUntil->format('Y-m-d H:i:s'))
            ->set('updated_at', $this->clock->now()->format('Y-m-d H:i:s'))
            ->set('attempts', 'attempts + 1', false)
            ->update();

        return $this->db->affectedRows() > 0;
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
     * PM5-REM-02 (PM-AUD-05 PM5-NOT-02b): every terminal write is FENCED
     * with the claimant's lease — `WHERE id = ? AND status = 'processing'
     * AND next_attempt_at = <the claimant's lease>` — so a stale drain
     * (its lease taken over by a newer claim) moves NOTHING. A missing
     * row still throws OutboxRowNotFound (the explicit existence read).
     *
     * @param array<string, mixed> $changes
     */
    private function mutate(int $id, array $changes, DateTimeImmutable $lease): bool
    {
        $exists = $this->db->table('outbox_events')
            ->select('id')
            ->where('id', $id)
            ->get()
            ->getRow();

        if ($exists === null) {
            throw OutboxRowNotFound::forId($id);
        }

        $changes['updated_at'] = $this->clock->now()->format('Y-m-d H:i:s');

        $this->db->table('outbox_events')
            ->where('id', $id)
            ->where('status', OutboxStatus::Processing->value)
            ->where('next_attempt_at', $lease->format('Y-m-d H:i:s'))
            ->update($changes);

        return $this->db->affectedRows() > 0;
    }
}
