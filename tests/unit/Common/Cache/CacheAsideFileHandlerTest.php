<?php

declare(strict_types=1);

namespace Tests\Common\Cache;

use CodeIgniter\Cache\Handlers\FileHandler;
use Common\Cache\CacheAside;
use Tests\Support\TestCase;

/**
 * WO Phase 5 finding F-21: the cache-aside contract over the REAL file
 * handler (the MVP baseline), not the MockCache. The file handler's
 * increment() gives a MISSING version counter a 60 s TTL while entries
 * live 300 s: after a quiet minute the counter expired, the next bump
 * restarted at v1 and every orphaned v1 entry was hit again — a write
 * followed by stale reads for up to the entry TTL (observed on the public
 * listing). A counter must outlive the entries written under it.
 *
 * @covers PRD §15.2 (cache-aside rules)
 */
final class CacheAsideFileHandlerTest extends TestCase
{
    private string $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = sys_get_temp_dir() . '/fm-cache-aside-' . bin2hex(random_bytes(4)) . '/';
        mkdir($this->store, 0775); // an absent storePath makes the handler fall back to the real writable/cache
        $config            = clone config('Cache');
        $config->handler   = 'file';
        $config->file      = ['storePath' => $this->store]; // the handler reads file.storePath

        CacheAside::enable();
        \Config\Services::injectMock('cache', new FileHandler($config));
    }

    protected function tearDown(): void
    {
        CacheAside::disable();
        CacheAside::reset();

        array_map('unlink', glob($this->store . '*') ?: []);
        @rmdir($this->store);

        parent::tearDown();
    }

    public function testAVersionCounterIsCreatedWithoutExpiry(): void
    {
        CacheAside::invalidate('kernel.file');

        $metadata = service('cache')->getMetadata('fm.kernel.file.ver');

        $this->assertIsArray($metadata);
        $this->assertNull($metadata['expire'], 'the counter must never expire (entries written under it live for their TTL)');
    }

    public function testBumpsKeepTheCounterAliveWhileEntriesExpire(): void
    {
        CacheAside::invalidate('kernel.file');
        CacheAside::remember('kernel.file', 'list', static fn (): array => ['generation' => 'one']);
        CacheAside::invalidate('kernel.file');

        $this->assertNull(service('cache')->getMetadata('fm.kernel.file.ver')['expire']);
        $this->assertNotNull(service('cache')->getMetadata('fm.kernel.file.v1.list')['expire'], 'entries still expire by TTL');
        $this->assertSame(2, service('cache')->get('fm.kernel.file.ver'));
    }

    /**
     * F-22: the file handler matches deleteMatching() against file names
     * that carry the configured key prefix — flush() used to pass the bare
     * kernel prefix and deleted nothing on the production handler.
     */
    public function testFlushRemovesEveryKernelEntryAndCounter(): void
    {
        CacheAside::remember('kernel.file', 'list', static fn (): array => ['generation' => 'one']);
        CacheAside::invalidate('kernel.file');
        $this->assertNotEmpty(glob($this->store . '*'), 'the lane needs stored entries');

        CacheAside::flush();

        $this->assertSame([], glob($this->store . '*'), 'flush must remove the entries and the counter');
        $this->assertNull(service('cache')->get('fm.kernel.file.ver'));
    }
}
