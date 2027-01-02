<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Content;

use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Permissions;
use Modules\Content\Application\Commands\CreateArticle;
use Modules\Content\Application\Commands\PublishArticle;
use Modules\Content\Application\Commands\UnpublishArticle;
use Modules\Content\Application\Commands\UpdateArticle;
use Modules\Content\Application\Queries\PublishedArticleQuery;
use Modules\Content\Domain\Contracts\ArticleRepositoryInterface;
use Modules\Content\Domain\Entities\Article;
use Modules\Content\Domain\Exceptions\ArticleNotFound;
use Modules\Content\Domain\Exceptions\DuplicateArticleSlug;
use Modules\Content\Domain\Exceptions\InvalidArticleState;
use Modules\Content\Infrastructure\Repositories\DatabaseArticleRepository;
use Tests\Support\Content\FixedClock;
use Tests\Support\Table;
use Tests\Support\TestCase;

/**
 * D05-BUILD-01 (CNT-001/CNT-002): the article commands' own lanes —
 *
 *   - the RBAC gate (fail-closed; nothing lands);
 *   - create: the stored body IS the sanitizer's output + the audit row;
 *   - publish: the row's status/published_at + the outbox event + the
 *     audit row, all inside ONE transaction; the deterministic visibility
 *     gate (a future-dated published_at is invisible until its moment);
 *   - unpublish: the inverse + its own event;
 *   - the slug UNIQUE collision's typed refusal (the thrown arm — the
 *     silent arm is the MySQL race sibling, ArticleSlugRaceTest);
 *   - update: re-sanitization on the UPDATE path too;
 *   - the transition refusals are typed, never a 500.
 *
 * @covers CNT-001 CNT-002
 */
final class ArticleCommandLaneTest extends TestCase
{
    private const NOW = '2027-01-02 12:00:00';

    private const ATTACK = '<h2>Hi</h2><script>alert(1)</script>'
        . '<p>Read <a href="javascript:alert(1)">sneaky</a>'
        . '<a href="https://fontmarket.example">more</a></p>';

    private ArticleRepositoryInterface $articles;

    private CreateArticle $create;

    private UpdateArticle $update;

    private PublishArticle $publish;

    private UnpublishArticle $unpublish;

    private int $authorRowId;

    private int $plainUserId;

    protected function setUp(): void
    {
        parent::setUp();

        // The standing harness gap (the OutboxReplayTest precedent): the
        // unit harness never registers the module services, so the real
        // outbox/auditWriter cannot resolve without this.
        \Config\Services::registerModules();

        // A real users row for both actors — author_id is FK-bound to
        // users (RESTRICT) and the MySQL CI lane enforces the FK.
        db()->table('users')->insert(['username' => 'cta-' . substr(uniqid('', true), 0, 23)]);
        $this->authorRowId = (int) db()->insertID();
        db()->table('users')->insert(['username' => 'ctp-' . substr(uniqid('', true), 0, 23)]);
        $this->plainUserId = (int) db()->insertID();

        $this->articles = new DatabaseArticleRepository();
        $this->create   = new CreateArticle($this->articles, service('auditWriter'), new FixedClock(self::NOW));
        $this->update   = new UpdateArticle($this->articles, service('auditWriter'), new FixedClock(self::NOW));
        $this->publish  = new PublishArticle($this->articles, service('outbox'), service('auditWriter'), new FixedClock(self::NOW));
        $this->unpublish = new UnpublishArticle($this->articles, service('outbox'), service('auditWriter'), new FixedClock(self::NOW));

        Table::clear('articles');
        Table::clear('notification_attempts');
        Table::clear('outbox_events');
        Table::clear('audit_logs');
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        Table::clear('articles');
        Table::clear('notification_attempts');
        Table::clear('outbox_events');
        Table::clear('audit_logs');
    }

