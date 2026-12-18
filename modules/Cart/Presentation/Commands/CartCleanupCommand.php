<?php

declare(strict_types=1);

namespace Modules\Cart\Presentation\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Modules\Cart\Config\Services as CartServices;

/**
 * CLI runner for the expired-cart purge (CHK-006; PRD §6.5 "keranjang lama
 * dibersihkan otomatis"): `php spark cart:cleanup` invokes
 * CleanupExpiredCarts — TTL-cutoff batch deletion, idempotent, bounded per
 * batch (CartRules::CLEANUP_BATCH), fresh carts never touched.
 *
 * Intended schedule: DAILY — to be wired into the shared task scheduler
 * (app/Config/Tasks.php) by the platform owner; that file is owned by the
 * main agent and is intentionally NOT touched here. The command is
 * idempotent so a missed or doubled schedule is harmless.
 *
 * No actor gate: this is a system job, never request-facing.
 *
 * @covers CHK-006
 */
final class CartCleanupCommand extends BaseCommand
{
    /**
     * The group the command is lumped under when listing commands.
     *
     * @var string
     */
    protected $group = 'Cart';

    /**
     * The command's name.
     *
     * @var string
     */
    protected $name = 'cart:cleanup';

    /**
     * The command's short description.
     *
     * @var string
     */
    protected $description = 'Purges expired carts (TTL cutoff) together with their items.';

    /**
     * The command's usage.
     *
     * @var string
     */
    protected $usage = 'cart:cleanup';

    /**
     * @param array<array-key, string|null> $params
     */
    public function run(array $params): int
    {
        $deleted = CartServices::cleanupExpiredCarts()->handle();

        CLI::write(sprintf('Deleted %d expired cart(s).', $deleted));

        return 0;
    }
}
