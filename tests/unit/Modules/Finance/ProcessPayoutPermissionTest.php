<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Finance;

use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Permissions;
use Common\Contracts\AuditWriterInterface;
use Common\Contracts\OutboxInterface;
use Common\Events\DomainEvent;
use Common\Time\SystemClock;
use Modules\Finance\Application\Commands\ProcessPayout;
use Modules\Finance\Infrastructure\Models\LedgerAccountModel;
use Modules\Finance\Infrastructure\Models\LedgerEntryModel;
use Modules\Finance\Infrastructure\Models\LedgerTransactionModel;
use Modules\Finance\Infrastructure\Models\PayoutRequestModel;
use Modules\Finance\Infrastructure\Models\PayoutTransactionModel;
use Modules\Finance\Infrastructure\Repositories\DatabaseLedgerAccountRepository;
use Modules\Finance\Infrastructure\Repositories\DatabaseLedgerEntryRepository;
use Modules\Finance\Infrastructure\Repositories\DatabaseLedgerTransactionRepository;
use Modules\Finance\Infrastructure\Repositories\DatabasePayoutRequestRepository;
use Modules\Finance\Infrastructure\Repositories\DatabasePayoutTransactionRepository;
use Tests\Support\TestCase;

/**
 * PM5-REM-02 (PM-AUD-05 PM5-ADM-04): ProcessPayout owns its permission —
 * FINANCE_PAYOUTS_APPROVE at the COMMAND boundary, from the actor context
 * (the controller's duplicate check drops). A buyer actor is refused
 * BEFORE anything is read or written.
 *
 * @covers PM5-ADM-04
 */
final class ProcessPayoutPermissionTest extends TestCase
{
    public function testABuyerActorIsRefusedAndNothingIsWritten(): void
    {
        $buyer  = $this->buyer();
        $clock  = new SystemClock();
        $outbox = new RefusalOutbox();
        $audit  = new RefusalAudit();

        $process = new ProcessPayout(
            new DatabasePayoutRequestRepository(model(PayoutRequestModel::class), $clock),
            new DatabasePayoutTransactionRepository(model(PayoutTransactionModel::class), $clock),
            new DatabaseLedgerAccountRepository(model(LedgerAccountModel::class), $clock),
            new DatabaseLedgerTransactionRepository(model(LedgerTransactionModel::class), model(LedgerEntryModel::class), $clock),
            new DatabaseLedgerEntryRepository(model(LedgerEntryModel::class), $clock),
            $outbox,
            $audit,
            $clock,
        );

        $this->expectException(AuthorizationDeniedException::class);

        $process->handle($buyer, 1);

        self::assertSame([], $outbox->events, 'no outbox event for a refused actor');
        self::assertSame([], $audit->actions, 'no audit row for a refused actor');
    }

    private function buyer(): ActorContext
    {
        return new ActorContext(
            21,
            'buyer@example.test',
            ['buyer'],
            [Permissions::CHECKOUT_EXECUTE],
            'req_payout_gate',
        );
    }
}

/**
 * @internal
 */
final class RefusalOutbox implements OutboxInterface
{
    /** @var list<DomainEvent> */
    public array $events = [];

    public function append(DomainEvent $event): void
    {
        $this->events[] = $event;
    }
}

/**
 * @internal
 */
final class RefusalAudit implements AuditWriterInterface
{
    /** @var list<string> */
    public array $actions = [];

    public function record(string $action, string $targetType, int|string|null $targetId, array $context = []): void
    {
        $this->actions[] = $action;
    }
}

