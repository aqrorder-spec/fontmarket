<?php

declare(strict_types=1);

namespace Tests\CommerceE2E;

use CodeIgniter\Shield\Entities\User;
use Modules\Payment\Config\Services as PaymentServices;
use Modules\Payment\Domain\Exceptions\RefundNotPossible;
use Tests\Support\CommerceE2E\CommerceTestEnvironment;

/**
 * WO Phase 4 (§7.3) — refund MECHANICS and the revocation boundary, on the
 * REAL engine with the REAL composition.
 *
 * What is exercised: the production refund command (the admin seam
 * `service('processRefund')` — it has no HTTP route), the fake gateway's
 * refund operation, the `finance.refund_processed` event through the real
 * outbox, the Finance adjustment subscriber, the cumulative allocation
 * anchor, and the duplicate-event idempotency of the ledger.
 *
 * What is NOT exercised, on purpose: policy. Who may refund, within which
 * window, with which partial rules (DEC-012 / DEC-013) and every entitlement
 * revoke/hold semantics are owner decisions that are still open — the two
 * branches below are marked SKIPPED with that reason so the block is visible
 * in every report, never silently green. The only revocation-adjacent
 * assertion is the existing fail-closed READ: a download request for an
 * entitlement row already marked revoked is denied.
 *
 * @covers PAY-004 FIN-002 DLV-002
 */
final class CommerceRefundAndRevocationTest extends CommerceTestEnvironment
{
    public function testPartialRefundsAdjustTheBooksOnceEachAndReconcileCumulatively(): void
    {
        $admin = $this->actor('admin', 'e2e-admin');
        $buyer = $this->actor('buyer', 'e2e-buyer');
        $finance = $this->actor('finance', 'e2e-finance');

        [$product] = $this->productOf($admin);
        $placed   = $this->placedOrder($buyer, $product);
        $orderId  = (int) $placed['order']['id'];

        $this->postPaymentWebhook($placed['order'], 'payment_succeeded', 'evt-refund-base')->assertStatus(200);

        // The production command's own gate: refunds start from a PAID order.
        // (Recorded: once the drain issues the entitlements the order is
        // `fulfilled`, which ProcessRefund refuses — inventory §14, F-5.)
        $first = PaymentServices::processRefund()->handle((int) $finance->id, $orderId, 1000, 'E2E partial refund #1');
        $this->drainOutbox();

        $this->assertSame(1, $this->countRows('refunds', ['order_id' => $orderId]), 'One refund row per refund operation.');
        $this->assertSame(1, $this->countRows('ledger_transactions', ['order_id' => $orderId, 'kind' => 'refund_adjustment']), 'One adjustment after the first refund.');
        $this->assertSame($first->refundId, (int) $this->row('refunds', ['order_id' => $orderId])['id'], 'The command returned the persisted refund.');
        $this->assertSame($first->amountMinor, 1000, 'The refund operation carries its amount.');
        $this->assertSame(1000, (int) $this->row('finance_refund_allocations', ['order_id' => $orderId])['cumulative_buyer_refund_minor'], 'The cumulative allocation anchor carries the first refund.');

        // The second partial refund: cumulative, exactly reconciled.
        PaymentServices::processRefund()->handle((int) $finance->id, $orderId, 1775, 'E2E partial refund #2');
        $this->drainOutbox();

        $this->assertSame(2, $this->countRows('ledger_transactions', ['order_id' => $orderId, 'kind' => 'refund_adjustment']), 'One adjustment per refund operation — two.');
        $this->assertSame(2775, (int) $this->row('finance_refund_allocations', ['order_id' => $orderId])['cumulative_buyer_refund_minor'], 'Cumulative refunds reconcile exactly to the captured total (2500 + the 275 tax).');
        // RECORDED FINDING (inventory §14, F-6): in this ordering the drain
        // runs AFTER the first refund moved the order to `partially_refunded` (the
        // and both paid-status gates refuse that status — the captured 2500
        // is never settled and no entitlement is issued, while the refund
        // adjustment IS booked. Asserted as the implemented boundary.
        $this->assertSame(0, $this->countRows('ledger_transactions', ['order_id' => $orderId, 'kind' => 'order_settlement']), 'F-6: a refund issued before the drain leaves the captured payment unsettled.');
        $this->assertSame(0, $this->countRows('entitlements', ['order_id' => $orderId]), 'F-6: ... and the order undelivered.');
    }

