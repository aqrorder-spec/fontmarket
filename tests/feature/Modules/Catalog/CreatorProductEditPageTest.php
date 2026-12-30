<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Catalog;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Catalog\CatalogTestDatabase;
use Tests\Support\TestCase;

/**
 * WO Phase 5 finding F-15: the creator's product editor page — the only
 * way a creator edits a draft's details through the UI — must answer 200
 * with the product's own values. It used to fatal with a TypeError (the
 * edit query hands over a ProductDetail DTO; the form helpers still took
 * the pre-DTO array), and no test opened the page over HTTP. F-17: the
 * form's action was a relative path, so every save posted into a 404.
 *
 * @covers CAT-001
 */
final class CreatorProductEditPageTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = 'Modules\Catalog';

    public function testTheCreatorOpensTheEditorOfTheirOwnDraft(): void
    {
        $creatorId = $this->loginAs('creator');
        CatalogTestDatabase::stage([$creatorId]);
        $productId = CatalogTestDatabase::product($creatorId, CatalogTestDatabase::family('Edit Page Family'), 'edit-page-' . bin2hex(random_bytes(3)), 'draft');

        $result = $this->get('creator/products/' . $productId . '/edit');

        $this->assertSame(200, $result->response()->getStatusCode());
        $result->assertSee('Edit product');
        // F-17: a relative action resolves against /creator/products/{id}/edit
        // and posts into a 404 — the form must target the absolute path.
        $this->assertStringContainsString('action="/creator/products/' . $productId . '/update"', (string) $result->getBody());
    }

    public function testTheNewProductFormPostsToTheAbsoluteStorePath(): void
    {
        $this->loginAs('creator');

        $result = $this->get('creator/products/new');

        $this->assertSame(200, $result->response()->getStatusCode());
        $this->assertStringContainsString('action="/creator/products"', (string) $result->getBody());
    }

    private function loginAs(string $group): int
    {
        $suffix = bin2hex(random_bytes(4));

        helper('auth');

        $users = model(\CodeIgniter\Shield\Models\UserModel::class);

        $user = new \CodeIgniter\Shield\Entities\User();
        $user->fill([
            'username' => $group . '_' . $suffix,
            'email'    => $group . '_' . $suffix . '@example.test',
            'password' => 'Secret1234!',
        ]);
        $users->save($user);

        $user = $users->findById($users->getInsertID());
        $user->addGroup($group);

        $this->loginShieldUser($user);

        return (int) $user->id;
    }
}
