<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Checkout;

use CodeIgniter\Test\DatabaseTestTrait;
use Common\Authorization\ActorContext;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Contracts\OutboxInterface;
use Common\Events\DomainEvent;
use Modules\Checkout\Application\Commands\InitiateCheckout;
use Modules\Checkout\Config\Services as CheckoutServices;
use RuntimeException;
use Tests\Support\Checkout\FixedClock;
use Tests\Support\Checkout\StubCartReadQuery;
use Tests\Support\Checkout\CheckoutTestDatabase;
use Tests\Support\TestCase;

/**
 * PM-RIDER-02 (ledger-sweep A1, the PM3-CAT-08 class): the Checkout
 * initiation's transaction boundary — the session row and its
 * checkout.started outbox append share ONE boundary; a FAILING outbox
 * append must roll the session row back (the ADM-01/CRE-03
 * failure-injection recipe on the REAL session repository — the rollback
 * is physical over the tests database).
 *
 * Regression pin across the AtomicTransaction conversion: the
 * thrown-failure rollback held before (the manual catch) and must hold
 * identically after the effects run inside `AtomicTransaction::run`.
 *
 * @covers PM-RIDER-02 A1 / PM3-CAT-08
 */
final class CheckoutCommandsBoundaryTest extends TestCase
{
    use DatabaseTestTrait;

    protected $namespace = 'Modules\Checkout';

    private const BUYER = 7;

    protected function setUp(): void
    {
        parent::setUp();

        // The integration harness never fires pre_system — the module
        // registrar chain must run for the real session repository to
        // resolve (the standing harness gap idiom; register is idempotent).
        \Config\Services::registerModules();

        CheckoutTestDatabase::stageAll([self::BUYER]);
    }

    protected function tearDown(): void
    {
        \Config\Services::resetSingle('checkoutSessionRepository');

        parent::tearDown();
    }

    public function testAFailingOutboxAppendRollsTheSessionRowBack(): void
    {
        $command = new InitiateCheckout(
            CheckoutServices::checkoutSessionRepository(),
            StubCartReadQuery::cart(),
            Authorizer::forActor($this->buyerActor()),
            new class () implements OutboxInterface {
                public function append(DomainEvent $event): void
                {
                    throw new RuntimeException('outbox_events insert failed (boundary lane)');
                }
            },
            new FixedClock(),
        );

        try {
            $command->handle(self::BUYER);
            self::fail('The failing outbox append must roll the session row back.');
        } catch (RuntimeException $failure) {
            self::assertSame('outbox_events insert failed (boundary lane)', $failure->getMessage());
        }

        self::assertSame(
            0,
            db()->table('checkout_sessions')->where('buyer_id', self::BUYER)->countAllResults(),
            'PM3-CAT-08: no checkout session row lands when its outbox append cannot.',
        );
    }

    private function buyerActor(): ActorContext
    {
        return new ActorContext(
            self::BUYER,
            'boundary-buyer@example.test',
            ['buyer'],
            [Permissions::CHECKOUT_EXECUTE],
            'pm_rider_02_boundary',
        );
    }
}
