<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Asset;

use CodeIgniter\Test\DatabaseTestTrait;
use Modules\Asset\Database\Migrations\CreateAssetTables;
use Modules\Asset\Database\Migrations\CreateAssetPreviewDerivatives;
use Modules\Asset\Domain\Entities\AssetPreviewDerivative;
use Modules\Asset\Domain\Enums\PreviewDerivativeStatus;
use Modules\Asset\Infrastructure\Models\AssetPreviewDerivativesModel;
use Modules\Asset\Infrastructure\Repositories\DatabaseAssetPreviewDerivativeRepository;
use Tests\Support\Creator\FixedClock;
use Tests\Support\Delivery\DeliveryTestDatabase;
use Tests\Support\Table;
use Tests\Support\TestCase;

/**
 * S3-M06 persistence lane: the asset_preview_derivatives migration
 * over the SQLite tests lane — the round-trip, the (asset_version_id,
 * kind) unique (one derivative per version per kind), the
 * ready-without-derivative selection query, and the unavailable ->
 * generated recovery update. Staging mirrors the production migration
 * order (users -> assets -> preview derivatives).
 *
 * @covers S3-M06
 */
final class PreviewDerivativeRepositoryTest extends TestCase
{
    use DatabaseTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    private DatabaseAssetPreviewDerivativeRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();

        DeliveryTestDatabase::ensureUsersTable();
        DeliveryTestDatabase::user(7);

        if (! Table::exists('asset_versions')) {
            (new CreateAssetTables())->up();
        }

        if (! Table::exists('asset_preview_derivatives')) {
            (new CreateAssetPreviewDerivatives())->up();
        }

