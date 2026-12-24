<?php

declare(strict_types=1);

namespace Tests\Support\Payment;

use Modules\Payment\Database\Migrations\AddProviderReferenceToPaymentAttempts;
use Modules\Payment\Database\Migrations\AddSettlementInvariantsToPaymentTables;
use Modules\Payment\Database\Migrations\RefundProviderNamespacing;
use Modules\Payment\Database\Migrations\CreatePaymentTables;
use Modules\Payment\Database\Migrations\CreatePaymentLateRecoveries;
use Modules\Payment\Database\Migrations\RefundRetryRecoveryMetadata;
use Tests\Support\Order\OrderTestDatabase;

/**
 * Shared Payment feature/integration staging helpers (mirrors
 * Tests\Support\Order\OrderTestDatabase): the Payment tables reference
 * orders (and users through refunds.actor_id), so the SQLite test lane
 * stages the Order tables FIRST (production migration order: 0001
 * users … 0700 order tables … 0800 payment tables) and reuses the Order
 * lane's parent/fixture helpers.
 */
final class PaymentTestDatabase
{
    /**
     * Full staging: Order lane parents + order tables + payment tables.
     *
     * @param list<int> $userIds users to stage (idempotent)
     */
    public static function stageAll(array $userIds = []): void
    {
        OrderTestDatabase::stageAll($userIds);

        self::ensurePaymentTables();
    }
    /**
     * Order row fixture for the Payment lane (delegates to the Order lane
     * helper so call sites stay uniform across lanes).
     *
     * @param array<string, mixed> $overrides
     */
    public static function order(int $buyerId, string $orderNumber, array $overrides = []): int
    {
        return OrderTestDatabase::order($buyerId, $orderNumber, $overrides);
    }


    /**
     * Tear down the full staging: rows only, FK-safe order (see
     * Tests\Support\Table::truncateMaster()).
     */
    public static function regressAll(): void
    {
        \Tests\Support\Table::truncateMaster();
    }

    /**
     * Stage the Payment module tables (migration 0800 + the session-18
     * 050000 provider_reference column addition + the session-19 080000
     * settlement invariants — production migration order). All are
     * no-ops when the once-migration already created the tables WITH the
     * column/keys.
     */
    public static function ensurePaymentTables(): void
    {
        if (! \Tests\Support\Table::exists('payment_attempts')) {
            (new CreatePaymentTables())->up();
        }

        self::ensureProviderReferenceColumn();
        self::ensureSettlementInvariants();
        self::ensureRefundProviderNamespacing();
        self::ensureLateRecoveries();
        self::ensureRefundRetryRecoveryMetadata();
    }

    /**
     * The late-payment recovery cases (2026-12-24-150000, F-02 financial
     * P0 wave): the durable recovery landing rows. Applied when the
     * staging path created a bare payment schema; the shared
     * once-migration chain already carries it.
     */
    private static function ensureLateRecoveries(): void
    {
        if (! \Tests\Support\Table::exists('payment_late_recoveries')) {
            (new CreatePaymentLateRecoveries())->up();
        }
    }

    /**
     * The refund retry/recovery metadata (2026-12-24-180000, P1-RF-02
     * follow-up): the refunds operational columns + the
     * refund_recovery_cases ledger. Applied when the staging path created
     * a bare schema; the shared once-migration chain already carries it.
     */
    private static function ensureRefundRetryRecoveryMetadata(): void
    {
        if (! \Tests\Support\Table::exists('refund_recovery_cases')) {
            (new RefundRetryRecoveryMetadata())->up();
        }
    }

    /**
     * The refunds provider namespacing (2026-12-23-131000, wave-3 PAY-002):
     * the provider column + composite UNIQUE (provider, provider_refund_id).
     * Applied when the staging path created a bare table; the shared
     * once-migration chain already carries it.
     */
    private static function ensureRefundProviderNamespacing(): void
    {
        $columns = array_column(
            db()->query('PRAGMA table_info(' . db()->protectIdentifiers(db()->DBPrefix . 'refunds') . ')')->getResultArray(),
            'name',
        );

        if (! in_array('provider', $columns, true)) {
            (new RefundProviderNamespacing())->up();
        }
    }

    /**
     * The provider_reference column (2026-12-22-050000) — the reconcile
     * statusFor key. Added when the 0800 staging above created a bare
     * table (the shared once-migration chain already carries it).
     */
    private static function ensureProviderReferenceColumn(): void
    {
        $columns = array_column(
            db()->query('PRAGMA table_info(' . db()->protectIdentifiers(db()->DBPrefix . 'payment_attempts') . ')')->getResultArray(),
            'name',
        );

        if (! in_array('provider_reference', $columns, true)) {
            (new AddProviderReferenceToPaymentAttempts())->up();
        }
    }

    /**
     * The settlement invariants (2026-12-22-080000, session-19 F-10):
     * UNIQUE(attempt_id) + UNIQUE(provider_txn_id) on payment_transactions
     * (explicit uk_ names — see the migration). Applied when the staging
     * path created a bare table; the once-migration chain already
     * carries them.
     */
    private static function ensureSettlementInvariants(): void
    {
        $db    = db();
        $index = 'uk_payment_transactions_attempt_id';

        if ($db->DBDriver === 'SQLite3') {
            $row = $db->query(
                'SELECT COUNT(*) AS n FROM sqlite_master WHERE type = \'index\' AND name = ' . $db->escape($index),
            )->getRowArray();

            if ((int) ($row['n'] ?? 0) > 0) {
                return;
            }
        } else {
            $rows = $db->query(
                'SHOW INDEX FROM ' . $db->protectIdentifiers($db->DBPrefix . 'payment_transactions')
                . ' WHERE Key_name = ' . $db->escape($index),
            )->getResultArray();

            if ($rows !== []) {
                return;
            }
        }

        (new AddSettlementInvariantsToPaymentTables())->up();
    }

