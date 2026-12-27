<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Delivery;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Modules\Analytics\Database\Migrations\CreateAnalyticsTables;
use Modules\Asset\Config\Services as AssetServices;
use Modules\Asset\Infrastructure\Adapters\Storage\CopyObjectOptions;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterInterface;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageSizeCapExceededException;
use Modules\Delivery\Config\DeliveryRules;
use Tests\Support\Delivery\DeliveryTestDatabase;
use Tests\Support\TestCase;

/**
 * AST-DC-06 (Asset–S3 Distributed Consistency audit, batch C): the proxied
 * stream's byte-cap guard fires BEFORE the object is read — the old path
 * loaded the WHOLE object into RAM (storage->get) and only then compared
 * strlen() against PROXIED_MAX_BYTES, so an oversized object OOM'd the
 * worker before the guard could refuse.
 *
 * The proof binds a spy storage adapter whose sizeBytes() answers OVER
 * the cap while get() records any read attempt: the stream route must
 * answer the guard error with ZERO object reads.
 *
 * @covers STR-008 STR-009
 */
final class ProxiedStreamSizeGuardTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    private const BUYER_A = 7;
    private const ENTITLEMENT = 4242;

    protected function setUp(): void
    {
        parent::setUp();

        DeliveryTestDatabase::stageAll([self::BUYER_A]);

        $assetVersionId = DeliveryTestDatabase::assetVersion(self::BUYER_A);

        // The grant stays redeemable well past the real clock.
        DeliveryTestDatabase::grant(self::ENTITLEMENT, self::BUYER_A, $assetVersionId, [
            'expires_at' => '2030-12-18 10:00:00',
        ]);

        if (! \Tests\Support\Table::exists('analytics_events')) {
            (new CreateAnalyticsTables())->up();
        }
    }

    protected function tearDown(): void
    {
        DeliveryTestDatabase::regressAll();
        \Tests\Support\Table::clear('analytics_events');

        // Restore the module's default bindings + clear shared instances.
        AssetServices::register();
        AssetServices::reset();
        StreamGuardSpyStorage::reset();

        parent::tearDown();
    }

    public function testTheByteCapGuardRefusesBeforeTheObjectIsEverRead(): void
    {
        // Bind the spy adapter through the module seam (the same surface
        // DownloadsController resolves via AssetServicesProvider).
        $this->bindSpyStorage();

        $buyer = model(\CodeIgniter\Shield\Models\UserModel::class)->findById(self::BUYER_A);
        $buyer?->addGroup('buyer');
        $this->loginShieldUser($buyer);

        $result = $this->get('account/downloads/' . self::ENTITLEMENT . '/latest');

        $result->assertStatus(403);
        $result->assertSee('exceeds the proxied delivery size guard', 'body');

        // THE proof: the size probe ran, the object bytes were NEVER read.
        self::assertSame(1, StreamGuardSpyStorage::$sizeProbes, 'The guard probed the object size exactly once.');
        self::assertSame(0, StreamGuardSpyStorage::$reads, 'The oversized object was NEVER loaded into memory (AST-DC-06).');
    }

    public function testAnInBoundsObjectStillStreams(): void
    {
        StreamGuardSpyStorage::$probeSize = 1024;
        $this->bindSpyStorage();

        $buyer = model(\CodeIgniter\Shield\Models\UserModel::class)->findById(self::BUYER_A);
        $buyer?->addGroup('buyer');
        $this->loginShieldUser($buyer);

        $result = $this->get('account/downloads/' . self::ENTITLEMENT . '/latest');

        $result->assertStatus(200);
        $result->assertHeader('Content-Type', 'font/otf');

        self::assertSame(1, StreamGuardSpyStorage::$sizeProbes);
        self::assertSame(1, StreamGuardSpyStorage::$streamReads, 'An in-bounds object streams through the capped streaming seam (S3-M03).');
        self::assertSame(0, StreamGuardSpyStorage::$reads, 'The buffered whole-body get() lane is never used anymore (AST-S3-05).');
    }

    public function testAnIndeterminateSizeStillCannotOverflowTheWorker(): void
    {
        // sizeBytes() answers NULL (indeterminate) while the object is
        // OVER the cap: the pre-read guard cannot refuse, so the in-flight
        // cap must abort the transfer — the worker NEVER holds more than
        // PROXIED_MAX_BYTES (the old post-read strlen defense fired only
        // AFTER an unbounded read). The scripted size stays decoupled from
        // the materialized bytes so the lane never allocates a 50MB string.
        StreamGuardSpyStorage::$probeSize = null;
        StreamGuardSpyStorage::$objectSize = DeliveryRules::PROXIED_MAX_BYTES + 1;
        $this->bindSpyStorage();

        $buyer = model(\CodeIgniter\Shield\Models\UserModel::class)->findById(self::BUYER_A);
        $buyer?->addGroup('buyer');
        $this->loginShieldUser($buyer);

        $result = $this->get('account/downloads/' . self::ENTITLEMENT . '/latest');

        $result->assertStatus(403);
        $result->assertSee('exceeds the proxied delivery size guard', 'body');

        self::assertSame(1, StreamGuardSpyStorage::$sizeProbes);
        self::assertSame(1, StreamGuardSpyStorage::$streamReads, 'The streaming seam was attempted and aborted at the cap.');
        self::assertSame(0, StreamGuardSpyStorage::$reads, 'The oversized object was NEVER buffered as a whole-body string (AST-S3-05).');
    }

    // ------------------------------------------------------------------
    // Helpers
    // ----------------------------------------------------------------

    private function bindSpyStorage(): void
    {
        // Seed the module's SHARED instance cache: the framework boot's
        // pre_system registrar (app/Config/Events.php -> registerModules)
        // rewrites the BINDINGS on every feature request, but the shared
        // instance cache survives — so storageAdapter() resolves the spy.
        $instances = new \ReflectionProperty(AssetServices::class, 'instances');
        $current   = $instances->getValue();

        $instances->setValue(null, array_merge(is_array($current) ? $current : [], [
            'storageAdapter' => new StreamGuardSpyStorage(),
        ]));
    }
}

