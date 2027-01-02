<?php

declare(strict_types=1);

namespace Modules\Content\Config;

use Modules\Content\Application\Commands\CreateArticle;
use Modules\Content\Application\Commands\PublishArticle;
use Modules\Content\Application\Commands\UnpublishArticle;
use Modules\Content\Application\Commands\UpdateArticle;
use Modules\Content\Application\Queries\AdminArticleQuery;
use Modules\Content\Application\Queries\PublishedArticleQuery;
use Modules\Content\Domain\Contracts\ArticleRepositoryInterface;
use Modules\Content\Infrastructure\Repositories\DatabaseArticleRepository;

/**
 * Content module services (D05-BUILD-01, 2027-01-02; SCOPE-D05
 * RATIFIED MVP_REQUIRED; DEC-021's editorial policy halves stay OPEN).
 *
 * register() is invoked once at pre_system by app/Config/Services::
 * registerModules(). The module only EMITS
 * 'content.article_published'/'content.article_unpublished' in this
 * slice — no inbound subscription exists yet, so register() registers
 * nothing on the dispatcher (the Catalog precedent for an emit-only
 * module).
 *
 * The HTTP surface is PUBLIC READ ONLY (/blog, /blog/(:slug) —
 * storefront posture); the write surface is the command API gated on
 * CONTENT_ARTICLES_MANAGE (the admin HTTP surface rides a later
 * batch — recorded in docs/plans/2027-01-02-d05-content-mvp-build.md
 * §1, never silently dropped).
 */
final class Services
{
    /** @var array<string, mixed> */
    private static array $shared = [];

    public static function register(): void
    {
        // Emit-only module: no dispatcher subscriptions in this slice.
    }

    private static function shared(string $key, bool $getShared, callable $factory): mixed
    {
        if (! $getShared) {
            return $factory();
        }

        if (! array_key_exists($key, self::$shared)) {
            self::$shared[$key] = $factory();
        }

        return self::$shared[$key];
    }

    public static function articleRepository(bool $getShared = true): ArticleRepositoryInterface
    {
        return self::shared(__FUNCTION__, $getShared, static function (): ArticleRepositoryInterface {
            return new DatabaseArticleRepository();
        });
    }

    public static function createArticle(bool $getShared = true): CreateArticle
    {
        return self::shared(__FUNCTION__, $getShared, static function (): CreateArticle {
            return new CreateArticle(
                self::articleRepository(),
                service('auditWriter'),
                service('clock'),
            );
        });
    }

    public static function updateArticle(bool $getShared = true): UpdateArticle
    {
        return self::shared(__FUNCTION__, $getShared, static function (): UpdateArticle {
            return new UpdateArticle(
                self::articleRepository(),
                service('auditWriter'),
                service('clock'),
            );
        });
    }

    public static function publishArticle(bool $getShared = true): PublishArticle
    {
        return self::shared(__FUNCTION__, $getShared, static function (): PublishArticle {
            return new PublishArticle(
                self::articleRepository(),
                service('outbox'),
                service('auditWriter'),
                service('clock'),
            );
        });
    }

    public static function unpublishArticle(bool $getShared = true): UnpublishArticle
    {
        return self::shared(__FUNCTION__, $getShared, static function (): UnpublishArticle {
            return new UnpublishArticle(
                self::articleRepository(),
                service('outbox'),
                service('auditWriter'),
                service('clock'),
            );
        });
    }

    public static function publishedArticleQuery(bool $getShared = true): PublishedArticleQuery
    {
        return self::shared(__FUNCTION__, $getShared, static function (): PublishedArticleQuery {
            return new PublishedArticleQuery(
                self::articleRepository(),
                service('clock'),
            );
        });
    }

    /**
     * The admin listing (D05-BUILD-02) — NOT cached (the curation
     * surface sees fresh rows; only public reads ride content.pages).
     */
    public static function adminArticleQuery(bool $getShared = true): AdminArticleQuery
    {
        return self::shared(__FUNCTION__, $getShared, static function (): AdminArticleQuery {
            return new AdminArticleQuery(
                self::articleRepository(),
            );
        });
    }
}
