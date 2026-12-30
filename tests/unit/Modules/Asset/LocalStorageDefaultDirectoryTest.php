<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Asset;

use Modules\Asset\Infrastructure\Adapters\Storage\LocalFilesystemAdapter;
use Tests\Support\TestCase;

/**
 * WO Phase 5 finding F-13: the default local adapter's base directory is
 * writable/uploads/assets (STR-001, the adapter's own docblock) — never
 * the system temp directory. The constructor used to test the framework
 * constant WRITABLEPATH, which CodeIgniter 4 no longer defines, so every
 * default deployment silently stored masters under /tmp.
 *
 * @covers STR-001
 */
final class LocalStorageDefaultDirectoryTest extends TestCase
{
    public function testDefaultBaseDirectoryIsTheWritableAssetsDirectory(): void
    {
        $adapter = new LocalFilesystemAdapter();
        $baseDir = (new \ReflectionProperty($adapter, 'baseDir'))->getValue($adapter);

        $this->assertSame(rtrim(WRITEPATH . 'uploads/assets', '/'), $baseDir);
    }
}
