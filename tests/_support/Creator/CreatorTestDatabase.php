<?php

declare(strict_types=1);

namespace Tests\Support\Creator;

/**
 * Shared Creator feature-test staging: minimal `users` stand-in (the real
 * users table belongs to Shield/Identity, not this branch) plus helper
 * rows for creator_applications / creator_stores.
 */
final class CreatorTestDatabase
{
    /**
     * @param list<int> $userIds users to stage (idempotent across tests —
     *                           the users stand-in survives Creator migrations)
     */
    public static function stage(array $userIds): void
    {
        self::ensureUsersTable();

        foreach ($userIds as $id) {
            $existing = db()->table('users')->select('id')->where('id', $id)->limit(1)->get()->getRowArray();

            if ($existing !== null) {
                continue;
            }

            db()->table('users')->insert([
                'id'    => $id,
                'email' => sprintf('user-%d@example.test', $id),
            ]);
        }
    }

    public static function ensureUsersTable(): void
    {
        if (\Tests\Support\Table::exists('users')) {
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
     * @param array<string, mixed> $overrides
     */
    public static function application(int $userId, string $status, array $overrides = []): int
    {
        $row = array_merge([
            'user_id'      => $userId,
            'display_name' => sprintf('Foundry %d', $userId),
            'portfolio_url' => null,
            'motivation'    => null,
            'status'       => $status,
            'submitted_at' => '2026-12-17 09:00:00',
            'decided_by'   => null,
            'decided_at'    => null,
            'decision_note' => null,
            'created_at'   => '2026-12-17 09:00:00',
            'updated_at'   => '2026-12-17 09:00:00',
        ], $overrides);

        db()->table('creator_applications')->insert($row);

        return (int) db()->table('creator_applications')->select('id')->where('user_id', $userId)->orderBy('id', 'DESC')->limit(1)->get()->getRowArray()['id'];
    }

    public static function store(int $userId, string $slug): void
    {
        db()->table('creator_stores')->insert([
            'user_id'      => $userId,
            'slug'         => $slug,
            'display_name' => sprintf('Foundry %d', $userId),
            'tagline'      => 'Type with intent',
            'bio'          => 'A staged store profile.',
            'created_at'   => '2026-12-17 09:00:00',
            'updated_at'   => '2026-12-17 09:00:00',
        ]);
    }
}
