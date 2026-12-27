<?php

declare(strict_types=1);

namespace Modules\Delivery\Presentation;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Modules\Delivery\Application\DTO\RedeemedDownload;
use Modules\Delivery\Config\DeliveryRules;
use Modules\Delivery\Config\Services as DeliveryServices;
use Modules\Delivery\Domain\Exceptions\DownloadNotAuthorized;
use Modules\Delivery\Domain\Exceptions\GrantExpired;
use Modules\Delivery\Domain\Exceptions\GrantNotFound;
use Modules\Delivery\Infrastructure\AssetServicesProvider;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterException;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageSizeCapExceededException;
use Throwable;

/**
 * Buyer download surface (STR-008/STR-009): POST /account/downloads/{entitlementId}
 * (PRD §11.2 POST /me/downloads/{entitlementId} analogue) + the proxied
 * stream GET /account/downloads/{entitlementId}/latest.
 *
 * Presentation responsibilities only (PRD §27.1/27.6):
 *   request — hand the ActorContext snapshot to the RequestDownload use
 *             case; a presigned issuance redirects to the short-TTL URL,
 *             a proxied issuance continues into the stream route; denials
 *             render the unified error state (no reason leakage).
 *   stream  — redeem the BUYER'S latest still-issued grant for the
 *             entitlement (the route is session-scoped, never
 *             ref-keyed — invariant 8) and stream the bytes with
 *             per-request validation (Content-Type/Disposition/Length
 *             headers + the PROXIED_MAX_BYTES guard).
 *
 * The presigned URL is used as a redirect target and never echoed into a
 * view, log, or audit context (PRD §6.12 — bearer credential).
 *
 * @covers STR-008 STR-009
 */
final class DownloadsController extends Controller
{
    public function request(int $entitlementId): string|RedirectResponse
    {
        $actor = $this->actor();

        if ($actor === null) {
            return redirect()->route('auth-login');
        }

        if ($entitlementId < 1) {
            return $this->renderError('Invalid download request.');
        }

        try {
            $access = DeliveryServices::requestDownload()->handle($actor, $entitlementId);
        } catch (AuthorizationDeniedException|DownloadNotAuthorized|GrantNotFound|GrantExpired|\InvalidArgumentException) {
            // Denials are already recorded by the use case (STR-008); the
            // buyer sees one stable, non-leaky message.
            return $this->renderError('This download is not available for your account.');
        }

        // Presigned posture: the short-TTL URL is the redirect target.
        if ($access->url !== null) {
            return redirect()->to($access->url);
        }

        // Proxied posture: continue into the redemption stream keyed by
        // the entitlement + the session-scoped buyer.
        return redirect()->route('delivery-stream', [$entitlementId]);
    }

