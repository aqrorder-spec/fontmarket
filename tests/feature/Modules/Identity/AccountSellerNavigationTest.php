<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Identity;

use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Models\UserModel;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\TestCase;

/**
 * The MOM-04 HTTP surface (the SSOT §13 MOM-04 step; acceptance rows
 * A-01/A-02) — and the CLOSURE of browser-smoke finding F-14 ("no link
 * reaches the creator area from the account page or the primary
 * navigation — the area is reachable by URL only"): the account page now
 * renders the projected seller entries server-side. A creator sees the
 * creator-area links under the seeded interim posture; a buyer (or any
 * actor without the seller permissions) sees none — the section itself
 * stays hidden, exactly the projection's contract.
 *
 * @covers MOM-04
 */
final class AccountSellerNavigationTest extends TestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    public function testTheAccountPageLinksTheCreatorAreaForACreator(): void
    {
        $creator = $this->actor('creator', 'nav-creator');

        $this->loginShieldUser($creator);

        $response = $this->get('account');

        $response->assertOK();

        // F-14 CLOSED: the creator area is reachable by link now —
        // 'My products' (the /creator/products entry) is present.
        $response->assertSee('Creator area');
        $response->assertSee('My products');
        $response->assertSee('/creator/products');

        $this->assertSame(1, substr_count($response->getBody(), 'href="/creator/products"'));
    }

    public function testTheAccountPageShowsNoCreatorAreaForABuyer(): void
    {
        $buyer = $this->actor('buyer', 'nav-buyer');

        $this->loginShieldUser($buyer);

        $response = $this->get('account');

        $response->assertOK();
        $response->assertDontSee('Creator area');
        $response->assertDontSee('My products');
        $response->assertDontSee('/creator/apply');
    }

    /**
     * A user created through the real Shield persistence path (user +
     * group row; permissions resolve from the group matrix).
     */
    private function actor(string $group, string $prefix): User
    {
        $suffix = bin2hex(random_bytes(4));
        $users  = model(UserModel::class);

        $user = new User();
        $user->fill([
            'username' => $prefix . '-' . $suffix,
            'email'    => $prefix . '-' . $suffix . '@example.test',
            'password' => 'Sup3r-Secret-Nav-1',
        ]);
        $users->save($user);

        $user = $users->findById($users->getInsertID());
        $user->addGroup($group);

        return $user;
    }
}