/**
 * Spy storage adapter for the guard lanes: sizeBytes() answers the
 * scripted probe size (null = indeterminate); readToStream counts the
 * streaming reads and enforces the in-flight cap on the scripted
 * object bytes; get() counts any WHOLE-BODY read attempt (must stay 0
 * everywhere on the delivery path).
 */
final class StreamGuardSpyStorage implements StorageAdapterInterface
{
    /** @var int|null scripted sizeBytes() answer (null = indeterminate) */
    public static ?int $probeSize = 52428801;

    /** @var int sizeBytes() invocation count */
    public static int $sizeProbes = 0;

    /** @var int get() invocation count — must stay 0 on every lane */
    public static int $reads = 0;

    /** @var int readToStream() invocation count */
    public static int $streamReads = 0;

    /** @var int the scripted object size (decoupled from the bytes) */
    public static int $objectSize = 9;

    /** @var string the scripted object bytes */
    public static string $objectBytes = 'SPY-BYTES';

    public static function reset(): void
    {
        self::$probeSize = 52428801;
        self::$sizeProbes = 0;
        self::$reads = 0;
        self::$streamReads = 0;
        self::$objectSize = 9;
        self::$objectBytes = 'SPY-BYTES';
    }

    public function bucketName(): string
    {
        return 'stream-guard-spy';
    }

    public function put(string $objectKey, string $bytes, string $contentType): void
    {
    }

    public function get(string $objectKey): ?string
    {
        self::$reads++;

        return 'SPY-BYTES';
    }

    public function exists(string $objectKey): bool
    {
        return true;
    }

    public function delete(string $objectKey): void
    {
    }

    public function copy(string $sourceKey, string $targetKey, ?CopyObjectOptions $options = null): void
    {
    }

    public function localReadablePath(string $objectKey): string
    {
        return '/dev/null';
    }

    public function releaseLocalPath(string $path): void
    {
    }

    public function sizeBytes(string $objectKey): ?int
    {
        self::$sizeProbes++;

        return self::$probeSize;
    }

    public function readToStream(string $objectKey, $destination, ?int $maxBytes = null): void
    {
        self::$streamReads++;

        if ($maxBytes !== null && self::$objectSize > $maxBytes) {
            throw StorageSizeCapExceededException::sizeCapExceeded($objectKey, $maxBytes);
        }

        fwrite($destination, self::$objectBytes);
    }

    public function presign(string $objectKey, string $method, int $ttlSeconds): ?string
    {
        return null;
    }
}
