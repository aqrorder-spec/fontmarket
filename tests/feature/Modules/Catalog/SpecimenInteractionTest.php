<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Catalog;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Modules\Analytics\Database\Migrations\CreateAnalyticsTables;
use Tests\Support\TestCase;

/**
 * HTTP behavior of the §6.12 specimen interaction beacon (CAT-005
 * engagement side; feature lane): POST /catalog/specimens/interaction
 * records one catalog.specimen_interacted analytics row per whitelisted
 * control kind; malformed payloads are rejected with 400 and no row;
 * the global CSRF filter rejects token-less posts.
 *
 * @covers CAT-005 ANA-002
 */
final class SpecimenInteractionTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    /**
     * @var bool
     */
    protected $migrate = true;

    /**
     * @var bool
     */
    protected $migrateOnce = true;

    /**
     * @var bool
     */
    protected $refresh = false;

    /**
     * @var string|null
     */
    protected $namespace = null;

    private ?CreateAnalyticsTables $migration = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->migration = new CreateAnalyticsTables();

        if (! \Tests\Support\Table::exists('analytics_events')) {
            $this->migration->up();
        }
    }

    protected function tearDown(): void
    {
        \Tests\Support\Table::clear('analytics_events');

        parent::tearDown();
    }

    public function testValidBeaconRecordsAnalyticsRowForGuest(): void
    {
        $response = $this->withHeaders($this->csrfHeader())
            ->post('catalog/specimens/interaction', [
                'product_id' => '42',
                'kind'       => 'text',
            ]);

        $response->assertStatus(204);

        $row = db()->table('analytics_events')
            ->where('event_name', 'catalog.specimen_interacted')
            ->get()
            ->getRowArray();

        self::assertNotNull($row, 'The beacon must leave exactly one analytics row');
        self::assertNull($row['actor_id'], 'Guests record a null actor id');

        $payload = json_decode((string) $row['payload'], true);

        self::assertSame(42, $payload['product_id']);
        self::assertSame('text', $payload['kind']);
    }

    public function testEveryControlKindIsWhitelistedAndRecorded(): void
    {
        foreach (['text', 'size', 'line_height', 'align'] as $kind) {
            db()->table('analytics_events')->truncate();

            $response = $this->withHeaders($this->csrfHeader())
                ->post('catalog/specimens/interaction', [
                    'product_id' => '7',
                    'kind'       => $kind,
                ]);

            $response->assertStatus(204);

            $count = db()->table('analytics_events')
                ->where('event_name', 'catalog.specimen_interacted')
                ->countAllResults();

            self::assertSame(1, $count, 'One row per beacon: ' . $kind);
        }
    }

    public function testInvalidKindIsRejectedWithoutARow(): void
    {
        $response = $this->withHeaders($this->csrfHeader())
            ->post('catalog/specimens/interaction', [
                'product_id' => '42',
                'kind'       => 'keystroke_telemetry',
            ]);

        $response->assertStatus(400);

        $count = db()->table('analytics_events')
            ->where('event_name', 'catalog.specimen_interacted')
            ->countAllResults();

        self::assertSame(0, $count, 'Rejected beacons must not record');
    }

    public function testNonNumericProductIdIsRejectedWithoutARow(): void
    {
        $response = $this->withHeaders($this->csrfHeader())
            ->post('catalog/specimens/interaction', [
                'product_id' => 'not-a-number',
                'kind'       => 'text',
            ]);

        $response->assertStatus(400);

        $count = db()->table('analytics_events')
            ->where('event_name', 'catalog.specimen_interacted')
            ->countAllResults();

        self::assertSame(0, $count);
    }

    public function testTokenlessPostIsRejectedByTheCsrfFilter(): void
    {
        try {
            $this->post('catalog/specimens/interaction', [
                'product_id' => '42',
                'kind'       => 'text',
            ]);
            $this->fail('The global CSRF filter must reject tokenless posts.');
        } catch (\CodeIgniter\Security\Exceptions\SecurityException) {
            // expected — the CSRF filter aborts the request before the controller.
        }

        $count = db()->table('analytics_events')
            ->where('event_name', 'catalog.specimen_interacted')
            ->countAllResults();

        self::assertSame(0, $count, 'A CSRF-rejected request never reaches the recorder');
    }

    /**
     * @return array<string, string>
     */
    private function csrfHeader(): array
    {
        return ['X-CSRF-TOKEN' => csrf_hash()];
    }
}
