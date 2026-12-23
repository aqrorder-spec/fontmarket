<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Checkout;

use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Test\DatabaseTestTrait;
use DateTimeImmutable;
use Modules\Checkout\Domain\Entities\CheckoutSession;
use Modules\Checkout\Domain\Enums\CheckoutSessionStatus;
use Modules\Checkout\Infrastructure\Models\CheckoutSessionModel;
use Modules\Checkout\Infrastructure\Repositories\DatabaseCheckoutSessionRepository;
use Tests\Support\Checkout\CheckoutTestDatabase;
use Tests\Support\TestCase;

/**
 * Checkout session persistence over the SQLite tests lane (CHK-001..004):
 * the 2026-12-18-0600 migration staged with its parent FK table (users);
 * buyer-scoped and idempotency-key reads; the confirm write path touches
 * ONLY status/order_id/payment_attempt_ref; the expiry selection honors
 * the actionable statuses, the strict cutoff and the bound; the UNIQUE
 * session_ref and idempotency_key constraints physically reject
 * duplicates.
 *
 * @covers CHK-001 CHK-002 CHK-003 CHK-004
 */
final class DatabaseCheckoutSessionRepositoryTest extends TestCase
{
    use DatabaseTestTrait;

    /**
     * Staging is explicit (CheckoutTestDatabase mirrors the production
     * migration order: users -> checkout_sessions), so the trait's own
     * migration runner stays off.
     */
    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    private const BUYER_A = 7;
    private const BUYER_B = 9;

    private DatabaseCheckoutSessionRepository $sessions;

    protected function setUp(): void
    {
        parent::setUp();

        CheckoutTestDatabase::stageAll([self::BUYER_A, self::BUYER_B]);

        $this->sessions = new DatabaseCheckoutSessionRepository(
            new CheckoutSessionModel(),
        );
    }

    protected function tearDown(): void
    {
        CheckoutTestDatabase::regressAll();

        parent::tearDown();
    }

    // ----------------------------------------------------------------
    // Insert + reads
    // ----------------------------------------------------------------

    public function testInsertPersistsTheInitiationSnapshot(): void
    {
        $stored = $this->sessions->insert($this->sessionFixture('CO-IntegrationOne0000001'));

        self::assertNotNull($stored->id);
        self::assertSame('initiated', $stored->statusValue());
        self::assertSame('2026-12-19 12:00:00', $stored->expiresAt);

        $row = db()->table('checkout_sessions')->where('id', $stored->id)->limit(1)->get()->getRowArray();

        self::assertSame('CO-IntegrationOne0000001', $row['session_ref']);
        self::assertSame(self::BUYER_A, (int) $row['buyer_id']);
        self::assertSame('USD', $row['currency']);
        self::assertSame(4500, (int) $row['subtotal_minor']);
        self::assertSame(4500, (int) $row['total_minor']);
        self::assertSame('chk-int-1', $row['idempotency_key']);
        self::assertNull($row['order_id']);
        self::assertNull($row['payment_attempt_ref']);
        self::assertStringContainsString('items', (string) $row['cart_snapshot']);
    }

    public function testFindByRefAndBuyerIsBuyerScoped(): void
    {
        $stored = $this->sessions->insert($this->sessionFixture('CO-IdorSessionRef0000001'));

        self::assertNotNull($this->sessions->findByRefAndBuyer('CO-IdorSessionRef0000001', self::BUYER_A));
        self::assertNull(
            $this->sessions->findByRefAndBuyer('CO-IdorSessionRef0000001', self::BUYER_B),
            'A foreign buyer must not resolve another buyer\'s session (IDOR floor).',
        );
        self::assertNull($this->sessions->findByRefAndBuyer('CO-UnknownRef00000000001', self::BUYER_A));
    }

    public function testFindByIdempotencyKeyResolvesTheInitiation(): void
    {
        $stored = $this->sessions->insert($this->sessionFixture('CO-KeySessionRef000000001'));

        $found = $this->sessions->findByIdempotencyKey('chk-int-1');

        self::assertNotNull($found);
        self::assertSame($stored->sessionRef, $found->sessionRef);
        self::assertNull($this->sessions->findByIdempotencyKey('chk-never-used'));
    }

