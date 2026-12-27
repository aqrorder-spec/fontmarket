<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Asset;

use CodeIgniter\Test\DatabaseTestTrait;
use Modules\Asset\Application\Commands\CompleteUploadSession;
use Modules\Asset\Application\Commands\InitiateUploadSession;
use Modules\Asset\Application\Commands\ProcessUploadSession;
use Modules\Asset\Database\Migrations\CreateAssetTables;
use Modules\Asset\Domain\Exceptions\AssetRejected;
use Modules\Asset\Infrastructure\Adapters\Storage\LocalFilesystemAdapter;
use Modules\Asset\Infrastructure\Adapters\Validation\BasicAssetValidator;
use Modules\Asset\Infrastructure\DatabaseProvider;
use Tests\Support\Asset\FakeRejectingScanner;
use Tests\Support\Creator\FixedClock;
use Tests\Support\Creator\SpyAuditWriter;
use Tests\Support\Creator\SpyOutbox;
use Tests\Support\TestCase;

/**
 * Quarantine + rejection paths (STR-004/STR-006): invalid files end up
 * rejected (from the scanning stage via a rejecting scanner, and from the
 * validated stage via magic-byte mismatch) — they NEVER reach ready, they
 * never become publishable/attachable, and their bytes stay sealed in the
 * quarantine-staging root.
 *
 * @covers STR-004 STR-006
 */
final class QuarantineRejectPathTest extends TestCase
{
    use DatabaseTestTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = null;

    private const SFNT_BYTES = "\x00\x01\x00\x00\x00\x01\x00\x10\x00\x00\x00\x00head\x00\x00\x00\x00\x00\x00\x00\x1C\x00\x00\x004HeadTableDataForTheMinimalSfntFontFixturePayloadXXXX"; // S3-M05: a real minimal structure (header + directory + table) - the deep content gate parses it.

    private const PNG_BYTES = "\x89PNG\r\n\x1a\n\x00\x00\x00\x00IHDR";

    private ?CreateAssetTables $migration = null;

    private int $creatorUserId = 0;

    private LocalFilesystemAdapter $storage;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ensureStandIns();
        $this->creatorUserId = $this->insertCreatorUser();

        $this->storage = new LocalFilesystemAdapter(
            sys_get_temp_dir() . '/fontmarket-quarantine-' . bin2hex(random_bytes(3)),
        );

        $this->migration = new CreateAssetTables();

