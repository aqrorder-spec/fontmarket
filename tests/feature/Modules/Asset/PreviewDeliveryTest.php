<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Asset;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Modules\Asset\Domain\Entities\AssetPreviewDerivative;
use Modules\Asset\Domain\Enums\PreviewDerivativeStatus;
use Modules\Asset\Infrastructure\Models\AssetPreviewDerivativesModel;
use Modules\Asset\Infrastructure\Repositories\DatabaseAssetPreviewDerivativeRepository;
use Tests\Support\Creator\FixedClock;
use Tests\Support\Delivery\DeliveryTestDatabase;
use Tests\Support\Table;
use Tests\Support\TestCase;

/**
 * S3-M07 (work order §5; AST-S3-09 delivery half): the PUBLIC preview
 * route — an approved generated derivative answers with font/woff2 +
 * the immutable cache header + the exact bytes; the CORS allowlist
 * echoes allowed origins and stays silent otherwise; and the
 * allowlist is STRUCTURAL (the derivative ledger): an unknown id, an
 * unavailable/disabled row, and a MASTER-shaped id all resolve to a
 * fail-closed 404 — no master is reachable through the preview path.
 *
 * @covers S3-M07
 */
final class PreviewDeliveryTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    private DatabaseAssetPreviewDerivativeRepository $derivatives;

    private \Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterInterface $storage;

    /** Real minimal WOFF2 (the approved derivative's bytes). */
    private const WOFF2_BYTES =
        "wOF2\x00\x01\x00\x00\x00\x00\x00\x40\x00\x00\x00\x10\x00\x01\x00\x00"
        . "\x00\x00\x00\x50\x00\x01\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00"
        . "head\x00\x00\x00\x00\x00\x00\x00\x34\x00\x00\x00\x34";

    private const APPROVED_ID = 'aabbccddeeffgghhiijjkk';
    private const UNAVAILABLE_ID = 'mmnnooppqqrrssttuuvvwx';
    private const DISABLED_ID = 'yzzxaabbccddeeffgghhiij';
    private const MASTER_SHAPED_ID = '0123456789abcdefghijkk';

    protected function setUp(): void
    {
        parent::setUp();

        DeliveryTestDatabase::ensureUsersTable();
        DeliveryTestDatabase::user(7);

        if (! Table::exists('asset_versions')) {
            (new \Modules\Asset\Database\Migrations\CreateAssetTables())->up();
        }

        if (! Table::exists('asset_preview_derivatives')) {
            (new \Modules\Asset\Database\Migrations\CreateAssetPreviewDerivatives())->up();
        }

        $this->derivatives = new DatabaseAssetPreviewDerivativeRepository(
            new AssetPreviewDerivativesModel(),
            new FixedClock(),
        );

        // The shared service storage (the controller resolves the SAME
        // instance): the object goes through AssetServices so the route
        // can read it back; the file is cleaned in tearDown.
        $this->storage = \Modules\Asset\Config\Services::storageAdapter();

        $versionId = $this->readyVersion();

        // The approved derivative: row + object.
        $this->derivatives->insert(new AssetPreviewDerivative(
            null, $versionId, 'woff2-subset', PreviewDerivativeStatus::GENERATED,
            'derived/' . self::APPROVED_ID . '.woff2', hash('sha256', self::WOFF2_BYTES),
            strlen(self::WOFF2_BYTES), 'font/woff2', null, null, null,
        ));
        $this->storage->put('derived/' . self::APPROVED_ID . '.woff2', self::WOFF2_BYTES, 'font/woff2');

        // The unavailable + disabled rows: each on its OWN version (the
        // unique (version, kind) key) — rows that exist but are never
        // servable (object_key null, status not generated).
        $unavailableVersion = $this->readyVersion();
        $this->derivatives->insert(new AssetPreviewDerivative(
            null, $unavailableVersion, 'woff2-subset', PreviewDerivativeStatus::UNAVAILABLE,
            null, null, null, null, 'toolchain failed', null, null,
        ));

        $disabledVersion = $this->readyVersion();
        $this->derivatives->insert(new AssetPreviewDerivative(
            null, $disabledVersion, 'woff2-subset', PreviewDerivativeStatus::DISABLED,
            null, null, null, null, 'disabled by policy', null, null,
        ));

        $_ENV['ASSET.PREVIEW_CORS_ORIGINS'] = '';
    }

    protected function tearDown(): void
    {
        unset($_ENV['ASSET.PREVIEW_CORS_ORIGINS'], $_SERVER['ASSET.PREVIEW_CORS_ORIGINS']);

        // Rows FIRST (an unlink failure must never abort the table
        // cleanup — a leaked ready version row poisons later lanes'
        // first-row assertions on the shared SQLite lane).
        Table::clear('asset_preview_derivatives');
        Table::clear('asset_versions');
        Table::clear('assets');

        // The staged object is removed through the adapter's own delete
        // seam (WRITABLEPATH is NOT defined on the test bootstrap — the
        // adapter's base-dir fallback owns the real path).
        try {
            $this->storage->delete('derived/' . self::APPROVED_ID . '.woff2');
        } catch (\Throwable) {
            // best-effort cleanup only
        }

        parent::tearDown();
    }

    // ----------------------------------------------------------------
    // The approved lane
    // ----------------------------------------------------------------

    public function testAnApprovedDerivativeServesWithTheDeliveryPolicy(): void
    {
        $result = $this->get('preview/' . self::APPROVED_ID . '.woff2');

        $result->assertStatus(200);
        $result->assertHeader('Content-Type', 'font/woff2');
        $result->assertHeader('Cache-Control', 'public, max-age=31536000, immutable');
        // NOTE: TestResponse::getBody() forwards through DOMParser::getBody()
        // (= DOMDocument::saveHTML() — a NORMALIZED serialization). The RAW
        // wire bytes come through the response accessor only.
        self::assertSame(self::WOFF2_BYTES, (string) $result->response()->getBody());
        self::assertSame((string) strlen(self::WOFF2_BYTES), (string) $result->response()->header('Content-Length')->getValue());
    }

    public function testAnAllowedOriginEchoesTheCorsHeader(): void
    {
        $_ENV['ASSET.PREVIEW_CORS_ORIGINS'] = 'https://storefront.example';

        $result = $this->withHeaders(['Origin' => 'https://storefront.example'])
            ->get('preview/' . self::APPROVED_ID . '.woff2');

        $result->assertStatus(200);
        $result->assertHeader('Access-Control-Allow-Origin', 'https://storefront.example');
    }

    public function testADisallowedOriginGetsNoCorsHeader(): void
    {
        $_ENV['ASSET.PREVIEW_CORS_ORIGINS'] = 'https://storefront.example';

        $result = $this->withHeaders(['Origin' => 'https://evil.example'])
            ->get('preview/' . self::APPROVED_ID . '.woff2');

        $result->assertStatus(200);
        self::assertNull($result->header('Access-Control-Allow-Origin'), 'A disallowed origin gets NO ACAO header.');
    }

    // ----------------------------------------------------------------
    // S3-M14 — the Vary: Origin correctness (the CDN/cache half)
    // ----------------------------------------------------------------

    public function testACorsDecisionCarriesVaryOrigin(): void
    {
        $_ENV['ASSET.PREVIEW_CORS_ORIGINS'] = 'https://storefront.example';

        $result = $this->withHeaders(['Origin' => 'https://storefront.example'])
            ->get('preview/' . self::APPROVED_ID . '.woff2');

        $vary = $result->response()->header('Vary');

        self::assertNotNull($vary, 'The CORS-dependent answer carries the Vary directive.');
        self::assertStringContainsString('Origin', (string) $vary->getValue(), 'A shared cache must key on the request Origin — Vary: Origin.');
    }

    public function testADeniedOriginStillCarriesVaryOrigin(): void
    {
        // The CORS decision depends on the request Origin whether the
        // current origin is allowed OR NOT — the answer varies by Origin
        // either way, so the directive rides the denied lane too.
        $_ENV['ASSET.PREVIEW_CORS_ORIGINS'] = 'https://storefront.example';

        $result = $this->withHeaders(['Origin' => 'https://evil.example'])
            ->get('preview/' . self::APPROVED_ID . '.woff2');

        self::assertNull($result->header('Access-Control-Allow-Origin'));
        $vary = $result->response()->header('Vary');
        self::assertNotNull($vary);
        self::assertStringContainsString('Origin', (string) $vary->getValue(), 'The denied lane varies by Origin as well.');
    }

    public function testTheCacheDoesNotReuseOriginAsAnswerForOriginB(): void
    {
        $_ENV['ASSET.PREVIEW_CORS_ORIGINS'] = 'https://storefront.example,https://partner.example';

        $uri   = 'preview/' . self::APPROVED_ID . '.woff2';
        $cache = new VaryAwareSharedCacheDouble();

        $originA = $cache->fetch($uri, 'https://storefront.example', fn () => $this->withHeaders(['Origin' => 'https://storefront.example'])->get($uri));
        $originB = $cache->fetch($uri, 'https://partner.example', fn () => $this->withHeaders(['Origin' => 'https://partner.example'])->get($uri));

        self::assertSame('https://storefront.example', $originA['acao'], 'Origin A (allowed) echoes its own origin.');
        self::assertSame('https://partner.example', $originB['acao'], 'Origin B receives ITS OWN answer — never A\'s cached response (the cache-mixing the Vary directive prevents).');
        self::assertStringContainsString('Origin', (string) $originB['vary'], 'The stored entry carries the Vary directive the cache keyed on.');
    }

    public function testTheFailClosedRefusalsCarryNoCorsOrImmutableCachePolicy(): void
    {
        $result = $this->withHeaders(['Origin' => 'https://storefront.example'])
            ->get('preview/' . self::MASTER_SHAPED_ID . '.woff2');

        $result->assertStatus(404);
        self::assertNull($result->header('Access-Control-Allow-Origin'), 'A refusal carries no CORS decision.');

        // The framework's default Cache-Control carries an ARRAY value
        // (['no-store', 'max-age=0', 'no-cache'] etc.) — render both
        // shapes and assert the immutable preview policy never rides a
        // fail-closed refusal.
        $cacheControl = $result->response()->header('Cache-Control');
        $rendered     = '';

        if ($cacheControl !== null) {
            $value   = $cacheControl->getValue();
            $rendered = is_array($value) ? implode(', ', $value) : (string) $value;
        }

        self::assertStringNotContainsString('immutable', $rendered, 'A fail-closed refusal is never cached as the immutable public derivative.');
    }

    // ----------------------------------------------------------------
    // The structural allowlist (fail-closed 404s)
    // ----------------------------------------------------------------

    public function testAnUnknownIdIsANotFound(): void
    {
        $result = $this->get('preview/qqwwzzxyyxxxxxxxxxxxxx.woff2');

        $result->assertStatus(404);
    }

    public function testAnUnavailableRowIsNeverServed(): void
    {
        $result = $this->get('preview/' . self::UNAVAILABLE_ID . '.woff2');

        $result->assertStatus(404);
    }

    public function testADisabledRowIsNeverServed(): void
    {
        $result = $this->get('preview/' . self::DISABLED_ID . '.woff2');

        $result->assertStatus(404);
    }

    public function testAMasterShapedIdIsStructurallyUnresolvable(): void
    {
        // The MASTER key's own opaque id in the preview URL shape: there
        // is no derivative row for it — and there NEVER can be (the
        // derivative object_key root is derived/, the master's is
        // private-master/). The 404 is structural, not accidental.
        $result = $this->get('preview/' . self::MASTER_SHAPED_ID . '.woff2');

        $result->assertStatus(404);
    }

    // ----------------------------------------------------------------
    // Builders
    // ----------------------------------------------------------------

    private function readyVersion(): int
    {
        $db = db();

        $db->table('assets')->insert([
            'user_id'     => 7,
            'asset_class' => 'private-master',
            'kind'        => 'font-file',
            'created_at'  => '2026-12-27 11:00:00',
            'updated_at'  => '2026-12-27 11:00:00',
        ]);

        $assetId = (int) $db->insertID();

        $db->table('asset_versions')->insert([
            'asset_id'    => $assetId,
            'version_no'  => 1,
            'object_key'  => sprintf('private-master/p%021d.woff2', $assetId % 10 ** 21),
            'status'      => 'ready',
            'content_type' => 'font/otf',
            'uploaded_by' => 7,
            'created_at'  => '2026-12-27 11:00:00',
            'updated_at'  => '2026-12-27 11:00:00',
        ]);

        return (int) $db->insertID();
    }

    private function removeDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }

        @rmdir($dir);
    }
}

