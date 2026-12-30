<?php

declare(strict_types=1);

namespace Tests\Support\Payment;

use Modules\Payment\Domain\Contracts\PaymentLateRecoveryRepositoryInterface;
use Modules\Payment\Domain\Entities\PaymentLateRecovery;

/**
 * In-memory late-payment recovery case repository (F-02 test lanes):
 * satisfies the domain repository contract with array storage so
 * settlement/capture/webhook/reconciliation command tests never touch a
 * database (unit lane per CONVENTIONS.md).
 */
final class InMemoryPaymentLateRecoveryRepository implements PaymentLateRecoveryRepositoryInterface
{
    /** @var array<int, PaymentLateRecovery> recovery id => stored case */
    public array $rows = [];

    private int $nextId = 1;

    public function insertIfAbsent(PaymentLateRecovery $recovery): bool
    {
        foreach ($this->rows as $case) {
            if ($case->provider === $recovery->provider
                && $case->providerTxnId === $recovery->providerTxnId) {
                return false;
            }

            if ($case->attemptId === $recovery->attemptId) {
                return false;
            }
        }

        $id = $this->nextId++;

        $this->rows[$id] = PaymentLateRecovery::fromRow(
            $recovery->toInsertRow() + [
                'id'         => $id,
                'created_at' => '2026-12-18 12:00:00',
                'updated_at' => '2026-12-18 12:00:00',
            ],
        );

        return true;
    }

    public function findForAttempt(int $attemptId): ?PaymentLateRecovery
    {
        foreach ($this->rows as $case) {
            if ($case->attemptId === $attemptId) {
                return $case;
            }
        }

        return null;
    }

    public function findByProviderTxn(string $provider, string $providerTxnId): ?PaymentLateRecovery
    {
        foreach ($this->rows as $case) {
            if ($case->provider === $provider && $case->providerTxnId === $providerTxnId) {
                return $case;
            }
        }

        return null;
    }

    /** @return list<PaymentLateRecovery> */
    public function listOpen(int $limit): array
    {
        $open = array_values(array_filter(
            $this->rows,
            static fn (PaymentLateRecovery $case): bool => $case->status === PaymentLateRecovery::STATUS_OPEN,
        ));

        usort($open, static fn (PaymentLateRecovery $a, PaymentLateRecovery $b): int => ($a->id ?? 0) <=> ($b->id ?? 0));

        return array_slice($open, 0, $limit);
    }

    public function resolve(int $recoveryId, string $resolutionNote, int $resolvedBy, string $resolvedAt): bool
    {
        $case = $this->rows[$recoveryId] ?? null;

        if ($case === null || $case->status !== PaymentLateRecovery::STATUS_OPEN) {
            return false;
        }

        // PM6-REM-01 (PM-AUD-06 PM6-QA-01): array_replace, NOT the array
        // union — `toInsertRow() + [overrides]` kept the LEFT side's
        // status/resolved_* keys on every collision, so the double
        // answered true while the stored row stayed open (a lying
        // fixture, invisible until a lane re-read the stored state).
        $this->rows[$recoveryId] = PaymentLateRecovery::fromRow(array_replace(
            $case->toInsertRow(),
            [
                'id'              => $recoveryId,
                'status'          => PaymentLateRecovery::STATUS_RESOLVED,
                'resolution_note' => $resolutionNote,
                'resolved_by'     => $resolvedBy,
                'resolved_at'     => $resolvedAt,
                'created_at'      => $case->createdAt,
                'updated_at'      => '2026-12-18 12:00:00',
                'detected_at'     => $case->detectedAt,
            ],
        ));

        return true;
    }
}
