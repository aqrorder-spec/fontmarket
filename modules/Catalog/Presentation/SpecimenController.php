<?php

declare(strict_types=1);

namespace Modules\Catalog\Presentation;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;
use Modules\Analytics\Config\Services as AnalyticsServices;

/**
 * Public specimen interaction beacon (CAT-005 engagement side; PRD §6.12
 * minimum name catalog.specimen_interacted; §? KPI "Specimen interaction
 * rate" — visitors who edit text/size/leading/alignment over detail-page
 * visitors).
 *
 * POST /catalog/specimens/interaction — fire-and-forget beacon sent by
 * resources/js/specimen.js (progressive enhancement, ADR-0003): the page
 * embeds the CSRF hash (Security::$tokenRandomize = false keeps the
 * session token stable); the global csrf filter validates the header.
 *
 * The beacon NEVER touches master font files (CAT-005 acceptance) — the
 * specimen preview stays client-side; this endpoint only observes that an
 * interaction happened. Payload discipline (PRD §6.12): product id +
 * control kind only, no keystroke content, no visitor identifiers beyond
 * the logged-in actor id.
 *
 * Guests record a null actor id; logged-in buyers their user id. Recording
 * is best-effort by contract — the recorder never throws into callers and
 * failures are logged and swallowed, so a full storefront page never 500s
 * because analytics hiccuped.
 *
 * @covers CAT-005 ANA-002
 */
final class SpecimenController extends Controller
{
    /**
     * Whitelisted interaction kinds — exactly the four CAT-005 specimen
     * controls. Anything else is a malformed beacon (400, no row).
     */
    private const INTERACTION_KINDS = ['text', 'size', 'line_height', 'align'];

    /**
     * @var list<string>
     */
    private const ALLOWED_METHODS = ['POST'];

    public function interaction(): ResponseInterface
    {
        if (! in_array($this->request->getMethod(), self::ALLOWED_METHODS, true)) {
            return $this->response->setStatusCode(405)->setJSON(['error' => 'method_not_allowed']);
        }

        $productId = $this->request->getPost('product_id');
        $kind      = (string) $this->request->getPost('kind');

        if (! is_string($productId) || ! ctype_digit($productId) || (int) $productId <= 0
            || ! in_array($kind, self::INTERACTION_KINDS, true)) {
            return $this->response->setStatusCode(400)->setJSON(['error' => 'invalid_payload']);
        }

        try {
            $actorId = function_exists('auth') && auth()->loggedIn()
                ? (int) auth()->id()
                : null;

            AnalyticsServices::analyticsRecorder()->record('catalog.specimen_interacted', $actorId, [
                'product_id' => (int) $productId,
                'kind'       => $kind,
            ]);
        } catch (\Throwable $e) {
            log_message('error', '[analytics] record failed: ' . $e->getMessage());
        }

        return $this->response->setStatusCode(204);
    }
}