    // ----------------------------------------------------------------
    // Confirm write path (CHK-004: only status/refs mutate)
    // ----------------------------------------------------------------

    public function testUpdateStatusConfirmsWithTheOrderAndAttemptRefs(): void
    {
        $stored = $this->sessions->insert($this->sessionFixture('CO-ConfirmSessionRef0001'));

        $moved = $this->sessions->updateStatus(
            (int) $stored->id,
            CheckoutSessionStatus::INITIATED,
            CheckoutSessionStatus::CONFIRMED,
            501,
            'PAY-ATTEMPT-0001',
        );

        self::assertTrue($moved, 'The conditional move succeeds while the row holds the expected state.');

        $row = db()->table('checkout_sessions')->where('id', $stored->id)->limit(1)->get()->getRowArray();

        self::assertSame('confirmed', $row['status']);
        self::assertSame(501, (int) $row['order_id']);
        self::assertSame('PAY-ATTEMPT-0001', $row['payment_attempt_ref']);

        // The money block is untouched by the only mutation path.
        self::assertSame(4500, (int) $row['subtotal_minor']);
        self::assertSame(4500, (int) $row['total_minor']);
    }

    public function testUpdateStatusLeavesNullOptionalsUnchanged(): void
    {
        $stored = $this->sessions->insert($this->sessionFixture('CO-AbandonSessionRef0001'));

        $this->sessions->updateStatus(
            (int) $stored->id,
            CheckoutSessionStatus::INITIATED,
            CheckoutSessionStatus::ABANDONED,
        );

        $row = db()->table('checkout_sessions')->where('id', $stored->id)->limit(1)->get()->getRowArray();

        self::assertSame('abandoned', $row['status']);
        self::assertNull($row['order_id'], 'A plain status move never clears the refs.');
        self::assertNull($row['payment_attempt_ref']);
    }

    // ----------------------------------------------------------------
    // Expiry selection (checkout:expire-sessions scope)
    // ----------------------------------------------------------------

    public function testListExpiredSelectsActionableSessionsPastTheCutoff(): void
    {
        CheckoutTestDatabase::session(self::BUYER_A, 'CO-ExpiredInitiated00001', [
            'expires_at' => '2026-12-18 11:00:00',
        ]);
        CheckoutTestDatabase::session(self::BUYER_A, 'CO-ExpiredConfirmed001', [
            'expires_at' => '2026-12-18 11:30:00',
            'status'    => 'confirmed',
            'order_id'  => 501,
        ]);
        CheckoutTestDatabase::session(self::BUYER_A, 'CO-StillActionable0001', [
            'expires_at' => '2026-12-19 12:00:00',
        ]);
        CheckoutTestDatabase::session(self::BUYER_A, 'CO-TerminalAbandoned001', [
            'expires_at' => '2026-12-18 10:00:00',
            'status'    => 'abandoned',
        ]);

        $expired = $this->sessions->listExpired(new DateTimeImmutable('2026-12-18 12:00:00'), 100);

        self::assertCount(2, $expired);
        self::assertSame('CO-ExpiredInitiated00001', $expired[0]->sessionRef, 'Oldest first.');
        self::assertSame('CO-ExpiredConfirmed001', $expired[1]->sessionRef);
    }

    public function testListExpiredHonorsTheBound(): void
    {
        CheckoutTestDatabase::session(self::BUYER_A, 'CO-LimitSessionRef000001', [
            'expires_at' => '2026-12-18 11:00:00',
        ]);
        CheckoutTestDatabase::session(self::BUYER_A, 'CO-LimitSessionRef000002', [
            'expires_at' => '2026-12-18 11:30:00',
        ]);

        $expired = $this->sessions->listExpired(new DateTimeImmutable('2026-12-18 12:00:00'), 1);

        self::assertCount(1, $expired);
        self::assertSame('CO-LimitSessionRef000001', $expired[0]->sessionRef);
    }

