<?php

declare(strict_types=1);

namespace Modules\Content\Application\Commands;

use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Cache\CacheAside;
use Common\Cache\CacheNamespaces;
use Common\Contracts\AuditWriterInterface;
use Common\Contracts\OutboxInterface;
use Common\Time\Clock;
use Common\Tx\AtomicTransaction;
use Modules\Content\Domain\ArticleSlug;
use Modules\Content\Domain\ArticleStatus;
use Modules\Content\Domain\Contracts\ArticleRepositoryInterface;
use Modules\Content\Domain\Entities\Article;
use Modules\Content\Domain\Exceptions\InvalidArticleState;
use Modules\Content\Domain\SanitizedHtml;

/**
 * Create a draft article (D05-BUILD-01; CNT-001 write half).
 *
 * The body is SANITIZED AT WRITE — the sanitizer's output is the only
 * form ever persisted (raw input never reaches storage). The insert,
 * and the audit row land inside ONE AtomicTransaction (invariant 15);
 * the UNIQUE(slug) collision answers the typed DuplicateArticleSlug
 * (the repository classifies both CI4 shapes — the A7 recipe).
 *
 * New rows are drafts: publishing is a separate deliberate act
 * (PublishArticle). A future-dated publish is DEC-021-adjacent
 * workflow — NOT invented here.
 *
 * @covers CNT-001
 */
final class CreateArticle
{
    public function __construct(
        private readonly ArticleRepositoryInterface $articles,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @param array{slug?: string, title?: string, body_html?: string, seo_meta?: string|null} $input
     *
     * @throws AuthorizationDeniedException missing content.articles.manage
     * @throws InvalidArticleState         malformed slug/title
     * @throws \Modules\Content\Domain\Exceptions\DuplicateArticleSlug
     */
    public function handle(ActorContext $actor, array $input): Article
    {
        Authorizer::forActor($actor)->requirePermission(Permissions::CONTENT_ARTICLES_MANAGE);

        $slug = ArticleSlug::normalize((string) ($input['slug'] ?? ''));

        ArticleSlug::assertValid($slug);

        $title = trim((string) ($input['title'] ?? ''));

        if ($title === '' || mb_strlen($title) > 191) {
            throw InvalidArticleState::forTitle('non-empty, at most 191 characters.');
        }

        $bodyHtml = (string) ($input['body_html'] ?? '');

        if ($bodyHtml === '') {
            throw InvalidArticleState::forTitle('body_html must not be empty (create with content).');
        }

        $seoMeta = self::normalizeSeoMeta($input['seo_meta'] ?? null);

        $article = new Article(
            $slug,
            $title,
            SanitizedHtml::sanitize($bodyHtml),
            ArticleStatus::DRAFT->value,
            null,
            $seoMeta,
            $actor->userId,
            $this->clock->nowString(),
            $this->clock->nowString(),
        );

        $stored = AtomicTransaction::run(
            'articles#' . $slug,
            function () use ($article, $actor): Article {
                $stored = $this->articles->insert($article);

                $this->audit->record(
                    'content.article_created',
                    'article',
                    (int) ($stored->id ?? 0),
                    [
                        'slug'           => $stored->slug,
                        'title'         => $stored->title,
                        'author_id'      => $stored->authorId,
                        'correlation_id' => $actor->correlationId,
                    ],
                );

                return $stored;
            },
        );

        // CNT-002 AFTER commit — a rollback must never drop a live entry.
        // A draft is invisible on the public read side (nothing to bump),
        // but the bump keeps the discipline uniform across the write set:
        // every content write bumps the namespace after its transaction.
        CacheAside::invalidate(CacheNamespaces::CONTENT_PAGES);

        return $stored;
    }

    /**
     * seo_meta is a TINY title/description JSON envelope ONLY (sitemap/
     * robots/canonical stay staged with DEC-021). Null/blank → NULL;
     * invalid JSON → typed refusal (fail-closed, never silent).
     * Public static: UpdateArticle shares the same envelope shape.
     */
    public static function normalizeSeoMeta(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        if ($trimmed === '') {
            return null;
        }

        $decoded = json_decode($trimmed, true);

        if (!is_array($decoded)) {
            throw InvalidArticleState::forTitle('seo_meta must be a JSON object (title/description).');
        }

        return json_encode($decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
