<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Content;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Table;
use Tests\Support\TestCase;

/**
 * Admin article surface over HTTP (D05-BUILD-02 — the D05-BUILD-01 plan
 * §1's staged follow-up): the area sits behind the session filter; the
 * permission floor is content.articles.manage (admin only — buyer is
 * bounced); an admin creates/updates/publishes/unpublishes articles
 * through the REAL commands — the stored body is the sanitizer's output
 * on BOTH write paths, every mutation is audit-recorded, the publish
 * rides the outbox, and a refused transition surfaces as a flash
 * error, never a 500.
 *
 * @covers CNT-001 CNT-002 (the write surface's HTTP half)
 */
final class BlogAdminSurfaceTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    protected function setUp(): void
    {
        parent::setUp();

        \Config\Services::registerModules();

        Table::clear('articles');
        Table::clear('notification_attempts');
        Table::clear('outbox_events');
        Table::clear('audit_logs');
    }

    protected function tearDown(): void
    {
        Table::clear('articles');
        Table::clear('notification_attempts');
        Table::clear('outbox_events');
        Table::clear('audit_logs');

        parent::tearDown();
    }

    public function testGuestIsRedirectedToLogin(): void
    {
        $result = $this->get('admin/content/articles');

        $result->assertStatus(302);
        $result->assertRedirect();
        self::assertStringContainsString('login', (string) $result->getRedirectUrl());
    }

    public function testBuyerIsBouncedWithoutThePermission(): void
    {
        $this->loginAs('buyer');

        $result = $this->get('admin/content/articles');

        $result->assertStatus(302);
        $result->assertRedirect();
        self::assertStringContainsString('/admin', (string) $result->getRedirectUrl());
    }

    public function testAdminSeesTheListAndCreateForm(): void
    {
        $this->loginAs('admin');

        $result = $this->get('admin/content/articles');

        $result->assertStatus(200);
        $result->assertSee('Content — articles', 'h1');
        $result->assertSee('Create article', 'h2');
        $result->assertSee('No articles yet.');
    }

    public function testAdminCreatesAnArticleAndTheStoredBodyIsTheSanitizersOutput(): void
    {
        $this->loginAs('admin');

        $result = $this->post('admin/content/articles', $this->withCsrf([
            'slug'      => 'first-admin-post',
            'title'     => 'First admin post',
            'body_html' => '<h2>Hi</h2><script>alert(1)</script>'
                . '<p>Read <a href="javascript:alert(1)">sneaky</a>'
                . '<a href="https://fontmarket.example">more</a></p>',
        ]));

        $result->assertStatus(302);
        $result->assertRedirect();

        $row = db()->table('articles')->where('slug', 'first-admin-post')->get()->getRowArray();

        self::assertNotNull($row, 'The article must exist after the create round-trip.');
        self::assertSame('draft', $row['status'], 'New rows are drafts — publishing is a separate act.');
        self::assertSame(
            '<h2>Hi</h2><p>Read sneaky<a href="https://fontmarket.example" rel="noopener nofollow">more</a></p>',
            $row['sanitized_html'],
            'The stored body is the sanitizer\'s output — the raw attack never persists through the HTTP path either.',
        );

        $audit = db()->table('audit_logs')
            ->where('action', 'content.article_created')
            ->where('target_id', (int) $row['id'])
            ->get()
            ->getRowArray();
        self::assertNotNull($audit, 'The create round-trip is audit-recorded.');
    }

    public function testAdminUpdatesAndTheUpdatePathReSanitizes(): void
    {
        $id = $this->stageArticle('update-me', '<p>old</p>');

        $this->loginAs('admin');

        $result = $this->post("admin/content/articles/{$id}", $this->withCsrf([
            'title'     => 'Updated title',
            'body_html' => '<p>new</p><script>document.location="https://evil.example"</script>',
        ]));

        $result->assertStatus(302);
        $result->assertRedirect();

        $row = db()->table('articles')->where('id', $id)->get()->getRowArray();
        self::assertSame('Updated title', $row['title']);
        self::assertSame('<p>new</p>', $row['sanitized_html'], 'The UPDATE path re-sanitizes through the HTTP surface too.');

        $audit = db()->table('audit_logs')
            ->where('action', 'content.article_updated')
            ->where('target_id', $id)
            ->get()
            ->getRowArray();
        self::assertNotNull($audit, 'The update round-trip is audit-recorded.');
    }

    public function testAdminPublishesWithTheScheduledMomentAndTheEventRidesTheOutbox(): void
    {
        $id = $this->stageArticle('publish-me', '<p>body</p>');

        $this->loginAs('admin');

        $result = $this->post("admin/content/articles/{$id}/publish", $this->withCsrf([
            'published_at' => '2027-01-02T10:30',
        ]));

        $result->assertStatus(302);
        $result->assertRedirect();

        $row = db()->table('articles')->where('id', $id)->get()->getRowArray();
        self::assertSame('published', $row['status']);
        self::assertSame('2027-01-02 10:30:00', $row['published_at'], 'The datetime-local form value normalizes to the command format.');

        $outbox = db()->table('outbox_events')
            ->where('event_name', 'content.article_published')
            ->where('aggregate_id', (string) $id)
            ->get()
            ->getRowArray();
        self::assertNotNull($outbox, 'The publish round-trip rides the transactional outbox.');

        $audit = db()->table('audit_logs')
            ->where('action', 'content.article_published')
            ->where('target_id', $id)
            ->get()
            ->getRowArray();
        self::assertNotNull($audit, 'The publish round-trip is audit-recorded.');
    }

    public function testAdminPublishesWithoutAMomentAndNowIsStamped(): void
    {
        $id = $this->stageArticle('publish-now', '<p>body</p>');

        $this->loginAs('admin');

        $result = $this->post("admin/content/articles/{$id}/publish", $this->withCsrf([]));

        $result->assertStatus(302);
        $result->assertRedirect();

        $row = db()->table('articles')->where('id', $id)->get()->getRowArray();
        self::assertSame('published', $row['status']);
        self::assertNotNull($row['published_at'], 'An empty field publishes NOW (the command contract).');
    }

    public function testAnUnparseablePublicationMomentIsRefusedTypedNeverSilentlyNow(): void
    {
        $id = $this->stageArticle('garbage-moment', '<p>body</p>');

        $this->loginAs('admin');

        $result = $this->post("admin/content/articles/{$id}/publish", $this->withCsrf([
            'published_at' => 'not-a-date',
        ]));

        $result->assertStatus(302);
        self::assertStringContainsString('/admin/content/articles', (string) $result->getRedirectUrl());

        $row = db()->table('articles')->where('id', $id)->get()->getRowArray();
        self::assertSame('draft', $row['status'], 'A scheduling typo must NOT become an immediate publish — the row stays a draft.');
    }

    public function testAdminUnpublishes(): void
    {
        $id = $this->stageArticle('unpublish-me', '<p>body</p>', 'published', '2027-01-02 08:00:00');

        $this->loginAs('admin');

        $result = $this->post("admin/content/articles/{$id}/unpublish", $this->withCsrf([]));

        $result->assertStatus(302);
        $result->assertRedirect();

        $row = db()->table('articles')->where('id', $id)->get()->getRowArray();
        self::assertSame('unpublished', $row['status']);

        $outbox = db()->table('outbox_events')
            ->where('event_name', 'content.article_unpublished')
            ->where('aggregate_id', (string) $id)
            ->get()
            ->getRowArray();
        self::assertNotNull($outbox, 'The unpublish round-trip rides the outbox.');
    }

    public function testADoublePublishAnswersTheTypedFlashNeverA500(): void
    {
        $id = $this->stageArticle('double-publish', '<p>body</p>', 'published', '2027-01-02 08:00:00');

        $this->loginAs('admin');

        $result = $this->post("admin/content/articles/{$id}/publish", $this->withCsrf([]));

        $result->assertStatus(302);
        $result->assertRedirect();
        self::assertStringContainsString('/admin/content/articles', (string) $result->getRedirectUrl());

        $row = db()->table('articles')->where('id', $id)->get()->getRowArray();
        self::assertSame('published', $row['status'], 'The row is untouched by the refused action.');
    }

    public function testADuplicateSlugSurfacesTheTypedRefusalAsAFlash(): void
    {
        $this->stageArticle('same-admin-slug', '<p>one</p>');

        $this->loginAs('admin');

        $result = $this->post('admin/content/articles', $this->withCsrf([
            'slug'      => 'same-admin-slug',
            'title'     => 'Duplicate',
            'body_html' => '<p>dup</p>',
        ]));

        $result->assertStatus(302);
        self::assertStringContainsString('/admin/content/articles', (string) $result->getRedirectUrl());
        self::assertSame(1, db()->table('articles')->where('slug', 'same-admin-slug')->countAllResults(), 'The UNIQUE anchor holds: one row.');
    }

    /**
     * Stage an article row directly (the write commands are covered by
     * their own lanes — this lane drives the HTTP surface).
     */
    private function stageArticle(string $slug, string $sanitizedHtml, string $status = 'draft', ?string $publishedAt = null): int
    {
        $now = '2027-01-02 12:00:00';

        db()->table('users')->insert(['username' => 'bas-' . substr(uniqid('', true), 0, 23)]);
        $authorId = (int) db()->insertID();

        db()->table('articles')->insert([
            'slug'           => $slug,
            'title'          => ucfirst(str_replace('-', ' ', $slug)),
            'sanitized_html' => $sanitizedHtml,
            'status'         => $status,
            'published_at'   => $publishedAt,
            'seo_meta'       => null,
            'author_id'      => $authorId,
            'created_at'     => $now,
            'updated_at'     => $now,
        ]);

        return (int) db()->insertID();
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function withCsrf(array $params): array
    {
        $params[csrf_token()] = csrf_hash();

        return $params;
    }

    /**
     * @todo NEEDS_REVIEW (ADR-0014): Shield 1.2 public API — UserModel::save,
     *       User::addGroup, auth()->login (loginShieldUser seam).
     */
    private function loginAs(string $group): void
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
    }
}
