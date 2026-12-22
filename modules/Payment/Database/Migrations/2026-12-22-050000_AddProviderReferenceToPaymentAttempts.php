<?php

declare(strict_types=1);

namespace Modules\Payment\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Payment-owned column addition (session-18): `provider_reference` on
 * `payment_attempts` — the provider-side session reference returned by
 * PaymentGatewayInterface::createPayment (PaymentGatewayResult->reference;
 * e.g. the PayPal Orders-v2 order id, the fake adapter's 'fakesn-' id).
 *
 * Why now: DEC-006 LANDED as PayPal (ADR-0021, owner decision
 * 2026-12-22), and ReconcilePayments (PAY-006) could only recover the
 * statusFor key by parsing the FAKE adapter's '?ref=' redirect URL —
 * the real PayPal approve link carries '?token=', not 'ref=', so every
 * real-provider attempt reconciled as 'no-provider-reference'
 * (unresolved). The stored column is the durable provider identity the
 * reconciliation inquires by; the redirect-URL parse remains only as a
 * legacy fallback for rows written before this column existed.
 *
 * NULL = legacy row (or a redirect-less method) — no backfill is
 * possible retroactively (the reference was never stored). No index:
 * the column is a VALUE handed to the provider inquiry, never a query
 * predicate (the reconcile scan stays status+created_at driven).
 *
 * @covers PAY-006
 */
final class AddProviderReferenceToPaymentAttempts extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('payment_attempts', [
            'provider_reference' => [
                'type'       => 'VARCHAR',
                'constraint' => 191,
                'null'       => true,
            ],
        ]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('payment_attempts', 'provider_reference');
    }
}
