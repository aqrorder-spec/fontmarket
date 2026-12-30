<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Creator;

use CodeIgniter\Test\DatabaseTestTrait;
use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Permissions;
use Modules\Creator\Application\SavePayoutProfile;
use Modules\Creator\Application\UpdateStore;
use Modules\Creator\Domain\Exceptions\StoreSlugTaken;
use Modules\Creator\Infrastructure\Repositories\CreatorPayoutProfileRepository;
use Modules\Creator\Infrastructure\Repositories\CreatorStoreRepository;
use Tests\Support\Creator\CreatorTestDatabase;
use Tests\Support\Creator\SpyAuditWriter;
use Tests\Support\TestCase;

/**
 * CRT-004 ownership isolation: a creator may only mutate their OWN store
 * scope; cross-creator access is denied (IDOR) and leaves the other
 * creator's data untouched.
 *
 * @covers CRT-002
 * @covers CRT-004
 */
final class CreatorStoreIdorTest extends TestCase
{
    use DatabaseTestTrait;

    /**
     * @var list<string>|string
     */
    protected $namespace = 'Modules\Creator';

    private const OWNER    = 7;
    private const INTRUDER = 9;

    private UpdateStore $updateStore;

    private SavePayoutProfile $savePayout;

    protected function setUp(): void
    {
        parent::setUp();

        CreatorTestDatabase::stage([self::OWNER, self::INTRUDER]);

        $this->updateStore = new UpdateStore(new CreatorStoreRepository(), new SpyAuditWriter());

        // Real encryption seam is not needed to prove IDOR; repository works
        // against the staged table with lazy encrypter resolution deferred
        // until an actual save, which the payout-denial test never reaches.
        $this->savePayout = new SavePayoutProfile(new CreatorPayoutProfileRepository(), new SpyAuditWriter(), new \Tests\Support\Creator\FixedCredentialVerifier(true));
    }

    public function testCrossCreatorStoreMutationIsDenied(): void
    {
        $this->expectException(AuthorizationDeniedException::class);
        $this->updateStore->handle(
            $this->intruder(),
            self::OWNER,
            'stolen-slug',
            'Intruder Foundry',
        );
    }

    public function testDeniedMutationLeavesOwnerRowUntouched(): void
    {
        CreatorTestDatabase::store(self::OWNER, 'owner-store');
        $before = $this->ownerRow();

        try {
            $this->updateStore->handle(
                $this->intruder(),
                self::OWNER,
                'stolen-slug',
                'Intruder Foundry',
            );
            $this->fail('AuthorizationDeniedException was expected.');
        } catch (AuthorizationDeniedException) {
            // expected negative-authorization path (CRT-004)
        }

        $after = $this->ownerRow();

        self::assertSame($before, $after, 'Cross-creator write must not touch the owner row.');
    }

    public function testOwnerCanCreateAndThenUpdateOwnStore(): void
    {
        $store = $this->updateStore->handle(
            $this->owner(),
            self::OWNER,
            'owner-store',
            'Owner Foundry',
            'Typed with care',
            'First version of the bio.',
        );

        self::assertNotNull($store->id);
        self::assertSame('owner-store', $store->slug);

        $updated = $this->updateStore->handle(
            $this->owner(),
            self::OWNER,
            'owner-store-v2',
            'Owner Foundry Renamed',
            null,
            null,
        );

        self::assertSame('owner-store-v2', $updated->slug);
        self::assertSame(
            'Owner Foundry Renamed',
            $this->ownerRow()['display_name'],
        );
    }

    public function testOwnerKeepsTheirOwnSlug(): void
    {
        CreatorTestDatabase::store(self::OWNER, 'owner-store');

        // Same slug, same owner: allowed (uniqueness scoped to other rows).
        $this->updateStore->handle(
            $this->owner(),
            self::OWNER,
            'owner-store',
            'Owner Foundry',
        );

        self::assertSame(1, db()->table('creator_stores')->where('user_id', self::OWNER)->countAllResults());
    }

    public function testSlugTakenByAnotherCreatorIsRejected(): void
    {
        CreatorTestDatabase::store(self::INTRUDER, 'taken-by-intruder');

        $this->expectException(StoreSlugTaken::class);
        $this->updateStore->handle(
            $this->owner(),
            self::OWNER,
            'taken-by-intruder',
            'Owner Foundry',
        );
    }

    public function testCrossCreatorPayoutMutationIsDenied(): void
    {
        $this->expectException(AuthorizationDeniedException::class);
        $this->savePayout->handle(
            $this->intruder(),
            self::OWNER,
            'bank',
            'Not My Name',
            '0000000',
            'irrelevant-under-refusal',
        );
    }

    private function ownerRow(): array
    {
        return db()->table('creator_stores')
            ->select('user_id, slug, display_name, tagline, bio')
            ->where('user_id', self::OWNER)
            ->limit(1)
            ->get()
            ->getRowArray();
    }

    private function owner(): ActorContext
    {
        return $this->actorContext(self::OWNER, ['creator'], [Permissions::CATALOG_PRODUCTS_MANAGE]);
    }

    private function intruder(): ActorContext
    {
        return $this->actorContext(self::INTRUDER, ['creator'], [Permissions::CATALOG_PRODUCTS_MANAGE]);
    }
}