    // ----------------------------------------------------------------
    // Physical uniqueness (CHK-004 backstop)
    // ----------------------------------------------------------------

    public function testSessionRefIsPhysicallyUnique(): void
    {
        $this->expectNotToPerformAssertions();

        $this->sessions->insert($this->sessionFixture('CO-DuplicateRef00000001'));

        try {
            $this->sessions->insert($this->sessionFixture('CO-DuplicateRef00000001', [
                'idempotency_key' => 'chk-other',
            ]));
            $this->fail('A second session under the same ref must be rejected by the UNIQUE constraint.');
        } catch (DatabaseException) {
            // expected: the schema physically enforces the opaque-ref uniqueness.
        }
    }

    public function testIdempotencyKeyIsPhysicallyUnique(): void
    {
        $this->expectNotToPerformAssertions();

        $this->sessions->insert($this->sessionFixture('CO-IdemRef000000000001'));

        try {
            $this->sessions->insert($this->sessionFixture('CO-IdemRef000000000002', [
                'idempotency_key' => 'chk-int-1',
            ]));
            $this->fail('A second session under the same idempotency key must be rejected by the UNIQUE constraint (CHK-004).');
        } catch (DatabaseException) {
            // expected: the schema physically enforces CHK-004.
        }
    }

    // ----------------------------------------------------------------
    // Fixture helpers
    // ----------------------------------------------------------------

    /**
     * Consistent initiation snapshot row (two-line cart, 4500 total).
     *
     * @param array<string, mixed> $overrides
     */
    private function sessionFixture(string $sessionRef, array $overrides = []): CheckoutSession
    {
        $snapshot = [
            'items'         => [
                ['product_id' => 101, 'option_id' => 21, 'quantity' => 1, 'unit_price_minor' => 2500, 'line_total_minor' => 2500, 'currency' => 'USD'],
                ['product_id' => 102, 'option_id' => 22, 'quantity' => 2, 'unit_price_minor' => 1000, 'line_total_minor' => 2000, 'currency' => 'USD'],
            ],
            'subtotal_minor' => 4500,
            'currency'      => 'USD',
            'item_count'    => 2,
        ];

        $row = array_merge([
            'session_ref'    => $sessionRef,
            'buyer_id'       => self::BUYER_A,
            'cart_snapshot'  => (string) json_encode($snapshot, JSON_THROW_ON_ERROR),
            'currency'       => 'USD',
            'subtotal_minor' => 4500,
            'total_minor'    => 4500,
            'status'         => 'initiated',
            'idempotency_key' => 'chk-int-1',
            'expires_at'     => '2026-12-19 12:00:00',
        ], $overrides);

        return CheckoutSession::initiate(
            (string) $row['session_ref'],
            (int) $row['buyer_id'],
            (string) $row['cart_snapshot'],
            (string) $row['currency'],
            (int) $row['subtotal_minor'],
            0,
            0,
            0,
            (int) $row['total_minor'],
            (string) $row['idempotency_key'],
            (string) $row['expires_at'],
        );
    }

    public function testUpdateStatusIsAConditionalTransitionAndMovesNothingOnDrift(): void
    {
        // CHK-001 (wave 3): a session raced past the expected state moves
        // NOTHING — the compare-and-set returns false and the row stands.
        $stored = $this->sessions->insert($this->sessionFixture('CO-RaceSessionRef000001'));

        // A concurrent writer moves the session to 'confirmed' first.
        db()->table('checkout_sessions')->where('id', $stored->id)->update(['status' => 'confirmed']);

        $moved = $this->sessions->updateStatus(
            (int) $stored->id,
            CheckoutSessionStatus::INITIATED,
            CheckoutSessionStatus::ABANDONED,
        );

        self::assertFalse($moved, 'The drifted session is not stomped by the conditional write.');

        $row = db()->table('checkout_sessions')->where('id', $stored->id)->limit(1)->get()->getRowArray();

        self::assertSame('confirmed', $row['status'], "The winner's state stands.");
    }
}
