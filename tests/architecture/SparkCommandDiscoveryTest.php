<?php

declare(strict_types=1);

namespace Tests\Architecture;

use Tests\Support\TestCase;

/**
 * PM5-REM-01 (PM-AUD-05 finding PM5-NOT-01, 2026-12-29): every command the
 * scheduler registers in app/Config/Tasks.php must be DISCOVERABLE by the
 * console the owner runbook's cron lines invoke. The console lists
 * commands from <psr4-root>/Commands/ only (CLI/Commands::discoverCommands)
 * — a module command living anywhere else answers "Command not found" on
 * every scheduled run, and the suite never exercises spark. This lane runs
 * the REAL entry.
 *
 * @covers PM5-NOT-01
 */
final class SparkCommandDiscoveryTest extends TestCase
{
    public function testEveryScheduledCommandIsListedByTheRealSparkEntry(): void
    {
        $scheduled = $this->scheduledCommandNames();

        self::assertNotEmpty($scheduled, 'app/Config/Tasks.php schedules commands.');
        self::assertContains('outbox:process', $scheduled, 'The outbox drain is the scheduler\'s lifeline.');

        $list = $this->sparkList();

        foreach ($scheduled as $name) {
            self::assertSame(
                1,
                preg_match('/^\s*' . preg_quote($name, '/') . '\s+\S/m', $list),
                sprintf('`php spark list` does not know "%s" — the runbook cron line answers "Command not found".', $name),
            );
        }
    }

    /**
     * @return list<string>
     */
    private function scheduledCommandNames(): array
    {
        preg_match_all("/->command\\('([^']+)'/", (string) file_get_contents(APPPATH . 'Config/Tasks.php'), $matches);

        return array_values(array_unique($matches[1]));
    }

    private function sparkList(): string
    {
        exec(
            escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(ROOTPATH . 'spark') . ' list 2>&1',
            $lines,
            $exit,
        );

        self::assertSame(0, $exit, '`php spark list` must exit 0.');

        return implode("\n", $lines);
    }
}
