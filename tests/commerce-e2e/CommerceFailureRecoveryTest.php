<?php

declare(strict_types=1);

namespace Tests\CommerceE2E;

use CodeIgniter\Shield\Entities\User;
use Modules\Asset\Domain\Exceptions\AssetRejected;
use Modules\Asset\Infrastructure\Adapters\Scanning\ScannerUnavailable;
use Tests\Support\Asset\FakeRejectingScanner;
use Tests\Support\Asset\UnavailableScannerFake;
use Tests\Support\CommerceE2E\CommerceTestEnvironment;

/**
 * WO Phase 4 (§7.3) — the negative and recovery journeys of the commerce
 * path, on the REAL engine with the REAL composition. Every lane drives the
 * failure through the production surface (route, command, processor, or a
 * swapped EXTERNAL boundary: scanner, storage transport, provider) and
 * asserts the persisted outcome: fail-closed, idempotent, nothing half-done.
 *
 * What this file deliberately does NOT do: invent policy. Coupon fixtures
 * (§7.2 step 10), refund rules (DEC-012/DEC-013) and entitlement revocation
 * semantics are owner decisions; the refund/revocation file states the
 * blocked branches explicitly.
 *
 * @covers CHK-004 PAY-002 PAY-003 AST-004 DLV-002 NTF-003
 */
final class CommerceFailureRecoveryTest extends CommerceTestEnvironment
{
    public function testAnUnsupportedProviderCurrencyRouteIsRefusedBeforeAnyOrderExists(): void
    {
        $admin     = $this->actor('admin', 'e2e-admin');
        $buyer     = $this->actor('buyer', 'e2e-buyer');
        $creator   = $this->actor('creator', 'e2e-creator');
        $moderator = $this->actor('moderator', 'e2e-moderator');

        // A product priced in a currency the marketplace serves but the
        // selected provider does not (PayPal x IDR — DEC-IDR-PAYMENT-ROUTE).
        // The refusal must precede any provider call: this lane never reaches
        // the live adapter's transport.
        $this->useProvider('paypal');
        $product = $this->publishedProduct($admin, $creator, $moderator, '400000', 'IDR');

        $ref = $this->checkoutOf($buyer, $product['slug'], $product['optionId']);
        $this->assertSame('IDR', $this->row('checkout_sessions', ['session_ref' => $ref])['currency'], 'The session carries the IDR price.');

        $this->confirmCheckout($buyer, $ref);

        $this->assertSame(0, $this->countRows('orders'), '§7.3: an unsupported provider/currency route places no order.');
        $this->assertSame(0, $this->countRows('payment_attempts'), '§7.3: ... and no payment attempt — the provider was never called.');
        $this->assertSame('initiated', $this->row('checkout_sessions', ['session_ref' => $ref])['status'], '§7.3: the session stays initiated — the refusal happened before placement.');
    }

    public function testAnUnknownProviderFailsClosedBeforeAnyOrderExists(): void
    {
        $admin = $this->actor('admin', 'e2e-admin');
        $buyer = $this->actor('buyer', 'e2e-buyer');

        [$product] = $this->productOf($admin);

        $this->useProvider('acme-not-a-registered-gateway');

        $ref = $this->checkoutOf($buyer, $product['slug'], $product['optionId']);
        $this->confirmCheckout($buyer, $ref);

        $this->assertSame(0, $this->countRows('orders'), '§7.3: an unknown provider places no order — fail-closed, never a fallback.');
        $this->assertSame(0, $this->countRows('payment_attempts'), '§7.3: an unknown provider opens no attempt.');
    }

    public function testRepeatingTheConfirmPlacesNoSecondOrderOrAttempt(): void
    {
        $admin = $this->actor('admin', 'e2e-admin');
        $buyer = $this->actor('buyer', 'e2e-buyer');

        [$product] = $this->productOf($admin);

        $ref = $this->checkoutOf($buyer, $product['slug'], $product['optionId']);
        $this->confirmCheckout($buyer, $ref);
        $this->confirmCheckout($buyer, $ref);

        $this->assertSame(1, $this->countRows('orders'), '§7.3: a repeated confirm is idempotent — one order.');
        $this->assertSame(1, $this->countRows('payment_attempts'), '§7.3: a repeated confirm opens no second attempt.');
    }