    private function managerActor(): ActorContext
    {
        return new ActorContext(
            $this->authorRowId,
            'content-manager@example.test',
            ['admin'],
            [Permissions::CONTENT_ARTICLES_MANAGE],
            'd05_build_01',
        );
    }

    private function plainActor(): ActorContext
    {
        return new ActorContext(
            $this->plainUserId,
            'content-plain@example.test',
            ['buyer'],
            [],
            'd05_build_01',
        );
    }

    private function createOne(string $slug = 'first-post'): Article
    {
        return $this->create->handle(
            $this->managerActor(),
            [
                'slug'      => $slug,
                'title'     => 'First post',
                'body_html' => self::ATTACK,
            ],
        );
    }

    public function testCreateStoresTheSanitizersOutputNeverTheRawInput(): void
    {
        $article = $this->createOne();

        $row = db()->table('articles')->where('id', $article->id)->get()->getRowArray();

        $this->assertSame(
            '<h2>Hi</h2><p>Read sneaky<a href="https://fontmarket.example" rel="noopener nofollow">more</a></p>',
            $row['sanitized_html'],
            'The stored body is the sanitizer\'s output — the raw attack never persists.',
        );
        $this->assertSame('draft', $row['status']);
        $this->assertNull($row['published_at']);
        $this->assertSame($this->authorRowId, (int) $row['author_id']);

        $audit = db()->table('audit_logs')
            ->where('action', 'content.article_created')
            ->where('target_id', $article->id)
            ->get()
            ->getRowArray();

        $this->assertNotNull($audit, 'Create lands its audit row.');
        $this->assertSame('article', $audit['target_type']);
        $context = json_decode((string) $audit['context'], true);
        $this->assertSame('d05_build_01', $context['correlation_id']);
    }

    public function testTheGateIsRealAnActorWithoutThePermissionIsRefusedAndNothingLands(): void
    {
        try {
            $this->create->handle(
                $this->plainActor(),
                ['slug' => 'denied', 'title' => 'Denied', 'body_html' => '<p>x</p>'],
            );
            $this->fail('The plain actor must be refused.');
        } catch (AuthorizationDeniedException $refused) {
            $this->assertStringContainsString('content.articles.manage', $refused->getMessage());
        }

        $this->assertSame(0, db()->table('articles')->countAllResults());
        $this->assertSame(0, db()->table('audit_logs')->where('action', 'content.article_created')->countAllResults());
    }

    public function testTheSlugUniqueCollisionAnswersTheTypedRefusal(): void
    {
        $this->createOne('same-slug');

        try {
            $this->createOne('same-slug');
            $this->fail('The duplicate slug must be refused.');
        } catch (DuplicateArticleSlug $duplicate) {
            $this->assertStringContainsString('same-slug', $duplicate->getMessage());
        }

        $this->assertSame(1, db()->table('articles')->where('slug', 'same-slug')->countAllResults(), 'The UNIQUE anchor holds: one row.');
    }

    public function testPublishLandsTheRowTheEventAndTheAuditInOneTransactionAndTheGateIsDeterministic(): void
    {
        $article = $this->createOne('published-one');

        $published = $this->publish->handle($this->managerActor(), (int) $article->id, '2027-01-02 10:00:00');

        $this->assertSame('published', $published->status);

        $row = db()->table('articles')->where('id', $article->id)->get()->getRowArray();
        $this->assertSame('published', $row['status']);
        $this->assertSame('2027-01-02 10:00:00', $row['published_at']);

        $outbox = db()->table('outbox_events')
            ->where('event_name', 'content.article_published')
            ->where('aggregate_id', (string) $article->id)
            ->get()
            ->getRowArray();

        $this->assertNotNull($outbox, 'Publish rides the transactional outbox (invariant 15).');
        $this->assertSame('pending', $outbox['status']);
        $this->assertSame('content', $outbox['source_module']);
        $payload = json_decode((string) $outbox['payload'], true);
        $this->assertSame('published-one', $payload['slug']);
        $this->assertSame('2027-01-02 10:00:00', $payload['published_at']);
        $this->assertSame($this->authorRowId, $payload['published_by']);

        $audit = db()->table('audit_logs')
            ->where('action', 'content.article_published')
            ->where('target_id', $article->id)
            ->get()
            ->getRowArray();
        $this->assertNotNull($audit, 'Publish lands its audit row.');

        // The deterministic gate on the READ side: the repository's own
        // selector answers published-only + published_at <= asOf.
        $this->assertNotNull($this->articles->findVisibleBySlug('published-one', '2027-01-02 12:00:00'));
        $this->assertNull($this->articles->findVisibleBySlug('published-one', '2027-01-02 09:59:59'), 'Before the moment: invisible (the gate is in the WHERE, not a cron).');
    }

