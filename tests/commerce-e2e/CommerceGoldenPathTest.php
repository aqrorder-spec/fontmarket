<?php

declare(strict_types=1);

namespace Tests\CommerceE2E;

use Tests\Support\CommerceE2E\CommerceTestEnvironment;

/**
 * WO Phase 4 (§7.2) — the Commerce golden path, buyer to download, on the
 * REAL engine with the REAL composition: one journey through the production
 * HTTP routes, the production commands and the production event wiring,
 * asserting the persisted effect of every step (never only the response
 * code). The step numbers in the assertion messages are §7.2's.
 *
 * External boundaries (and ONLY these) are faked: the `fake` payment gateway
 * that lives in production code (it signs the webhook this journey delivers
 * over the real route) and the framework mail transport (RecordingEmail).
 * The virus scan runs the production default scanner binding. Two steps have
 * no complete HTTP surface: linking the uploaded master to the product
 * (AttachProductAsset has no route at all) and the multipart file POST (CI4's
 * test client cannot multipart — the Asset lanes' documented seam); both are
 * driven through the very application services the controllers invoke.
 *
 * @covers CHK-003 CHK-004 PAY-002 LIC-001 FIN-001 DLV-001
 */
final class CommerceGoldenPathTest extends CommerceTestEnvironment
{
    private const PRICE_MAJOR = '25.00';
    private const PRICE_MINOR = 2500;

