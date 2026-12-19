<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Asset;

use Common\Pagination\PageRequest;
use Modules\Asset\Application\Queries\AssetQuery;
use Modules\Asset\Infrastructure\DatabaseProvider;
use Tests\Support\Asset\CountingAssetVersionRepository;
use Tests\Support\TestCase;

/**
 * ERN-1 regression gate: the creator-area asset listing must read the
 * page's version facts through BATCHED statements, never per-row.
 *
 * Instrumentation: the real SQL version repository is wrapped in
 * CountingAssetVersionRepository; every batched method of the real
 * repository issues exactly one statement, so method-call count is the
 * SQL statement count on that seam. The listing is exercised at the
 * audit's required page sizes 1 / 10 / 50 / max (100) over a seeded set
 * of 55 owned assets — under the pre-fix code this fanned out into
 * 2N per-row reads; the bound must stay CONSTANT now.
 *
 * @covers STR-006 (creator asset progress surface reads)
 */
final class AssetQueryBatchReadsTest extends TestCase
{
    private const OWNER        = 7;
    private const OTHER_OWNER  = 8;
    private const TOTAL_ASSETS = 55;

    /** Owner-7 rows: TOTAL_ASSETS - 2 (the last two seeded rows belong to the other owner). */
    private const OWNER_ASSETS = 53;

    private CountingAssetVersionRepository $versions;

    private AssetQuery $query;

    /** @var array<int, array{latest: string, count: int}> asset id => expected latest status + version count */
    private array $expected = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedOwnerAssets();

        $this->versions = new CountingAssetVersionRepository(
            DatabaseProvider::assetVersionRepository(),
        );

