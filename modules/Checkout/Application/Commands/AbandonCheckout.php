<?php

declare(strict_types=1);

namespace Modules\Checkout\Application\Commands;

use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\State\InvalidTransitionException;
use Common\State\TransitionGuard;
use Modules\Checkout\Domain\Contracts\CheckoutSessionRepositoryInterface;
use Modules\Checkout\Domain\Enums\CheckoutSessionStatus;
use Modules\Checkout\Domain\Exceptions\CheckoutSessionNotFound;

/**
 * Buyer-initiated checkout abandonment (CHK-004; PRD §6.5): the buyer
 * explicitly gives up a session (initiated OR confirmed — the MAP decides;
 * an already-terminal session throws InvalidTransitionException).
 *
 * Abandoning a CONFIRMED session does NOT cancel its order — the order
 * side has its own machine (Order module, PRD §6.6); the Order module's
 * expiry scheduler closes stranded pending_payment orders on its own
 * window. No outbox event: PRD §6.5 lists checkout.started/confirmed only
 * (abandonment analytics lands with the future Analytics module).
 *
 * @covers CHK-004
 */
final class AbandonCheckout
{
    public function __construct(
        private readonly CheckoutSessionRepositoryInterface $sessions,
        private readonly Authorizer $authorizer,
    ) {
    }

    /**
     * @throws \Common\Authorization\AuthorizationDeniedException actor lacks CHECKOUT_EXECUTE
     * @throws CheckoutSessionNotFound                          session unknown or foreign (IDOR)
     * @throws \Common\State\InvalidTransitionException          session already terminal
     */
    public function handle(int $userId, string $sessionRef): void
    {
        $this->authorizer->requirePermission(Permissions::CHECKOUT_EXECUTE);

        $session = $this->sessions->findByRefAndBuyer($sessionRef, $userId);

        if ($session === null) {
            throw CheckoutSessionNotFound::forRef($sessionRef);
        }

        TransitionGuard::assert(
            $session->status(),
            CheckoutSessionStatus::ABANDONED,
            CheckoutSessionStatus::MAP,
            'checkout.abandon',
        );

        // CHK-001 (wave 3): conditional transition — a session raced past
        // 'initiated' surfaces the same typed failure as the guard above.
        if (! $this->sessions->updateStatus(
            (int) $session->id,
            CheckoutSessionStatus::INITIATED,
            CheckoutSessionStatus::ABANDONED,
        )) {
            throw new InvalidTransitionException(
                CheckoutSessionStatus::INITIATED->value,
                CheckoutSessionStatus::ABANDONED->value,
                'checkout_sessions#' . (string) $session->id,
                'the session raced past the expected state (conditional update moved 0 rows)',
            );
        }
    }
}
