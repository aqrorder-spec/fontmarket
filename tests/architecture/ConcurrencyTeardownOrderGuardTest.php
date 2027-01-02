<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\TestCase;
use Tests\Support\Mysql\MysqlConcurrencyTestCase;

/**
 * D05-BUILD-01's rider ROOT CAUSE, made mechanical (Lesson 83): the
 * MySQL concurrency teardown is an FK-respecting ORDER over the schema
 * contract — DERIVED, not remembered.
 *
 * The poisoning class has now fired twice: PM-RIDER-03 (a lane-authored
 * child mode's table missing from the list — 53 lanes died) and
 * D05-BUILD-01 (a schema-authored table missing — 68 lanes died, run
 * 53293923150). Both times the teardown died on a parent DELETE with
 * live child rows, and EVERY later lane inherited the poisoned state.
 *
 * The guard derives the rule from the contract's own FK list: for every
 * foreign key (child -> parent) where the PARENT is teardown-deleted,
 * the child must be teardown-deleted FIRST. A table that forgets the
 * list fails HERE — in its own batch — instead of poisoning the family
 * on its first CI run. The first derivation found ten latent omissions
 * plus one latent order break (none yet exploded only because no MySQL
 * lane had written those rows); they were back-filled in the same edit.
 *
 * The SQLite master cleanup (Table::truncateMaster) runs with
 * foreign_keys OFF — no death possible — so its wider row-coverage list
 * stays a soft staleness rule, deliberately outside this guard.
 *
 * Runs everywhere (contract JSON + a const; no MySQL, no database).
 *
 * @covers Lesson 83 (the per-TABLE teardown invariant, derived)
 */
final class ConcurrencyTeardownOrderGuardTest extends TestCase
{
    public function testEveryTeardownParentDeletesItsChildrenFirst(): void
    {
        $manifestPath = ROOTPATH . 'scripts/database/schema-contract.json';

        self::assertFileExists($manifestPath, 'the schema contract must exist');

        $manifest = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);

        $foreignKeys = $manifest['required_foreign_keys'] ?? null;

        self::assertIsArray($foreignKeys, 'the contract must carry required_foreign_keys');
        self::assertNotSame([], $foreignKeys);

        $order = MysqlConcurrencyTestCase::TEARDOWN_TABLES;

        self::assertNotSame([], $order, 'the teardown manifest must not be empty');
        self::assertSame($order, array_unique($order), 'the teardown manifest must not repeat a table');

        $position = array_flip($order);

        $violations = [];

        foreach ($foreignKeys as $foreignKey) {
            $child  = (string) $foreignKey['table'];
            $parent = (string) $foreignKey['referenced_table'];

            // A parent the teardown never deletes (the configuration
            // tables — settings, marketplace_*) may keep live children:
            // only PARENT deletes can violate the FK.
            if (! isset($position[$parent])) {
                continue;
            }

            if (! isset($position[$child])) {
                $violations[] = sprintf(
                    '%s.%s -> %s: the parent IS teardown-deleted (position %d) but the child is NOT in the list — the 53/68-lane poisoning class',
                    $child,
                    (string) $foreignKey['column'],
                    $parent,
                    $position[$parent] + 1,
                );

                continue;
            }

            if ($position[$child] > $position[$parent]) {
                $violations[] = sprintf(
                    '%s (position %d) must delete BEFORE its FK parent %s (position %d) — the parents-after-children order is the whole contract',
                    $child,
                    $position[$child] + 1,
                    $parent,
                    $position[$parent] + 1,
                );
            }
        }

        self::assertSame(
            [],
            $violations,
            "the MySQL concurrency teardown violates the schema contract's FK order (Lesson 83):\n"
            . implode("\n", $violations),
        );
    }
}