        $this->query = new AssetQuery(
            DatabaseProvider::assetRepository(),
            $this->versions,
            DatabaseProvider::assetUploadSessionRepository(),
        );
    }

    protected function tearDown(): void
    {
        \Tests\Support\Table::truncateMaster();

        parent::tearDown();
    }

    /**
     * @dataProvider pageSizes
     */
    public function testListByOwnerVersionReadsAreBounded(int $pageSize): void
    {
        $this->versions->reset();

        $result = $this->query->listByOwner(
            self::OWNER,
            PageRequest::of(1, $pageSize, 'created'),
        );

        // The bound: exactly one latest-read and one count-read for the
        // whole page, and ZERO per-row reads — at every page size.
        self::assertSame(
            1,
            $this->versions->callsOf('findLatestByAssetIds'),
            sprintf('pageSize %d: one batched latest-read expected.', $pageSize),
        );
        self::assertSame(
            1,
            $this->versions->callsOf('countByAssetIds'),
            sprintf('pageSize %d: one batched count-read expected.', $pageSize),
        );
        self::assertSame(
            0,
            $this->versions->callsOf('findLatestByAssetId'),
            sprintf('pageSize %d: per-row findLatestByAssetId fan-out must not happen.', $pageSize),
        );
        self::assertSame(
            0,
            $this->versions->callsOf('listByAssetId'),
            sprintf('pageSize %d: per-row listByAssetId counting must not happen.', $pageSize),
        );

        // Row-level correctness is unaffected by the batching.
        self::assertCount(
            min($pageSize, self::OWNER_ASSETS),
            $result->items,
            sprintf('pageSize %d: page row count mismatch.', $pageSize),
        );
        self::assertSame(self::OWNER_ASSETS, $result->total);

        foreach ($result->items as $summary) {
            $expect = $this->expected[(int) $summary->id] ?? null;

            self::assertNotNull($expect, 'Row for a seeded asset expected.');
            self::assertSame($expect['latest'], $summary->latestStatus);
            self::assertSame($expect['count'], $summary->versionCount);
        }
    }

    public function testRecentVersionsByOwnerUsesOneBatchedLatestRead(): void
    {
        $this->versions->reset();

        $rows = $this->query->recentVersionsByOwner(self::OWNER, 10);

        self::assertSame(1, $this->versions->callsOf('findLatestByAssetIds'), 'One batched latest-read expected.');
        self::assertSame(0, $this->versions->callsOf('findLatestByAssetId'), 'Per-row latest reads must not happen.');
        self::assertSame(0, $this->versions->callsOf('listByAssetId'));

        // 10 rows, each carrying the LATEST version facts of its asset.
        self::assertCount(10, $rows);

        foreach ($rows as $row) {
            self::assertArrayHasKey('asset_class', $row);
            self::assertArrayHasKey('kind', $row);

            $expect = $this->expected[(int) $row['asset_id']] ?? null;
            self::assertNotNull($expect);
            self::assertSame($expect['latest'], $row['status'], 'The latest version row must surface.');
        }
    }

    public function testEmptyPageIssuesNoVersionReadsAtAll(): void
    {
        $this->versions->reset();

        $result = $this->query->listByOwner(
            999, // no rows
            PageRequest::of(1, 10, 'created'),
        );

        self::assertSame(0, $this->versions->callsOf('findLatestByAssetIds'));
        self::assertSame(0, $this->versions->callsOf('countByAssetIds'));
        self::assertSame([], $result->items);
        self::assertSame(0, $result->total);
    }

    /**
     * @return list<list<int>>
     */
    public static function pageSizes(): array
    {
        return [
            'pageSize 1' => [1],
            'pageSize 10' => [10],
            'pageSize 50' => [50],
            'pageSize max (100)' => [PageRequest::MAX_PER_PAGE],
        ];
    }

    /**
     * Seeds 55 assets for the owner: 54 with 2-3 versions each plus ONE
     * versionless asset (the "initiated / zero-count" edge), and 2 assets
     * for a second owner that must never surface in the owner's pages.
     */
    private function seedOwnerAssets(): void
    {
        $this->insertUser(self::OWNER);
        $this->insertUser(self::OTHER_OWNER);

        $assetRows = [];
        $versionRows = [];
        $expected = [];

        $keyHex = bin2hex(random_bytes(4));

        for ($i = 1; $i <= self::TOTAL_ASSETS; $i++) {
            $owner = $i <= self::TOTAL_ASSETS - 2 ? self::OWNER : self::OTHER_OWNER;

            $assetRows[] = [
                'user_id'     => $owner,
                'asset_class' => 'private-master',
                'kind'        => 'font-file',
                'created_at'  => '2026-12-18 03:00:00',
                'updated_at'  => '2026-12-18 03:00:00',
            ];
        }

        db()->table('assets')->insertBatch($assetRows);

        // insertBatch's insertID() is the LAST row's id — read the ids back
        // in insertion order instead of guessing a contiguous range.
        $assetIds = array_map(
            static fn (array $row): int => (int) $row['id'],
            db()->table('assets')->select('id')->orderBy('id', 'ASC')->get()->getResultArray(),
        );

        for ($i = 0; $i < self::TOTAL_ASSETS; $i++) {
            $assetId = $assetIds[$i];
            $owner   = $i <= self::TOTAL_ASSETS - 3 ? self::OWNER : self::OTHER_OWNER;

            if ($owner === self::OTHER_OWNER || $i === 0) {
                // Owner-8 assets get one version each; the owner's FIRST
                // asset (id $firstAssetId) stays versionless on purpose.
                if ($owner === self::OTHER_OWNER) {
                    $versionRows[] = $this->versionRow($assetId, 1, 'uploaded', $keyHex);
                    $expected[$assetId] = ['latest' => 'uploaded', 'count' => 1];
                } else {
                    $expected[$assetId] = ['latest' => 'initiated', 'count' => 0];
                }

                continue;
            }

            // Two versions, latest `ready`; every 5th asset gets a third
            // `validated` version instead (latest-status variety).
            $versionRows[] = $this->versionRow($assetId, 1, 'uploaded', $keyHex);

            if ($i % 5 === 0) {
                $versionRows[] = $this->versionRow($assetId, 2, 'scanning', $keyHex);
                $versionRows[] = $this->versionRow($assetId, 3, 'validated', $keyHex);
                $expected[$assetId] = ['latest' => 'validated', 'count' => 3];
            } else {
                $versionRows[] = $this->versionRow($assetId, 2, 'ready', $keyHex);
                $expected[$assetId] = ['latest' => 'ready', 'count' => 2];
            }
        }

        db()->table('asset_versions')->insertBatch($versionRows);

        $this->expected = $expected;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function versionRow(int $assetId, int $versionNo, string $status, string $keyHex): array
    {
        return [
            'asset_id'       => $assetId,
            'version_no'     => $versionNo,
            // OpaqueId shape: 22 alnum chars under the final root (STR-002).
            'object_key'     => sprintf(
                'private-master/%s.otf',
                substr(md5($keyHex . '-' . $assetId . '-' . $versionNo), 0, 22),
            ),
            'status'         => $status,
            'storage_bucket' => 'local',
            'uploaded_by'    => self::OWNER,
            'created_at'     => '2026-12-18 03:00:00',
            'updated_at'     => '2026-12-18 03:00:00',
        ];
    }

    private function insertUser(int $id): void
    {
        // Idempotent (same guard as AssetTablesMigrationTest).
        $existing = db()->table('users')->select('id')->where('id', $id)->limit(1)->get()->getRowArray();

        if ($existing !== null) {
            return;
        }

        db()->table('users')->insert([
            'id'    => $id,
            'email' => sprintf('ern1-user-%d@example.test', $id),
        ]);
    }
}