    public function testACrashBetweenPlacementAndSessionConfirmationPreservesTheOriginalOrderSnapshot(): void
    {
        $admin = $this->actor('admin', 'e2e-admin');
        $buyer = $this->actor('buyer', 'e2e-buyer');

        [$product] = $this->productOf($admin);

        $ref = $this->checkoutOf($buyer, $product['slug'], $product['optionId']);
        $this->confirmCheckout($buyer, $ref);

        $order = $this->row('orders', ['buyer_id' => $buyer->id]);

        // The crash window: the placement committed, the session's confirmed
        // move never did — and the live price moved since.
        db()->table('checkout_sessions')->where('session_ref', $ref)->update(['status' => 'initiated']);
        db()->table('product_license_options')->where('id', $product['optionId'])->update(['price_override' => 3000]);

        $replay = $this->confirmCheckout($buyer, $ref);

        $this->assertStringContainsString('/account/orders', (string) $replay->getRedirectUrl(), '§7.3: the refused replay points the buyer at the order that exists.');
        $this->assertSame(1, $this->countRows('orders', ['buyer_id' => $buyer->id]), '§7.3: still exactly the one original order.');
        $this->assertSame(2775, (int) $this->row('orders', ['id' => $order['id']])['total_minor'], '§7.3: at its original total (+ the locked 275 tax).');
        $this->assertSame(2500, (int) $this->row('order_items', ['order_id' => $order['id']])['unit_price_minor'], '§7.3: the item snapshot is immutable.');
        $this->assertSame(1, $this->countRows('payment_attempts', ['order_id' => $order['id']]), '§7.3: no second payment attempt.');
    }

    public function testADuplicateWebhookDoesNotSettleOrIssueTwice(): void
    {
        $admin = $this->actor('admin', 'e2e-admin');
        $buyer = $this->actor('buyer', 'e2e-buyer');

        [$product] = $this->productOf($admin);
        $placed   = $this->placedOrder($buyer, $product);

        $this->postPaymentWebhook($placed['order'], 'payment_succeeded', 'evt-dup-1')->assertStatus(200);
        $this->postPaymentWebhook($placed['order'], 'payment_succeeded', 'evt-dup-1')->assertStatus(200);
        $this->drainOutbox();

        $this->assertSame(1, $this->countRows('ledger_transactions', ['order_id' => $placed['order']['id']]), '§7.3: one settlement after a duplicate delivery.');
        $this->assertSame(1, $this->countRows('entitlements', ['order_id' => $placed['order']['id']]), '§7.3: one entitlement per item after a duplicate delivery.');
        $this->assertSame(1, $this->countRows('payment_transactions', ['order_id' => $placed['order']['id']]), '§7.3: one captured transaction.');
        $this->assertSame(1, $this->countRows('payment_webhook_events'), '§7.3: one intake row — the second delivery was recognised as a duplicate.');
    }

    public function testTheReturnCaptureAndTheWebhookSettleOnce(): void
    {
        $admin = $this->actor('admin', 'e2e-admin');
        $buyer = $this->actor('buyer', 'e2e-buyer');

        [$product] = $this->productOf($admin);
        $placed   = $this->placedOrder($buyer, $product);

        // The buyer returns from the provider: the return route captures the
        // pending payment through the registered gateway (its status query).
        $this->loginAs($buyer);
        $this->get("checkout/{$placed['ref']}/return");
        $this->assertSame('paid', $this->row('orders', ['id' => $placed['order']['id']])['status'], '§7.3: the return capture paid the order.');

        // The provider's webhook for the same payment arrives afterwards.
        $this->postPaymentWebhook($placed['order'], 'payment_succeeded', 'evt-race-1')->assertStatus(200);
        $this->drainOutbox();

        $this->assertSame(1, $this->countRows('ledger_transactions', ['order_id' => $placed['order']['id']]), '§7.3: webhook and capture race — one settlement.');
        $this->assertSame(1, $this->countRows('entitlements', ['order_id' => $placed['order']['id']]), '§7.3: webhook and capture race — one entitlement per item.');
        $this->assertSame(1, $this->countRows('payment_transactions', ['order_id' => $placed['order']['id']]), '§7.3: one captured transaction.');
    }

