<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Analytics;

use Modules\Notification\Database\Migrations\CreateNotificationTables;
use Modules\Notification\Infrastructure\Outbox\DatabaseOutbox;
use Modules\Search\Application\Queries\SearchProductsQuery;
use Modules\Search\Domain\ValueObjects\SearchCriteria;
use Tests\Support\Search\FixedClock as SearchFixedClock;
use Tests\Support\Search\InMemorySearchAdapter;
use Tests\Support\Table;
use Tests\Support\TestCase;

/**
 * PM-RIDER-03 (PM-AUD-04 PM4-COV-01 f, 2027-01-01): the per-event
 * ROW-level evidence for the ten §6.12 minimums that derive from outbox
 * events — the §6.12 coverage gate (MinimumEventCoverageTest) is a
 * source scan, so "0 of the 10 outbox-derived events has a row-level
 * test" was the honest count. This family lands one lane per event:
 * each drives the REAL emitter with the REAL DatabaseOutbox and asserts
 * the outbox_events ROW (name, aggregate id, payload contract, pending
 * status) — the row the wildcard sink replays into analytics_events.
 *
 * Each lane's construction mirrors its emitter's own unit lane (fakes
 * for the repositories; the REAL outbox for the seam under test — the
 * row is what the Analytics sink or a future indexed engine consumes).
 * The three Catalog lanes' walk mirrors PublicVisibilityEventRowsTest.
 *
 * @covers PM4-COV-01
 */
final class MinimumOutboxEventRowsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! Table::exists('notification_attempts')) {
            (new CreateNotificationTables())->up();
        }

        Table::clear('outbox_events');
    }

    protected function tearDown(): void
    {
        Table::clear('outbox_events');

        parent::tearDown();
    }

    /**
     * SRC-004: every executed search appends exactly one
     * catalog.search_performed row — PII-safe by construction (the
     * truncated term hash, never the raw term at the default sampling).
     */
    public function testASearchAppendsTheSearchPerformedRow(): void
    {
        $adapter = new InMemorySearchAdapter([
            ['id' => 1, 'display_name' => 'Grotesk Sans', 'family_name' => 'Grotesk', 'foundry' => 'Foundry One',
             'short_description' => 'A geometric sans family', 'classification' => 'sans', 'status' => 'published',
             'price_amount_minor' => 1900, 'published_at' => '2026-12-01 09:00:00', 'category_slugs' => [],
             'tag_slugs' => [], 'styles' => [], 'slug' => 'grotesk-sans', 'creator_id' => 11],
        ]);

        $query = new SearchProductsQuery($adapter, $this->outbox(), new SearchFixedClock());

        $query->search(SearchCriteria::default());

        $rows = db()->table('outbox_events')->where('event_name', 'catalog.search_performed')->get()->getResultArray();

        self::assertCount(1, $rows, 'PM4-COV-01 (f): one executed search, one outbox row.');

        $payload = json_decode((string) $rows[0]['payload'], true);

        self::assertSame(1, $payload['result_count'], 'The payload carries the result count.');
        self::assertArrayNotHasKey('term', $payload, 'The raw term never rides the payload at the default sampling (PII-safe by construction).');
        self::assertSame('catalog', $rows[0]['source_module'], 'The source module derives from the event name prefix.');
        self::assertSame('pending', $rows[0]['status']);
    }

    /**
     * CHK-002: InitiateCheckout appends checkout.started inside the
     * session-creation transaction.
     */
    public function testInitiatingCheckoutAppendsTheCheckoutStartedRow(): void
    {
        $sessions = new \Tests\Support\Checkout\InMemoryCheckoutSessionRepository();

        $command = new \Modules\Checkout\Application\Commands\InitiateCheckout(
            $sessions,
            \Tests\Support\Checkout\StubCartReadQuery::cart(),
            \Common\Authorization\Authorizer::forActor(new \Common\Authorization\ActorContext(
                7,
                'rows-buyer@example.test',
                ['buyer'],
                [\Common\Authorization\Permissions::CHECKOUT_EXECUTE],
                'rows_lane',
            )),
            $this->outbox(),
            new \Tests\Support\Checkout\FixedClock(),
        );

        $view = $command->handle(7);

        $row = $this->singleRow('checkout.started');

        $payload = json_decode((string) $row['payload'], true);

        self::assertSame($view->sessionRef, $row['aggregate_id'], 'The aggregate is the session reference.');
        self::assertSame(7, (int) $payload['buyer_id'], 'The payload carries the buyer.');
        self::assertSame('pending', $row['status']);
    }

    /**
     * PAY-005: a reconciled succeeded attempt settles payment.succeeded
     * through the REAL settlement boundary.
     */
    public function testAReconciledSucceededAttemptAppendsThePaymentSucceededRow(): void
    {
        $orders = new \Tests\Support\Payment\FakeOrderSnapshotQuery();
        $orders->add(5, 'FM-RowsPayOne0000000001', 'pending_payment', 7, 'USD', 4500);

        $attempts     = new \Tests\Support\Payment\InMemoryPaymentAttemptRepository();
        $transactions = new \Tests\Support\Payment\InMemoryPaymentTransactionRepository();
        $gateway      = new \Tests\Support\Payment\ScriptedStatusGateway('paypal');
        $orderStatus  = new \Tests\Support\Payment\SpyOrderStatusMutation();
        $audit        = new \Tests\Support\Payment\SpyAuditWriter();
        $late         = new \Tests\Support\Payment\InMemoryPaymentLateRecoveryRepository();

        // The attempt row with a STORED provider reference (the inquiry
        // key — the ReconcilePaymentsTest seeding recipe), aged past the
        // 3600 s window.
        $attempts->rows[1] = \Modules\Payment\Domain\Entities\PaymentAttempt::fromRow([
            'id'               => 1,
            'attempt_ref'      => 'PA-rowsrecon0000000000001',
            'order_id'         => 5,
            'provider'         => 'paypal',
            'provider_reference' => 'PAYPAL-ROWS-1',
            'amount_minor'    => 4500,
            'currency'        => 'USD',
            'status'           => 'redirected',
            'redirect_url'    => 'https://www.sandbox.paypal.com/checkoutnow?token=PAYPAL-ROWS-1',
            'return_url'      => '/account/orders',
            'cancel_url'      => null,
            'idempotency_key' => 'rows-recon-1',
            'created_at'      => '2026-12-18 08:00:00',
            'updated_at'      => '2026-12-18 08:00:00',
            'expires_at'      => '2026-12-19 08:00:00',
        ]);

        $gateway->statusScript['PAYPAL-ROWS-1'] = new \Modules\Payment\Domain\Contracts\Gateway\PaymentGatewayStatus(
            providerTxnId: 'CAPTURE-ROWS-1',
            status: 'succeeded',
            amountMinor: 4500,
            currency: 'USD',
        );

        $reconcile = new \Modules\Payment\Application\Commands\ReconcilePayments(
            $gateway,
            new \Modules\Payment\Application\Commands\SettlePaymentSucceeded(
                $orders,
                $orderStatus,
                $attempts,
                $transactions,
                $late,
                $this->outbox(),
                $audit,
                new \Tests\Support\Payment\FixedClock(),
            ),
            $attempts,
            $transactions,
            $audit,
            // The attempt's created_at is the fixed clock's '2026-12-18
            // 12:00:00' — the DRIVE clock ages 2 h past it so the row is
            // inside the 3600 s reconciliation window.
            new \Tests\Support\Payment\FixedClock('2026-12-18 14:00:00'),
        );

        $result = $reconcile->reconcile();

        self::assertSame(1, $result->committed, 'The aged attempt settled (the emitter path ran).');

        $row = $this->singleRow('payment.succeeded');

        $payload = json_decode((string) $row['payload'], true);

        self::assertSame('5', (string) $row['aggregate_id'], 'The aggregate is the order id.');
        self::assertSame(4500, (int) $payload['amount_minor'], 'The payload carries the settled amount.');
        self::assertSame('pending', $row['status']);
    }

    /**
     * PAY-003/PAY-005: a failed-provider webhook appends payment.failed
     * inside the failure transaction (the ProcessWebhook failure arm).
     */
    public function testAFailedWebhookAppendsThePaymentFailedRow(): void
    {
        $orders = new \Tests\Support\Payment\FakeOrderSnapshotQuery();
        $orders->add(5, 'FM-RowsPayTwo0000000001', 'pending_payment', 7, 'USD', 4500);

        $attempts     = new \Tests\Support\Payment\InMemoryPaymentAttemptRepository();
        $transactions = new \Tests\Support\Payment\InMemoryPaymentTransactionRepository();
        $webhookEvents = new \Tests\Support\Payment\InMemoryPaymentWebhookEventRepository();
        $refunds       = new \Tests\Support\Payment\InMemoryRefundRepository();
        $gateway       = new \Modules\Payment\Infrastructure\Adapters\FakePaymentGateway();
        $orderStatus   = new \Tests\Support\Payment\SpyOrderStatusMutation();
        $audit         = new \Tests\Support\Payment\SpyAuditWriter();
        $late          = new \Tests\Support\Payment\InMemoryPaymentLateRecoveryRepository();

        $attempts->insert(\Modules\Payment\Domain\Entities\PaymentAttempt::initiate(
            attemptRef: 'PA-rowsfail00000000000001',
            orderId: 5,
            provider: 'fake',
            amountMinor: 4500,
            currency: 'USD',
            redirectUrl: '/webhooks/fake/pay-sandbox?ref=rows-fail',
            returnUrl: '/account/orders',
            cancelUrl: null,
            idempotencyKey: 'rows-fail-1',
            expiresAt: '2026-12-19 12:00:00',
        ));

        $process = new \Modules\Payment\Application\Commands\ProcessWebhook(
            $gateway,
            new \Modules\Payment\Application\Commands\SettlePaymentSucceeded(
                $orders,
                $orderStatus,
                $attempts,
                $transactions,
                $late,
                $this->outbox(),
                $audit,
                new \Tests\Support\Payment\FixedClock(),
            ),
            $orders,
            $orderStatus,
            $attempts,
            $transactions,
            $webhookEvents,
            $refunds,
            new \Modules\Payment\Application\Commands\FinalizeRefundOperation(
                $transactions,
                $webhookEvents,
                $refunds,
                new \Tests\Support\Payment\InMemoryRefundRecoveryCaseRepository(),
                $orderStatus,
                $this->outbox(),
                $audit,
                new \Tests\Support\Payment\FixedClock(),
            ),
            $this->outbox(),
            $audit,
            new \Tests\Support\Payment\FixedClock(),
        );

        $payload = [
            'event_id'        => 'evt-rows-fail-1',
            'transaction_id'  => 'ftxn-rows-fail-1',
            'event_kind'      => 'payment_failed',
            'order_reference' => 'FM-RowsPayTwo0000000001',
            'amount_minor'    => 4500,
            'currency'        => 'USD',
        ];

        $rawBody = (string) json_encode($payload, JSON_THROW_ON_ERROR);

        $outcome = $process->handle('fake', ['X-Fake-Signature' => $gateway->sign($rawBody)], $rawBody);

        self::assertTrue($outcome->processed, 'The failure webhook was processed.');

        $row = $this->singleRow('payment.failed');

        $rowPayload = json_decode((string) $row['payload'], true);

        self::assertSame('5', (string) $row['aggregate_id'], 'The aggregate is the order id.');
        self::assertSame(4500, (int) $rowPayload['amount_minor'], 'The payload carries the failed amount.');
        self::assertSame('pending', $row['status']);
    }

    /**
     * ORD-004: MutateOrderStatus::markFulfilled appends order.fulfilled
     * inside the status-change transaction (the unit lane's real-outbox
     * counterpart).
     */
    public function testMarkFulfilledAppendsTheOrderFulfilledRow(): void
    {
        $orders = new \Tests\Support\Order\InMemoryOrderRepository();

        $orderId = $orders->insert(
            \Modules\Order\Domain\Entities\Order::place('FM-ROWSORDER0000001', 42, 'USD', 2500, 0, 0, 0, 2500, 'rows-fulfilled', '2027-01-01 12:00:00'),
            [],
        );

        self::assertTrue($orders->updateStatus($orderId, \Modules\Order\Domain\Enums\OrderStatus::PENDING_PAYMENT, \Modules\Order\Domain\Enums\OrderStatus::PAID, '2027-01-01 12:05:00'));

        (new \Modules\Order\Application\Commands\MutateOrderStatus(
            $orders,
            new \Tests\Support\Order\InMemoryOrderStatusHistoryRepository(),
            $this->outbox(),
            new \Tests\Support\Order\SpyAuditWriter(),
            new \Tests\Support\Order\FixedClock(),
        ))->markFulfilled($orderId);

        $row = $this->singleRow('order.fulfilled');

        $payload = json_decode((string) $row['payload'], true);

        self::assertSame((string) $orderId, (string) $row['aggregate_id'], 'The aggregate is the order id.');
        self::assertSame(42, (int) $payload['buyer_id'], 'The payload carries the buyer.');
        self::assertSame('pending', $row['status']);
    }

    /**
     * DEL-004: RequestDownload appends BOTH delivery rows (the requested
     * + completed pair ride the one grant transaction).
     */
    public function testAGrantedDownloadAppendsBothDeliveryRows(): void
    {
        $grants       = new \Tests\Support\Delivery\InMemoryDownloadGrantRepository();
        $events       = new \Tests\Support\Delivery\InMemoryDownloadEventRepository();
        $entitlements = new \Tests\Support\Delivery\FakeLicenseEntitlementQuery();
        $versions     = new \Tests\Support\Delivery\FakeAssetVersionRepository();
        $audit        = new \Tests\Support\Delivery\SpyAuditWriter();
        $clock        = new \Tests\Support\Delivery\FixedClock();

        $entitlements->addRow([
            'id'               => 5,
            'buyer_id'         => 7,
            'status'           => 'active',
            'asset_version_id' => 55,
            'order_number'     => 'FM-RowsDelivery0000001',
            'price_minor'      => 1000,
        ]);

        $versions->add(new \Modules\Asset\Domain\Entities\AssetVersion(
            id: 55,
            assetId: 9,
            versionNo: 1,
            objectKey: \Modules\Asset\Domain\ValueObjects\ObjectKey::fromString('private/2fJ7xKq9vBq2T3wR1mN5aB.otf'),
            status: \Modules\Asset\Domain\Enums\UploadStatus::READY,
            checksumSha256: null,
            sizeBytes: 2048,
            contentType: 'font/otf',
            storageBucket: 'local',
            encryption: null,
            uploadedBy: 2,
            createdAt: '2026-12-18 09:00:00',
            updatedAt: '2026-12-18 09:00:00',
        ));

        $authorization = new \Modules\Delivery\Application\Queries\EntitlementAuthorizationQuery(
            $entitlements,
            $grants,
            $clock,
            new \Tests\Support\Delivery\FixedDeliveryPolicy(0, 300),
        );

        $request = new \Modules\Delivery\Application\Commands\RequestDownload(
            $grants,
            $events,
            $authorization,
            $entitlements,
            $versions,
            new \Tests\Support\Delivery\FakeStorageAdapter(true),
            $this->outbox(),
            $audit,
            $clock,
            new \Tests\Support\Delivery\FixedDeliveryPolicy(0, 300),
        );

        $request->handle(new \Common\Authorization\ActorContext(7, 'rows-buyer@example.test', ['buyer'], [\Common\Authorization\Permissions::DOWNLOADS_REQUEST], 'rows_lane'), 5);

        $requested = $this->singleRow('delivery.download_requested');
        $completed = $this->singleRow('delivery.download_completed');

        // The two aggregates differ BY CONTRACT: requested keys the
        // entitlement, completed the grant reference — both ride the one
        // grant transaction.
        self::assertSame('7', (string) $requested['aggregate_id'], 'The requested row keys the buyer (its aggregate contract).');
        self::assertStringStartsWith('DG-', (string) $completed['aggregate_id'], 'The completed row keys the grant reference.');

        $completedPayload = json_decode((string) $completed['payload'], true);

        self::assertSame('pending', $completed['status']);
        self::assertNotNull($completedPayload, 'The completed row\'s payload decodes.');
    }

    /**
     * CAT-005: SubmitProductForReview appends
     * catalog.product_submitted_for_review inside the submission
     * transaction (the walk's first leg).
     */
    public function testSubmittingForReviewAppendsTheSubmittedRow(): void
    {
        $this->walkProductToUnderReview('rows-submitted');

        $row = $this->singleRow('catalog.product_submitted_for_review');

        $payload = json_decode((string) $row['payload'], true);

        self::assertArrayHasKey('product_id', $payload, 'The payload contract carries the product id.');
        self::assertSame('pending', $row['status']);
    }

    /**
     * CAT-007: DecideProduct's APPROVED arm appends
     * catalog.product_approved inside the decision transaction.
     */
    public function testTheApprovedDecisionAppendsTheApprovedRow(): void
    {
        $productId = $this->walkProductToUnderReview('rows-approved');

        (new \Modules\Catalog\Application\Commands\DecideProduct(
            \Modules\Catalog\Infrastructure\DatabaseProvider::productRepository(),
            \Tests\Support\Catalog\CatalogCommandsFactory::recordVersion(),
            $this->outbox(),
            new \Tests\Support\Catalog\SpyAuditWriter(),
        ))->handle($this->moderator(), $productId, \Modules\Catalog\Domain\Enums\ProductStatus::APPROVED);

        $row = $this->singleRow('catalog.product_approved');

        self::assertSame((string) $productId, (string) $row['aggregate_id']);
        self::assertSame('pending', $row['status']);
    }

    /**
     * CAT-007: DecideProduct's REJECTED arm appends
     * catalog.product_rejected inside the decision transaction.
     */
    public function testTheRejectedDecisionAppendsTheRejectedRow(): void
    {
        $productId = $this->walkProductToUnderReview('rows-rejected');

        (new \Modules\Catalog\Application\Commands\DecideProduct(
            \Modules\Catalog\Infrastructure\DatabaseProvider::productRepository(),
            \Tests\Support\Catalog\CatalogCommandsFactory::recordVersion(),
            $this->outbox(),
            new \Tests\Support\Catalog\SpyAuditWriter(),
        ))->handle($this->moderator(), $productId, \Modules\Catalog\Domain\Enums\ProductStatus::REJECTED, 'Not ready.');

        $row = $this->singleRow('catalog.product_rejected');

        self::assertSame((string) $productId, (string) $row['aggregate_id']);
        self::assertSame('pending', $row['status']);
    }

    // ----------------------------------------------------------------
    // Helpers
    // ----------------------------------------------------------------

    private function outbox(): DatabaseOutbox
    {
        return new DatabaseOutbox(db(), new \Tests\Support\Notification\FixedClock());
    }

    /**
     * @return array<string, mixed>
     */
    private function singleRow(string $eventName): array
    {
        $rows = db()->table('outbox_events')
            ->where('event_name', $eventName)
            ->get()
            ->getResultArray();

        self::assertCount(1, $rows, sprintf('PM4-COV-01 (f): exactly one %s row lands from the real emitter.', $eventName));

        return $rows[0];
    }

    /**
     * The Catalog walk's first two legs (draft → submitted → under_review)
     * over the real repositories; returns the product id.
     */
    private function walkProductToUnderReview(string $slug): int
    {
        if (! Table::exists('products')) {
            \Tests\Support\Catalog\CatalogTestDatabase::stage([]);
        }

        // The walk's principals (products.creator_id is FK-bound).
        \Tests\Support\Catalog\CatalogTestDatabase::stage([7, 8]);

        $productId = \Tests\Support\Catalog\CatalogTestDatabase::product(
            7,
            \Tests\Support\Catalog\CatalogTestDatabase::family(sprintf('%s Family', $slug)),
            $slug,
            'draft',
        );

        (new \Modules\Catalog\Application\Commands\SubmitProductForReview(
            \Modules\Catalog\Infrastructure\DatabaseProvider::productRepository(),
            \Tests\Support\Catalog\CatalogCommandsFactory::recordVersion(),
            $this->outbox(),
            new \Tests\Support\Catalog\SpyAuditWriter(),
        ))->handle($this->creator(), $productId);

        (new \Modules\Catalog\Application\Commands\PickUpProductForReview(
            \Modules\Catalog\Infrastructure\DatabaseProvider::productRepository(),
            \Tests\Support\Catalog\CatalogCommandsFactory::recordVersion(),
            new \Tests\Support\Catalog\SpyAuditWriter(),
        ))->handle($this->moderator(), $productId);

        return $productId;
    }

    private function creator(): \Common\Authorization\ActorContext
    {
        return new \Common\Authorization\ActorContext(
            7,
            'rows-creator@example.test',
            ['creator'],
            [\Common\Authorization\Permissions::CATALOG_PRODUCTS_MANAGE],
            'rows_lane',
        );
    }

    private function moderator(): \Common\Authorization\ActorContext
    {
        return new \Common\Authorization\ActorContext(
            8,
            'rows-moderator@example.test',
            ['moderator'],
            [
                \Common\Authorization\Permissions::MODERATION_PRODUCTS_DECIDE,
                \Common\Authorization\Permissions::CATALOG_TAXONOMY_MANAGE,
            ],
            'rows_lane',
        );
    }
}
