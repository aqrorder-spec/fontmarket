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
use Modules\Content\Domain\Events\ArticleUnpublished;
use Modules\Content\Domain\Exceptions\ArticleNotFound;
use Modules\Content\Domain\Exceptions\InvalidArticleState;

/**
 * Unpublish a published article (CNT-002's invisibility half — the
 * cached public projection must not outlive the row's own visibility).
 *
 * published_at stays as the HISTORICAL last-publication stamp (the
 * visibility gate is status-driven — an unpublished row is invisible
 * regardless); republishing stamps a fresh moment.
 *
 * The status move, the outbox event and the audit row land inside ONE
 * AtomicTransaction (invariant 15); the repository's updateStatus is
 * the CONDITIONAL write (the TransitionGuard discipline in the WHERE).
 *
 * @covers CNT-002
 */
final class UnpublishArticle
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
    public function handle(ActorContext $actor, int $articleId): Article
    {
        Authorizer::forActor($actor)->requirePermission(Permissions::CONTENT_ARTICLES_MANAGE);

        $article = $this->articles->findById($articleId);

        if ($article === null) {
            throw ArticleNotFound::forId($articleId);
        }

        try {
            TransitionGuard::assert(
                $article->status,
                ArticleStatus::UNPUBLISHED->value,
                ArticleStatus::TRANSITIONS,
                'articles#' . $articleId,
            );
        } catch (InvalidTransitionException $exception) {
            throw InvalidArticleState::fromTransitionFailure($exception);
        }

        AtomicTransaction::run(
            'articles#' . $articleId,
            function () use ($article, $articleId, $actor): void {
                $moved = $this->articles->updateStatus(
                    $articleId,
                    $article->status,
                    ArticleStatus::UNPUBLISHED->value,
                    null,
                    $this->clock->nowString(),
                );

                if (!$moved) {
                    // The row moved under us: re-read, answer the typed
                    // transition refusal — fail-closed, never a silent no-op.
                    $current = $this->articles->findById($articleId);

                    throw InvalidArticleState::forTransition(
                        (string) ($current?->status ?? $article->status),
                        ArticleStatus::UNPUBLISHED->value,
                    );
                }

                // Outbox event shares the unpublish transaction (invariant 15).
                $this->outbox->append(new ArticleUnpublished(
                    $articleId,
                    $article->slug,
                    $actor->userId,
                ));

                $this->audit->record(
                    'content.article_unpublished',
                    'article',
                    $articleId,
                    [
                        'slug'           => $article->slug,
                        'unpublished_by' => $actor->userId,
                        'correlation_id' => $actor->correlationId,
                    ],
                );
            },
        );

        // CNT-002 AFTER commit — the cached public projection must not
        // outlive the row's own visibility; a rollback never drops a
        // live entry.
        CacheAside::invalidate(CacheNamespaces::CONTENT_PAGES);

        return $this->articles->findById($articleId) ?? $article;
    }
}
