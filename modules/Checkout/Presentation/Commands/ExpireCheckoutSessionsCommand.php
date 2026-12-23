<?php

declare(strict_types=1);

namespace Modules\Checkout\Presentation\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Common\State\InvalidTransitionException;
use Common\State\TransitionGuard;
use Common\Time\Clock;
use Modules\Checkout\Config\CheckoutRules;
use Modules\Checkout\Config\Services as CheckoutServices;
use Modules\Checkout\Domain\Enums\CheckoutSessionStatus;
use Throwable;

/**
 * Checkout session expiry scheduler (CHK-004; PRD §6.5 payment-window
 * TTL): `php spark checkout:expire-sessions`.
 *
 * Marks every actionable session (initiated|confirmed) whose expires_at
 * is in the past as abandoned, one guarded
 * CheckoutSessionRepositoryInterface::updateStatus() call each —
 * TransitionGuard-validated per row BEFORE the write (the guard rejects
 * sessions that moved between selection and this run — skipped, never
 * crashed). Idempotent by construction: sessions already moved out of
 * the actionable statuses never re-enter the selection.
 *
 * Scope note: abandoning a CONFIRMED session does NOT touch its order —
 * the Order module's own `order:expire` scheduler closes stranded
 * pending_payment orders on OrderRules::PAYMENT_WINDOW_SECONDS (separate
 * machines, PRD §6.6; TTL values TBD on both sides).
 *
 * Intended schedule (docblock only): every 15 minutes through the CI4
 * Tasks system. app/Config/Tasks.php is owned by the main agent and is
 * NOT touched by this module branch — the registration entry to add when
 * the task file is next opened:
 *
 *   (new Scheduler())->command('checkout:expire-sessions')->everyMinute(15);
 *
 * @covers CHK-004
 */
final class ExpireCheckoutSessionsCommand extends BaseCommand
{
    /**
     * @var string
     */
    protected $group = 'Checkout';

    /**
     * @var string
     */
    protected $name = 'checkout:expire-sessions';

    /**
     * @var string
     */
    protected $description = 'Abandons initiated/confirmed checkout sessions past expires_at (guarded moves; idempotent).';

    /**
     * @var string
     */
    protected $usage = 'checkout:expire-sessions';

    /**
     * @param list<string|null> $params
     */
    public function run(array $params)
    {
        $now = $this->now();

        $sessions = CheckoutServices::checkoutSessionRepository()
            ->listExpired($now, CheckoutRules::EXPIRE_BATCH_LIMIT);

        if ($sessions === []) {
            CLI::write(sprintf('checkout:expire-sessions — no expired sessions before %s.', $now->format('Y-m-d H:i:s')), 'dark_gray');

            return 0;
        }

        CLI::write(sprintf(
            'checkout:expire-sessions — %d expired session(s) before %s.',
            count($sessions),
            $now->format('Y-m-d H:i:s'),
        ));

        $abandoned = 0;
        $skipped   = 0;

        foreach ($sessions as $session) {
            try {
                // Guard BEFORE the write: a session that moved between the
                // selection and this run is skipped, never stomped.
                TransitionGuard::assert(
                    $session->status(),
                    CheckoutSessionStatus::ABANDONED,
                    CheckoutSessionStatus::MAP,
                    'checkout.expire',
                );

                // CHK-001 (wave 3): conditional transition keyed to the
                // session's own scanned state — the guard above and the
                // compare-and-set agree; a raced session moves nothing.
                CheckoutServices::checkoutSessionRepository()->updateStatus(
                    (int) $session->id,
                    $session->status(),
                    CheckoutSessionStatus::ABANDONED,
                );

                $abandoned++;

                CLI::write(sprintf('  abandoned %s (#%d)', $session->sessionRef, (int) $session->id));
            } catch (InvalidTransitionException) {
                // Lost the race: the guard rejects the move — skip.
                $skipped++;

                CLI::write(sprintf('  skipped %s (#%d) — no longer actionable', $session->sessionRef, (int) $session->id), 'dark_gray');
            } catch (Throwable $failure) {
                // One failing session must not abort the sweep.
                $skipped++;

                log_message(
                    'error',
                    '[checkout] expiry failed for session #{id}: {msg}',
                    ['id' => $session->id, 'msg' => $failure->getMessage()],
                );

                CLI::write(sprintf('  failed #%d (see logs)', (int) $session->id), 'red');
            }
        }

        CLI::write(sprintf('checkout:expire-sessions done — %d abandoned, %d skipped/failed.', $abandoned, $skipped));

        return 0;
    }

    /**
     * Selection clock (shared kernel; falls back to a UTC now when the
     * shared clock service is not bound in bare CLI contexts).
     */
    private function now(): \DateTimeImmutable
    {
        $clock = service('clock');

        if ($clock instanceof Clock) {
            return $clock->now();
        }

        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}
