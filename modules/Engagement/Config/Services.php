<?php

declare(strict_types=1);

namespace Modules\Engagement\Config;

use Modules\Engagement\Application\Commands\AddWishlistItem;
use Modules\Engagement\Application\Commands\CreateWishlist;
use Modules\Engagement\Application\Commands\DeleteOwnReview;
use Modules\Engagement\Application\Commands\ModerateReview;
use Modules\Engagement\Application\Commands\ModerateReviewReport;
use Modules\Engagement\Application\Commands\RemoveWishlistItem;
use Modules\Engagement\Application\Commands\ReportReview;
use Modules\Engagement\Application\Commands\SubmitReview;
use Modules\Engagement\Application\Commands\UpdateOwnReview;
use Modules\Engagement\Application\Commands\UpdateWishlistVisibility;
use Modules\Engagement\Application\Contracts\ReviewEligibilityQueryInterface;
use Modules\Engagement\Application\Contracts\ReviewQueryInterface;
use Modules\Engagement\Application\Contracts\WishlistQueryInterface;
use Modules\Engagement\Application\Queries\AdminReviewQuery;
use Modules\Engagement\Application\Queries\ReviewQuery;
use Modules\Engagement\Application\Queries\WishlistQuery;
use Modules\Engagement\Domain\Contracts\ReviewReportRepositoryInterface;
use Modules\Engagement\Domain\Contracts\ReviewRepositoryInterface;
use Modules\Engagement\Domain\Contracts\WishlistRepositoryInterface;
use Modules\Engagement\Infrastructure\LicenseReviewEligibilityQuery;
use Modules\Engagement\Infrastructure\Models\ReviewModel;
use Modules\Engagement\Infrastructure\Models\ReviewReportModel;
use Modules\Engagement\Infrastructure\Models\WishlistItemModel;
use Modules\Engagement\Infrastructure\Models\WishlistModel;
use Modules\Engagement\Infrastructure\Repositories\DatabaseReviewReportRepository;
use Modules\Engagement\Infrastructure\Repositories\DatabaseReviewRepository;
use Modules\Engagement\Infrastructure\Repositories\DatabaseWishlistRepository;

/**
 * Engagement module service registration (PRD v2.2 §6.11 ENG; activated
 * per ADR-0026 2026-12-23), invoked once at pre_system by
 * app\Config\Services::registerModules().
 *
 * register() registers shared factories only (Promotion module
 * pattern): the module has NO inbound domain-event subscriptions — it
 * exposes its buyer/moderation surfaces plus two cross-module READ
 * dependencies resolved through the frozen seams:
 *   - review eligibility -> License EntitlementQueryInterface
 *     (Modules\License\Config\Services::entitlementQuery, bridged by
 *     Infrastructure\LicenseReviewEligibilityQuery);
 *   - wishlist product cards -> Catalog PublishedProductQueryInterface
 *     (Modules\Catalog\Config\Services::publicCatalogQuery; module
 *     registration order guarantees both providers exist).
 *
 * Cache policy: the module is a SOURCE OF TRUTH (owns reviews/
 * wishlists/review_reports — moderation evidence) and deliberately
 * carries NO cache tokens (enforced by NoCacheInSourceOfTruthModulesTest,
 * Engagement added to the guard list).
 *
 * @covers ENG-001 ENG-002 ENG-003 ENG-004 ENG-005
 */
final class Services
{
    /** @var array<string, \Closure(): object> lazy factories by service name */
    private static array $factories = [];

    /** @var array<string, object> resolved shared instances */
    private static array $shared = [];

    public static function register(): void
    {
        self::factory(
            'reviewRepository',
            static fn (): ReviewRepositoryInterface => new DatabaseReviewRepository(new ReviewModel()),
        );

        self::factory(
            'reviewReportRepository',
            static fn (): ReviewReportRepositoryInterface => new DatabaseReviewReportRepository(new ReviewReportModel()),
        );

        self::factory(
            'wishlistRepository',
            static fn (): WishlistRepositoryInterface => new DatabaseWishlistRepository(
                new WishlistModel(),
                new WishlistItemModel(),
            ),
        );

        self::factory(
            'reviewEligibilityQuery',
            static fn (): ReviewEligibilityQueryInterface => new LicenseReviewEligibilityQuery(),
        );

        self::factory(
            'reviewQuery',
            static fn (): ReviewQueryInterface => new ReviewQuery(
                self::reviewRepository(),
            ),
        );

        self::factory(
            'wishlistQuery',
            static fn (): WishlistQueryInterface => new WishlistQuery(
                self::wishlistRepository(),
                \Modules\Catalog\Config\Services::publicCatalogQuery(),
            ),
        );

        self::factory(
            'adminReviewQuery',
            static fn (): AdminReviewQuery => new AdminReviewQuery(
                self::reviewRepository(),
                self::reviewReportRepository(),
            ),
        );

        self::factory(
            'submitReview',
            static fn (): SubmitReview => new SubmitReview(
                self::reviewRepository(),
                self::reviewEligibilityQuery(),
                service('auditWriter'),
            ),
        );

        self::factory(
            'updateOwnReview',
            static fn (): UpdateOwnReview => new UpdateOwnReview(
                self::reviewRepository(),
                service('auditWriter'),
            ),
        );

        self::factory(
            'deleteOwnReview',
            static fn (): DeleteOwnReview => new DeleteOwnReview(
                self::reviewRepository(),
                service('auditWriter'),
                service('clock'),
            ),
        );

        self::factory(
            'reportReview',
            static fn (): ReportReview => new ReportReview(
                self::reviewRepository(),
                self::reviewReportRepository(),
                service('auditWriter'),
            ),
        );

        self::factory(
            'moderateReview',
            static fn (): ModerateReview => new ModerateReview(
                self::reviewRepository(),
                service('auditWriter'),
                service('clock'),
            ),
        );

        self::factory(
            'moderateReviewReport',
            static fn (): ModerateReviewReport => new ModerateReviewReport(
                self::reviewReportRepository(),
                service('auditWriter'),
                service('clock'),
            ),
        );

        self::factory(
            'createWishlist',
            static fn (): CreateWishlist => new CreateWishlist(
                self::wishlistRepository(),
                service('auditWriter'),
            ),
        );

        self::factory(
            'addWishlistItem',
            static fn (): AddWishlistItem => new AddWishlistItem(
                self::wishlistRepository(),
                \Modules\Catalog\Config\Services::publicCatalogQuery(),
                service('auditWriter'),
            ),
        );

        self::factory(
            'removeWishlistItem',
            static fn (): RemoveWishlistItem => new RemoveWishlistItem(
                self::wishlistRepository(),
                service('auditWriter'),
            ),
        );

        self::factory(
            'updateWishlistVisibility',
            static fn (): UpdateWishlistVisibility => new UpdateWishlistVisibility(
                self::wishlistRepository(),
                service('auditWriter'),
            ),
        );
    }

