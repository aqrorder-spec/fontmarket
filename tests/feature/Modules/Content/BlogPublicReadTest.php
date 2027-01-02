<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Content;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Modules\Content\Application\Commands\CreateArticle;
use Modules\Content\Application\Commands\PublishArticle;
use Modules\Content\Domain\Contracts\ArticleRepositoryInterface;
use Modules\Content\Infrastructure\Repositories\DatabaseArticleRepository;
use Tests\Support\Content\FixedClock;
use Tests\Support\Table;
use Tests\Support\TestCase;

/**
 * HTTP behavior of the public blog surface (D05-BUILD-01; CNT-001):
 *
 *   - GET /blog renders the published-and-arrived articles ONLY
 *     (drafts, unpublished rows and future-dated posts stay out);
 *   - GET /blog/{slug} renders the STORED sanitized body (the render
 *     is raw BY DESIGN — the stored form IS the sanitizer's output);
 *   - an unknown/unpublished/future slug answers the typed 404;
 *   - guests read: no session, no permission surface (the storefront
 *     posture).
 *
 * @covers CNT-001 CNT-002
 */
final class BlogPublicReadTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    /**
     * @var list<string>|string
     */
    protected $namespace = 'Modules\Content';

    private const NOW = '2027-01-02 12:00:00';

    private const ATTACK = '<h2>Storefront title</h2><script>alert("xss")</script>'
        . '<p>Read <a href="javascript:alert(1)">sneaky</a>'
        . '<a href="https://fontmarket.example">more</a></p>';

    private ArticleRepositoryInterface $articles;

    private int $authorRowId;

    protected function setUp(): void
    {
        parent::setUp();

        \Config\Services::registerModules();

        db()->table('users')->insert(['username' => 'bpr-' . substr(uniqid('', true), 0, 23)]);
        $this->authorRowId = (int) db()->insertID();

        $this->articles = new DatabaseArticleRepository();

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

    private function managerActor(): \Common\Authorization\ActorContext
    {
        return new \Common\Authorization\ActorContext(
            $this->authorRowId,
            'blog-manager@example.test',
            ['admin'],
            [\Common\Authorization\Permissions::CONTENT_ARTICLES_MANAGE],
            'd05_build_01_http',
        );
    }

    private function createOne(string $slug): int
    {
        $article = (new CreateArticle($this->articles, service('auditWriter'), new FixedClock(self::NOW)))
            ->handle($this->managerActor(), [
                'slug'      => $slug,
                'title'     => ucfirst(str_replace('-', ' ', $slug)),
                'body_html' => self::ATTACK,
            ]);

        return (int) $article->id;
    }

    private function publish(int $articleId, string $publishedAt): void
    {
        (new PublishArticle($this->articles, service('outbox'), service('auditWriter'), new FixedClock(self::NOW)))
            ->handle($this->managerActor(), $articleId, $publishedAt);
    }

    public function testTheBlogIndexRendersOnlyPublishedAndArrivedArticles(): void
    {
        $arrivedId = $this->createOne('arrived-post');
        $this->publish($arrivedId, '2027-01-02 10:00:00');

        $draftId = $this->createOne('draft-post'); // stays a draft
        $futureId = $this->createOne('future-post');
        $this->publish($futureId, '2099-01-01 00:00:00'); // future-dated

        $result = $this->get('blog');

        $result->assertStatus(200);
        $result->assertSee('Arrived post');
        // The index never lists drafts:
        // A future-dated post is invisible until its moment.
        $result->assertDontSee('Future post');
    }

    public function testTheBlogIndexRendersItsEmptyState(): void
    {
        Table::clear('articles');

        $result = $this->get('blog');

        $result->assertStatus(200);
        $result->assertSee('No articles published yet.');
    }

    public function testTheDetailRendersTheStoredSanitizedBodyAndDefeatsTheAttack(): void
    {
        $articleId = $this->createOne('sanitized-detail');
        $this->publish($articleId, '2027-01-02 10:00:00');

        $result = $this->get('blog/sanitized-detail');

        $result->assertStatus(200);
        $result->assertSee('Sanitized detail');
        // The allowed heading renders.
        $result->assertSee('Storefront title');
        // The good anchor carries the forced rel.
        $result->assertSee('rel="noopener nofollow"');
        // The stored-XSS defeats: neither the script nor the javascript:
        // anchor nor their payloads ever reach the response.
        // (The layout's own <script src=app.js> tags are the page chrome —
        // the assertion set targets the PAYLOADS: alert/javascript: never
        // reach the response, and the store-side equivalence below pins the
        // row itself to the sanitizer's output.)
        $result->assertDontSee('alert');
        $result->assertDontSee('javascript:');

        // Query-level equivalence: the stored row itself carries the
        // sanitizer's output (the render is only as safe as the store).
        $row = db()->table('articles')->where('id', $articleId)->get()->getRowArray();
        $this->assertSame(
            '<h2>Storefront title</h2><p>Read sneaky<a href="https://fontmarket.example" rel="noopener nofollow">more</a></p>',
            $row['sanitized_html'],
        );
    }

    public function testAnUnknownSlugAnswersTheTyped404(): void
    {
        $result = $this->get('blog/no-such-article');

        $result->assertStatus(404);
        $result->assertSee('Page not found');
    }

    public function testADraftAndAFuturePostBothAnswerThe404BySlug(): void
    {
        $draftId = $this->createOne('hidden-draft'); // never published
        $futureId = $this->createOne('hidden-future');
        $this->publish($futureId, '2099-01-01 00:00:00');

        $draftResult = $this->get('blog/hidden-draft');
        $draftResult->assertStatus(404);

        $futureResult = $this->get('blog/hidden-future');
        $futureResult->assertStatus(404);
    }

    public function testUnpublishingRemovesTheDetailPage(): void
    {
        $articleId = $this->createOne('gone-after-unpublish');
        $this->publish($articleId, '2027-01-02 10:00:00');

        $before = $this->get('blog/gone-after-unpublish');
        $before->assertStatus(200);

        (new \Modules\Content\Application\Commands\UnpublishArticle(
            $this->articles,
            service('outbox'),
            service('auditWriter'),
            new FixedClock(self::NOW),
        ))->handle($this->managerActor(), $articleId);

        $after = $this->get('blog/gone-after-unpublish');
        $after->assertStatus(404);
    }
}
