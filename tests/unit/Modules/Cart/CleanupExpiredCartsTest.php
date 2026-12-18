<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Cart;

use DateTimeImmutable;
use Modules\Cart\Application\Commands\CleanupExpiredCarts;
use Modules\Cart\Config\CartRules;
use Tests\Support\Cart\FixedCartClock;
use Tests\Support\Cart\InMemoryCartRepository;
use Tests\Support\TestCase;

/**
 * CleanupExpiredCarts use case (CHK-006; PRD §6.5) on the unit lane with an
 * in-memory repository and a fixed clock: strictly-older-than-TTL cutoff,
 * fresh carts never touched, idempotency, bounded batches drained by the
 * loop, and the empty case.
 *
 * @covers CHK-006
 */
final class CleanupExpiredCartsTest extends TestCase
{
    /** Fixed "now": 2026-12-18 12:00:00 → cutoff is 30 days earlier. */
    private const NOW = '2026-12-18 12:00:00';

    public function testDeletesOnlyCartsOlderThanTtl(): void
    {
        $carts = $this->repository([
            ['user_id' => 1, 'updated_at' => new DateTimeImmutable('2026-11-01 00:00:00')], // stale
            ['user_id' => 2, 'updated_at' => new DateTimeImmutable('2026-12-17 00:00:00')], // fresh
        ]);

        $deleted = $this->command($carts)->handle();

        self::assertSame(1, $deleted);
        self::assertNull($carts->findForUser(1), 'Stale cart is purged.');
        self::assertNotNull($carts->findForUser(2), 'Fresh cart is never touched.');
    }

    public function testCartExactlyAtCutoffIsNotDeleted(): void
    {
        $cutoff = (new DateTimeImmutable(self::NOW))
            ->modify(sprintf('-%d seconds', CartRules::CART_TTL_SECONDS));

        $carts = $this->repository([
            ['user_id' => 1, 'updated_at' => $cutoff],
        ]);

        self::assertSame(0, $this->command($carts)->handle());
        self::assertNotNull($carts->findForUser(1), 'Cutoff is strictly-older-than: the boundary cart survives.');
    }

    public function testCleanupIsIdempotent(): void
    {
        $carts = $this->repository([
            ['user_id' => 1, 'updated_at' => new DateTimeImmutable('2026-11-01 00:00:00')],
            ['user_id' => 2, 'updated_at' => new DateTimeImmutable('2026-11-02 00:00:00')],
        ]);

        $command = $this->command($carts);

        self::assertSame(2, $command->handle(), 'First run purges both stale carts.');
        self::assertSame(0, $command->handle(), 'Repeated run is a no-op (idempotent).');
    }

    public function testCleanupDrainsStaleCartsAcrossBatches(): void
    {
        $seed = [];

        for ($userId = 1; $userId <= CartRules::CLEANUP_BATCH + 1; $userId++) {
            $seed[] = ['user_id' => $userId, 'updated_at' => new DateTimeImmutable('2026-11-01 00:00:00')];
        }

        $carts   = $this->repository($seed);
        $command = $this->command($carts);

        self::assertSame(CartRules::CLEANUP_BATCH + 1, $command->handle(), 'Full batches loop until drained.');

        for ($userId = 1; $userId <= CartRules::CLEANUP_BATCH + 1; $userId++) {
            self::assertNull($carts->findForUser($userId), sprintf('Cart for user #%d must be purged.', $userId));
        }
    }

    public function testEmptyRegistryDeletesNothing(): void
    {
        self::assertSame(0, $this->command($this->repository([]))->handle());
    }

    /**
     * @param list<array{user_id?: int, currency?: ?string, updated_at?: DateTimeImmutable}> $seed
     */
    private function repository(array $seed): InMemoryCartRepository
    {
        return new InMemoryCartRepository($seed);
    }

    private function command(InMemoryCartRepository $carts): CleanupExpiredCarts
    {
        return new CleanupExpiredCarts($carts, new FixedCartClock(self::NOW));
    }
}