        // Guarded: the once-migration may already have created these tables.
        if (! \Tests\Support\Table::exists('assets')) {
            $this->migration->up();
        }
    }

    protected function tearDown(): void
    {
        // Rows only (Tests\Support\Table::truncateMaster()) — dropping the
        // tables here stranded every later lane (missing-table cascades).
        \Tests\Support\Table::truncateMaster();

        parent::tearDown();
    }

    public function testScannerRejectionMovesTheVersionToRejected(): void
    {
        $sessionId = $this->completeUpload(self::SFNT_BYTES);

        try {
            $this->processUpload($sessionId, new FakeRejectingScanner());
            self::fail('A rejecting scanner must terminate the pipeline with a typed rejection.');
        } catch (AssetRejected $exception) {
            self::assertStringContainsString('signature', $exception->getMessage());
        }

        $version = db()->table('asset_versions')->get()->getRowArray();

        self::assertSame('rejected', (string) $version['status'], 'scanning -> rejected (PRD fail path).');
        self::assertNotSame('ready', (string) $version['status'], 'A rejected version can never be ready (STR-006).');
        self::assertStringStartsWith('quarantine-staging/', (string) $version['object_key'], 'Rejected bytes stay sealed in quarantine.');

        $session = db()->table('asset_upload_sessions')->where('id', $sessionId)->get()->getRowArray();
        self::assertSame('rejected', (string) $session['status']);
        self::assertStringContainsString('signature', (string) $session['outcome_reason']);

        $scan = db()->table('asset_scan_results')->get()->getRowArray();
        self::assertSame('rejected', (string) $scan['verdict'], 'The rejection is recorded as inspection evidence.');
    }

    public function testContentRejectionAtTheValidatedStageNeverBecomesReady(): void
    {
        // PNG bytes declared as an OTF: transport passes (no declared size
        // mismatch), the noop scanner passes, but the magic-byte check at
        // the validated stage fails -> rejected.
        $sessionId = $this->completeUpload(self::PNG_BYTES);

        try {
            $this->processUpload($sessionId);
            self::fail('A magic-byte mismatch must terminate the pipeline with a typed rejection.');
        } catch (AssetRejected $exception) {
            self::assertStringContainsString('magic bytes', $exception->getMessage());
        }

        $version = db()->table('asset_versions')->get()->getRowArray();

        self::assertSame('rejected', (string) $version['status'], 'validated -> rejected (PRD fail path).');
        self::assertStringStartsWith('quarantine-staging/', (string) $version['object_key']);

        $scan = db()->table('asset_scan_results')->get()->getRowArray();
        self::assertSame('passed', (string) $scan['verdict'], 'The scanner itself passed — the content gate rejected.');

        $session = db()->table('asset_upload_sessions')->where('id', $sessionId)->get()->getRowArray();
        self::assertSame('rejected', (string) $session['status']);
    }

    public function testRejectedVersionsCannotBeAttachedToProducts(): void
    {
        $sessionId = $this->completeUpload(self::PNG_BYTES);

        try {
            $this->processUpload($sessionId);
        } catch (AssetRejected) {
            // expected
        }

        $versionId = (int) db()->table('asset_versions')->get()->getRowArray()['id'];

        $actor = $this->actorContext($this->creatorUserId, ['creator'], ['assets.upload']);

        $attach = new \Modules\Asset\Application\Commands\AttachProductAsset(
            DatabaseProvider::assetRepository(),
            DatabaseProvider::assetVersionRepository(),
            DatabaseProvider::productAssetRepository(),
            new SpyAuditWriter(),
        );

        try {
            $attach->handle($actor, 1, $versionId, 11, 'master');
            self::fail('A rejected version must not be attachable (STR-004: invalid files are never publishable).');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('ready', $exception->getMessage());
        }

        self::assertSame(0, db()->table('product_assets')->countAllResults());
    }

    public function testTerminalRejectedSessionCannotBeReprocessed(): void
    {
        $sessionId = $this->completeUpload(self::PNG_BYTES);

        try {
            $this->processUpload($sessionId);
        } catch (AssetRejected) {
            // expected
        }

        $this->expectException(\Modules\Asset\Domain\Exceptions\InvalidUploadState::class);

        $this->processUpload($sessionId);
    }

    // ----------------------------------------------------------------
    // Service seams
    // ----------------------------------------------------------------

    private function completeUpload(string $bytes): int
    {
        $actor = $this->actorContext($this->creatorUserId, ['creator'], ['assets.upload']);

        $session = (new InitiateUploadSession(
            DatabaseProvider::assetUploadSessionRepository(),
            new FixedClock(),
        ))->handle(
            $actor,
            finalClass: 'private-master',
            kind: 'font-file',
            extension: 'otf',
        );

        $tempPath = tempnam(sys_get_temp_dir(), 'fm-quarantine-');
        file_put_contents($tempPath, $bytes);

        $this->completeCommand()->handle($actor, (int) $session->id, $tempPath);

        return (int) $session->id;
    }

    private function processUpload(int $sessionId, ?\Modules\Asset\Domain\Contracts\AssetScannerInterface $scanner = null): void
    {
        $actor = $this->actorContext($this->creatorUserId, ['creator'], ['assets.upload']);

        $this->processCommand($scanner ?? new \Modules\Asset\Infrastructure\Adapters\Scanning\NoopAssetScanner())
            ->handle($actor, $sessionId);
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

    private function processCommand(\Modules\Asset\Domain\Contracts\AssetScannerInterface $scanner): ProcessUploadSession
    {
        return new ProcessUploadSession(
            DatabaseProvider::assetUploadSessionRepository(),
            DatabaseProvider::assetVersionRepository(),
            DatabaseProvider::assetRepository(),
            DatabaseProvider::assetScanResultRepository(),
            $scanner,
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
