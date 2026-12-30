<?php

declare(strict_types=1);

namespace Tests\MysqlConcurrency;

use Modules\Notification\Domain\Entities\OutboxEvent;
use Modules\Notification\Infrastructure\Repositories\OutboxEventRepository;
use Tests\Support\Mysql\MysqlConcurrencyTestCase;
use Tests\Support\Mysql\MysqlLane;

/**
 * PM5-REM-01 (PM-AUD-05 finding PM5-NOT-01, 2026-12-29): the scheduled outbox
 * drain, executed through the REAL `spark` entry — the entry the owner runbook's
 * cron line invokes (`php /<path>/spark outbox:process`). Two layers must hold
 * on that path: the console must DISCOVER the command, and the module
 * registrars must have RUN (the email / analytics / identity subscribers live
 * on the dispatcher only after `registerModules()`). One staged row drained to
 * `processed` with the wildcard sink's analytics row proves both; the suite
 * otherwise never exercises spark.
 *
 * @covers PM5-NOT-01
 */
final class OutboxDrainSparkSmokeTest extends MysqlConcurrencyTestCase
{
    public function testTheRealSparkEntryDrainsOnePendingRowIntoProcessedPlusOneAnalyticsRow(): void
    {
        $this->assertDriverIsMysql();

        $eventId = 'OE-PM5-SMOKE-' . bin2hex(random_bytes(4));
        $clock   = service('clock');

        $id = (new OutboxEventRepository(db(), $clock))->insert(new OutboxEvent(
            null,
            $eventId,
            'delivery.download_completed',
            '1',
            $clock->nowString(),
            'Delivery',
            1,
            ['buyer_id' => 4242, 'delivery_mode' => 'proxy'],
        ));

        [$exit, $output] = $this->runSpark('outbox:process', '5');

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('published 1', $output);

        $row = db()->table('outbox_events')->select('status, attempts')->where('id', $id)->get()->getRowArray();

        self::assertSame('processed', $row['status'], 'The row is drained by the real entry.');
        self::assertSame(
            1,
            $this->countRows('analytics_events', ['event_id' => $eventId]),
            'The module registrars ran on the CLI path — the wildcard sink recorded the fact.',
        );
    }

    /**
     * @return array{0: int, 1: string} exit code + combined output
     */
    private function runSpark(string ...$args): array
    {
        $lane = MysqlLane::env();

        // F-23: a child PHP process never receives dotted environment names,
        // so the old `database.default.*` pinning was a no-op and the child
        // drained whatever .env pointed at (locally: the developer's own
        // database). The isolated console overrides the LOADED database
        // configuration from SMOKE_DB_* — the same entry the browser smoke uses.
        $env    = MysqlLane::childEnv() + [
            'SMOKE_DB_HOST' => $lane['host'],
            'SMOKE_DB_PORT' => $lane['port'],
            'SMOKE_DB_NAME' => $lane['database'],
            'SMOKE_DB_USER' => $lane['username'],
            'SMOKE_DB_PASS' => $lane['password'],
        ];
        $cmd    = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(ROOTPATH . 'scripts/browser-agent/console.php')
            . ' ' . implode(' ', array_map('escapeshellarg', $args));
        $pipes  = [];
        $proc   = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);

        self::assertIsResource($proc, 'The spark child spawns.');

        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);

        return [(int) proc_close($proc), (string) $output];
    }
}