    public function testAPaymentFailureLeavesTheOrderUnpaidAndRetryableWithoutAProviderFallback(): void
    {
        $admin = $this->actor('admin', 'e2e-admin');
        $buyer = $this->actor('buyer', 'e2e-buyer');

        [$product] = $this->productOf($admin);
        $placed   = $this->placedOrder($buyer, $product);

        $this->postPaymentWebhook($placed['order'], 'payment_failed', 'evt-fail-1')->assertStatus(200);
        $this->drainOutbox();

        $order = $this->row('orders', ['id' => $placed['order']['id']]);
        $this->assertSame('payment_failed', $order['status'], '§7.3: a failed payment is recorded on the order — unpaid, nothing booked.');
        $this->assertNull($order['paid_at'], '§7.3: nothing was marked paid.');
        $this->assertSame('failed', $this->row('payment_attempts', ['order_id' => $order['id']])['status'], '§7.3: the attempt records the failure.');
        $this->assertSame(0, $this->countRows('ledger_transactions'), '§7.3: nothing was booked.');
        $this->assertSame(0, $this->countRows('entitlements'), '§7.3: nothing was issued.');
        $this->assertSame(1, $this->countRows('payment_attempts', ['provider' => 'fake']), '§7.3: the attempt stays on its provider — no silent fallback.');

        // `payment_failed` is terminal in the order state machine (OrderStatus::MAP):
        // a late success for THIS order must never become a payment.
        // RECORDED FINDING (inventory §14, F-3): that late webhook is currently
        // answered 500 on every delivery — the attempt transition guard
        // refuses `failed -> verified` before the late-recovery arm runs — so
        // the provider keeps redelivering and no late capture is ever recorded.
        // The status code is deliberately NOT asserted here: the invariant is.
        $this->postPaymentWebhook($placed['order'], 'payment_succeeded', 'evt-fail-1-late');
        $this->assertSame('payment_failed', $this->row('orders', ['id' => $order['id']])['status'], '§7.3: a late success does not pay a failed order.');
        $this->assertSame(0, $this->countRows('ledger_transactions'), '§7.3: ... and books nothing.');
        $this->assertSame(0, $this->countRows('entitlements'), '§7.3: ... and issues nothing.');

        // Retryable at the journey level: the buyer checks out again — a NEW order.
        $again = $this->placedOrder($buyer, $product);
        $this->assertSame(2, $this->countRows('orders', ['buyer_id' => $buyer->id]), '§7.3: the buyer can place a fresh order.');
        $this->assertSame('pending_payment', $this->row('orders', ['id' => $again['order']['id']])['status'], '§7.3: the fresh order awaits payment.');
    }

    public function testAScannerThatIsUnavailableLeavesTheUploadUnreadyAndUnattachable(): void
    {
        $admin   = $this->actor('admin', 'e2e-admin');
        $creator = $this->actor('creator', 'e2e-creator');
        $buyer   = $this->actor('buyer', 'e2e-buyer');

        [$product] = $this->productOf($admin, $creator);

        $this->useScanner(UnavailableScannerFake::class);

        $session = null;

        try {
            $this->uploadMaster($creator, $product['id'], self::FONT_BYTES);
            $this->fail('§7.3: an unavailable scanner must surface, never pass silently.');
        } catch (ScannerUnavailable) {
            $session = $this->row('asset_upload_sessions', ['user_id' => $creator->id], 'id');
        }

        $this->assertSame('scanning', $session['status'], '§7.3: the upload waits in scanning — never ready.');
        $this->assertSame(0, $this->countRows('asset_scan_results', ['asset_version_id' => $session['asset_version_id']]), '§7.3: no scan record is fabricated.');
        $this->assertSame('scanning', $this->row('asset_versions', ['id' => $session['asset_version_id']])['status'], '§7.3: the version is not ready.');

        $this->assertRefusesToAttach($creator, $product['id']);
    }

    public function testAnInfectedUploadIsRejectedAndTheScanRecordPersisted(): void
    {
        $admin   = $this->actor('admin', 'e2e-admin');
        $creator = $this->actor('creator', 'e2e-creator');

        [$product] = $this->productOf($admin, $creator);

        $this->useScanner(FakeRejectingScanner::class);

        try {
            $this->uploadMaster($creator, $product['id'], self::FONT_BYTES);
            $this->fail('§7.3: an infected upload must be rejected.');
        } catch (AssetRejected) {
            // The production contract: a terminal rejection.
        }

        $session = $this->row('asset_upload_sessions', ['user_id' => $creator->id], 'id');
        $this->assertSame('rejected', $session['status'], '§7.3: the upload is rejected.');
        $session = $this->row('asset_upload_sessions', ['user_id' => $creator->id], 'id');
        $this->assertSame('rejected', $session['status'], '§7.3: the upload is rejected.');

        $versionId = (int) $session['asset_version_id'];
        $this->assertSame(1, $this->countRows('asset_scan_results', ['asset_version_id' => $versionId]), '§7.3: the scan record is persisted.');
        $this->assertSame('rejected', $this->row('asset_scan_results', ['asset_version_id' => $versionId])['verdict'], '§7.3: the record says rejected.');

        $version = $this->row('asset_versions', ['id' => $versionId]);
        $this->assertSame('rejected', $version['status'], '§7.3: the version is rejected.');
        $this->assertStringStartsWith('quarantine-staging/', (string) $version['object_key'], '§7.3: the bytes never leave the quarantine namespace.');

        $this->assertRefusesToAttach($creator, $product['id']);
    }

