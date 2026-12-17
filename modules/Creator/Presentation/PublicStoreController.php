<?php

declare(strict_types=1);

namespace Modules\Creator\Presentation;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Public creator store page (CRT-002): GET /creators/{slug}.
 *
 * Fully public (no session filter). Renders ONLY stores whose owner has
 * an approved application — the repository read resolves visibility via
 * the approved-application join (public status follows approval/policy).
 * ViewModel-only data; no queries in the view (PRD §27.3).
 *
 * @covers CRT-002
 */
final class PublicStoreController extends Controller
{
    /**
     * @return ResponseInterface|string
     */
    public function show(string $slug): ResponseInterface | string
    {
        $profile = service('creatorPublicProfileQuery')->forSlug($slug);

        if ($profile === null) {
            return $this->response
                ->setStatusCode(404)
                ->setBody(view('storefront/pages/404', ['title' => 'Creator not found']));
        }

        return view('storefront/creator_store', [
            'title'           => $profile->displayName,
            'metaDescription' => $profile->tagline,
            'profile'         => $profile->toArray(),
        ]);
    }
}