    /**
     * Proxied stream: redeem the buyer's latest active grant for the
     * entitlement and deliver the bytes.
     */
    public function stream(int $entitlementId): string|ResponseInterface
    {
        $actor = $this->actor();

        if ($actor === null) {
            return redirect()->route('auth-login');
        }

        if ($entitlementId < 1) {
            return $this->renderError('Invalid download request.');
        }

        $grant = DeliveryServices::downloadGrantRepository()
            ->latestActiveForBuyer($entitlementId, (int) $actor->userId);

        if ($grant === null) {
            return $this->renderError('No active download grant was found for this purchase.', 404);
        }

        try {
            $redeemed = DeliveryServices::redeemGrant()->handle($actor, $grant->grantRef);
        } catch (GrantExpired) {
            return $this->renderError('This download link has expired. Request it again from your library.');
        } catch (GrantNotFound) {
            return $this->renderError('No active download grant was found for this purchase.', 404);
        } catch (AuthorizationDeniedException) {
            return $this->renderError('This download is not available for your account.');
        }

        $storage = AssetServicesProvider::storageAdapter();

        // AST-DC-06: the byte-cap guard fires BEFORE the full read. The
        // old path loaded the WHOLE object into RAM and only then checked
        // strlen() — for an oversized object the worker OOM'd before the
        // guard could refuse. sizeBytes() stats/HEADs the object; null
        // (missing/indeterminate) falls through to the read path's own
        // missing-object handling.
        $objectSize = $storage->sizeBytes($redeemed->objectKey);

        if ($objectSize !== null && $objectSize > DeliveryRules::PROXIED_MAX_BYTES) {
            // TBD guard (DeliveryRules): the request worker never ferries
            // unbounded objects; presigned delivery serves those.
            return $this->renderError('This file exceeds the proxied delivery size guard.');
        }

        // S3-M03 (AST-S3-05): the read STREAMS through the capped seam into
        // a bounded php://temp buffer — the object never becomes an
        // unbounded whole-body string. When sizeBytes() was INDETERMINATE
        // (null) and the object proves oversized, the in-flight cap aborts
        // the transfer (the typed StorageSizeCapExceededException below)
        // with the SAME guard refusal as the pre-read guard — the worker
        // never holds more than PROXIED_MAX_BYTES (the old post-read
        // strlen defense fired only AFTER an unbounded read).
        $handle = @fopen('php://temp/maxmemory:' . DeliveryRules::PROXIED_MAX_BYTES, 'wb+');

        if ($handle === false) {
            return $this->renderError('The purchased file could not be read from storage.', 404);
        }

        try {
            $storage->readToStream($redeemed->objectKey, $handle, DeliveryRules::PROXIED_MAX_BYTES);

            rewind($handle);
            $bytes = (string) stream_get_contents($handle);
        } catch (StorageSizeCapExceededException) {
            return $this->renderError('This file exceeds the proxied delivery size guard.');
        } catch (StorageAdapterException) {
            return $this->renderError('The purchased file could not be read from storage.', 404);
        } finally {
            if (is_resource($handle)) {
                @fclose($handle);
            }
        }

        if ($bytes === '') {
            return $this->renderError('The purchased file could not be read from storage.', 404);
        }

        if (strlen($bytes) > DeliveryRules::PROXIED_MAX_BYTES) {
            // Defense-in-depth (retained): the in-flight cap makes this
            // unreachable by construction; it stays as the belt-and-braces
            // refusal, never removed silently.
            return $this->renderError('This file exceeds the proxied delivery size guard.');
        }

        return $this->binaryResponse($redeemed, $bytes);
    }

    // --------------------------------------------------------------------
    // Response helpers
    // --------------------------------------------------------------------

    /**
     * Attachment response with per-request validation facts (the object
     * key itself never leaves the server boundary).
     */
    private function binaryResponse(RedeemedDownload $redeemed, string $bytes): ResponseInterface
    {
        $contentType = $redeemed->contentType !== '' ? $redeemed->contentType : 'application/octet-stream';

        $this->response->setBody($bytes);
        $this->response->setHeader('Content-Type', $contentType);
        $this->response->setHeader('Content-Disposition', 'attachment; filename="' . $redeemed->fileName . '"');
        $this->response->setHeader('Content-Length', (string) strlen($bytes));

        return $this->response;
    }

    /**
     * Unified denied/error state (denied + error share one stable view —
     * no reason tokens to the buyer UI).
     */
    private function renderError(string $message, int $status = 403): string
    {
        $this->response->setStatusCode($status);

        return view('account/downloads/error', [
            'title'   => 'Download unavailable',
            'message' => $message,
            'backUrl' => '/account/library',
        ]);
    }

    /**
     * Request-scoped actor snapshot (built once by the ActorContextFilter
     * — RBAC-REQ-01). Null is possible only when the session filter did
     * not run; treat as guest -> login.
     */
    private function actor(): ?ActorContext
    {
        $actor = service('actorContext');

        if ($actor === null || $actor->userId === null) {
            return null;
        }

        return $actor;
    }
}
