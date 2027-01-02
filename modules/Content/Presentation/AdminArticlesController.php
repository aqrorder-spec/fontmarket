<?php

declare(strict_types=1);

namespace Modules\Content\Presentation;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Pagination\PageRequest;
use Modules\Content\Config\Services as ContentServices;
use Modules\Content\Domain\Exceptions\ArticleNotFound;
use Modules\Content\Domain\Exceptions\DuplicateArticleSlug;
use Modules\Content\Domain\Exceptions\InvalidArticleState;
use Throwable;

/**
 * Admin article surface (D05-BUILD-02 — the D05-BUILD-01 plan §1's own
 * staged follow-up) behind the `session` filter —
 * CONTENT_ARTICLES_MANAGE (admin only; every command re-checks the
 * gate):
 *
 *   GET  /admin/content/articles                       list + create form
 *   POST /admin/content/articles                       create
 *   POST /admin/content/articles/{id}                  update (slug immutable)
 *   POST /admin/content/articles/{id}/publish          publish (optional
 *                                                     published_at — empty
 *                                                     = now; the scheduled
 *                                                     publish rides the
 *                                                     deterministic gate)
 *   POST /admin/content/articles/{id}/unpublish       unpublish
 *
 * Presentation responsibilities only (PRD §27.1/27.6): validate input,
 * call exactly ONE application service per action, then redirect or
 * render ViewModel arrays — no SQL, no state math. The permission gate
 * runs BEFORE the form is read (the PM5-PRO-04d discipline); typed
 * command refusals answer flash errors, never a framework 500.
 *
 * DEC-021 (editorial policy: role separation, review workflow) stays
 * OPEN — this surface is ONE manage permission's flat CRUD, never an
 * invented workflow.
 *
 * @covers CNT-001 CNT-002 (the write surface's HTTP half)
 */
final class AdminArticlesController extends Controller
{
    private const PAGE_SIZE = 20;

    public function index(): ResponseInterface | string
    {
        $actor = $this->currentActor();

        if ($actor === null) {
            return redirect()->to('/login');
        }

        try {
            Authorizer::forActor($actor)->requirePermission(Permissions::CONTENT_ARTICLES_MANAGE);
        } catch (AuthorizationDeniedException) {
            return redirect()->to('/admin')->with('error', 'You do not have permission to manage articles.');
        }

        try {
            // PM5-PRO-04c (PM5-REM-02): the admin list pages through
            // PageRequest — a bounded, validated `page`, never a
            // hardcoded page 1.
            $page = PageRequest::fromQuery((array) service('request')->getGet(), [], 'newest');

            $listing = ContentServices::adminArticleQuery()->list($page->page, self::PAGE_SIZE);
        } catch (Throwable $failure) {
            log_message('error', '[content] article list failed: {msg}', ['msg' => $failure->getMessage()]);

            return view('admin/content/articles', $this->viewModel(['rows' => [], 'total' => 0, 'page' => 1], 'Loading articles failed. Please try again.'));
        }

        return view('admin/content/articles', $this->viewModel($listing, null));
    }

    public function store(): RedirectResponse
    {
        $actor = $this->currentActor();

        if ($actor === null) {
            return redirect()->to('/login');
        }

        // PM5-PRO-04d: the permission gate runs BEFORE the form is read.
        try {
            Authorizer::forActor($actor)->requirePermission(Permissions::CONTENT_ARTICLES_MANAGE);
        } catch (AuthorizationDeniedException $refused) {
            return $this->backWithError($refused->getMessage());
        }

        try {
            ContentServices::createArticle()->handle($actor, [
                'slug'      => trim((string) $this->request->getPost('slug')),
                'title'     => trim((string) $this->request->getPost('title')),
                'body_html' => (string) $this->request->getPost('body_html'),
                'seo_meta'  => $this->nullablePost('seo_meta'),
            ]);
        } catch (AuthorizationDeniedException $refused) {
            return $this->backWithError($refused->getMessage());
        } catch (InvalidArticleState $invalid) {
            return $this->backWithError($invalid->getMessage());
        } catch (DuplicateArticleSlug $conflict) {
            return $this->backWithError($conflict->getMessage());
        } catch (Throwable $failure) {
            log_message('error', '[content] article create failed: {msg}', ['msg' => $failure->getMessage()]);

            return $this->backWithError('Creating the article failed. Please try again.');
        }

        return redirect()->to('/admin/content/articles')->with('message', 'Article created (draft).');
    }

    public function update(int $articleId): RedirectResponse
    {
        $actor = $this->currentActor();

        if ($actor === null) {
            return redirect()->to('/login');
        }

        try {
            Authorizer::forActor($actor)->requirePermission(Permissions::CONTENT_ARTICLES_MANAGE);
        } catch (AuthorizationDeniedException $refused) {
            return $this->backWithError($refused->getMessage());
        }

        $input = [
            'title'     => trim((string) $this->request->getPost('title')),
            'body_html' => (string) $this->request->getPost('body_html'),
        ];

        $seoMeta = $this->nullablePost('seo_meta');

        if ($seoMeta !== null) {
            $input['seo_meta'] = $seoMeta;
        }

        try {
            ContentServices::updateArticle()->handle($actor, $articleId, $input);
        } catch (AuthorizationDeniedException $refused) {
            return $this->backWithError($refused->getMessage());
        } catch (ArticleNotFound $missing) {
            return $this->backWithError($missing->getMessage());
        } catch (InvalidArticleState $invalid) {
            return $this->backWithError($invalid->getMessage());
        } catch (Throwable $failure) {
            log_message('error', '[content] article update failed: {msg}', ['msg' => $failure->getMessage()]);

            return $this->backWithError('Updating the article failed. Please try again.');
        }

        return redirect()->to('/admin/content/articles')->with('message', sprintf('Article #%d updated.', $articleId));
    }

