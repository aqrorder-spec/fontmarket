<?php

declare(strict_types=1);

namespace Tests\MysqlConcurrency;

use Tests\Support\Mysql\MysqlConcurrencyTestCase;

/**
 * PM3-REM-01 (PM-AUD-03 finding PM3-CAT-02, 2026-12-28): CreateProduct's
 * slug pre-check is check-then-insert — the racing duplicate (a creator
 * double-submitting the create form) hit the products.slug UNIQUE floor. In
 * the default production/child posture that INSERT dies SILENTLY (insertID
 * 0 inside the open transaction), and the command walked on with a phantom
 * id. The repository now guards the silent shape and verifies by the anchor
 * re-read. This lane is the real-engine proof of that arm:
 *
 *   two creators create the SAME slug in parallel through the REAL
 *   CreateProduct (the Catalog module's own service factory) → exactly ONE
 *   product row on the slug, the loser answers the TYPED ProductSlugTaken,
 *   never a phantom id and never a raw unique-key death.
 *
 * ENV-GATED like the whole lane; the RED was observed LOCALLY first on the
 * user-space MySQL 8.4.10 (the 2026-12-28 mandate). The thrown shape is
 * pinned on SQLite by CatalogDuplicateTranslationTest.
 *
 * @covers PM3-CAT-02
 */
final class CatalogProductCreateRaceTest extends MysqlConcurrencyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertDriverIsMysql();
    }

    public function testTwoParallelCreatesOfOneSlugLandExactlyOneProductAndTheLoserIsTypedRefused(): void
    {
        $creatorId = $this->stageCreator();
        $slug      = 'create-race-' . substr(bin2hex(random_bytes(6)), 0, 12);

        // Both children hold the FREE slug answer until the peer has read too
        // (HoldingProductRepository) — the race window is deterministic.
        $markerA = $this->marker('create-a');
        $markerB = $this->marker('create-b');

        $first  = $this->spawnChild('catalog-create', ['userId' => $creatorId, 'slug' => $slug, 'familyName' => 'Race Family A', 'ownMarker' => $markerA, 'peerMarker' => $markerB]);
        $second = $this->spawnChild('catalog-create', ['userId' => $creatorId, 'slug' => $slug, 'familyName' => 'Race Family B', 'ownMarker' => $markerB, 'peerMarker' => $markerA]);

        $outFirst  = $this->awaitChild($first, 'create A');
        $outSecond = $this->awaitChild($second, 'create B');

        $this->assertTrue($outFirst['ok'] === true, 'create A failed: ' . json_encode($outFirst));
        $this->assertTrue($outSecond['ok'] === true, 'create B failed: ' . json_encode($outSecond));

        $created = array_values(array_filter([$outFirst, $outSecond], static fn (array $out): bool => $out['created'] === true));

        $this->assertCount(1, $created, 'Exactly one create lands; the loser is the typed refusal: ' . json_encode([$outFirst, $outSecond]));
        $this->assertGreaterThan(0, (int) $created[0]['id'], 'The winner answers a real id, never the phantom 0 of a silent insert.');
        $this->assertSame(1, $this->countRows('products', ['slug' => $slug]), 'Exactly one product row on the slug.');

        $refused = array_values(array_filter([$outFirst, $outSecond], static fn (array $out): bool => $out['created'] !== true))[0];
        $this->assertTrue(($refused['raced'] ?? false) === true, 'The loser answers the typed ProductSlugTaken, never the silent phantom id: ' . json_encode($refused));
        $families = $this->countRows('font_families', ['family_name' => 'Race Family A']) + $this->countRows('font_families', ['family_name' => 'Race Family B']);
        $this->assertSame(1, $families, 'The loser\'s family row rolls back with its boundary.');
    }

    /**
     * A creator (Shield 'creator' group → CATALOG_PRODUCTS_MANAGE).
     */
    private function stageCreator(): int
    {
        $now = date('Y-m-d H:i:s');

        db()->table('users')->insert([
            'username' => 'cre-' . substr(uniqid('', true), 0, 23), // 'cre-' + 23 max = 26 — the Shield username width (the PM1-REM-01 r1 lesson)
        ]);
        $creatorId = (int) db()->insertID();

        db()->table('auth_groups_users')->insert([
            'user_id'    => $creatorId,
            'group'      => 'creator',
            'created_at' => $now,
        ]);

        return $creatorId;
    }
}
