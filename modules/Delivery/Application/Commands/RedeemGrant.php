<?php

declare(strict_types=1);

namespace Modules\Delivery\Application\Commands;

use Common\Authorization\ActorContext;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Contracts\AuditWriterInterface;
use Common\State\TransitionGuard;
use Common\Time\Clock;
use Modules\Asset\Domain\Contracts\AssetVersionRepositoryInterface;
use Modules\Delivery\Application\DTO\RedeemedDownload;
use Modules\Delivery\Domain\Contracts\DownloadEventRepositoryInterface;
use Modules\Delivery\Domain\Contracts\DownloadGrantRepositoryInterface;
use Modules\Delivery\Domain\Entities\DownloadEvent;
use Modules\Delivery\Application\Contracts\ProductTitleQueryInterface;
use Modules\Delivery\Application\Queries\NullProductTitleQuery;
use Modules\Delivery\Domain\Enums\GrantStatus;
use Modules\Delivery\Domain\ValueObjects\DownloadFilenamePolicy;
use Modules\Delivery\Domain\Exceptions\GrantExpired;
use Modules\Delivery\Domain\Exceptions\GrantNotFound;

/**
 * Proxied-delivery redemption (STR-008; PRD §6.8 per-request validation
 * posture): consume one still-issued grant and hand the presentation
 * layer the server-held object key + response facts.
 *
 * Invariant 8 (knowing the ref is not enough): a foreign buyer's ref
 * resolves the SAME GrantNotFound as an unknown ref — no existence
 * reveal; the buyer scope comes from the ActorContext, never input.
 *
 * Expired TTL is handled lazily here (issued -> expired transition,
 * row marked + event recorded, then GrantExpired) — the
 * delivery:expire-grants sweep covers the rest of the population.
 * The issued -> redeemed transition runs through TransitionGuard +
 * GrantStatus::MAP (PRD §6.3), is marked + recorded, and audited.
 *
 * @covers STR-008 STR-009
 */
final class RedeemGrant
{
    public function __construct(
        private readonly DownloadGrantRepositoryInterface $grants,
        private readonly DownloadEventRepositoryInterface $events,
        private readonly AssetVersionRepositoryInterface $versions,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
        private readonly ?ProductTitleQueryInterface $titleQuery = null,
    ) {
    }

    /**
     * @throws GrantNotFound unknown ref OR another buyer's grant (invariant 8)
     * @throws GrantExpired   TTL elapsed (marked + recorded before the throw)
     * @throws \Common\State\InvalidTransitionException already-redeemed/expired/revoked grant
     *
     * @return RedeemedDownload object key + content type + filename + grant snapshot
     */
    public function handle(ActorContext $actor, string $grantRef): RedeemedDownload
    {
        Authorizer::forActor($actor)->requirePermission(Permissions::DOWNLOADS_REQUEST);

        $grant = $this->grants->findByRef($grantRef);

        if ($grant === null) {
            throw GrantNotFound::forRef($grantRef);
        }

        // Buyer scope from the actor snapshot; a foreign buyer gets the
        // same GrantNotFound (never an existence reveal).
        if ($grant->buyerId !== (int) $actor->userId) {
            throw GrantNotFound::forRef($grantRef);
        }

        $now = $this->clock->now();

        // Lazy expiry first: TTL elapsed -> issued -> expired.
        if ($grant->status === GrantStatus::ISSUED && $grant->expiredAt($now)) {
            TransitionGuard::assert(
                $grant->status->value,
                GrantStatus::EXPIRED->value,
                GrantStatus::MAP,
                sprintf('grant %s', $grantRef),
            );

            $this->grants->markExpired((int) $grant->id, $now); // DEL-001: false = a redemption landed first — fall through to the guard

            $this->events->append(DownloadEvent::record(
                $grant->id,
                $grant->entitlementId,
                $grant->buyerId,
                $grant->assetVersionId,
                DownloadEvent::RESULT_EXPIRED,
                'ttl_elapsed',
                $actor->correlationId,
            ));

            throw GrantExpired::forRef($grantRef);
        }

        // issued -> redeemed through the guard.
        TransitionGuard::assert(
            $grant->status->value,
            GrantStatus::REDEEMED->value,
            GrantStatus::MAP,
            sprintf('grant %s', $grantRef),
        );

        // DEL-001 (wave 3): the ATOMIC redemption — the conditional write
        // lands for exactly ONE of two parallel redeem requests; the
        // loser re-reads the canonical state and the guard below surfaces
        // the typed failure (the download already happened through the
        // winner; a redemption never overwrites the row a second time).
        if (! $this->grants->markRedeemed((int) $grant->id, $now)) {
            $raced = $this->grants->findByRef($grantRef);

            TransitionGuard::assert(
                $raced?->status->value ?? GrantStatus::REDEEMED->value,
                GrantStatus::REDEEMED->value,
                GrantStatus::MAP,
                sprintf('grant %s', $grantRef),
            );

            throw new \RuntimeException(sprintf('grant %s redemption was claimed by a parallel request.', $grantRef));
        }

        $this->events->append(DownloadEvent::record(
            $grant->id,
            $grant->entitlementId,
            $grant->buyerId,
            $grant->assetVersionId,
            DownloadEvent::RESULT_REDEEMED,
            null,
            $actor->correlationId,
        ));

        // STR-009 audit trail — no URL, no object key in the context.
        $this->audit->record(
            'delivery.download_redeemed',
            'download_grant',
            $grant->id,
            [
                'grant_ref'       => $grant->grantRef,
                'entitlement_id'  => $grant->entitlementId,
                'asset_version_id' => $grant->assetVersionId,
                'buyer_id'        => $grant->buyerId,
                'correlation_id'  => $actor->correlationId,
            ],
        );

        // Presentation facts: content type from the version (the stored
        // transport fact), object key stays server-held.
        $version     = $this->versions->findById($grant->assetVersionId);
        $contentType = ($version?->contentType) ?? 'application/octet-stream';

        // S3-M08 (AST-S3-08): the buyer's filename derives from TRUSTED
        // metadata through the normalization policy — the product display
        // name (joined) + the version's own extension, with the
        // server-generated fallback. The generic fontmarket-<ref>.bin is
        // gone; the token is header-safe by construction (T-S3-027).
        $displayName = ($this->titleQuery ?? new NullProductTitleQuery())
            ->displayNameForVersion($grant->assetVersionId);

        $fileName = DownloadFilenamePolicy::for(
            $displayName,
            (int) $grant->assetVersionId,
            $version?->objectKey->extension() ?? 'bin',
        );

        return new RedeemedDownload(
            objectKey: $grant->objectKey,
            contentType: $contentType,
            fileName: $fileName,
            grant: $grant->toArray(),
            deliveryMode: $grant->deliveryMode,
        );
    }
}
