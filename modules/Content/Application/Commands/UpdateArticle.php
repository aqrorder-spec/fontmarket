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
use Common\Time\Clock;
use Common\Tx\AtomicTransaction;
use Modules\Content\Domain\Contracts\ArticleRepositoryInterface;
use Modules\Content\Domain\Entities\Article;
use Modules\Content\Domain\Exceptions\ArticleNotFound;
use Modules\Content\Domain\Exceptions\InvalidArticleState;
use Modules\Content\Domain\SanitizedHtml;

/**
 * Update an article's content (title/body/seo_meta) — the CNT-001
 * re-sanitize + CNT-002 invalidation halves together.
 *
 * The slug and the lifecycle status are IMMUTABLE here: the slug is the
 * public URL identity (mutating it breaks published URLs — a redirect/
 * canonical policy is DEC-021 SEO ownership, staged); the status moves
 * through PublishArticle/UnpublishArticle only. Both refusals are
 * typed, never silent.
 *
 * The sanitizer runs AGAIN on update — the stored MEDIUMTEXT only ever
 * holds the sanitizer's OUTPUT (a historical row can never smuggle raw
 * input past a re-write).
 *
 * @covers CNT-001 CNT-002
 */
final class UpdateArticle
{
    public function __construct(
        private readonly ArticleRepositoryInterface $articles,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @param array{title?: string, body_html?: string, seo_meta?: string|null} $input
     *
     * @throws AuthorizationDeniedException missing content.articles.manage
     * @throws ArticleNotFound             unknown article id
     * @throws InvalidArticleState         malformed title/body/seo_meta
     */
    public function handle(ActorContext $actor, int $articleId, array $input): Article
    {
        Authorizer::forActor($actor)->requirePermission(Permissions::CONTENT_ARTICLES_MANAGE);

        $article = $this->articles->findById($articleId);

        if ($article === null) {
            throw ArticleNotFound::forId($articleId);
        }

        $title = trim((string) ($input['title'] ?? $article->title));

        if ($title === '' || mb_strlen($title) > 191) {
            throw InvalidArticleState::forTitle('non-empty, at most 191 characters.');
        }

        $bodyHtml = (string) ($input['body_html'] ?? $article->sanitizedHtml);

        if ($bodyHtml === '') {
            throw InvalidArticleState::forTitle('body_html must not be empty.');
        }

        $seoMeta = array_key_exists('seo_meta', $input)
            ? CreateArticle::normalizeSeoMeta($input['seo_meta'])
            : $article->seoMeta;

        $sanitized = SanitizedHtml::sanitize($bodyHtml);

        AtomicTransaction::run(
            'articles#' . $articleId,
            function () use ($articleId, $article, $title, $sanitized, $seoMeta, $actor): void {
                $this->articles->updateContent(
                    $articleId,
                    $title,
                    $sanitized,
                    $seoMeta,
                    $this->clock->nowString(),
                );

                $this->audit->record(
                    'content.article_updated',
                    'article',
                    $articleId,
                    [
                        'slug'           => $article->slug,
                        'author_id'      => $actor->userId,
                        'correlation_id' => $actor->correlationId,
                    ],
                );
            },
        );

        // CNT-002 AFTER commit — a published article's cached projection
        // must never outlive its own update.
        CacheAside::invalidate(CacheNamespaces::CONTENT_PAGES);

        $updated = $this->articles->findById($articleId);

        return $updated ?? $article;
    }
}