    public function testAFutureDatedPublishIsInvisibleUntilItsMoment(): void
    {
        $article = $this->createOne('scheduled-one');

        // The deterministic scheduled publish: status published, moment in
        // the future (the SSOT gate §12's own wording).
        $this->publish->handle($this->managerActor(), (int) $article->id, '2099-01-01 00:00:00');

        $this->assertNull(
            $this->articles->findVisibleBySlug('scheduled-one', '2027-01-02 12:00:00'),
            'A future-dated published row stays invisible until its moment.',
        );

        $visible = $this->articles->listVisible(500, '2027-01-02 12:00:00');
        $this->assertSame([], $visible, 'The list selector carries the same deterministic gate.');
    }

    public function testUnpublishFlipsInvisibilityWithItsOwnEventAndAudit(): void
    {
        $article = $this->createOne('unpublish-me');
        $this->publish->handle($this->managerActor(), (int) $article->id);
        $this->assertNotNull($this->articles->findVisibleBySlug('unpublish-me', self::NOW));

        $unpublished = $this->unpublish->handle($this->managerActor(), (int) $article->id);

        $this->assertSame('unpublished', $unpublished->status);
        $this->assertNull($this->articles->findVisibleBySlug('unpublish-me', self::NOW), 'Unpublished is invisible regardless of published_at.');

        $outbox = db()->table('outbox_events')
            ->where('event_name', 'content.article_unpublished')
            ->where('aggregate_id', (string) $article->id)
            ->get()
            ->getRowArray();

        $this->assertNotNull($outbox, 'Unpublish rides the transactional outbox.');
        $payload = json_decode((string) $outbox['payload'], true);
        $this->assertSame('unpublish-me', $payload['slug']);

        $audit = db()->table('audit_logs')
            ->where('action', 'content.article_unpublished')
            ->where('target_id', $article->id)
            ->get()
            ->getRowArray();
        $this->assertNotNull($audit, 'Unpublish lands its audit row.');
    }

    public function testRepublishStampsAFreshMoment(): void
    {
        $article = $this->createOne('round-trip');
        $this->publish->handle($this->managerActor(), (int) $article->id, '2027-01-02 10:00:00');
        $this->unpublish->handle($this->managerActor(), (int) $article->id);

        $again = $this->publish->handle($this->managerActor(), (int) $article->id, '2027-01-02 11:30:00');

        $this->assertSame('published', $again->status);
        $this->assertSame('2027-01-02 11:30:00', $again->publishedAt, 'Republishing stamps the fresh moment.');

        // Two publish events in the outbox for the one article (the
        // lifecycle is fully recorded).
        $count = db()->table('outbox_events')
            ->where('event_name', 'content.article_published')
            ->where('aggregate_id', (string) $article->id)
            ->countAllResults();
        $this->assertSame(2, $count);
    }

