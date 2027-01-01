<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Catalog;

use CodeIgniter\Test\DatabaseTestTrait;
use Common\Authorization\ActorContext;
use Common\Authorization\Permissions;
use Common\Contracts\AuditWriterInterface;
use Modules\Catalog\Application\Commands\ArchiveProduct;
use Modules\Catalog\Infrastructure\DatabaseProvider;
use RuntimeException;
use Tests\Support\Catalog\CatalogCommandsFactory;
use Tests\Support\Catalog\CatalogTestDatabase;
use Tests\Support\Catalog\FixedClock;
use Tests\Support\TestCase;

/**
 * PM-RIDER-02 (ledger-sweep A1, the PM3-CAT-08 class): the Catalog write
 * commands' transaction boundary — a FAILING audit write inside the
 * boundary must roll the business write back (the ADM-01/CRE-03
 * failure-injection recipe; the lane runs the REAL repository over the
 * shared tests database so the rollback is physical, never asserted on a
 * fake).
 *
 * These are regression pins across the AtomicTransaction conversion: the
 * thrown-failure rollback held before the conversion (the manual catch
 * rolled back) and must hold identically after every Catalog command runs
 * its effects inside `AtomicTransaction::run` — the kernel's effects-phase
 * arm rolls back and rethrows the ORIGINAL exception.
 *
 * @covers PM-RIDER-02 A1 / PM3-CAT-08
 */
final class CatalogCommandsBoundaryTest extends TestCase
{
    use DatabaseTestTrait;

    protected $namespace = 'Modules\Catalog';

    private const OWNER = 7;

    protected function setUp(): void
    {
        parent::setUp();

        CatalogTestDatabase::stageAll([self::OWNER]);
    }

    public function testAFailingAuditWriteRollsTheArchiveBack(): void
    {
        $familyId   = CatalogTestDatabase::family('Boundary Archive Family');
        $productId  = CatalogTestDatabase::product(self::OWNER, $familyId, 'boundary-archive-slug', 'published');
        $versionsFor = fn (): int => db()
            ->table('product_versions')
            ->where('product_id', $productId)
            ->countAllResults();

        $before = $versionsFor();

        $command = new ArchiveProduct(
            DatabaseProvider::productRepository(),
            CatalogCommandsFactory::recordVersion(),
            new \Tests\Support\Catalog\SpyOutbox(),
            new class () implements AuditWriterInterface {
                public function record(
                    string $action,
                    string $targetType,
                    int|string|null $targetId,
                    array $context = [],
                ): void {
                    throw new RuntimeException('audit_logs insert failed (boundary lane)');
                }
            },
            new FixedClock(),
        );

        try {
            $command->handle($this->ownerActor(), $productId);
            self::fail('The failing audit write must roll the archive back.');
        } catch (RuntimeException $failure) {
            self::assertSame('audit_logs insert failed (boundary lane)', $failure->getMessage());
        }

        $row = db()->table('products')->where('id', $productId)->limit(1)->get()->getRowArray();

        self::assertSame('published', $row['status'], 'PM3-CAT-08: the archive never landed without its audit row.');
        self::assertSame($before, $versionsFor(), 'PM3-CAT-08: no version row lands when the audit row cannot.');
    }

    public function testAFailingAuditWriteRollsTheCreateBack(): void
    {
        $familyId = CatalogTestDatabase::family('Boundary Create Family');

        $command = new \Modules\Catalog\Application\Commands\CreateProduct(
            DatabaseProvider::productRepository(),
            DatabaseProvider::fontFamilyRepository(),
            CatalogCommandsFactory::recordVersion(),
            new class () implements AuditWriterInterface {
                public function record(
                    string $action,
                    string $targetType,
                    int|string|null $targetId,
                    array $context = [],
                ): void {
                    throw new RuntimeException('audit_logs insert failed (boundary lane)');
                }
            },
        );

        try {
            $command->handle(
                $this->ownerActor(),
                [
                    'slug'           => 'boundary-create-slug',
                    'displayName'    => 'Boundary Create Font',
                    'familyName'     => 'Boundary Create Family',
                ],
            );
            self::fail('The failing audit write must roll the create back.');
        } catch (RuntimeException $failure) {
            self::assertSame('audit_logs insert failed (boundary lane)', $failure->getMessage());
        }

        self::assertSame(
            0,
            db()->table('products')->where('slug', 'boundary-create-slug')->countAllResults(),
            'PM3-CAT-08: no product row lands when its audit row cannot.',
        );
    }

    private function ownerActor(): ActorContext
    {
        return new ActorContext(
            self::OWNER,
            'boundary-owner@example.test',
            ['creator'],
            [Permissions::CATALOG_PRODUCTS_MANAGE],
            'pm_rider_02_boundary',
        );
    }
}