        $this->repository = new DatabaseAssetPreviewDerivativeRepository(
            new AssetPreviewDerivativesModel(),
            new FixedClock(),
        );
    }

    protected function tearDown(): void
    {
        Table::clear('asset_preview_derivatives');
        Table::clear('asset_versions');
        Table::clear('assets');

        parent::tearDown();
    }

    public function testTheMigrationRoundTripsADerivativeRow(): void
    {
        $versionId = $this->readyVersion();

        $inserted = $this->repository->insert(new AssetPreviewDerivative(
            null,
            $versionId,
            'woff2-subset',
            PreviewDerivativeStatus::GENERATED,
            'derived/0123456789abcdefghijkP.woff2',
            str_repeat('a', 64),
            64,
            'font/woff2',
            null,
            null,
            null,
        ));

        self::assertNotNull($inserted->id);
        self::assertNotNull($inserted->createdAt, 'The repository stamps created_at.');

        $found = $this->repository->findForVersion($versionId, 'woff2-subset');

        self::assertNotNull($found, 'The row re-reads through the parent linkage.');
        self::assertSame($inserted->id, $found->id);
        self::assertSame(PreviewDerivativeStatus::GENERATED, $found->status);
        self::assertSame('derived/0123456789abcdefghijkP.woff2', $found->objectKey);
        self::assertSame('font/woff2', $found->contentType);
        self::assertSame(64, $found->sizeBytes);
    }

    public function testTheUniqueKeyRejectsADuplicatePerVersionAndKind(): void
    {
        $versionId = $this->readyVersion();

        $this->repository->insert(new AssetPreviewDerivative(
            null, $versionId, 'woff2-subset', PreviewDerivativeStatus::GENERATED,
            'derived/0123456789abcdefghijkP.woff2', str_repeat('a', 64), 64, 'font/woff2', null, null, null,
        ));

        try {
            $this->repository->insert(new AssetPreviewDerivative(
                null, $versionId, 'woff2-subset', PreviewDerivativeStatus::UNAVAILABLE,
                null, null, null, null, 'toolchain failed', null, null,
            ));
            self::fail('A second row for the same (version, kind) must violate the unique key.');
        } catch (\Throwable $duplicate) {
            // The unique constraint fired (SQLite UNIQUE constraint / MySQL Duplicate entry).
            self::assertMatchesRegularExpression(
                '/constraint|duplicate/i',
                (string) $duplicate->getMessage(),
                'Expected the unique-constraint violation, got: ' . $duplicate->getMessage(),
            );
        }

        self::assertCount(1, db()->table('asset_preview_derivatives')->where('asset_version_id', $versionId)->get()->getResultArray());
    }

    public function testTheQuerySelectsReadyVersionsWithoutADerivativeRow(): void
    {
        $covered   = $this->readyVersion();
        $uncovered = $this->readyVersion();
        $notReady  = $this->nonReadyVersion();

        $this->repository->insert(new AssetPreviewDerivative(
            null, $covered, 'woff2-subset', PreviewDerivativeStatus::GENERATED,
            'derived/0123456789abcdefghijkP.woff2', str_repeat('a', 64), 64, 'font/woff2', null, null, null,
        ));

        $ids = $this->repository->findVersionIdsNeedingPreview('woff2-subset', 10);

        self::assertContains($uncovered, $ids, 'A ready version without a derivative row is selected.');
        self::assertNotContains($covered, $ids, 'A version already covered is skipped.');
        self::assertNotContains($notReady, $ids, 'A non-ready version is never selected.');
    }

    /**
     * S3-M13-A: the candidate query restricts to FONT assets — a
     * source-bundle/readme/license-attachment master is never preview
     * material at the query layer.
     */
    public function testTheQuerySkipsNonFontAssetKinds(): void
    {
        $font    = $this->versionRow('ready');
        $bundle  = $this->versionRow('ready', 'source-bundle', 'zip');
        $readme  = $this->versionRow('ready', 'readme', 'txt');
        $license = $this->versionRow('ready', 'license-attachment', 'pdf');

        $ids = $this->repository->findVersionIdsNeedingPreview('woff2-subset', 10);

        self::assertContains($font, $ids, 'A font-file master is selected.');
        self::assertNotContains($bundle, $ids, 'A source-bundle is never preview material (query layer).');
        self::assertNotContains($readme, $ids, 'A readme is never preview material (query layer).');
        self::assertNotContains($license, $ids, 'A license attachment is never preview material (query layer).');
    }

    public function testTheUnavailabilityRecoveryUpdatePersists(): void
    {
        $versionId = $this->readyVersion();

        $unavailable = $this->repository->insert(new AssetPreviewDerivative(
            null, $versionId, 'woff2-subset', PreviewDerivativeStatus::UNAVAILABLE,
            null, null, null, null, 'toolchain failed', null, null,
        ));

        $recovered = $this->repository->update(new AssetPreviewDerivative(
            $unavailable->id, $versionId, 'woff2-subset', PreviewDerivativeStatus::GENERATED,
            'derived/0123456789abcdefghijkP.woff2', str_repeat('a', 64), 64, 'font/woff2', null, null, null,
        ));

        $found = $this->repository->findForVersion($versionId, 'woff2-subset');

        self::assertSame(PreviewDerivativeStatus::GENERATED, $found->status, 'The recovery update persisted.');
        self::assertSame($recovered->id, $found->id);
    }

    // ----------------------------------------------------------------
    // Builders
    // ----------------------------------------------------------------

    /** Stage a READY asset_version row through the FK chain; returns the version id. */
    private function readyVersion(): int
    {
        return $this->versionRow('ready');
    }

    private function nonReadyVersion(): int
    {
        return $this->versionRow('validated');
    }

    private function versionRow(string $status, string $kind = 'font-file', string $extension = 'woff2'): int
    {
        $db = db();

        $db->table('assets')->insert([
            'user_id'     => 7,
            'asset_class' => 'private-master',
            'kind'        => $kind,
            'created_at'  => '2026-12-27 10:00:00',
            'updated_at'  => '2026-12-27 10:00:00',
        ]);

        $assetId = (int) $db->insertID();

        $db->table('asset_versions')->insert([
            'asset_id'    => $assetId,
            'version_no'  => 1,
            'object_key'  => sprintf('private-master/m%021d.%s', $assetId % 10 ** 21, $extension),
            'status'      => $status,
            'content_type' => 'font/otf',
            'uploaded_by' => 7,
            'created_at'  => '2026-12-27 10:00:00',
            'updated_at'  => '2026-12-27 10:00:00',
        ]);

        return (int) $db->insertID();
    }
}
