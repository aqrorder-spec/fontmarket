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
use Common\State\InvalidTransitionException;
use Common\State\TransitionGuard;
use Common\Time\Clock;
use Common\Tx\AtomicTransaction;
use Modules\Content\Domain\ArticleStatus;
use Modules\Content\Domain\Contracts\ArticleRepositoryInterface;
use Modules\Content\Domain\Entities\Article;
use Modules\Content\Domain\Events\ArticlePublished;
use Modules\Content\Domain\Exceptions\ArticleNotFound;
use Modules\Content\Domain\Exceptions\InvalidArticleState;

/**
 * Publish an article (CNT-001 deterministic publishing half).
 *
 * The status move, the outbox event and the audit row land inside ONE
 * AtomicTransaction (invariant 15 — the SuspendProduct recipe). The
 * repository's updateStatus is the CONDITIONAL write (the TransitionGuard
 * discipline in the WHERE): a concurrent move answers false, never a
 * wrong-state overwrite.
 *
 * published_at is operator-supplied; NULL = now (the Clock). The READ
 * side resolves visibility as status='published' AND published_at <=
 * NOW() — a FUTURE-dated published_at is the deterministic scheduled
 * publish (the SSOT gate §12's own wording), NOT a distinct workflow
 * state (that is DEC-021, staged).
 *
 * @covers CNT-001 CNT-002
 */
final class PublishArticle
{
    public function __construct(
        private readonly ArticleRepositoryInterface $articles,
        private readonly OutboxInterface $outbox,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @throws AuthorizationDeniedException missing content.articles.manage
     * @throws ArticleNotFound             unknown article id
     * @throws InvalidArticleState         the transition is not allowed
     */
    public function handle(ActorContext $actor, int $articleId, ?string $publishedAt = null): Article
    {
        Authorizer::forActor($actor)->requirePermission(Permissions::CONTENT_ARTICLES_MANAGE);

        $article = $this->articles->findById($articleId);

        if ($article === null) {
            throw ArticleNotFound::forId($articleId);
        }

        try {
            TransitionGuard::assert(
                $article->status,
                ArticleStatus::PUBLISHED->value,
                ArticleStatus::TRANSITIONS,
                'articles#' . $articleId,
            );
        } catch (InvalidTransitionException $exception) {
            throw InvalidArticleState::fromTransitionFailure($exception);
        }

        $publishedAt = self::normalizeDateTime($publishedAt) ?? $this->clock->nowString();

        AtomicTransaction::run(
            'articles#' . $articleId,
            function () use ($article, $articleId, $publishedAt, $actor): void {
                $moved = $this->articles->updateStatus(
                    $articleId,
                    $article->status,
                    ArticleStatus::PUBLISHED->value,
                    $publishedAt,
                    $this->clock->nowString(),
                );

                if (!$moved) {
                    // The row moved under us (concurrent publish/unpublish):
                    // re-read and answer the typed transition refusal —
                    // fail-closed, never a silent no-op success.
                    $current = $this->articles->findById($articleId);

                    throw InvalidArticleState::forTransition(
                        (string) ($current?->status ?? $article->status),
                        ArticleStatus::PUBLISHED->value,
                    );
                }

                // Outbox event shares the publish transaction (invariant 15).
                $this->outbox->append(new ArticlePublished(
                    $articleId,
                    $article->slug,
                    $publishedAt,
                    $actor->userId,
                ));

                $this->audit->record(
                    'content.article_published',
                    'article',
                    $articleId,
                    [
                        'slug'           => $article->slug,
                        'published_at'   => $publishedAt,
                        'author_id'      => $actor->userId,
                        'correlation_id' => $actor->correlationId,
                    ],
                );
            },
        );

        // CNT-002 AFTER commit — the published projection must appear on
        // the public read side immediately; a rollback never drops a live
        // entry.
        CacheAside::invalidate(CacheNamespaces::CONTENT_PAGES);

        return $this->articles->findById($articleId) ?? $article;
    }

    private static function normalizeDateTime(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim($value);

        if ($value === '') {
            return null;
        }

        $parsed = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $value);

        return $parsed === false ? null : $parsed->format('Y-m-d H:i:s');
    }
}
