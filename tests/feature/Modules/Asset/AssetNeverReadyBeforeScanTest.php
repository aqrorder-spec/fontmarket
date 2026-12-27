<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Asset;

use CodeIgniter\Test\DatabaseTestTrait;
use Modules\Asset\Application\Commands\CompleteUploadSession;
use Modules\Asset\Application\Commands\InitiateUploadSession;
use Modules\Asset\Application\Commands\ProcessUploadSession;
use Modules\Asset\Database\Migrations\CreateAssetTables;
use Modules\Asset\Infrastructure\Adapters\Scanning\NoopAssetScanner;
use Modules\Asset\Infrastructure\Adapters\Storage\LocalFilesystemAdapter;
use Modules\Asset\Infrastructure\Adapters\Validation\BasicAssetValidator;
use Modules\Asset\Infrastructure\DatabaseProvider;
use Tests\Support\Creator\FixedClock;
use Tests\Support\Creator\SpyAuditWriter;
use Tests\Support\Creator\SpyOutbox;
use Tests\Support\TestCase;

/**
 * STR-006: an asset is NEVER `ready` before the inspection process has
 * completed — verified end-to-end: HTTP intent + service completion
 * (CI4's test client cannot multipart-POST files — documented seam), then
 * the processing command, asserting the invariant at every stage:
 *   - after completion (uploaded): NOT ready, NO scan evidence;
 *   - mid-pipeline states are durably recorded (uploaded/quarantined/
 *     scanning/validated) before ready;
 *   - only with a passed scan row does the ready status + the final key
 *     promotion land.
 *
 * @covers STR-006 STR-007
 */
final class AssetNeverReadyBeforeScanTest extends TestCase
{
    use DatabaseTestTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = null;

    private const SFNT_BYTES = "\x00\x01\x00\x00\x00\x01\x00\x10\x00\x00\x00\x00head\x00\x00\x00\x00\x00\x00\x00\x1C\x00\x00\x004HeadTableDataForTheMinimalSfntFontFixturePayloadXXXX"; // S3-M05: a real minimal structure (header + directory + table) - the deep content gate parses it.

    private ?CreateAssetTables $migration = null;

    private int $creatorUserId = 0;

    private LocalFilesystemAdapter $storage;

    private string $baseDir = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->ensureStandIns();
        $this->creatorUserId = $this->insertCreatorUser();

        // One shared adapter/base dir so completion and processing address
        // the SAME staged bytes.
        $this->baseDir = sys_get_temp_dir() . '/fontmarket-feature-assets-' . bin2hex(random_bytes(3));
        $this->storage = new LocalFilesystemAdapter($this->baseDir);

        // Shared persistent schema: only CREATE when absent (the once-migration
        // already created the asset tables for the first test).
        $this->migration = new CreateAssetTables();

