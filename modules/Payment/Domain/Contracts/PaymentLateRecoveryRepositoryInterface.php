<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Contracts;

use Modules\Payment\Domain\Entities\PaymentLateRecovery;

/**
 * Late-payment recovery case persistence (F-02, financial P0 wave).
 *
 * Implementations MUST use explicit projections (no SELECT *), keep
 * money rows exactly as handed by the entity, and back the
 * insertIfAbsent idempotency with the schema UNIQUE anchors
 * (provider, provider_txn_id) + (attempt_id).
 *
 * @covers F-02
 */
interface PaymentLateRecoveryRepositoryInterface
{
    /**
     * Idempotent detection write: inserts ONLY when no case exists yet
     * for the provider movement (UNIQUE (provider, provider_txn_id) /
     * UNIQUE (attempt_id) — whichever collides first resolves the case
     * identity). Returns TRUE when THIS call created the row, FALSE when
     * the case already existed (a repeated webhook/reconciliation run
     * resolves to the SAME case, never a second one).
     *
     * MUST be called inside the caller's open transaction (the recovery
     * case rides the settlement boundary).
     */
    public function insertIfAbsent(PaymentLateRecovery $recovery): bool;

    /** The case recorded for the attempt, when one exists. */
    public function findForAttempt(int $attemptId): ?PaymentLateRecovery;

    /**
     * The case recorded for a provider movement (recovery workflow
     * lookup by provider + provider transaction id).
     */
    public function findByProviderTxn(string $provider, string $providerTxnId): ?PaymentLateRecovery;

    /** @return list<PaymentLateRecovery> open cases, oldest first (ops queue). */
    public function listOpen(int $limit): array;

    /**
     * One-way disposition: resolves the case (status open -> resolved,
     * note + resolver + timestamp). Conditional single-writer write:
     * returns TRUE when THIS call resolved it; FALSE when it was already
     * resolved (or vanished) — a repeated workflow run never
     * double-resolves.
     */
    public function resolve(int $recoveryId, string $resolutionNote, int $resolvedBy, string $resolvedAt): bool;
}