    public function testAStorageTransportFailureLeavesTheUploadFailedWithADurableRecord(): void
    {
        $admin   = $this->actor('admin', 'e2e-admin');
        $creator = $this->actor('creator', 'e2e-creator');

        [$product] = $this->productOf($admin, $creator);

        $this->failStorageWrites();

        try {
            $this->uploadMaster($creator, $product['id'], self::FONT_BYTES);
            $this->fail('§7.3: a storage outage must surface.');
        } catch (AssetRejected) {
            // atTransport: the transport gate failed.
        }

        $session = $this->row('asset_upload_sessions', ['user_id' => $creator->id], 'id');
        $this->assertSame('failed', $session['status'], '§7.3: the upload is failed, never ready.');
        $this->assertStringContainsString('staging write failed', (string) $session['outcome_reason'], '§7.3: the reason is on the session row.');
        $this->assertSame(1, $this->countRows('audit_logs', ['action' => 'asset.upload_failed']), '§7.3: the failure is audited — the operator-visible reconciliation record.');
        $this->assertNull($session['asset_version_id'], '§7.3: the transport gate stopped the upload before any version existed.');
        $this->assertSame(1, $this->countRows('asset_versions'), '§7.3: only the fixture\'s earlier version exists — nothing new was stored.');
    }

    public function testAnExpiredGrantAndAReplayedGrantAreBothDenied(): void
    {
        $admin = $this->actor('admin', 'e2e-admin');
        $buyer = $this->actor('buyer', 'e2e-buyer');

        $entitlementId = $this->entitlementOf($admin, $buyer);

        $this->loginAs($buyer);
        $this->postCsrf("account/downloads/{$entitlementId}")->assertRedirect();
        $grant = $this->row('download_grants', ['entitlement_id' => $entitlementId]);

        // Time passes beyond the grant's TTL (a row-level time travel, no sleep).
        db()->table('download_grants')->where('id', $grant['id'])->update(['expires_at' => '2000-01-01 00:00:00']);
        $this->assertSame(403, $this->get("account/downloads/{$entitlementId}/latest")->response()->getStatusCode(), '§7.3: an expired grant is denied.');

        $this->postCsrf("account/downloads/{$entitlementId}")->assertRedirect();
        $this->get("account/downloads/{$entitlementId}/latest")->assertOK();
        $this->assertSame(404, $this->get("account/downloads/{$entitlementId}/latest")->response()->getStatusCode(), '§7.3: a redeemed grant cannot be replayed.');

        $this->assertSame(1, $this->countRows('download_events', ['result' => 'redeemed']), '§7.3: exactly one redemption happened.');
    }

    public function testReplayingTheDrainedOutboxBooksNothingTwice(): void
    {
        $admin = $this->actor('admin', 'e2e-admin');
        $buyer = $this->actor('buyer', 'e2e-buyer');

        $entitlementId = $this->entitlementOf($admin, $buyer);
        $orderId       = (int) $this->row('entitlements', ['id' => $entitlementId])['order_id'];

        // An idle processor finds nothing due.
        $this->assertSame(0, $this->drainOutbox(), '§7.3: a drained outbox has nothing due.');

        // At-least-once redelivery of the business events under new event ids.
        foreach (db()->table('outbox_events')->whereIn('event_name', ['order.paid', 'license.entitlement_granted', 'order.fulfilled'])->get()->getResultArray() as $event) {
            $copy = $event;
            unset($copy['id']);
            $copy['event_id'] = 'OE-REPLAY-' . bin2hex(random_bytes(8));
            $copy['status']   = 'pending';
            db()->table('outbox_events')->insert($copy);
        }

        $this->drainOutbox();

        $this->assertSame(1, $this->countRows('ledger_transactions', ['order_id' => $orderId]), '§7.3: replay does not double-book finance.');
        $this->assertSame(1, $this->countRows('entitlements', ['order_id' => $orderId]), '§7.3: replay issues no duplicate entitlement.');
        $this->assertSame(0, $this->countRows('outbox_events', ['status !=' => 'processed']), '§7.3: every redelivered row was consumed.');

        // Lease expiration: a drain that died mid-dispatch leaves its row
        // `processing` under an expired lease — the next drain re-claims and
        // re-dispatches it (at-least-once), the dedupe gates absorb it.
        $expired = $this->row('outbox_events', ['event_name' => 'order.paid']);
        db()->table('outbox_events')->where('id', $expired['id'])->update(['status' => 'processing', 'next_attempt_at' => '2000-01-01 00:00:00']);
        $this->drainOutbox();

        $this->assertSame('processed', $this->row('outbox_events', ['id' => $expired['id']])['status'], '§7.3: the expired lease is recovered.');
        $this->assertSame(1, $this->countRows('ledger_transactions', ['order_id' => $orderId]), '§7.3: lease recovery does not double-book finance.');
        $this->assertSame(1, $this->countRows('entitlements', ['order_id' => $orderId]), '§7.3: lease recovery issues no duplicate entitlement.');
    }