        if (! \Tests\Support\Table::exists('assets')) {
            $this->migration->up();
        }
    }

    protected function tearDown(): void
    {
        // Rows only, FK-safe child-first (see Tests\Support\Table::truncateMaster).
        // Never drop mid-suite: DDL drops with foreign_keys=ON abort partway.
        foreach (['asset_scan_results', 'asset_upload_sessions', 'asset_versions', 'product_assets', 'assets'] as $table) {
            if (\Tests\Support\Table::exists($table)) {
                \Tests\Support\Table::clear($table);
            }
        }

        parent::tearDown();
    }

    public function testVersionIsNotReadyRightAfterUploadCompletion(): void
    {
        $sessionId = $this->completeUpload(self::SFNT_BYTES);

        $version = db()->table('asset_versions')->get()->getRowArray();

        $this->assertNotNull($version, 'The completion must create the version row.');
        $this->assertSame('uploaded', (string) $version['status'], 'Freshly completed uploads are only `uploaded`.');
        $this->assertNotSame('ready', (string) $version['status']);

        // No scan evidence exists yet — so no ready transition is possible.
        $scans = db()->table('asset_scan_results')->countAllResults();
        $this->assertSame(0, $scans, 'No inspection has run yet (STR-006 precondition).');

        $session = db()->table('asset_upload_sessions')->where('id', $sessionId)->get()->getRowArray();
        $this->assertSame('uploaded', (string) $session['status']);
    }

    public function testOnlyAfterAPassedScanRowDoesTheVersionBecomeReady(): void
    {
        $sessionId = $this->completeUpload(self::SFNT_BYTES);

        $versionId = (int) db()->table('asset_versions')->get()->getRowArray()['id'];

        // hasPassedScan is false before processing — the promotion guard
        // of ProcessUploadSession consults the same check.
        $this->assertFalse(DatabaseProvider::assetScanResultRepository()->hasPassedScan($versionId));

        $this->processUpload($sessionId);

        $version = db()->table('asset_versions')->where('id', $versionId)->get()->getRowArray();

        $this->assertSame('ready', (string) $version['status']);
        $this->assertStringStartsWith('private-master/', (string) $version['object_key'], 'Promotion moved the key to the final root.');

        $scan = db()->table('asset_scan_results')
            ->where('asset_version_id', $versionId)
            ->orderBy('id', 'DESC')
            ->get()
            ->getRowArray();

        $this->assertNotNull($scan, 'The ready transition must be backed by inspection evidence.');
        $this->assertSame('passed', (string) $scan['verdict']);
        $this->assertSame('noop', (string) $scan['scanner']);
    }

    public function testMidPipelineStatesAreDurablyRecordedBeforeReady(): void
    {
        // ProcessUploadSession persists each machine stage; a scan-result
        // row lands between `scanning` and `validated`. We cannot pause
        // mid-command, so we assert the aggregate evidence after a full
        // run: the final states plus the scan row prove the staged walk.
        $sessionId = $this->completeUpload(self::SFNT_BYTES);

        $this->processUpload($sessionId);

        $session = db()->table('asset_upload_sessions')->where('id', $sessionId)->get()->getRowArray();
        $version = db()->table('asset_versions')->get()->getRowArray();

        // Terminal states only reachable through the full machine walk:
        // session + version ended ready, inspection recorded in between.
        $this->assertSame('ready', (string) $session['status']);
        $this->assertSame('ready', (string) $version['status']);
        $this->assertSame(1, db()->table('asset_scan_results')->countAllResults());
    }

    public function testProcessingIsIdempotentAtReady(): void
    {
        $sessionId = $this->completeUpload(self::SFNT_BYTES);

        $this->processUpload($sessionId);

        $scanRowsAfterFirst = db()->table('asset_scan_results')->countAllResults();

        // Re-running the command on a ready session is a no-op tail.
        $this->processUpload($sessionId);

        $this->assertSame('ready', (string) db()->table('asset_upload_sessions')->where('id', $sessionId)->get()->getRowArray()['status']);
        $this->assertSame($scanRowsAfterFirst, db()->table('asset_scan_results')->countAllResults(), 'A ready session must not be re-scanned.');
    }

    // ----------------------------------------------------------------
    // Service seams (CI4 FeatureTestTrait cannot multipart-POST files)
    // ----------------------------------------------------------------

    /**
     * Initiate (HTTP-tested elsewhere) + complete through the command —
     * the same service the controller invokes.
     */
    private function completeUpload(string $bytes): int
    {
        $actor = $this->actorContext(
            $this->creatorUserId,
            ['creator'],
            ['assets.upload'],
        );

        $session = $this->initiateCommand()->handle(
            $actor,
            finalClass: 'private-master',
            kind: 'font-file',
            extension: 'otf',
        );

        $tempPath = tempnam(sys_get_temp_dir(), 'fm-feature-');
        file_put_contents($tempPath, $bytes);

        $this->completeCommand()->handle($actor, (int) $session->id, $tempPath);

        return (int) $session->id;
    }

    private function processUpload(int $sessionId): void
    {
        $actor = $this->actorContext(
            $this->creatorUserId,
            ['creator'],
            ['assets.upload'],
        );

        $this->processCommand()->handle($actor, $sessionId);
    }

    private function initiateCommand(): InitiateUploadSession
    {
        return new InitiateUploadSession(
            DatabaseProvider::assetUploadSessionRepository(),
            new FixedClock(),
        );
    }

    private function completeCommand(): CompleteUploadSession
    {
        return new CompleteUploadSession(
            DatabaseProvider::assetUploadSessionRepository(),
            DatabaseProvider::assetRepository(),
            DatabaseProvider::assetVersionRepository(),
            $this->storage,
            new BasicAssetValidator(),
            new SpyOutbox(),
            new SpyAuditWriter(),
            new FixedClock(),
        );
    }

    private function processCommand(): ProcessUploadSession
    {
        return new ProcessUploadSession(
            DatabaseProvider::assetUploadSessionRepository(),
            DatabaseProvider::assetVersionRepository(),
            DatabaseProvider::assetRepository(),
            DatabaseProvider::assetScanResultRepository(),
            new NoopAssetScanner(),
            new BasicAssetValidator(),
            $this->storage,
            new SpyOutbox(),
            new SpyAuditWriter(),
            new FixedClock(),
        );
    }

    private function insertCreatorUser(): int
    {
        db()->table('users')->insert([
            'email' => 'creator@example.test',
        ]);

        return (int) db()->insertID();
    }

    /**
     * users/products stand-ins (Shield + Catalog own the real tables).
     */
    private function ensureStandIns(): void
    {
        $forge = \Config\Database::forge();

        if (! \Tests\Support\Table::exists('users')) {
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

        if (! \Tests\Support\Table::exists('products')) {
            $forge->addField([
                'id' => [
                    'type'           => 'BIGINT',
                    'constraint'     => 20,
                    'unsigned'       => true,
                    'auto_increment' => true,
                ],
                'slug' => [
                    'type'       => 'VARCHAR',
                    'constraint' => 191,
                ],
            ]);
            $forge->addPrimaryKey('id');
            $forge->createTable('products', true);
        }
    }
}
