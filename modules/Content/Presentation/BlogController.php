<?php

declare(strict_types=1);

namespace Modules\Content\Presentation;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;
use Modules\Content\Config\Services as ContentServices;

/**
 * Public blog storefront (D05-BUILD-01; PRD §11.2 public group):
 *
 *   GET /blog            published articles, newest-first (bounded 500)
 *   GET /blog/{slug}     the deterministic visibility gate (CNT-001)
 *
 * Fully public (no session filter; guests read): the query service
 * resolves visibility (status='published' AND published_at <= NOW())
 * — nothing to re-check here. Presentation responsibilities only:
 * call ONE query service, render a ViewModel. No SQL, no state
 * transitions in views.
 *
 * The detail renders sanitized_html RAW by design — it IS the
 * sanitizer's output (the only form ever persisted); everything else
 * (title, slug, meta) is escaped.
 *
 * @covers CNT-001 CNT-002
 */
final class BlogController extends Controller
{
    public function index(): string
    {
        $articles = ContentServices::publishedArticleQuery()->listPublished();

        return view('storefront/blog/index', [
            'articles' => $articles,
            'title'    => 'Blog',
            'metaDescription' => 'Articles and updates from the marketplace.',
        ]);
    }

    /**
     * @return ResponseInterface|string
     */
    public function show(string $slug): ResponseInterface | string
    {
        $article = ContentServices::publishedArticleQuery()->findBySlug($slug);

        if ($article === null) {
            // The deterministic gate refused it (unknown, unpublished, or
            // published_at in the future) — the typed 404, never a 500.
            return $this->response
                ->setStatusCode(404)
                ->setBody(view('storefront/pages/404', ['title' => 'Article not found']));
        }

        return view('storefront/blog/detail', [
            'article' => $article,
            'title'   => $article['title'],
            'metaDescription' => $this->metaDescription($article),
        ]);
    }

    /**
     * The seo_meta envelope's description when present, else the plain
     * title (the layout's own meta var — no invented SEO policy beyond
     * the MVP envelope; sitemap/robots/canonical stay staged DEC-021).
     *
     * @param array<string, mixed> $article
     */
    private function metaDescription(array $article): string
    {
        $envelope = $article['seo_meta'] === null ? null : json_decode((string) $article['seo_meta'], true);

        if (is_array($envelope) && isset($envelope['description']) && is_string($envelope['description']) && $envelope['description'] !== '') {
            return $envelope['description'];
        }

        return $article['title'];
    }
}
