<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Creator;

use CodeIgniter\Test\DatabaseTestTrait;
use Modules\Creator\Application\Queries\CreatorEligibilityQuery;
use Modules\Creator\Application\Queries\CreatorPublicProfileQuery;
use Modules\Creator\Infrastructure\Repositories\CreatorApplicationRepository;
use Modules\Creator\Infrastructure\Repositories\CreatorStoreRepository;
use Tests\Support\Creator\CreatorTestDatabase;
use Tests\Support\Creator\FixedClock;
use Tests\Support\TestCase;

/**
 * Public store visibility (CRT-002): /creators/{slug} renders ONLY
 * stores whose owner has an approved application; pending, rejected,
 * suspended owners and unknown slugs resolve to nothing.
 *
 * @covers CRT-001
 * @covers CRT-002
 */
final class PublicStoreVisibilityTest extends TestCase
{
    use DatabaseTestTrait;

    /**
     * @var list<string>|string
     */
    protected $namespace = 'Modules\Creator';

    private const APPROVED  = 7;
    private const PENDING   = 9;
    private const SUSPENDED = 11;
    private const REJECTED  = 13;
    private const NOSTORE   = 15;

    private CreatorPublicProfileQuery $publicQuery;

    private CreatorEligibilityQuery $eligibilityQuery;

    protected function setUp(): void
    {
        parent::setUp();

        CreatorTestDatabase::stage([
            self::APPROVED, self::PENDING, self::SUSPENDED, self::REJECTED, self::NOSTORE,
        ]);

        $this->publicQuery = new CreatorPublicProfileQuery(new CreatorStoreRepository());
        $this->eligibilityQuery = new CreatorEligibilityQuery(new CreatorApplicationRepository(new FixedClock()));
    }

    public function testApprovedCreatorStoreIsPublic(): void
    {
        $this->stageStores();

        $profile = $this->publicQuery->forSlug('approved-store');

        self::assertNotNull($profile);
        self::assertSame(self::APPROVED, $profile->userId);
        self::assertSame('approved-store', $profile->slug);
        self::assertSame('Type with intent', $profile->tagline);
        self::assertSame('Foundry 7', $profile->displayName);
    }

    public function testPendingCreatorStoreIsHidden(): void
    {
        $this->stageStores();

        self::assertNull($this->publicQuery->forSlug('pending-store'));
    }

    public function testSuspendedCreatorStoreIsHidden(): void
    {
        $this->stageStores();

        self::assertNull($this->publicQuery->forSlug('suspended-store'));
    }

    public function testRejectedCreatorStoreIsHidden(): void
    {
        $this->stageStores();

        self::assertNull($this->publicQuery->forSlug('rejected-store'));
    }

    public function testUnknownSlugResolvesToNull(): void
    {
        $this->stageStores();

        self::assertNull($this->publicQuery->forSlug('does-not-exist'));
    }

    public function testEligibilityFollowsApprovalState(): void
    {
        $this->stageStores();

        self::assertTrue($this->eligibilityQuery->isEligibleCreator(self::APPROVED));
        self::assertFalse($this->eligibilityQuery->isEligibleCreator(self::PENDING));
        self::assertFalse($this->eligibilityQuery->isEligibleCreator(self::SUSPENDED));
        self::assertFalse($this->eligibilityQuery->isEligibleCreator(self::REJECTED));
        self::assertTrue($this->eligibilityQuery->isEligibleCreator(self::NOSTORE), 'Approved application keeps the user eligible even before a store is created.');
        self::assertFalse($this->eligibilityQuery->isEligibleCreator(999), 'Unknown users are not eligible.');
    }

    private function stageStores(): void
    {
        CreatorTestDatabase::store(self::APPROVED, 'approved-store');
        CreatorTestDatabase::store(self::PENDING, 'pending-store');
        CreatorTestDatabase::store(self::SUSPENDED, 'suspended-store');
        CreatorTestDatabase::store(self::REJECTED, 'rejected-store');

        CreatorTestDatabase::application(self::APPROVED, 'approved', ['decided_by' => 2, 'decided_at' => '2026-12-18 09:00:00']);
        CreatorTestDatabase::application(self::PENDING, 'submitted');
        CreatorTestDatabase::application(self::SUSPENDED, 'suspended', ['decided_by' => 2, 'decided_at' => '2026-12-18 09:00:00']);
        CreatorTestDatabase::application(self::REJECTED, 'rejected', ['decided_by' => 2, 'decided_at' => '2026-12-18 09:00:00']);
        CreatorTestDatabase::application(self::NOSTORE, 'approved', ['decided_by' => 2, 'decided_at' => '2026-12-18 09:00:00']);
    }
}
