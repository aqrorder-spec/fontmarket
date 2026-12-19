<?php

declare(strict_types=1);

namespace Tests\Support;

use CodeIgniter\Database\MigrationRunner;

/**
 * TEMPORARY audit instrument (FM_DEBUG_MIGRATE): a MigrationRunner that
 * logs every regress() call with the calling stack, so a mid-suite
 * "history wipe" can be attributed to its caller.
 */
final class DebugMigrationRunner extends MigrationRunner
{
    public function regress($batch = 0, $group = null)
    {
        fwrite(STDERR, "\n## regress(batch=" . var_export($batch, true) . ', group=' . var_export($group, true) . ")\n");
        fwrite(STDERR, (new \Exception())->getTraceAsString() . "\n");

        return parent::regress($batch, $group);
    }
}