    public function testTheTransitionRefusalsAreTyped(): void
    {
        $article = $this->createOne('transition-guards');

        // A draft cannot be unpublished (no published history yet).
        try {
            $this->unpublish->handle($this->managerActor(), (int) $article->id);
            $this->fail('Unpublishing a draft must be refused.');
        } catch (InvalidArticleState $refused) {
            $this->assertStringContainsString('draft -> unpublished', $refused->getMessage());
        }

        $this->publish->handle($this->managerActor(), (int) $article->id);

        // A published row cannot be published again.
        try {
            $this->publish->handle($this->managerActor(), (int) $article->id);
            $this->fail('Publishing a published row must be refused.');
        } catch (InvalidArticleState $refused) {
            $this->assertStringContainsString('published -> published', $refused->getMessage());
        }
    }

    public function testUnknownArticleIdsAnswerTheTypedNotFound(): void
    {
        try {
            $this->publish->handle($this->managerActor(), 999999999);
            $this->fail('An unknown id must answer typed.');
        } catch (ArticleNotFound $notFound) {
            $this->assertStringContainsString('999999999', $notFound->getMessage());
        }
    }

    public function testUpdateReSanitizesTheBodyOnTheUpdatePath(): void
    {
        $article = $this->createOne('update-me');

        $updated = $this->update->handle($this->managerActor(), (int) $article->id, [
            'title'     => 'Updated title',
            'body_html' => '<p>safe</p><script>document.location="https://evil.example"</script>',
        ]);

        $row = db()->table('articles')->where('id', $article->id)->get()->getRowArray();

        $this->assertSame('Updated title', $row['title']);
        $this->assertSame('<p>safe</p>', $row['sanitized_html'], 'The UPDATE path re-sanitizes — a raw body never lands via update either.');

        $audit = db()->table('audit_logs')
            ->where('action', 'content.article_updated')
            ->where('target_id', $article->id)
            ->get()
            ->getRowArray();
        $this->assertNotNull($audit, 'Update lands its audit row.');

        $this->assertSame($updated->title, 'Updated title');
    }

    public function testUpdateRefusesToMutateTheSlug(): void
    {
        $article = $this->createOne('immutable-slug');

        // The slug is immutable through UpdateArticle (its mutability is
        // not even an input: the command simply has no slug field — the
        // assertion pins that absence, a redirect/canonical policy for a
        // mutating slug is DEC-021, staged).
        $row = db()->table('articles')->where('id', $article->id)->get()->getRowArray();
        $this->assertSame('immutable-slug', $row['slug']);

        $this->update->handle($this->managerActor(), (int) $article->id, ['title' => 'New title']);

        $row = db()->table('articles')->where('id', $article->id)->get()->getRowArray();
        $this->assertSame('immutable-slug', $row['slug'], 'The slug never moves through UpdateArticle.');
        $this->assertSame('New title', $row['title']);
    }

    public function testThePublicQuerySeesOnlyVisibleArticles(): void
    {
        $query = new PublishedArticleQuery($this->articles, new FixedClock(self::NOW));

        $this->assertSame([], $query->listPublished(), 'Empty blog: nothing published yet.');

        $first  = $this->createOne('a-first');
        $second = $this->createOne('b-second');
        $third  = $this->createOne('c-third');

        $this->publish->handle($this->managerActor(), (int) $first->id, '2027-01-02 10:00:00');
        // b-second stays a draft; c-third is published in the future.
        $this->publish->handle($this->managerActor(), (int) $third->id, '2099-01-01 00:00:00');

        $cards = $query->listPublished();

        $this->assertCount(1, $cards, 'Only the published-and-arrived article is visible.');
        $this->assertSame('a-first', $cards[0]['slug']);
        $this->assertSame('First post', $cards[0]['title']);

        $this->assertNotNull($query->findBySlug('a-first'));
        $this->assertNull($query->findBySlug('b-second'), 'A draft is invisible by slug.');
        $this->assertNull($query->findBySlug('c-third'), 'A future-dated publish is invisible by slug.');
        $this->assertNull($query->findBySlug('never-created'), 'An unknown slug answers null (never a 500).');
    }
}