/**
 * S3-M14: the Vary-aware shared-cache double — standard cache semantics:
 * a stored entry is reusable for a new request only when its Vary
 * participants (Origin) match the incoming request; an entry whose
 * response carried NO Vary reuses on URI alone (the exact cache-mixing
 * shape the Vary directive must prevent).
 */
final class VaryAwareSharedCacheDouble
{
    /** @var list<array{uri: string, origin: ?string, vary: ?string, acao: ?string, status: int, body: string}> */
    public array $entries = [];

    /**
     * @param callable(): \CodeIgniter\Test\TestResponse $miss forwards to the origin server (the feature harness)
     *
     * @return array{uri: string, origin: ?string, vary: ?string, acao: ?string, status: int, body: string}
     */
    public function fetch(string $uri, ?string $origin, callable $miss): array
    {
        foreach ($this->entries as $entry) {
            if ($entry['uri'] !== $uri) {
                continue;
            }

            $varyValues = $entry['vary'] === null
                ? []
                : array_map('trim', explode(',', (string) $entry['vary']));

            if (in_array('Origin', $varyValues, true)) {
                if ($entry['origin'] === $origin) {
                    return $entry; // a Vary-aware hit: same URI AND same Origin
                }

                continue;
            }

            return $entry; // URI-only reuse: the cache-mixing shape (no Vary on the stored response)
        }

        $response = $miss()->response();

        $headers = [];

        foreach ($response->headers() as $name => $header) {
            $headers[strtolower((string) $name)] = $header->getValue();
        }

        $entry = [
            'uri'    => $uri,
            'origin' => $origin,
            'vary'   => $headers['vary'] ?? null,
            'acao'   => $headers['access-control-allow-origin'] ?? null,
            'status' => $response->getStatusCode(),
            'body'   => (string) $response->getBody(),
        ];

        $this->entries[] = $entry;

        return $entry;
    }
}
