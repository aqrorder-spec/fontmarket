<?php

declare(strict_types=1);

namespace Modules\Cart\Application\Commands;

use Common\Time\Clock;
use Modules\Cart\Config\CartRules;
use Modules\Cart\Domain\Contracts\CartRepositoryInterface;

/**
 * Purge expired carts (CHK-006; PRD §6.5 "keranjang lama dibersihkan
 * otomatis"): carts whose updated_at is older than the TTL are deleted in
 * bounded batches (together with their items) until none remain.
 *
 * Properties (acceptance):
 *   - idempotent: a repeated run deletes 0 (everything eligible is gone);
 *   - batched: at most CartRules::CLEANUP_BATCH carts per repository call,
 *     looping while a full batch signals more may remain — never one giant
 *     DELETE (bounded writes);
 *   - fresh carts are NEVER touched (strictly-older-than cutoff);
 *   - no actor: a system job (CLI cron / future Tasks schedule), so no
 *     authorizer gate applies — it must never run inside a request.
 *
 * The TTL default is TBD (PRD-silent; CartRules::CART_TTL_SECONDS —
 * DEC-008 discipline) and re-read on every run, so an owner tuning the
 * constant changes the next run with zero migration impact.
 *
 * @covers CHK-006
 */
final class CleanupExpiredCarts
{
    public function __construct(
        private readonly CartRepositoryInterface $carts,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @return int number of carts deleted by this run
     */
    public function handle(): int
    {
        $cutoff = $this->clock
            ->now()
            ->modify(sprintf('-%d seconds', CartRules::CART_TTL_SECONDS));

        $deleted = 0;

        do {
            $batch = $this->carts->deleteOlderThan($cutoff, CartRules::CLEANUP_BATCH);
            $deleted += $batch;
        } while ($batch === CartRules::CLEANUP_BATCH);

        return $deleted;
    }
}
