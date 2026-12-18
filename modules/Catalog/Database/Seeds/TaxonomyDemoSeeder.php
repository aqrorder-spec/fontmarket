<?php

declare(strict_types=1);

namespace Modules\Catalog\Database\Seeds;

use CodeIgniter\CLI\CLI;
use CodeIgniter\Database\Seeder;

/**
 * Neutral demo taxonomy seeder (wave-6 integration; PLAN step 19; SPEC §3:
 * seeds carry NON-BUSINESS data only — DEC-013 discipline).
 *
 * Seeds only the platform taxonomy (categories + tags = the storefront
 * filter vocabulary, CAT-003): 5 neutral font classes + 3 neutral tags,
 * 8 rows total, all is_active=1. NO products, license options, users or
 * any other business data — owners create those through the real flows.
 *
 * Idempotent: inserts only when the target table is EMPTY
 * (countAllResults() guard) — re-running on a populated store is a no-op
 * and never clobbers owner-managed taxonomy values.
 */
final class TaxonomyDemoSeeder extends Seeder
{
    /**
     * Neutral classification vocabulary (categories.name / categories.slug).
     * Deliberately generic: the storefront filter UI (CAT-003) has
     * something to render out of the box.
     */
    private const DEMO_CATEGORIES = [
        ['name' => 'Serif',     'slug' => 'serif'],
        ['name' => 'Sans Serif', 'slug' => 'sans-serif'],
        ['name' => 'Display',   'slug' => 'display'],
        ['name' => 'Script',    'slug' => 'script'],
        ['name' => 'Monospace', 'slug' => 'monospace'],
    ];

    /**
     * Neutral tag vocabulary (tags.name / tags.slug).
     */
    private const DEMO_TAGS = [
        ['name' => 'Variable',      'slug' => 'variable'],
        ['name' => 'Multilingual', 'slug' => 'multilingual'],
        ['name' => 'Display only', 'slug' => 'display-only'],
    ];

    public function run(): void
    {
        $db  = db();
        $now = date('Y-m-d H:i:s');

        $targets = [
            'categories' => self::DEMO_CATEGORIES,
            'tags'       => self::DEMO_TAGS,
        ];

        foreach ($targets as $table => $rows) {
            if (! $db->tableExists($table)) {
                // Migrations not run yet (or SQLite test lane shape) — surface, skip.
                CLI::write(sprintf('TaxonomyDemoSeeder: table "%s" not found — run `php spark migrate --all` first; skipped.', $table), 'yellow');
                continue;
            }

            if ($db->table($table)->countAllResults() > 0) {
                CLI::write(sprintf('TaxonomyDemoSeeder: %s already populated — skipped (idempotent).', $table), 'yellow');
                continue;
            }

            $payload = array_map(
                static fn (array $row): array => $row + [
                    'is_active'  => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                $rows,
            );

            $db->table($table)->insertBatch($payload);

            CLI::write(sprintf('TaxonomyDemoSeeder: seeded %d demo %s row(s).', count($payload), $table), 'green');
        }

        log_message('info', 'TaxonomyDemoSeeder: neutral taxonomy seed complete (categories + tags, idempotent).');
    }
}