    // ----------------------------------------------------------------

    public static function reviewRepository(bool $fresh = false): ReviewRepositoryInterface
    {
        return self::resolve('reviewRepository', ReviewRepositoryInterface::class, $fresh);
    }

    public static function reviewReportRepository(bool $fresh = false): ReviewReportRepositoryInterface
    {
        return self::resolve('reviewReportRepository', ReviewReportRepositoryInterface::class, $fresh);
    }

    public static function wishlistRepository(bool $fresh = false): WishlistRepositoryInterface
    {
        return self::resolve('wishlistRepository', WishlistRepositoryInterface::class, $fresh);
    }

    public static function reviewEligibilityQuery(bool $fresh = false): ReviewEligibilityQueryInterface
    {
        return self::resolve('reviewEligibilityQuery', ReviewEligibilityQueryInterface::class, $fresh);
    }

    public static function reviewQuery(bool $fresh = false): ReviewQueryInterface
    {
        return self::resolve('reviewQuery', ReviewQueryInterface::class, $fresh);
    }

    public static function wishlistQuery(bool $fresh = false): WishlistQueryInterface
    {
        return self::resolve('wishlistQuery', WishlistQueryInterface::class, $fresh);
    }

    public static function adminReviewQuery(bool $fresh = false): AdminReviewQuery
    {
        return self::resolve('adminReviewQuery', AdminReviewQuery::class, $fresh);
    }

    public static function submitReview(bool $fresh = true): SubmitReview
    {
        return self::resolve('submitReview', SubmitReview::class, $fresh);
    }

    public static function updateOwnReview(bool $fresh = true): UpdateOwnReview
    {
        return self::resolve('updateOwnReview', UpdateOwnReview::class, $fresh);
    }

    public static function deleteOwnReview(bool $fresh = true): DeleteOwnReview
    {
        return self::resolve('deleteOwnReview', DeleteOwnReview::class, $fresh);
    }

    public static function reportReview(bool $fresh = true): ReportReview
    {
        return self::resolve('reportReview', ReportReview::class, $fresh);
    }

    public static function moderateReview(bool $fresh = true): ModerateReview
    {
        return self::resolve('moderateReview', ModerateReview::class, $fresh);
    }

    public static function moderateReviewReport(bool $fresh = true): ModerateReviewReport
    {
        return self::resolve('moderateReviewReport', ModerateReviewReport::class, $fresh);
    }

    public static function createWishlist(bool $fresh = true): CreateWishlist
    {
        return self::resolve('createWishlist', CreateWishlist::class, $fresh);
    }

    public static function addWishlistItem(bool $fresh = true): AddWishlistItem
    {
        return self::resolve('addWishlistItem', AddWishlistItem::class, $fresh);
    }

    public static function removeWishlistItem(bool $fresh = true): RemoveWishlistItem
    {
        return self::resolve('removeWishlistItem', RemoveWishlistItem::class, $fresh);
    }

    public static function updateWishlistVisibility(bool $fresh = true): UpdateWishlistVisibility
    {
        return self::resolve('updateWishlistVisibility', UpdateWishlistVisibility::class, $fresh);
    }

    // ----------------------------------------------------------------

    private static function factory(string $name, \Closure $make): void
    {
        self::$factories[$name] = $make;
    }

    private static function resolve(string $name, string $expected, bool $fresh): object
    {
        if ($fresh) {
            unset(self::$shared[$name]);
        }

        if (! isset(self::$shared[$name])) {
            $make = self::$factories[$name] ?? null;

            if ($make === null) {
                throw new \RuntimeException(sprintf('Service "%s" is not registered.', $name));
            }

            self::$shared[$name] = $make();
        }

        $service = self::$shared[$name];

        if (! $service instanceof $expected) {
            throw new \RuntimeException(sprintf('Service "%s" does not implement %s.', $name, $expected));
        }

        return $service;
    }
}
