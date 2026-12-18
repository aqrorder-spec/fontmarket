<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Finance;

use Common\Authorization\AuthorizationDeniedException;
use Modules\Finance\Application\Commands\RequestPayout;
use Modules\Finance\Application\DTO\PayoutView;
use Modules\Finance\Application\Queries\PayableQuery;
use Modules\Finance\Domain\Entities\LedgerEntry;
use Modules\Finance\Domain\Enums\LedgerEntryCategory;
use Modules\Finance\Domain\Events\PayoutRequested;
use Modules\Finance\Domain\Exceptions\InsufficientPayable;
use Modules\Finance\Domain\Exceptions\PayoutExceedsPayable;
use Tests\Support\Finance\FixedClock;
use Tests\Support\Finance\InMemoryLedgerRepositories;
use Tests\Support\Finance\InMemoryPayoutRepositories;
use Tests\Support\Finance\SpyAuditWriter;
use Tests\Support\Finance\SpyOutbox;
use Tests\Support\TestCase;

/**
 * Payout request command (FIN-004; invariant 10): the payable ceiling gate,
 * the happy path (request row + outbox event + audit), and the
 * permission-or-ownership gate.
 *
 * @covers FIN-004
 */
final class RequestPayoutTest extends TestCase
{
    private const CREATOR_ID = 5;

    private InMemoryLedgerRepositories $ledger;
    private InMemoryPayoutRepositories $payoutRequests;
    private SpyOutbox $outbox;
    private SpyAuditWriter $audit;
    private RequestPayout $command;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ledger        = new InMemoryLedgerRepositories();
        $this->payoutRequests = new InMemoryPayoutRepositories();
        $this->outbox         = new SpyOutbox();
        $this->audit         = new SpyAuditWriter();

        $this->command = new RequestPayout(
            $this->payoutRequests,
            new PayableQuery($this->ledger),
            $this->outbox,
            $this->audit,
            new FixedClock(),
        );
    }

    /**
     * Seed payable: gross credits minus fee/refund/adjustment/payout debits.
     */
    private function seedLedger(int $payable): void
    {
        $account = $this->ledger->findOrCreateCreatorAccount(self::CREATOR_ID, 'USD');

        $this->ledger->insertMany([
            LedgerEntry::new($account->id, LedgerEntry::DIRECTION_CREDIT, LedgerEntryCategory::GROSS_SALES, $payable, 'USD'),
        ]);
    }

    public function testPayoutAbovePayableIsRejected(): void
    {
        $this->seedLedger(9000);
        $actor = $this->actorContext(self::CREATOR_ID, ['creator'], ['finance.payouts.request']);

        try {
            $this->command->handle($actor, self::CREATOR_ID, 9001, 'USD');
            self::fail('PayoutExceedsPayable was not raised for an amount above the payable balance.');
        } catch (PayoutExceedsPayable $exception) {
            self::assertStringContainsString('9001', $exception->getMessage());
        }

        self::assertSame([], $this->payoutRequests->requests, 'No request row is written when invariant 10 fails.');
        self::assertSame([], $this->outbox->events, 'No event is emitted when invariant 10 fails.');
    }

    public function testHappyPathInsertsRequestEmitsEventAndAudits(): void
    {
        $this->seedLedger(9000);
        $actor = $this->actorContext(self::CREATOR_ID, ['creator'], ['finance.payouts.request']);

        $view = $this->command->handle($actor, self::CREATOR_ID, 4000, 'USD', 'monthly payout');

        self::assertInstanceOf(PayoutView::class, $view);
        self::assertSame(4000, $view->amountMinor);
        self::assertSame('USD', $view->currency);
        self::assertSame('requested', $view->status);
        self::assertStringStartsWith('PO-', $view->payoutRef, 'Payout refs use the PO- opaque prefix.');

        $stored = $this->payoutRequests->find($view->id);
        self::assertNotNull($stored);
        self::assertSame('requested', $stored->status);
        self::assertSame(self::CREATOR_ID, $stored->requestedBy, 'The actor is recorded as the requester.');

        self::assertSame(['finance.payout_requested'], $this->outbox->eventNames());

        $event = $this->outbox->events[0];
        self::assertInstanceOf(PayoutRequested::class, $event);
        self::assertSame(4000, $event->payload()['amount_minor']);
        self::assertSame(self::CREATOR_ID, $event->payload()['creator_id']);

        self::assertContains('finance.payout_requested', $this->audit->actions());
    }

    public function testZeroAmountIsRejected(): void
    {
        $this->seedLedger(9000);
        $actor = $this->actorContext(self::CREATOR_ID, ['creator'], ['finance.payouts.request']);

        $this->expectException(InsufficientPayable::class);

        $this->command->handle($actor, self::CREATOR_ID, 0, 'USD');
    }

    public function testForeignCreatorWithoutPermissionIsDenied(): void
    {
        $this->seedLedger(9000);

        // Buyer 99: neither the creator-owner nor FINANCE_PAYOUTS_REQUEST.
        $actor = $this->actorContext(99, ['buyer'], []);

        $this->expectException(AuthorizationDeniedException::class);

        $this->command->handle($actor, self::CREATOR_ID, 4000, 'USD');
    }

    public function testOpsActorWithPermissionMayRequestForCreator(): void
    {
        $this->seedLedger(9000);

        // Finance operator (not the creator) with FINANCE_PAYOUTS_REQUEST.
        $actor = $this->actorContext(42, ['finance'], ['finance.payouts.request']);

        $view = $this->command->handle($actor, self::CREATOR_ID, 4000, 'USD');

        self::assertSame(42, $view->requestedBy, 'The ops actor is recorded as the requester.');
    }
}
