<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Asset;

use CodeIgniter\Test\DatabaseTestTrait;
use Modules\Asset\Database\Migrations\CreateAssetObjectIntents;
use Modules\Asset\Database\Migrations\CreateAssetTables;
use Modules\Asset\Domain\Enums\ObjectIntentState;
use Modules\Asset\Infrastructure\Models\AssetObjectIntentsModel;
use Modules\Asset\Infrastructure\Repositories\DatabaseObjectIntentRepository;
use Tests\Support\Creator\FixedClock;
use Tests\Support\Delivery\DeliveryTestDatabase;
use Tests\Support\Table;
use Tests\Support\TestCase;

/**
 * S3-M12 persistence lane: the asset_object_intents migration over the
 * SQLite tests lane — the round-trip (created_at stamped, the parent
 * reference nullable), the (intent_kind, object_key) unique rejecting
 * duplicates (the raw DB-constraint lane), the grace-horizon selection
 * (fresh rows excluded, non-pending rows never re-selected), the
 * cleanup-pending sweep selection, and the state-transition save.
 * Staging mirrors the production migration order (users -> assets ->
 * versions -> the intent ledger).
 *
 * @covers S3-M12
 */
final class ObjectIntentsRepositoryTest extends TestCase
{
    use DatabaseTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    private DatabaseObjectIntentRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();

        DeliveryTestDatabase::ensureUsersTable();
        DeliveryTestDatabase::user(7);

        if (! Table::exists('asset_versions')) {
            (new CreateAssetTables())->up();
        }

        if (! Table::exists('asset_object_intents')) {
            (new CreateAssetObjectIntents())->up();
        }

