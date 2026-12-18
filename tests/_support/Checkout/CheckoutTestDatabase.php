<?php

declare(strict_types=1);

namespace Tests\Support\Checkout;

use Modules\Checkout\Database\Migrations\CreateCheckoutSessions;

/**
 * Shared Checkout feature/integration staging helpers (mirrors
 * Tests\Support\Order\OrderTestDatabase): the checkout_sessions table
 * references users (Shield) only — the logical order_id reference has no
 * physical FK by the fixed migration order (see the migration's
 * NEEDS_REVIEW note) — so the SQLite test lane stages the users stand-in
 * plus migration 2026-12-18-0600 alone.
 */
final class CheckoutTestDatabase
{
    /**
     * Full staging: users stand-in + the checkout_sessions table.
     *
     * @param list<int> $userIds users to stage (idempotent)
     */
    public static function stageAll(array $userIds = []): void
    {
        self::ensureUsersTable();
        self::ensureCheckoutSessionsTable();

        foreach ($userIds as $id) {
            self::user($id);
        }
    }

    /**
     * Tear down the staging (checkout_sessions first, then the users
     * stand-in — other modules' test lanes may still hold rows there).
     */
    public static function regressAll(): void
    {
        if (db()->tableExists('checkout_sessions')) {
            (new CreateCheckoutSessions())->down();
        }
    }

    /**
     * Minimal users stand-in (Shield owns the real users migrations).
     */
    public static function ensureUsersTable(): void
    {
        if (db()->tableExists('users')) {
            return;
        }

        $forge = \Config\Database::forge();
        $forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'email' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
            ],
        ]);
        $forge->addPrimaryKey('id');
        $forge->createTable('users', true);
    }

    /**
     * Stage the Checkout module table (migration 0600).
     */
    public static function ensureCheckoutSessionsTable(): void
    {
        if (db()->tableExists('checkout_sessions')) {
            return;
        }

        (new CreateCheckoutSessions())->up();
    }

    /**
     * Idempotent user fixture.
     */
    public static function user(int $id): int
    {
        $existing = db()->table('users')->select('id')->where('id', $id)->limit(1)->get()->getRowArray();

        if ($existing !== null) {
            return $id;
        }

        db()->table('users')->insert([
            'id'    => $id,
            'email' => sprintf('checkout-user-%d@example.test', $id),
        ]);

        return $id;
    }

    /**
     * Checkout session row fixture (explicit columns; defaults mirror
     * InitiateCheckout output shape).
     *
     * @param array<string, mixed> $overrides
     */
    public static function session(int $buyerId, string $sessionRef, array $overrides = []): int
    {
        db()->table('checkout_sessions')->insert(array_merge([
            'session_ref'    => $sessionRef,
            'buyer_id'       => $buyerId,
            'cart_snapshot'  => '{"items":[],"subtotal_minor":0,"currency":"USD","item_count":0}',
            'currency'       => 'USD',
            'subtotal_minor' => 0,
            'total_minor'    => 0,
            'status'         => 'initiated',
            'idempotency_key' => sprintf('key-%s', $sessionRef),
            'expires_at'     => '2026-12-19 12:00:00',
            'created_at'     => '2026-12-18 12:00:00',
            'updated_at'     => '2026-12-18 12:00:00',
        ], $overrides));

        return (int) db()->insertID();
    }
}
