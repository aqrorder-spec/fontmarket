<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Analytics;

use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Test\DatabaseTestTrait;
use DateTimeImmutable;
use Modules\Analytics\Database\Migrations\AddAnalyticsEventId;
use Modules\Analytics\Database\Migrations\CreateAnalyticsTables;
use Modules\Analytics\Domain\Contracts\AnalyticsEventRepositoryInterface;
use Modules\Analytics\Domain\Entities\AnalyticsEvent;
use Modules\Analytics\Infrastructure\DatabaseProvider;
use Tests\Support\Table;
use Tests\Support\TestCase;

/**
 * PM4-REM-01 (PM-AUD-04 finding PM4-ANA-01, 2026-12-28): the idempotency
 * anchor on the real SQLite schema — analytics_events.event_id, UNIQUE,
 * nullable. The migration runs explicitly (module migration discovery is an
 * aggregator concern; the once-migration may already have applied it — the
 * re-run must be idempotent).
 *
 *   the anchor is a REAL unique index (a raw duplicate insert dies);
 *   the repository classifies a redelivered event id as a NO-OP — the
 *     existing row's id comes back, nothing throws, one fact remains;
 *   the direct-recorded names carry no id and never collide (multiple
 *     NULLs are distinct rows on both engines).
 *
 * @covers PM4-ANA-01
 */
final class AnalyticsEventIdAnchorTest extends TestCase
{
    use DatabaseTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    private AnalyticsEventRepositoryInterface $repository;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Table::exists('analytics_events')) {
            (new CreateAnalyticsTables())->up();
        }

        (new AddAnalyticsEventId())->up();

        $this->repository = DatabaseProvider::analyticsEventRepository();
    }

    protected function tearDown(): void
    {
        Table::clear('analytics_events');

        parent::tearDown();
    }

    public function testTheAnchorIsARealUniqueIndexOnEventId(): void
    {
        db()->resetDataCache();
        self::assertTrue(db()->fieldExists('event_id', 'analytics_events'), 'analytics_events.event_id exists after the migration.');

        $row = $this->row('OE-anchor-raw', 'OE-anchor-raw');

        db()->table('analytics_events')->insert($row);

        $this->expectException(DatabaseException::class);

        db()->table('analytics_events')->insert($row);
    }

    public function testARedeliveredEventIdIsANoOpThatAnswersTheExistingFact(): void
    {
        $first  = $this->repository->insert($this->event('OE-anchor-replay', 'OE-anchor-replay'));
        $second = $this->repository->insert($this->event('OE-anchor-replay', 'OE-anchor-replay'));

        self::assertSame($first, $second, 'The redelivery answers the EXISTING row id — never a phantom insert.');
        self::assertSame(1, db()->table('analytics_events')->where('event_id', 'OE-anchor-replay')->countAllResults(), 'One event id, one fact.');

        $stored = AnalyticsEvent::fromRow(db()->table('analytics_events')->where('id', $first)->get()->getRowArray());

        self::assertSame('OE-anchor-replay', $stored->eventId);
    }

    public function testTheDirectRecordedNamesCarryNoIdAndNeverCollide(): void
    {
        $first  = $this->repository->insert($this->event(null, 'catalog.product_viewed'));
        $second = $this->repository->insert($this->event(null, 'catalog.product_viewed'));

        self::assertNotSame($first, $second, 'Two id-less facts are two rows (multiple NULLs are distinct).');
        self::assertSame(2, db()->table('analytics_events')->where('event_name', 'catalog.product_viewed')->countAllResults());
    }

    private function event(?string $eventId, string $name): AnalyticsEvent
    {
        $at = new DateTimeImmutable('2026-12-28 12:00:00');

        return new AnalyticsEvent(null, $name, 'Probe', $at, 42, 'req_probe', ['buyer_id' => 42], $at, $eventId);
    }

    /** @return array<string, mixed> */
    private function row(string $eventId, string $name): array
    {
        return [
            'event_name'     => $name,
            'source_module'  => 'Probe',
            'occurred_at'    => '2026-12-28 12:00:00',
            'actor_id'       => 42,
            'correlation_id' => 'req_probe',
            'payload'        => '{"buyer_id":42}',
            'created_at'     => '2026-12-28 12:00:00',
            'event_id'       => $eventId,
        ];
    }
}