    /**
     * Clear the Payment module rows (part of the FK-safe master list).
     */
    public static function regressPaymentTables(): void
    {
        \Tests\Support\Table::truncateMaster();
    }

    // ------------------------------------------------------------------
    // Row fixtures (explicit columns; refs unique per call)
    // ------------------------------------------------------------------

    /**
     * Payment attempt row fixture.
     *
     * @param array<string, mixed> $overrides
     */
    public static function attempt(int $orderId, string $idempotencyKey, array $overrides = []): int
    {
        $sessionRef = 'fakesn-' . self::opaque22('ref' . $orderId);

        db()->table('payment_attempts')->insert(array_merge([
            'attempt_ref'        => 'PA-' . self::opaque22('attempt' . $idempotencyKey . random_int(0, PHP_INT_MAX)),
            'order_id'           => $orderId,
            'provider'           => 'fake',
            'provider_reference' => $sessionRef,
            'amount_minor'       => 4500,
            'currency'           => 'USD',
            'status'             => 'initiated',
            'redirect_url'       => '/webhooks/fake/pay-sandbox?ref=' . $sessionRef,
            'return_url'         => '/account/orders',
            'cancel_url'         => null,
            'idempotency_key'    => $idempotencyKey,
            'created_at'         => '2026-12-18 12:00:00',
            'updated_at'         => '2026-12-18 12:00:00',
            'expires_at'         => '2026-12-19 12:00:00',
        ], $overrides));

        return (int) db()->insertID();
    }

    /**
     * Payment transaction row fixture.
     *
     * @param array<string, mixed> $overrides
     */
    public static function transaction(int $attemptId, int $orderId, array $overrides = []): int
    {
        db()->table('payment_transactions')->insert(array_merge([
            'attempt_id'       => $attemptId,
            'provider'         => 'fake',
            'provider_txn_id'  => 'ftxn-' . self::opaque22('txn' . $attemptId . random_int(0, PHP_INT_MAX)),
            'provider_event_id' => null,
            'order_id'          => $orderId,
            'amount_minor'      => 4500,
            'currency'          => 'USD',
            'status'            => 'verified',
            'verified_at'       => '2026-12-18 12:05:00',
            'created_at'        => '2026-12-18 12:05:00',
        ], $overrides));

        return (int) db()->insertID();
    }

    /**
     * Webhook event row fixture.
     *
     * @param array<string, mixed> $overrides
     */
    public static function webhookEvent(string $providerEventId, array $overrides = []): int
    {
        db()->table('payment_webhook_events')->insert(array_merge([
            'provider'         => 'fake',
            'provider_event_id' => $providerEventId,
            'event_type'       => 'payment_succeeded',
            'payload_redacted'  => '{"event_kind":"payment_succeeded"}',
            'signature_valid'  => 1,
            'received_at'      => '2026-12-18 12:05:00',
            'processed_at'     => '2026-12-18 12:05:01',
        ], $overrides));

        return (int) db()->insertID();
    }

    /**
     * Refund row fixture.
     *
     * @param array<string, mixed> $overrides
     */
    public static function refund(int $transactionId, int $orderId, array $overrides = []): int
    {
        db()->table('refunds')->insert(array_merge([
            'refund_ref'             => 'RF-' . self::opaque22('refund' . $transactionId . random_int(0, PHP_INT_MAX)),
            'payment_transaction_id' => $transactionId,
            'order_id'               => $orderId,
            'amount_minor'           => 1000,
            'currency'               => 'USD',
            'provider'               => 'fake',
            'reason'                 => 'test refund',
            'status'                 => 'requested',
            'provider_refund_id'    => null,
            'actor_id'               => null,
            'created_at'             => '2026-12-18 12:10:00',
            'updated_at'             => '2026-12-18 12:10:00',
            'processed_at'           => null,
        ], $overrides));

        return (int) db()->insertID();
    }

    /**
     * Refund recovery case row fixture (P1-RF-02 follow-up).
     *
     * @param array<string, mixed> $overrides
     */
    public static function refundRecoveryCase(int $refundId, string $refundRef, int $transactionId, int $orderId, array $overrides = []): int
    {
        db()->table('refund_recovery_cases')->insert(array_merge([
            'refund_id'               => $refundId,
            'refund_ref'              => $refundRef,
            'payment_transaction_id'  => $transactionId,
            'order_id'                => $orderId,
            'provider'                => 'fake',
            'provider_capture_id'     => null,
            'amount_minor'            => 1000,
            'currency'                => 'USD',
            'reason_code'             => \Modules\Payment\Domain\Entities\RefundRecoveryCase::REASON_RETENTION_EXPIRED_UNKNOWN_MOVEMENT,
            'status'                  => 'open',
            'resolution'              => null,
            'evidence_ref'            => null,
            'resolved_by'             => null,
            'created_at'              => '2026-12-24 12:00:00',
            'updated_at'              => '2026-12-24 12:00:00',
            'resolved_at'            => null,
        ], $overrides));

        return (int) db()->insertID();
    }

    /**
     * Deterministic 22-char base62 string for fixture refs (md5 hex
     * digits 0-9a-f are a base62 subset — mirrors OpaqueId's shape
     * without random state).
     */
    private static function opaque22(string $seed): string
    {
        $hex = substr(md5($seed), 0, 22);

        return str_pad($hex, 22, '0');
    }
}