        $this->repository = new DatabaseObjectIntentRepository(
            new AssetObjectIntentsModel(),
            new FixedClock(),
        );
    }

    protected function tearDown(): void
    {
        Table::clear('asset_object_intents');
        Table::clear('asset_versions');
        Table::clear('assets');

        parent::tearDown();
    }

    public function testTheMigrationRoundTripsAnIntentRow(): void
    {
        $recorded = $this->repository->record('sealed-final', 'private-master/0123456789abcdefghijR1.woff2', 55);

        self::assertNotNull($recorded->id);
        self::assertNotNull($recorded->createdAt, 'The repository stamps created_at.');
        self::assertSame(ObjectIntentState::PENDING, $recorded->state);
        self::assertSame(55, $recorded->expectedVersionId, 'The parent reference persists.');

        $found = $this->repository->findFor('sealed-final', 'private-master/0123456789abcdefghijR1.woff2');

        self::assertNotNull($found, 'The row re-reads through the (kind, key).');
        self::assertSame($recorded->id, $found->id);

        // The nullable parent reference (the preview-derivative shape).
        $parentless = $this->repository->record('preview-derivative', 'derived/0123456789abcdefghijR2.woff2', null);
        self::assertNull($parentless->expectedVersionId);
    }

    public function testTheUniqueKeyRejectsDuplicates(): void
    {
        $first  = $this->repository->record('sealed-final', 'private-master/0123456789abcdefghijR3.woff2', 1);
        $second = $this->repository->record('sealed-final', 'private-master/0123456789abcdefghijR3.woff2', 2);

        self::assertSame($first->id, $second->id, 'The same (kind, key) returns the EXISTING row — never a duplicate.');
        self::assertCount(1, db()->table('asset_object_intents')->get()->getResultArray());

        // The DB constraint itself (the record-race backstop): a RAW
        // second insert for the same (kind, key) must violate the unique.
        db()->table('asset_object_intents')->insert([
            'intent_kind'        => 'sealed-final',
            'object_key'         => 'private-master/0123456789abcdefghijR4.woff2',
            'expected_version_id' => null,
            'state'              => ObjectIntentState::PENDING->value,
            'attempts'           => 0,
            'created_at'         => '2026-12-28 10:00:00',
            'updated_at'         => '2026-12-28 10:00:00',
        ]);

        try {
            db()->table('asset_object_intents')->insert([
                'intent_kind'        => 'sealed-final',
                'object_key'         => 'private-master/0123456789abcdefghijR4.woff2',
                'expected_version_id' => null,
                'state'              => ObjectIntentState::PENDING->value,
                'attempts'           => 0,
                'created_at'         => '2026-12-28 10:00:00',
                'updated_at'         => '2026-12-28 10:00:00',
            ]);
            self::fail('A second raw row for the same (kind, key) must violate the unique key.');
        } catch (\Throwable $duplicate) {
            self::assertMatchesRegularExpression(
                '/constraint|duplicate|unique/i',
                (string) $duplicate->getMessage(),
                'Expected the unique-constraint violation, got: ' . $duplicate->getMessage(),
            );
        }
    }

    public function testTheGraceHorizonSelection(): void
    {
        $recorded = $this->repository->record('sealed-final', 'private-master/0123456789abcdefghijR5.woff2', 1);

        // Freshly stamped by the pinned clock (2026-12-18 10:00:00): NOT
        // past a horizon that lies in its future.
        self::assertSame([], $this->repository->findPendingBeyond('2026-12-18 09:00:00', 10), 'A fresh intent is inside the grace window.');

        // Backdate the row: it becomes a candidate, oldest-first.
        db()->table('asset_object_intents')->where('id', $recorded->id)->update(['created_at' => '2026-12-18 08:00:00']);

        $candidates = $this->repository->findPendingBeyond('2026-12-18 09:00:00', 10);

        self::assertCount(1, $candidates, 'The backdated intent is a candidate past the horizon.');
        self::assertSame($recorded->id, $candidates[0]->id);

        // The closure sweep selection: the state transition moves the row
        // out of the pending selection and into the cleanup-pending one.
        $moved = $this->repository->save($candidates[0]->asCleanupPending('2026-12-18 10:00:05'));

        self::assertSame(ObjectIntentState::CLEANUP_PENDING, $moved->state);
        self::assertSame([], $this->repository->findPendingBeyond('2026-12-18 09:00:00', 10), 'A moved row is never re-selected as a candidate.');
        self::assertCount(1, $this->repository->findCleanupPending(10), 'The sweep selection sees the moved row.');

        // The quiet marker semantics: markReferenced moves a PENDING row.
        $this->repository->record('preview-derivative', 'derived/0123456789abcdefghijR7.woff2', 2);
        $this->repository->markReferenced('preview-derivative', 'derived/0123456789abcdefghijR7.woff2');
        self::assertSame(ObjectIntentState::REFERENCED, $this->repository->findFor('preview-derivative', 'derived/0123456789abcdefghijR7.woff2')->state);

        // A cleanup_pending row does NOT move on markReferenced (the
        // delete race between the reconciler and the processor is the
        // PROCESSOR's pre-delete re-check lane, never a ledger rewrite) —
        // but markDone closes it.
        $this->repository->markReferenced('sealed-final', 'private-master/0123456789abcdefghijR5.woff2');
        self::assertSame(ObjectIntentState::CLEANUP_PENDING, $this->repository->findFor('sealed-final', 'private-master/0123456789abcdefghijR5.woff2')->state);

        $this->repository->markDone('sealed-final', 'private-master/0123456789abcdefghijR5.woff2');
        self::assertSame(ObjectIntentState::DONE, $this->repository->findFor('sealed-final', 'private-master/0123456789abcdefghijR5.woff2')->state);
        self::assertSame([], $this->repository->findCleanupPending(10), 'A closed row is never re-selected by the sweep.');
    }

    public function testTheBoundedSelection(): void
    {
        for ($i = 0; $i < 8; $i++) {
            $this->repository->record('sealed-final', sprintf('private-master/%022dR6.woff2', $i), null);
        }

        db()->table('asset_object_intents')->update(['created_at' => '2026-12-18 08:00:00']);

        $bounded = $this->repository->findPendingBeyond('2026-12-18 09:00:00', 3);

        self::assertCount(3, $bounded, 'Only the bounded batch is selected per query.');
    }
}
