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
            $this->ledger,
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

    /**
     * Seed an IDR payable on the creator's IDR account.
     */
    private function seedIdrLedger(int $payable): void
    {
        $account = $this->ledger->findOrCreateCreatorAccount(self::CREATOR_ID, 'IDR');

        $this->ledger->insertMany([
            LedgerEntry::new($account->id, LedgerEntry::DIRECTION_CREDIT, LedgerEntryCategory::GROSS_SALES, $payable, 'IDR'),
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

    // ----------------------------------------------------------------
    // F-05 (financial P0 wave): reservations consume the available amount
    // ----------------------------------------------------------------

    public function testASecondRequestBeyondTheRemainingAvailableIsRefused(): void
    {
        $this->seedLedger(9000);
        $actor = $this->actorContext(self::CREATOR_ID, ['creator'], ['finance.payouts.request']);

        // The first request reserves 6000; a second of 3001 would push the
        // combined reservations past the payable 9000.
        $this->command->handle($actor, self::CREATOR_ID, 6000, 'USD');

        try {
            $this->command->handle($actor, self::CREATOR_ID, 3001, 'USD');
            self::fail('The over-reserving request must be refused.');
        } catch (PayoutExceedsPayable $refused) {
            self::assertStringContainsString('3001', $refused->getMessage());
        }

        self::assertCount(1, $this->payoutRequests->requests, 'Only the first request row exists.');
        self::assertSame(6000, $this->payoutRequests->activeReservedMinorFor(self::CREATOR_ID, 'USD'));
    }

    public function testTwoRequestsThatExactlyFillThePayableBothSucceed(): void
    {
        $this->seedLedger(9000);
        $actor = $this->actorContext(self::CREATOR_ID, ['creator'], ['finance.payouts.request']);

        $this->command->handle($actor, self::CREATOR_ID, 6000, 'USD');
        $this->command->handle($actor, self::CREATOR_ID, 3000, 'USD');

        self::assertCount(2, $this->payoutRequests->requests);
        self::assertSame(9000, $this->payoutRequests->activeReservedMinorFor(self::CREATOR_ID, 'USD'));
    }

    public function testReservationsArePerCurrency(): void
    {
        $this->seedLedger(9000);
        $actor = $this->actorContext(self::CREATOR_ID, ['creator'], ['finance.payouts.request']);

        // USD reservation 9000; an IDR request reads its OWN pair.
        $this->command->handle($actor, self::CREATOR_ID, 9000, 'USD');

        $this->seedIdrLedger(5000);
        $view = $this->command->handle($actor, self::CREATOR_ID, 5000, 'IDR');

        self::assertSame('IDR', $view->currency);
        self::assertSame(9000, $this->payoutRequests->activeReservedMinorFor(self::CREATOR_ID, 'USD'));
        self::assertSame(5000, $this->payoutRequests->activeReservedMinorFor(self::CREATOR_ID, 'IDR'));
    }

    public function testARejectedRequestReleasesItsReservation(): void
    {
        $this->seedLedger(9000);
        $actor = $this->actorContext(self::CREATOR_ID, ['creator'], ['finance.payouts.request']);

        $view = $this->command->handle($actor, self::CREATOR_ID, 6000, 'USD');

        // The rejection path releases the reservation exactly once
        // (conditional status write).
        $request = $this->payoutRequests->find($view->id);
        $this->payoutRequests->updateStatus(
            $request->withStatus(\Modules\Finance\Domain\Enums\PayoutRequestStatus::Rejected->value, new \DateTimeImmutable('2026-12-18 13:00:00')),
            'requested',
        );

        self::assertSame(0, $this->payoutRequests->activeReservedMinorFor(self::CREATOR_ID, 'USD'));

        // The released slice is requestable again.
        $second = $this->command->handle($actor, self::CREATOR_ID, 6000, 'USD');
        self::assertNotNull($second);
    }

    public function testTheAvailabilityBreakdownSeparatesPayableReservedAndAvailable(): void
    {
        $this->seedLedger(9000);
        $actor = $this->actorContext(self::CREATOR_ID, ['creator'], ['finance.payouts.request']);

        $this->command->handle($actor, self::CREATOR_ID, 6000, 'USD');

        $breakdown = (new \Modules\Finance\Application\Queries\PayableQuery(
            $this->ledger,
            $this->payoutRequests,
        ))->breakdownForCreator(self::CREATOR_ID, 'USD');

        self::assertSame(9000, $breakdown->payableMinor);
        self::assertSame(6000, $breakdown->reservedMinor);
        self::assertSame(3000, $breakdown->availableMinor, 'The ledger net alone is never the available amount while reservations hold.');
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

    // ----------------------------------------------------------------
    // FIN-CP02/F04: the canonical currency whitelist re-asserted at the
    // payout-request lane — BEFORE any account/request/outbox/audit side
    // effect; the canonical value flows downstream
    // ----------------------------------------------------------------

    public function testUnsupportedCurrencyIsRejectedBeforeAnySideEffect(): void
    {
        $this->seedLedger(9000);
        $actor = $this->actorContext(self::CREATOR_ID, ['creator'], ['finance.payouts.request']);

        try {
            $this->command->handle($actor, self::CREATOR_ID, 100, 'EUR');
            self::fail('An unsupported marketplace currency must be rejected (fail closed).');
        } catch (\InvalidArgumentException $rejected) {
            self::assertStringContainsString('EUR', $rejected->getMessage());
            self::assertStringContainsString('supported', $rejected->getMessage());
        }

        self::assertSame([], $this->payoutRequests->requests, 'No request row was written.');
        self::assertSame([], $this->outbox->events, 'No outbox event was emitted.');
        self::assertSame([], $this->audit->actions(), 'No audit row was written.');
        self::assertNotContains('EUR', array_map(
            static fn (\Modules\Finance\Domain\Entities\LedgerAccount $account): string => $account->currency,
            $this->ledger->accounts,
        ), 'No foreign-currency account bucket was minted (the guard fires before the anchor).');
    }

    public function testADifferentlyCasedSupportedCurrencySettlesOnTheCanonicalBucket(): void
    {
        $this->seedLedger(9000);
        $actor = $this->actorContext(self::CREATOR_ID, ['creator'], ['finance.payouts.request']);

        $view = $this->command->handle($actor, self::CREATOR_ID, 100, 'usd');

        self::assertSame('USD', $view->currency, 'The canonicalized currency is what the request row carries.');
        self::assertNotContains('usd', array_map(
            static fn (\Modules\Finance\Domain\Entities\LedgerAccount $account): string => $account->currency,
            $this->ledger->accounts,
        ), 'A lowercase input never mints a second account bucket (account_key canonical).');
    }
}