    public function testABuyerPurchasesAndDownloadsAPublishedFont(): void
    {
        // ---- §7.2 actor setup: real auth/role persistence, least privilege.
        $admin     = $this->actor('admin', 'e2e-admin');
        $creator   = $this->actor('creator', 'e2e-creator');
        $moderator = $this->actor('moderator', 'e2e-moderator');
        $buyer     = $this->actor('buyer', 'e2e-buyer');
        $stranger  = $this->actor('buyer', 'e2e-stranger');
        $suffix    = bin2hex(random_bytes(3));
        $title     = 'E2E Golden Serif ' . $suffix;
        $slug      = 'e2e-golden-' . $suffix;
        $bytes     = self::FONT_BYTES;
        $checksum  = hash('sha256', $bytes);

        $templateId = $this->createLicenseTemplate($admin, 'e2e-desktop-' . $suffix);
        $this->assertGreaterThan(0, $templateId, 'Actor setup: the license template exists through its admin route.');

        // ---- §7.2 "Catalog publication"
        // 1. Creator creates a product draft.
        $product = $this->createProductDraft($creator, $slug, $title);
        $row     = $this->row('products', ['id' => $product['id']]);

        $this->assertSame('draft', $row['status'], 'Step 1: a new product is a draft.');
        $this->assertSame((int) $creator->id, (int) $row['creator_id'], 'Step 1: the draft belongs to its creator.');
        $productId = $product['id'];

        // 2. Creator uploads through the real application service composition
        //    + local filesystem adapter.
        $master = $this->uploadMaster($creator, $productId, $bytes);

        // 3. Validation and scan executed (inside the complete service,
        //    synchronously — the controller's own path); the scan record is
        //    persisted; the transition to ready happened only after it.
        $this->assertSame('ready', $this->row('asset_upload_sessions', ['id' => $master['sessionId']])['status'], 'Step 3: the upload is ready only after validation and scan.');

        $versionId = $master['versionId'];
        $version   = $this->row('asset_versions', ['id' => $versionId]);

        $this->assertSame('ready', $version['status'], 'Step 3: the asset version is ready.');
        $this->assertSame($checksum, $version['checksum_sha256'], 'Step 3: the stored checksum is the measured one.');
        $this->assertSame(strlen($bytes), (int) $version['size_bytes'], 'Step 3: the stored size is the measured one.');
        $this->assertSame(1, $this->countRows('asset_scan_results', ['asset_version_id' => $versionId]), 'Step 3: exactly one scan record is persisted.');
        $this->assertSame('passed', $this->row('asset_scan_results', ['asset_version_id' => $versionId])['verdict'], 'Step 3: the scan record says passed.');
        $this->assertFileExists($this->storedPath($version['object_key']), 'Step 3: the real local adapter stored the bytes.');
        $this->assertSame($checksum, hash_file('sha256', $this->storedPath($version['object_key'])), 'Step 3: the stored bytes are the uploaded bytes.');

        $this->attachMaster($creator, $master['assetId'], $versionId, $productId);
        $this->assertSame(1, $this->countRows('product_assets', ['product_id' => $productId, 'role' => 'master']), 'Step 3: the master version is linked to the product.');

        $optionId = $this->setPricing($creator, $productId, $templateId, self::PRICE_MAJOR);

        // 4. Creator submits for moderation.
        $this->submitForReview($creator, $productId);
        $this->assertSame('submitted', $this->row('products', ['id' => $productId])['status'], 'Step 4: the product is submitted.');

        // 5. Moderator approves; creator publishes.
        $this->approveAndPublish($moderator, $creator, $productId);
        $this->assertSame('published', $this->row('products', ['id' => $productId])['status'], 'Step 5: the product is published.');
        $this->assertNotNull($this->row('products', ['id' => $productId])['published_at'], 'Step 5: the governance stamp is set.');

        // 6. Catalog visibility, public detail, Search discoverability — the
        //    projection subscriber runs through the real outbox drain.
        $this->drainOutbox();

        $this->actAsGuest();

        $listing = $this->get('catalog/products');
        $listing->assertOK();
        $listing->assertSee($title);

        $detail = $this->get("catalog/products/{$slug}");
        $detail->assertOK();
        $detail->assertSee($title);

        $search = $this->get('search?q=' . urlencode('E2E Golden Serif'));
        $search->assertOK();
        $search->assertSee($slug);

        // ---- §7.2 "Cart and checkout"
        // 7. Buyer opens the public detail and adds it to the cart.
        $this->addToCart($buyer, $slug, $optionId);

        // 8. Cart ownership and the current product / version / license option.
        $cart = $this->row('carts', ['user_id' => $buyer->id]);
        $this->assertNotNull($cart, 'Step 8: the cart is the buyer\'s.');

        $cartItem = $this->row('cart_items', ['cart_id' => $cart['id']]);
        $this->assertSame($productId, (int) $cartItem['product_id'], 'Step 8: the cart holds the published product.');
        $this->assertSame($optionId, (int) $cartItem['license_option_id'], 'Step 8: the cart holds the chosen license option.');
        $this->assertSame(1, (int) $cartItem['quantity'], 'Step 8: the quantity is one.');

        $this->loginAs($buyer);

        $cartPage = $this->get('cart');
        $cartPage->assertOK();
        $cartPage->assertSee($title);

        // 9. Initiate checkout from the cart through its production controller.
        $ref = $this->startCheckout($buyer);

        $checkout = $this->row('checkout_sessions', ['session_ref' => $ref]);
        $this->assertNotNull($checkout, 'Step 9: the checkout session exists.');
        $this->assertSame('initiated', $checkout['status'], 'Step 9: the session is initiated.');
        $this->assertSame(self::PRICE_MINOR + 275, (int) $checkout['total_minor'], 'Step 9: the session total is the live price + the 11% tax (floor(2500×11%)=275).');
        $this->assertSame('USD', $checkout['currency'], 'Step 9: the session currency is the product currency.');

        // 10. No-coupon baseline. (The coupon branch waits for an explicitly
        //     approved fixture policy — §7.2 step 10; recorded, not invented.)
        $this->assertNull($checkout['coupon_code'], 'Step 10: the baseline session carries no coupon.');

        // 12. Confirm through HTTP with the fake gateway boundary: one order,
        //     immutable item/price/currency/license snapshot, one payment
        //     attempt, stable idempotency.
        $confirm = $this->confirmCheckout($buyer, $ref);
        $this->assertSame(1, preg_match('@/webhooks/fake/pay-sandbox\?ref=fakesn-[A-Za-z0-9]+$@D', (string) parse_url((string) $confirm->getRedirectUrl(), PHP_URL_PATH) . '?' . (string) parse_url((string) $confirm->getRedirectUrl(), PHP_URL_QUERY)), 'Step 12 (13): the fake gateway boundary answered with its redirect — provider "fake", its own session reference.');

        $order = $this->row('orders', ['buyer_id' => $buyer->id]);
        $this->assertNotNull($order, 'Step 12: the buyer\'s order exists.');
        $this->assertSame(1, $this->countRows('orders', ['buyer_id' => $buyer->id]), 'Step 12: one order — not two.');
        $this->assertSame('pending_payment', $order['status'], 'Step 12: the order waits for payment.');
        $this->assertSame(self::PRICE_MINOR + 275, (int) $order['total_minor'], 'Step 12: the order total is the live price + the locked tax.');
        $this->assertSame('USD', $order['currency'], 'Step 12: the order currency is the product currency.');
        $this->assertSame($checkout['idempotency_key'], $order['idempotency_key'], 'Step 12: the order idempotency key is the session key.');

        $item = $this->row('order_items', ['order_id' => $order['id']]);
        $this->assertSame($slug, $item['product_slug'], 'Step 12: the item snapshot carries the product slug.');
        $this->assertSame(self::PRICE_MINOR, (int) $item['unit_price_minor'], 'Step 12: the item snapshot carries the unit price.');
        $this->assertSame($optionId, (int) $item['license_option_id'], 'Step 12: the item snapshot carries the license option.');
        $this->assertSame($versionId, (int) $item['asset_version_id'], 'Step 12: the item pins the master asset version.');

        $licenseSnapshot = json_decode((string) $item['license_snapshot'], true);
        $this->assertSame($templateId, (int) $licenseSnapshot['template_id'], 'Step 12: the license snapshot carries the template.');
        $this->assertSame('E2E License e2e-desktop-' . $suffix, $licenseSnapshot['template_name'], 'Step 12: the license snapshot carries the template name.');
        $this->assertSame([['kind' => 'desktop', 'limit' => 5]], $licenseSnapshot['usage_limits'], 'Step 12: the license snapshot freezes the usage limits.');

        $attempt = $this->row('payment_attempts', ['order_id' => $order['id']]);
        $this->assertSame(1, $this->countRows('payment_attempts', ['order_id' => $order['id']]), 'Step 12: one payment attempt.');
        $this->assertSame('fake', $attempt['provider'], 'Step 12 (13): the attempt went through the fake gateway boundary.');
        $this->assertSame('initiated', $attempt['status'], 'Step 12: the attempt awaits the provider.');
        $this->assertSame($checkout['idempotency_key'], $attempt['idempotency_key'], 'Step 12: the attempt idempotency key is stable.');
        $this->assertSame('confirmed', $this->row('checkout_sessions', ['id' => $checkout['id']])['status'], 'Step 12: the session is confirmed.');

        // ---- §7.2 "Payment and settlement"
        // 14. A correctly signed fake webhook over the REAL HTTP webhook route
        //     — the payment command is never called directly.
        $this->postPaymentWebhook($order, 'payment_succeeded', 'evt-e2e-' . $suffix)->assertStatus(200);

        // 15. Webhook intake row, dedupe, attempt state, order paid, the
        //     emitted order.paid outbox event.
        $intake = $this->row('payment_webhook_events', ['provider' => 'fake', 'provider_event_id' => 'evt-e2e-' . $suffix]);
        $this->assertNotNull($intake, 'Step 15: the webhook intake row exists.');
        $this->assertNotNull($intake['processed_at'], 'Step 15: the intake row is marked processed.');
        $this->assertSame('succeeded', $this->row('payment_attempts', ['id' => $attempt['id']])['status'], 'Step 15: the attempt succeeded.');
        $this->assertSame('paid', $this->row('orders', ['id' => $order['id']])['status'], 'Step 15: the order is paid.');

        $paidEvent = $this->row('outbox_events', ['event_name' => 'order.paid', 'aggregate_id' => (string) $order['id']]);
        $this->assertNotNull($paidEvent, 'Step 15: the order.paid outbox event was emitted.');
        $this->assertSame('pending', $paidEvent['status'], 'Step 15: the event waits for the processor.');

        //     Duplicate delivery: no second effect.
        $this->postPaymentWebhook($order, 'payment_succeeded', 'evt-e2e-' . $suffix)->assertStatus(200);
        $this->assertSame(1, $this->countRows('payment_transactions', ['order_id' => $order['id']]), 'Step 15: a duplicate webhook does not record a second transaction.');

        // 16. The actual OutboxProcessor on the production module registry.
        $this->drainOutbox();

        // 17. Finance: exactly one settlement, the creator/platform legs, the
        //     ledger's own reconciliation equation, the audit record. (NOT
        //     classical double-entry equality — the ledger mirrors gross on
        //     both sides, so Σcredit ≠ Σdebit by construction; inventory §14.)
        $settlement = $this->row('ledger_transactions', ['order_id' => $order['id'], 'kind' => 'order_settlement']);
        $this->assertNotNull($settlement, 'Step 17: the settlement transaction exists.');
        $this->assertSame(1, $this->countRows('ledger_transactions', ['order_id' => $order['id']]), 'Step 17: exactly one settlement.');

        $accountsById = array_column(db()->table('ledger_accounts')->get()->getResultArray(), 'account_key', 'id');
        $legs         = [];

        foreach (db()->table('ledger_entries')->where('ledger_transaction_id', $settlement['id'])->get()->getResultArray() as $entry) {
            $legs[$accountsById[$entry['ledger_account_id']] . '|' . $entry['direction'] . '|' . $entry['category']] = (int) $entry['amount_minor'];
        }

        $creatorAccount = 'creator:' . $creator->id . ':USD';

        $this->assertCount(6, $legs, 'Step 17: the settlement posts creator + platform mirror legs + the separate tax-liability leg (TAX-001).');
        $this->assertSame(self::PRICE_MINOR, $legs[$creatorAccount . '|credit|gross_sales'] ?? null, 'Step 17: the creator is credited the gross.');
        $this->assertSame(self::PRICE_MINOR, $legs['platform:USD|debit|gross_sales'] ?? null, 'Step 17: the platform mirrors the gross.');
        $this->assertSame($legs[$creatorAccount . '|debit|platform_fee'] ?? null, $legs['platform:USD|credit|platform_fee'] ?? null, "Step 17: the fee withheld from the creator is the platform's fee revenue.");
        $this->assertSame(self::PRICE_MINOR, $legs['platform:USD|credit|creator_payable'] ?? null, 'Step 17: the creator payable equals the pre-tax gross (tax never mixes with royalty).');
        $this->assertSame(275, $legs['platform:USD|credit|tax_liability'] ?? null, 'Step 17: the collected tax books the SEPARATE tax-liability leg (TAX-001).');
        $this->assertSame(1, $this->countRows('audit_logs', ['action' => 'finance.order_settlement_recorded']), 'Step 17: the settlement audit record exists.');

        // 18. License: one entitlement per eligible item, on the frozen
        //     license and asset-version facts.
        $entitlement = $this->row('entitlements', ['order_id' => $order['id']]);
        $this->assertSame(1, $this->countRows('entitlements', ['order_id' => $order['id']]), 'Step 18: one entitlement per eligible item.');
        $this->assertSame((int) $buyer->id, (int) $entitlement['buyer_id'], 'Step 18: the entitlement is the buyer\'s.');
        $this->assertSame($versionId, (int) $entitlement['asset_version_id'], 'Step 18: the entitlement pins the master asset version.');
        $this->assertSame('active', $entitlement['status'], 'Step 18: the entitlement is active.');
        $this->assertSame($templateId, (int) $this->row('license_snapshots', ['id' => $entitlement['license_snapshot_id']])['license_template_id'], 'Step 18: the entitlement rests on the frozen license snapshot.');
        $this->assertSame(self::PRICE_MINOR, (int) $this->row('license_snapshots', ['id' => $entitlement['license_snapshot_id']])['price_minor'], 'Step 18: the frozen license snapshot carries the price.');
        $this->assertSame(1, $this->countRows('audit_logs', ['action' => 'license.entitlement_issued']), 'Step 18: the issuance audit record exists.');
        $this->assertSame('fulfilled', $this->row('orders', ['id' => $order['id']])['status'], 'Step 18: the order is fulfilled.');

        // 19. Notification and Analytics subscribers process their events.
        $attempts = db()->table('notification_attempts')->get()->getResultArray();
        $this->assertSame([], array_values(array_filter($attempts, static fn (array $a): bool => $a['status'] !== 'sent')), 'Step 19: every notification attempt was accepted by the transport.');

        $recipientsByKey = [];

        foreach ($attempts as $attemptRow) {
            $recipientsByKey[$attemptRow['template_key']][] = $attemptRow['recipient'];
        }

        $this->assertSame([$buyer->email], $recipientsByKey['email.payment_confirmation'] ?? null, 'Step 19: the payment confirmation goes to the buyer.');
        $this->assertSame([$buyer->email], $recipientsByKey['email.download_ready'] ?? null, 'Step 19: the download-ready notice goes to the buyer.');
        $this->assertSame([$creator->email], $recipientsByKey['email.product_moderation'] ?? null, 'Step 19: the moderation notice goes to the creator.');
        $this->assertSame([], array_values(array_diff(array_column($attempts, 'recipient'), [$buyer->email, $creator->email])), 'Step 19: no mail reaches anyone but the two parties of the journey.');
        $this->assertCount(count($attempts), $this->mailed(), 'Step 19: every dispatched attempt reached the transport exactly once.');

        $recorded = array_column(db()->table('analytics_events')->get()->getResultArray(), 'event_name');

        foreach (['order.paid', 'payment.succeeded', 'license.entitlement_granted'] as $eventName) {
            $this->assertContains($eventName, $recorded, 'Step 19: the analytics sink recorded ' . $eventName . '.');
        }

        $this->assertSame(0, $this->countRows('outbox_events', ['status' => 'pending']), 'Step 19: no outbox row is left pending.');

        // ---- §7.2 "Library and download"
        // 20. The buyer's library shows the entitled item.
        $this->loginAs($buyer);

        $library = $this->get('account/library');
        $library->assertOK();
        $library->assertSee($title);

        // 21. Buyer requests a download grant through Delivery's route.
        $entitlementId = (int) $entitlement['id'];
        $grantResponse = $this->postCsrf("account/downloads/{$entitlementId}");
        $grantResponse->assertRedirect();
        $this->assertStringEndsWith("/account/downloads/{$entitlementId}/latest", (string) parse_url((string) $grantResponse->getRedirectUrl(), PHP_URL_PATH), 'Step 21: the proxied grant redirects to the stream route.');

        $grant = $this->row('download_grants', ['entitlement_id' => $entitlementId]);
        $this->assertNotNull($grant, 'Step 21: the grant row exists.');
        $this->assertSame('issued', $grant['status'], 'Step 21: the grant is issued.');
        $this->assertSame('proxied', $grant['delivery_mode'], 'Step 21: the local adapter delivers proxied — never a presigned URL.');
        $this->assertNull($grant['url'], 'Step 21: no presigned URL is stored.');
        $this->assertSame($version['object_key'], $grant['object_key'], 'Step 21: the grant points at the pinned version.');

        // 22. Redeem and download through the real streaming adapter + HTTP path.
        $download = $this->get("account/downloads/{$entitlementId}/latest");
        $download->assertOK();

        // 23. Bytes, size, SHA-256, content disposition, safe filename, no
        //     leaked private object key, no presigned URL anywhere.
        $stream = $download->response()->getBody();
        $body   = is_resource($stream) ? stream_get_contents($stream) : (string) $stream;

        $this->assertSame($bytes, $body, 'Step 23: the downloaded bytes are the uploaded bytes.');
        $this->assertSame($checksum, hash('sha256', $body), 'Step 23: the SHA-256 of the body is the stored checksum.');
        $this->assertSame(strlen($bytes), (int) $download->response()->getHeaderLine('Content-Length'), 'Step 23: the declared length is the byte count.');

        $disposition = (string) $download->response()->getHeaderLine('Content-Disposition');

        $this->assertSame(1, preg_match('/^attachment; filename="([A-Za-z0-9._-]{1,64})"$/D', $disposition), 'Step 23: the response is an attachment with a sanitized filename token: ' . $disposition);
        $this->assertStringNotContainsString($version['object_key'], $body . $disposition . $download->response()->getHeaderLine('Content-Type'), 'Step 23: the private object key is not leaked.');
        $this->assertSame(0, db()->table('download_grants')->where('url IS NOT NULL')->countAllResults(), 'Step 23: no presigned URL in the database.');

        // 24. Another buyer cannot view, issue, redeem or stream (403/404 semantics).
        $this->loginAs($stranger);

        $foreignLibrary = $this->get('account/library');
        $foreignLibrary->assertOK();
        $foreignLibrary->assertDontSee($title);

        $foreignStream = $this->get("account/downloads/{$entitlementId}/latest");
        $this->assertContains($foreignStream->response()->getStatusCode(), [403, 404], 'Step 24: a foreign buyer cannot stream.');

        $foreignGrant = $this->postCsrf("account/downloads/{$entitlementId}");
        $this->assertContains($foreignGrant->response()->getStatusCode(), [403, 404], 'Step 24: a foreign buyer cannot request a grant.');

        // ---- §7.2 "Final consistency checks"
        // 25. Exactly one of each side effect; no orphan outbox row. The
        //     download steps appended their own events (the production cron
        //     consumer drains them — here the same processor, once more).
        $this->drainOutbox();

        $this->assertSame(1, $this->countRows('orders'), 'Step 25: one order.');
        $this->assertSame(1, $this->countRows('payment_transactions', ['order_id' => $order['id']]), 'Step 25: one captured fake transaction.');
        $this->assertSame(1, $this->countRows('ledger_transactions'), 'Step 25: one settlement transaction in the books.');
        $this->assertSame(1, $this->countRows('entitlements'), 'Step 25: one entitlement.');
        $this->assertSame(1, $this->countRows('download_grants', ['status' => 'redeemed']), 'Step 25: one authorized grant redemption.');
        $this->assertSame(1, $this->countRows('download_events', ['result' => 'redeemed']), 'Step 25: one download audit event.');
        $this->assertSame(0, $this->countRows('outbox_events', ['status !=' => 'processed']), 'Step 25: no orphan outbox row.');
        $this->assertSame(0, $this->countRows('outbox_events', ['status' => 'failed']), 'Step 25: no dead-lettered outbox row.');

        // One analytics fact per key event (the sink also records request-path
        // facts and maps some names — AnalyticsRules::NAME_MAP).
        foreach (['order.paid', 'payment.succeeded', 'license.entitlement_granted', 'order.fulfilled', 'delivery.download_succeeded'] as $fact) {
            $this->assertSame(1, $this->countRows('analytics_events', ['event_name' => $fact]), 'Step 25: exactly one analytics fact for ' . $fact . '.');
        }

        $this->assertSame(1, $this->countRows('analytics_events', ['event_name' => 'delivery.download_failed']), 'Step 24: the stranger\'s denied stream is recorded as a failed download fact.');

        // 26. Business invariants after the complete journey.
        $this->assertSame('fulfilled', $this->row('orders', ['id' => $order['id']])['status'], 'Step 26: a paid, delivered order is fulfilled.');
        $this->assertSame(1, $this->countRows('outbox_events', ['event_name' => 'order.paid']), 'Step 26: exactly one order.paid fact exists.');
        $this->assertSame(1, $this->countRows('license_snapshots'), 'Step 26: one frozen license snapshot.');
        $this->assertSame($versionId, (int) $this->row('entitlements', ['id' => $entitlementId])['asset_version_id'], 'Step 26: the entitlement still pins the master version after the download.');
    }
}