    public function testARefundOfAFulfilledOrderIsRefused(): void
    {
        $admin = $this->actor('admin', 'e2e-admin');
        $buyer = $this->actor('buyer', 'e2e-buyer');
        $finance = $this->actor('finance', 'e2e-finance');

        [$product] = $this->productOf($admin);
        $placed   = $this->placedOrder($buyer, $product);
        $orderId  = (int) $placed['order']['id'];

        $this->postPaymentWebhook($placed['order'], 'payment_succeeded', 'evt-refund-fulfilled')->assertStatus(200);
        $this->drainOutbox();
        $this->assertSame('fulfilled', $this->row('orders', ['id' => $orderId])['status'], 'The normal flow: paid, settled, delivered.');

        // RECORDED FINDING (inventory §14, F-5): REFUNDABLE_ORDER_STATUSES is
        // [paid, partially_refunded] — the state every DELIVERED order is in
        // is refused, so the refund command cannot refund a delivered order.
        try {
            PaymentServices::processRefund()->handle((int) $finance->id, $orderId, 1000, 'E2E refund of a delivered order');
            $this->fail('F-5 (recorded): a fulfilled order is outside the refund command\'s refundable statuses.');
        } catch (RefundNotPossible $refused) {
            $this->assertStringContainsString('fulfilled', $refused->getMessage(), 'The refusal names the status.');
        }

        $this->assertSame(0, $this->countRows('refunds'), 'Nothing was written.');
        $this->assertSame(1, $this->countRows('ledger_transactions', ['order_id' => $orderId, 'kind' => 'order_settlement']), 'The books are untouched.');
    }

    public function testADuplicateRefundEventAdjustsTheBooksOnce(): void
    {
        $admin = $this->actor('admin', 'e2e-admin');
        $buyer = $this->actor('buyer', 'e2e-buyer');
        $finance = $this->actor('finance', 'e2e-finance');

        [$product] = $this->productOf($admin);
        $placed   = $this->placedOrder($buyer, $product);
        $orderId  = (int) $placed['order']['id'];

        $this->postPaymentWebhook($placed['order'], 'payment_succeeded', 'evt-refund-dup')->assertStatus(200);
        PaymentServices::processRefund()->handle((int) $finance->id, $orderId, 1000, 'E2E refund (duplicate delivery)');
        $this->drainOutbox();

        // At-least-once redelivery of the SAME refund fact under a new outbox id.
        $event = $this->row('outbox_events', ['event_name' => 'finance.refund_processed']);
        unset($event['id']);
        $event['event_id'] = 'OE-REPLAY-' . bin2hex(random_bytes(8));
        $event['status']   = 'pending';
        db()->table('outbox_events')->insert($event);
        $this->drainOutbox();

        $this->assertSame(1, $this->countRows('ledger_transactions', ['order_id' => $orderId, 'kind' => 'refund_adjustment']), '§7.3: a duplicate refund event is idempotent — one adjustment.');
        $this->assertSame(1000, (int) $this->row('finance_refund_allocations', ['order_id' => $orderId])['cumulative_buyer_refund_minor'], '§7.3: the cumulative anchor did not move.');
    }

