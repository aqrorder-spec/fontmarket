<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Adapters\Storage;

use Modules\Asset\Config\AssetRules;

/**
 * The bounded per-process temporary workspace (S3-M03, AST-S3-05):
 *
 *   - CONCURRENCY budget: the number of simultaneously outstanding
 *     materialized temp files is capped (default 4). A caller that
 *     never releases its materialization cannot leak an unbounded
 *     number of full-size files — the budget fails closed with a
 *     typed StorageAdapterException BEFORE any network I/O.
 *   - BYTE bound: every materialization is HEAD-checked against the
 *     bound (default AssetRules::MAX_UPLOAD_BYTES) BEFORE the bytes
 *     transfer, and the transfer itself carries the same in-flight cap.
 *   - CRASH RECOVERY: workers killed mid-download leave DB-anchorless
 *     fm-s3-* files behind; sweepStale() removes exactly the ones older
 *     than the TTL (the scheduled asset:sweep-temp-files command's
 *     engine) while fresh files and foreign temp files are untouched.
 *
 * The registry is process-wide STATIC (the project's static-spy
 * convention): a request constructs its own adapter instance, but the
 * budget it spends belongs to the worker process as a whole.
 *
 * @covers S3-M03 (AST-S3-05)
 */
final class TemporaryWorkspace
{
    /** Temp-file prefix for adapter materializations (the AST-DC-04 release guard's own prefix). */
    public const TEMP_FILE_PREFIX = 'fm-s3-';

    /** @var array<string, true> materialized path => true (process-wide) */
    private static array $outstanding = [];

    /**
     * @param int $maxConcurrentFiles the concurrency budget (outstanding materializations)
     * @param int $maxFileBytes        the per-materialization byte bound
     */
    public function __construct(
        private readonly int $maxConcurrentFiles = 4,
        private readonly int $maxFileBytes = AssetRules::MAX_UPLOAD_BYTES,
    ) {
    }

    public function maxFileBytes(): int
    {
        return $this->maxFileBytes;
    }

    /**
     * Spend one budget slot for a materialized path. Refuses (fail-closed,
     * BEFORE any network I/O) when the concurrency budget is exhausted.
     */
    public function register(string $path): void
    {
        if (! isset(self::$outstanding[$path]) && count(self::$outstanding) >= $this->maxConcurrentFiles) {
            throw StorageAdapterException::materializationLimit($this->maxConcurrentFiles);
        }

        self::$outstanding[$path] = true;
    }

    /** Return a budget slot (idempotent — releasing twice is harmless). */
    public function unregister(string $path): void
    {
        unset(self::$outstanding[$path]);
    }

    /** Test hygiene: reset the process-wide registry. */
    public static function reset(): void
    {
        self::$outstanding = [];
    }

    /**
     * Crash recovery: remove the stale fm-s3-* materializations (mtime
     * older than the TTL) from the system temp dir. Fresh files (in-flight
     * materializations) and foreign temp files are never touched.
     *
     * @return int the number of stale files swept (cron log evidence)
     */
    public static function sweepStale(int $ttlSeconds = 3600): int
    {
        $cutoff = time() - max(0, $ttlSeconds);
        $swept  = 0;

        foreach (glob(sys_get_temp_dir() . '/' . self::TEMP_FILE_PREFIX . '*') ?: [] as $file) {
            if (is_file($file) && (int) @filemtime($file) < $cutoff && @unlink($file)) {
                $swept++;
            }
        }

        return $swept;
    }
}
