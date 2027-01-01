<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Localization;

use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Permissions;
use Modules\Localization\Application\Commands\RecordFxRateSnapshot;
use Modules\Localization\Domain\Exceptions\DuplicateFxRateSnapshot;
use Modules\Localization\Domain\Exceptions\InvalidFxRate;
use Modules\Localization\Domain\Exceptions\UnsupportedFxPair;
use Modules\Localization\Infrastructure\Repositories\DatabaseFxRateSnapshotRepository;
use Tests\Support\Localization\FixedClock;
use Tests\Support\Table;
use Tests\Support\TestCase;

/**
 * D06-BUILD-01 (DEC-022/LOC-001): the operator command's own lanes —
 * the RBAC gate (fail-closed), the append + audit + outbox rows inside
 * ONE transaction, the natural-key collision's typed refusal, the
 * validation refusals, and the supersession append.
 *
 * @covers LOC-001 DEC-022
 */
final class FxRateSnapshotRecordLaneTest extends TestCase
{
    private const NOW = '2027-01-02 12:00:00';

    private RecordFxRateSnapshot $command;

    private int $operatorRowId;

    private int $plainUserId;

    protected function setUp(): void
    {
        parent::setUp();

        // The standing harness gap (the OutboxReplayTest precedent): the
        // unit harness never registers the module services, so the real
        // outbox/auditWriter cannot resolve without this.
        \Config\Services::registerModules();

        // A real users row for both actors — recorded_by is FK-bound to
        // users and the MySQL CI lane enforces the FK (SQLite lanes keep
        // FKs off, the recorded posture).
        db()->table('users')->insert(['username' => 'fxr-' . substr(uniqid('', true), 0, 23)]);
        $this->operatorRowId = (int) db()->insertID();
        db()->table('users')->insert(['username' => 'fxp-' . substr(uniqid('', true), 0, 23)]);
        $this->plainUserId = (int) db()->insertID();

        $this->command = new RecordFxRateSnapshot(
            new DatabaseFxRateSnapshotRepository(),
            service('outbox'),
            service('auditWriter'),
            new FixedClock(self::NOW),
        );

        Table::clear('fx_rate_snapshots');
        Table::clear('notification_attempts');
        Table::clear('outbox_events');
        Table::clear('audit_logs');
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        Table::clear('fx_rate_snapshots');
        Table::clear('notification_attempts');
        Table::clear('outbox_events');
        Table::clear('audit_logs');
    }

    private function operatorActor(): ActorContext
    {
        return new ActorContext(
            $this->operatorRowId,
            'fx-operator@example.test',
            ['admin'],
            [Permissions::LOCALIZATION_FX_RATES_MANAGE],
            'd06_build_01',
        );
    }

    private function plainActor(): ActorContext
    {
        return new ActorContext(
            $this->plainUserId,
            'fx-plain@example.test',
            ['buyer'],
            [],
            'd06_build_01',
        );
    }

    public function testTheAppendLandsItsRowItsAuditAndItsOutboxEventInOneTransaction(): void
    {
        $snapshot = $this->command->handle(
            $this->operatorActor(),
            'admin-bi-midrate',
            'USD',
            'IDR',
            '15750.5',
            '2027-01-01 00:00:00',
        );

        $this->assertGreaterThan(0, (int) $snapshot->id);

        $row = db()->table('fx_rate_snapshots')->where('id', $snapshot->id)->get()->getRowArray();

        $this->assertSame('admin-bi-midrate', $row['source']);
        $this->assertSame('USD', $row['base_currency']);
        $this->assertSame('IDR', $row['quote_currency']);
        $this->assertSame(157505000000000, (int) $row['rate_scaled']);
        $this->assertSame('2027-01-01 00:00:00', $row['valid_from']);
        $this->assertNull($row['valid_until']);
        $this->assertSame($this->operatorRowId, (int) $row['recorded_by']);

        $audit = db()->table('audit_logs')
            ->where('action', 'localization.fx_rate_recorded')
            ->where('target_id', $snapshot->id)
            ->get()
            ->getRowArray();

        $this->assertNotNull($audit, 'The operator action lands its audit row.');
        $this->assertSame('fx_rate_snapshot', $audit['target_type']);
        $context = json_decode((string) $audit['context'], true);
        $this->assertSame(157505000000000, $context['rate_scaled']);
        $this->assertSame('d06_build_01', $context['correlation_id']);

        $outbox = db()->table('outbox_events')
            ->where('event_name', 'localization.fx_rate_snapshot_recorded')
            ->where('aggregate_id', (string) $snapshot->id)
            ->get()
            ->getRowArray();

        $this->assertNotNull($outbox, 'The snapshot event rides the transactional outbox.');
        $this->assertSame('pending', $outbox['status']);
        $this->assertSame('localization', $outbox['source_module']);
        $payload = json_decode((string) $outbox['payload'], true);
        $this->assertSame('USD', $payload['base_currency']);
        $this->assertSame('IDR', $payload['quote_currency']);
        $this->assertSame(157505000000000, $payload['rate_scaled']);
        $this->assertSame($this->operatorRowId, $payload['recorded_by']);
    }