    public function testARefundBeyondTheCapturedTotalIsRefusedAndBooksNothing(): void
    {
        $admin = $this->actor('admin', 'e2e-admin');
        $buyer = $this->actor('buyer', 'e2e-buyer');
        $finance = $this->actor('finance', 'e2e-finance');

        [$product] = $this->productOf($admin);
        $placed   = $this->placedOrder($buyer, $product);
        $orderId  = (int) $placed['order']['id'];

        $this->postPaymentWebhook($placed['order'], 'payment_succeeded', 'evt-refund-cap')->assertStatus(200);

        try {
            PaymentServices::processRefund()->handle((int) $finance->id, $orderId, 3000, 'E2E over-refund (beyond the tax-inclusive captured 2775)');
            $this->fail('§7.3: a refund above the captured total must be refused.');
        } catch (RefundNotPossible $refused) {
            // The command's own typed refusal.
        }

        $this->assertSame(0, $this->countRows('refunds', ['order_id' => $orderId]), 'No refund row was written.');
        $this->assertSame(0, $this->countRows('ledger_transactions', ['order_id' => $orderId, 'kind' => 'refund_adjustment']), 'Nothing was booked.');
        $this->assertSame(0, $this->countRows('outbox_events', ['event_name' => 'finance.refund_processed']), 'No refund fact was emitted.');
    }

    public function testARefundOfAnUnpaidOrderIsRefused(): void
    {
        $admin = $this->actor('admin', 'e2e-admin');
        $buyer = $this->actor('buyer', 'e2e-buyer');
        $finance = $this->actor('finance', 'e2e-finance');

        [$product] = $this->productOf($admin);
        $placed   = $this->placedOrder($buyer, $product);
        $orderId  = (int) $placed['order']['id'];

        try {
            PaymentServices::processRefund()->handle((int) $finance->id, $orderId, 1000, 'E2E refund before payment');
            $this->fail('A refund of an unpaid order must be refused.');
        } catch (RefundNotPossible $refused) {
            // forState(pending_payment).
        }

        $this->assertSame(0, $this->countRows('refunds'), 'Nothing was written.');
    }

    public function testADownloadRequestForARevokedEntitlementIsDeniedWithoutAGrant(): void
    {
        $admin = $this->actor('admin', 'e2e-admin');
        $buyer = $this->actor('buyer', 'e2e-buyer');

        $entitlementId = $this->entitlementOf($admin, $buyer);

        // The row is staged as revoked DIRECTLY: no production path infers a
        // revocation, and this lane does not either — it only checks that the
        // download read side is fail-closed for such a row.
        db()->table('entitlements')->where('id', $entitlementId)->update(['status' => 'revoked']);

        $this->loginAs($buyer);
        $response = $this->postCsrf("account/downloads/{$entitlementId}");
        $this->assertContains($response->response()->getStatusCode(), [403], 'A revoked entitlement cannot request a grant.');
        $this->assertSame(0, $this->countRows('download_grants', ['entitlement_id' => $entitlementId]), 'No grant was issued.');
    }

    public function testRefundPolicyBranchesRemainBlockedOnOwnerDecisions(): void
    {
        $this->markTestSkipped(
            'BLOCKED (owner decision): refund policy — who may refund, within which window, under which partial rules — '
            . 'is DEC-012 / DEC-013, both open. Only the mechanics above are exercised; no policy is inferred (WO §7.3).',
        );
    }

    public function testEntitlementRevokeAndHoldBranchesRemainBlockedOnOwnerDecisions(): void
    {
        $this->markTestSkipped(
            'BLOCKED (owner decision): entitlement revoke / hold semantics are not approved for any scenario. '
            . 'No code may infer them (WO §7.3); only the fail-closed read of a staged revoked row is asserted.',
        );
    }

    /** @return array{0: array<string, mixed>} */
    private function productOf(User $admin): array
    {
        return [$this->publishedProduct($admin, $this->actor('creator', 'e2e-creator'), $this->actor('moderator', 'e2e-moderator'))];
    }

    private function entitlementOf(User $admin, User $buyer): int
    {
        [$product] = $this->productOf($admin);
        $placed   = $this->placedOrder($buyer, $product);

        $this->postPaymentWebhook($placed['order'], 'payment_succeeded', 'evt-' . bin2hex(random_bytes(6)))->assertStatus(200);
        $this->drainOutbox();

        return (int) $this->row('entitlements', ['order_id' => $placed['order']['id']])['id'];
    }
}
