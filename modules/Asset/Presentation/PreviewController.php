<?php

declare(strict_types=1);

namespace Modules\Asset\Presentation;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;
use Modules\Asset\Config\Services as AssetServices;
use Modules\Asset\Domain\Enums\PreviewDerivativeStatus;
use Modules\Asset\Domain\ValueObjects\PreviewDeliveryPolicy;
use Throwable;

/**
 * S3-M07 (work order §5; AST-S3-09 delivery half): the PUBLIC preview
 * route — the browser @font-face surface for approved WOFF2 preview
 * derivatives.
 *
 * The allowlist is STRUCTURAL: only a GENERATED
 * asset_preview_derivatives row whose object_key is exactly
 * derived/{opaqueId}.woff2 resolves. A master, a source ZIP, a
 * quarantined object, an unavailable/disabled row, or an unknown id
 * resolves to NOTHING — a fail-closed 404 (no master is reachable
 * through the preview path, by construction of the derivative ledger).
 *
 * The delivery policy (PreviewDeliveryPolicy, env-configured):
 *   - Content-Type: font/woff2;
 *   - Cache-Control: public, max-age=31536000, immutable (the
 *     content-addressed public derivative — the master's private
 *     posture is untouched, S3-M04);
 *   - CORS: the Access-Control-Allow-Origin echo ONLY for allowed
 *     origins (deny-all default — no wildcard, no credentials).
 *
 * The bytes stream through the S3-M03 bounded seam (readToStream into
 * a bounded php://temp at the S3-M06 preview ceiling) — never a
 * whole-body unbounded string read.
 *
 * @covers S3-M07
 */
final class PreviewController extends Controller
{
    public function serve(string $opaqueId): ResponseInterface
    {
        // STR-002 hygiene: the route parameter is a normalized token —
        // only [a-z0-9] through the (:alphanumeric) placeholder; the
        // object key is assembled SERVER-side from the derivative row's
        // own minted key (the id alone never reaches storage raw).
        $objectKey = 'derived/' . strtolower($opaqueId) . '.woff2';

        $derivative = AssetServices::assetPreviewDerivativeRepository()->findByObjectKey($objectKey);

        if ($derivative === null || $derivative->status !== PreviewDerivativeStatus::GENERATED) {
            return $this->notFound();
        }

        $storage = AssetServices::storageAdapter();
        $policy  = PreviewDeliveryPolicy::fromEnvironment();

        // S3-M03 (AST-S3-05): the read STREAMS through the capped seam
        // into a bounded php://temp buffer at the S3-M06 preview ceiling.
        $handle = @fopen('php://temp/maxmemory:' . \Modules\Asset\Config\AssetRules::MAX_PREVIEW_BYTES, 'wb+');

        if ($handle === false) {
            return $this->notFound();
        }

        try {
            $storage->readToStream($objectKey, $handle, \Modules\Asset\Config\AssetRules::MAX_PREVIEW_BYTES);

            rewind($handle);
            $bytes = (string) stream_get_contents($handle);
        } catch (Throwable) {
            // A missing or oversized object is a 404 — never a crash, and
            // never a partial body (the typed cap/storage failures and any
            // transport fault share the fail-closed refusal).
            return $this->notFound();
        } finally {
            if (is_resource($handle)) {
                @fclose($handle);
            }
        }

        if ($bytes === '') {
            return $this->notFound();
        }

        // Defense-in-depth: the in-flight cap makes this unreachable by
        // construction (the derivative itself passed the same ceiling at
        // generation time) — retained as the belt-and-braces refusal.
        if (strlen($bytes) > \Modules\Asset\Config\AssetRules::MAX_PREVIEW_BYTES) {
            return $this->notFound();
        }

        $this->response->setBody($bytes);
        $this->response->setHeader('Content-Type', $policy->mimeType);
        $this->response->setHeader('Content-Length', (string) strlen($bytes));

        // The framework pre-sets a conservative Cache-Control on every
        // response; setHeader APPENDS to it — the preview policy must be
        // the ONLY value on the wire, so the default is removed first.
        $this->response->removeHeader('Cache-Control');
        $this->response->setHeader('Cache-Control', $policy->cacheControl);

        $origin = $this->request->getHeaderLine('Origin');

        $allowedOrigin = $policy->allowedOriginHeaderFor($origin !== '' ? $origin : null);

        if ($allowedOrigin !== null) {
            $this->response->setHeader('Access-Control-Allow-Origin', $allowedOrigin);
        }

        // S3-M14 (the re-audit's CDN-correctness finding): the CORS
        // decision depends on the request Origin — allowed OR not — so a
        // shared cache must never reuse one origin's answer for another.
        // The Vary directive carries the dependency, MERGED with any
        // existing Vary values (an upstream's Accept-Encoding survives;
        // never clobbered, never duplicated).
        $existingVary = $this->response->header('Vary');

        $this->response->setHeader('Vary', $policy->varyWithOrigin($existingVary?->getValue()));

        return $this->response;
    }

    /** The fail-closed refusal (every non-servable shape shares it). */
    private function notFound(): ResponseInterface
    {
        $this->response->setStatusCode(404);
        $this->response->setBody('Preview not found.');

        return $this->response;
    }
}
