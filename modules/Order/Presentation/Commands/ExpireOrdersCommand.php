<?php

declare(strict_types=1);

namespace Modules\Order\Presentation\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Common\State\InvalidTransitionException;
use Common\Time\Clock;
use Modules\Order\Config\OrderRules;
use Modules\Order\Config\Services as OrderServices;
use Throwable;

/**
 * Payment-window expiry scheduler (PAY-001; PRD §6.6 pending_payment ->
 * expired edge): `php spark order:expire`.
 *
 * Marks every pending_payment order whose placed_at is older than
 * PAYMENT_WINDOW_SECONDS as expired, one MutateOrderStatus::markExpired()
 * call each — the frozen seam (TransitionGuard + history row + outbox
 * event + audit row inside one transaction). Idempotent by construction:
 * an order already moved out of pending_payment fails the guard and is
 * skipped, not crashed.
 *
 * Intended schedule (docblock only): every 5 minutes through the
 * CI4 Tasks system. app/Config/Tasks.php is owned by the main agent and
 * is NOT touched by this module branch — the registration entry to add
 * when the task file is next opened:
 *
 *   (new Scheduler())->command('order:expire')->everyMinute(5);
 *
 * TTL is TBD (OrderRules::PAYMENT_WINDOW_SECONDS = 86400 placeholder).
 *
 * @covers PAY-001
 */
final class ExpireOrdersCommand extends BaseCommand
{
    /**
     * @var string
     */
    protected $group = 'Order';

    /**
     * @var string
     */
    protected $name = 'order:expire';

    /**
     * @var string
     */
    protected $description = 'Expires pending_payment orders past the payment window (markExpired each; idempotent).';

    /**
     * @var string
     */
    protected $usage = 'order:expire';

    /**
     * @param list<string|null> $params
     */
    public function run(array $params)
    {
        $cutoff = $this->cutoff();

        $orders = OrderServices::orderRepository()->listPendingPaymentOlderThan($cutoff);

        if ($orders === []) {
            CLI::write(sprintf('order:expire — no pending_payment orders older than %s.', $cutoff), 'dark_gray');

            return 0;
        }

        CLI::write(sprintf('order:expire — %d stale pending_payment order(s) older than %s.', count($orders), $cutoff));

        $mutations = OrderServices::orderStatusMutation();
        $expired   = 0;
        $skipped   = 0;

        foreach ($orders as $order) {
            try {
                $mutations->markExpired((int) $order->id);
                $expired++;

                CLI::write(sprintf('  expired %s (#%d)', $order->orderNumber, (int) $order->id));

                // F-02 (financial P0 wave): the expiry sweep closes the
                // payment window on BOTH sides — the order's still-open
                // attempt is expired too (guard-legal edges only, own
                // single-row transaction AFTER the order's commit; a
                // failure here is logged and non-fatal — the attempt is
                // still guarded by the eligibility re-checks and the
                // settlement's order-eligibility protocol).
                try {
                    if (\Modules\Payment\Config\Services::expireAttempts()->expireForOrder((int) $order->id)) {
                        CLI::write(sprintf('    attempt expired (#%d)', (int) $order->id), 'dark_gray');
                    }
                } catch (Throwable $attemptFailure) {
                    log_message(
                        'error',
                        '[payment] attempt expiry failed for order #{id}: {msg}',
                        ['id' => $order->id, 'msg' => $attemptFailure->getMessage()],
                    );
                }
            } catch (InvalidTransitionException) {
                // Lost the race (paid/cancelled between selection and this
                // run): the guard rejects the move — skip, never crash.
                $skipped++;

                CLI::write(sprintf('  skipped %s (#%d) — no longer pending_payment', $order->orderNumber, (int) $order->id), 'dark_gray');
            } catch (Throwable $failure) {
                // One failing order must not abort the sweep.
                $skipped++;

                log_message(
                    'error',
                    '[order] expiry failed for order #{id}: {msg}',
                    ['id' => $order->id, 'msg' => $failure->getMessage()],
                );

                CLI::write(sprintf('  failed #%d (see logs)', (int) $order->id), 'red');
            }
        }

        CLI::write(sprintf('order:expire done — %d expired, %d skipped/failed.', $expired, $skipped));

        return 0;
    }

    /**
     * Selection cutoff: now - PAYMENT_WINDOW_SECONDS (TBD const), in the
     * storage datetime format.
     */
    private function cutoff(): string
    {
        $clock = service('clock');

        $now = $clock instanceof Clock
            ? $clock->now()
            : new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        return $now
            ->modify(sprintf('-%d seconds', OrderRules::PAYMENT_WINDOW_SECONDS))
            ->format('Y-m-d H:i:s');
    }
}