    public function testAMailOutageNeverReachesTheOutboxRetryBudget(): void
    {
        $admin = $this->actor('admin', 'e2e-admin');
        $buyer = $this->actor('buyer', 'e2e-buyer');

        [$product] = $this->productOf($admin);
        $placed   = $this->placedOrder($buyer, $product);

        // RECORDED FINDING (inventory §14, F-4): PM5-REM-02 made the email
        // handler rethrow its typed failure "so it reaches the processor's
        // retry budget" — but the production subscription closure
        // (Notification/Config/Services.php) catches Throwable and logs, so
        // the row completes on the FIRST failed delivery whichever posture
        // the transport takes (throwing OR answering false). The retry is
        // proven only by a unit lane that subscribes the handler directly.
        // This lane pins the implemented boundary; it does not endorse it.
        $orderId = (int) $placed['order']['id'];

        foreach (['accepts' => false, 'rejects' => true] as $lever => $on) {
            $this->mailTransport()->{$lever} = $on;
            $this->postPaymentWebhook($placed['order'], 'payment_succeeded', 'evt-outage-' . $lever)->assertStatus(200);
            $this->drainOutbox();

            $this->assertSame(0, $this->countRows('outbox_events', ['status !=' => 'processed']), 'F-4: a failed mail delivery completes its outbox row (' . $lever . ').');
            $this->assertGreaterThan(0, $this->countRows('notification_attempts', ['status' => 'failed']), 'The failed delivery is recorded on the attempt row (' . $lever . ').');
            $this->assertSame(1, $this->countRows('ledger_transactions', ['order_id' => $orderId]), '§7.3: the books are untouched by the mail outage (' . $lever . ').');
            $this->assertSame(1, $this->countRows('entitlements', ['order_id' => $orderId]), '§7.3: the entitlement is untouched by the mail outage (' . $lever . ').');

            $this->mailTransport()->{$lever} = ! $on;
        }
    }

    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    /** @return array{0: array<string, mixed>, 1: \CodeIgniter\Shield\Entities\User} product + its creator */
    private function productOf(User $admin, ?User $creator = null, ?User $moderator = null, string $priceMajor = '25.00', string $currency = 'USD'): array
    {
        $creator ??= $this->actor('creator', 'e2e-creator');

        return [$this->publishedProduct($admin, $creator, $moderator ?? $this->actor('moderator', 'e2e-moderator'), $priceMajor, $currency), $creator];
    }

    private function checkoutOf(User $buyer, string $slug, int $optionId): string
    {
        $this->addToCart($buyer, $slug, $optionId);

        return $this->startCheckout($buyer);
    }

    private function entitlementOf(User $admin, User $buyer): int
    {
        [$product] = $this->productOf($admin);
        $placed   = $this->placedOrder($buyer, $product);

        $this->postPaymentWebhook($placed['order'], 'payment_succeeded', 'evt-' . bin2hex(random_bytes(6)))->assertStatus(200);
        $this->drainOutbox();

        return (int) $this->row('entitlements', ['order_id' => $placed['order']['id']])['id'];
    }

    private function assertRefusesToAttach(User $creator, int $productId): void
    {
        $session = $this->row('asset_upload_sessions', ['user_id' => $creator->id], 'id');
        $linksBefore = $this->countRows('product_assets', ['product_id' => $productId]);

        $this->loginAs($creator);

        try {
            service('attachProductAsset')->handle(service('actorContext'), (int) $session['asset_id'], (int) $session['asset_version_id'], $productId, 'master');
            $this->fail('§7.3: a version that is not ready must not be attachable.');
        } catch (\InvalidArgumentException $refusal) {
            $this->assertStringContainsString('ready', $refusal->getMessage());
        }

        $this->assertSame($linksBefore, $this->countRows('product_assets', ['product_id' => $productId]), '§7.3: no new link exists.');
        $this->assertSame(0, $this->countRows('product_assets', ['asset_version_id' => (int) $session['asset_version_id']]), '§7.3: the failed version is not linked.');
    }
}