    public function publish(int $articleId): RedirectResponse
    {
        $actor = $this->currentActor();

        if ($actor === null) {
            return redirect()->to('/login');
        }

        try {
            Authorizer::forActor($actor)->requirePermission(Permissions::CONTENT_ARTICLES_MANAGE);
        } catch (AuthorizationDeniedException $refused) {
            return $this->backWithError($refused->getMessage());
        }

        try {
            // The operator-supplied moment (empty = now — the command's own
            // contract). A non-empty but UNPARSEABLE value is refused
            // typed here — never silently published NOW (a scheduling
            // typo must not become an immediate publish; the command's
            // own normalizeDateTime falls back to now for garbage).
            $publishedAt = $this->normalizePublishedAt($this->request->getPost('published_at'));

            if ($publishedAt === false) {
                return $this->backWithError('The publication moment must be a valid date-time (e.g. 2027-01-02 15:30).');
            }

            ContentServices::publishArticle()->handle($actor, $articleId, $publishedAt);
        } catch (AuthorizationDeniedException $refused) {
            return $this->backWithError($refused->getMessage());
        } catch (ArticleNotFound $missing) {
            return $this->backWithError($missing->getMessage());
        } catch (InvalidArticleState $invalid) {
            // A refused transition (e.g. publishing a published row) is a
            // VALID admin action the domain refuses — a flash error, never
            // a 500.
            return $this->backWithError($invalid->getMessage());
        } catch (Throwable $failure) {
            log_message('error', '[content] article publish failed: {msg}', ['msg' => $failure->getMessage()]);

            return $this->backWithError('Publishing the article failed. Please try again.');
        }

        return redirect()->to('/admin/content/articles')->with('message', sprintf('Article #%d published.', $articleId));
    }

    public function unpublish(int $articleId): RedirectResponse
    {
        $actor = $this->currentActor();

        if ($actor === null) {
            return redirect()->to('/login');
        }

        try {
            Authorizer::forActor($actor)->requirePermission(Permissions::CONTENT_ARTICLES_MANAGE);
        } catch (AuthorizationDeniedException $refused) {
            return $this->backWithError($refused->getMessage());
        }

        try {
            ContentServices::unpublishArticle()->handle($actor, $articleId);
        } catch (AuthorizationDeniedException $refused) {
            return $this->backWithError($refused->getMessage());
        } catch (ArticleNotFound $missing) {
            return $this->backWithError($missing->getMessage());
        } catch (InvalidArticleState $invalid) {
            return $this->backWithError($invalid->getMessage());
        } catch (Throwable $failure) {
            log_message('error', '[content] article unpublish failed: {msg}', ['msg' => $failure->getMessage()]);

            return $this->backWithError('Unpublishing the article failed. Please try again.');
        }

        return redirect()->to('/admin/content/articles')->with('message', sprintf('Article #%d unpublished.', $articleId));
    }

    // ----------------------------------------------------------------
    // ViewModel helpers (PRD §27.6: explicit view data contracts)
    // ----------------------------------------------------------------

    /**
     * @param array{rows: list<array<string, mixed>>, total: int, page: int} $listing
     *
     * @return array<string, mixed>
     */
    private function viewModel(array $listing, ?string $error): array
    {
        return [
            'title'     => 'Content — articles',
            'rows'      => $listing['rows'],
            'total'     => $listing['total'],
            'page'      => $listing['page'],
            'pageSize'  => self::PAGE_SIZE,
            'error'    => $error,
        ];
    }

    /** Null ONLY for an absent/empty field — the commands' own trim rule. */
    private function nullablePost(string $field): ?string
    {
        $raw = trim((string) $this->request->getPost($field));

        return $raw === '' ? null : $raw;
    }

    /**
     * The datetime-local form value ("2027-01-02T15:30") normalized to
     * the command's "Y-m-d H:i:s". Null = empty field (publish NOW);
     * false = non-empty but unparseable (the typed refusal's marker —
     * never a silent fallback to now).
     */
    private function normalizePublishedAt(mixed $raw): string | false | null
    {
        $value = trim((string) $raw);

        if ($value === '') {
            return null;
        }

        $value = str_replace('T', ' ', $value);

        foreach (['Y-m-d H:i:s', 'Y-m-d H:i'] as $format) {
            $parsed = \DateTimeImmutable::createFromFormat($format, $value);

            if ($parsed !== false) {
                return $parsed->format('Y-m-d H:i:s');
            }
        }

        return false;
    }

    private function backWithError(string $message): RedirectResponse
    {
        return redirect()->to('/admin/content/articles')->with('error', $message);
    }

    /**
     * Request-scoped actor (RBAC-REQ-01; null only when the session
     * filter did not run, treated as guest → login).
     */
    private function currentActor(): ?ActorContext
    {
        $actor = service('actorContext');

        return $actor instanceof ActorContext ? $actor : null;
    }
}