    public function testTheGateIsRealAnActorWithoutThePermissionIsRefusedAndNothingLands(): void
    {
        try {
            $this->command->handle(
                $this->plainActor(),
                'admin-bi-midrate',
                'USD',
                'IDR',
                '15750.5',
                '2027-01-01 00:00:00',
            );
            $this->fail('The plain actor must be refused.');
        } catch (AuthorizationDeniedException $refused) {
            $this->assertStringContainsString('localization.fx-rates.manage', $refused->getMessage());
        }

        $this->assertSame(0, db()->table('fx_rate_snapshots')->countAllResults());
        $this->assertSame(0, db()->table('outbox_events')->where('event_name', 'localization.fx_rate_snapshot_recorded')->countAllResults());
        $this->assertSame(0, db()->table('audit_logs')->where('action', 'localization.fx_rate_recorded')->countAllResults());
    }

    public function testTheNaturalKeyCollisionAnswersTheTypedRefusalAndKeepsOneRow(): void
    {
        $this->command->handle($this->operatorActor(), 'admin-bi-midrate', 'USD', 'IDR', '15750.5', '2027-01-01 00:00:00');

        try {
            $this->command->handle($this->operatorActor(), 'admin-bi-midrate', 'USD', 'IDR', '16000', '2027-01-01 00:00:00');
            $this->fail('The duplicate natural key must be refused.');
        } catch (DuplicateFxRateSnapshot $duplicate) {
            $this->assertStringContainsString('supersede it with a NEW snapshot', $duplicate->getMessage());
        }

        $this->assertSame(1, db()->table('fx_rate_snapshots')->countAllResults(), 'Append-only: the collision leaves exactly the one row.');
        $this->assertSame(1, db()->table('outbox_events')->where('event_name', 'localization.fx_rate_snapshot_recorded')->countAllResults());
    }

    public function testSupersessionIsANewRowWithALaterWindowOpen(): void
    {
        $this->command->handle($this->operatorActor(), 'admin-bi-midrate', 'USD', 'IDR', '15750.5', '2027-01-01 00:00:00');
        $this->command->handle($this->operatorActor(), 'admin-bi-midrate', 'USD', 'IDR', '16000', '2027-01-02 06:00:00', '2027-01-03 00:00:00');

        $this->assertSame(2, db()->table('fx_rate_snapshots')->countAllResults());
        $this->assertSame(2, db()->table('outbox_events')->where('event_name', 'localization.fx_rate_snapshot_recorded')->countAllResults());
    }

    /** @return list<list<string>> */
    public static function refusalProvider(): array
    {
        return [
            ['USD', 'USD', '15750.5', '2027-01-01 00:00:00', null, UnsupportedFxPair::class, 'unsupported'],
            ['EUR', 'IDR', '15750.5', '2027-01-01 00:00:00', null, UnsupportedFxPair::class, 'unsupported'],
            ['USD', 'IDR', '1.12345678901', '2027-01-01 00:00:00', null, InvalidFxRate::class, 'invalid'],
            ['USD', 'IDR', '0', '2027-01-01 00:00:00', null, InvalidFxRate::class, 'invalid'],
            ['USD', 'IDR', '15750.5', '2027-01-03 00:00:00', '2027-01-02 00:00:00', InvalidFxRate::class, 'window'],
            ['USD', 'IDR', '15750.5', 'not-a-date', null, InvalidFxRate::class, 'window'],
        ];
    }

    /** @dataProvider refusalProvider */
    public function testValidationRefusalsAreTypedAndFailClosed(
        string $base,
        string $quote,
        string $rate,
        string $from,
        ?string $until,
        string $exceptionClass,
        string $needle,
    ): void {
        try {
            $this->command->handle($this->operatorActor(), 'admin-bi-midrate', $base, $quote, $rate, $from, $until);
            $this->fail('The malformed input must be refused.');
        } catch (\Throwable $refused) {
            $this->assertSame($exceptionClass, $refused::class);
            $this->assertStringContainsString($needle, $refused->getMessage());
        }

        $this->assertSame(0, db()->table('fx_rate_snapshots')->countAllResults());
    }

    public function testASourceLabelLongerThan64CharactersIsRefused(): void
    {
        try {
            $this->command->handle(
                $this->operatorActor(),
                str_repeat('x', 65),
                'USD',
                'IDR',
                '15750.5',
                '2027-01-01 00:00:00',
            );
            $this->fail('The overlong source must be refused.');
        } catch (InvalidFxRate $refused) {
            $this->assertStringContainsString('source label', $refused->getMessage());
        }

        $this->assertSame(0, db()->table('fx_rate_snapshots')->countAllResults());
    }
}
