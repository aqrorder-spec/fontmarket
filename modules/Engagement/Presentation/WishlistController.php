<?php

declare(strict_types=1);

namespace Modules\Engagement\Presentation;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Pagination\PageRequest;
use Modules\Engagement\Config\EngagementRules;
use Modules\Engagement\Config\Services as EngagementServices;
use Modules\Engagement\Domain\Enums\WishlistVisibility;
use Modules\Engagement\Domain\Exceptions\DuplicateWishlistItem;
use Modules\Engagement\Domain\Exceptions\ProductNotWishListable;
use Modules\Engagement\Domain\Exceptions\WishlistAccessDenied;
use Throwable;

/**
 * Buyer wishlist surface (PRD v2.2 §6.11 ENG; ADR-0026): the owner
 * account manager (create/list), item add/remove (published-product
 * floor through the Catalog seam), the private/public visibility
 * switch, the public collection view, and the storefront product
 * detail form's add entry point (STOREFRONT FM-ST-07 — ids in the POST
 * body, converging on the SAME add command path).
 *
 * Presentation responsibilities only (PRD §27.1/§27.6): validate input
 * shape, resolve the authenticated actor, call exactly ONE application
 * service per action, then render ViewModel arrays or redirect — no
 * SQL, no state math. Ownership is enforced inside every command
 * (owner_id never arrives from POST data; hidden buttons are cosmetic
 * only — RBAC-REQ-04).
 *
 * @covers ENG-004 ENG-005
 */
final class WishlistController extends Controller
{
    /**
     * Owner wishlist manager (account area; one page of lists).
     */
    public function index(): ResponseInterface|string
    {
        $actor = $this->currentActor();

        if ($actor === null) {
            return redirect()->to('/login');
        }

        try {
            $page = PageRequest::fromQuery((array) $this->request->getGet(), ['newest'], 'newest');
        } catch (\InvalidArgumentException) {
            $page = PageRequest::of(1, EngagementRules::WISHLIST_PAGE_SIZE, 'newest');
        }

        try {
            $wishlists = EngagementServices::wishlistQuery()->listForOwner((int) $actor->userId, $page);
        } catch (Throwable $failure) {
            log_message('error', '[engagement] wishlist list failed: {msg}', ['msg' => $failure->getMessage()]);

            // PM-RIDER-03 (PM4-ENG-04 / PM3-SRC-02): the failure-mask
            // family's fourth member — a 503, never a 200 mask.
            return service('response')->setStatusCode(503)->setBody(view('account/wishlists', $this->viewModel(['wishlists' => null], 'Loading wishlists failed. Please try again.')));
        }

        return view('account/wishlists', $this->viewModel([
            'wishlists' => [
                'rows'       => array_map(
                    static fn ($view): array => $view->toArray(),
                    $wishlists->items,
                ),
                'page'       => $wishlists->page,
                'totalPages' => $wishlists->totalPages(),
                'total'      => $wishlists->total,
            ],
        ], null));
    }

    /**
     * Create a wishlist (name validated by the entity floor; default
     * visibility PRIVATE).
     */
    public function create(): RedirectResponse
    {
        $actor = $this->currentActor();

        if ($actor === null) {
            return redirect()->to('/login');
        }

        // PM-RIDER-01 (PM-AUD-04 PM4-ENG-02): the shape validates at the
        // presentation edge FIRST (the entity bound mirrored, no second
        // hand-copied policy).
        if (! $this->validate([
            'name' => 'required|max_length[' . EngagementRules::WISHLIST_NAME_MAX_LENGTH . ']',
        ])) {
            return $this->backWith(implode(' ', $this->validator->getErrors()));
        }

        $name = trim((string) ($this->request->getPost('name') ?? ''));

        try {
            EngagementServices::createWishlist()->handle($actor, $name);
        } catch (AuthorizationDeniedException $refused) {
            return $this->backWith($refused->getMessage());
        } catch (\InvalidArgumentException $invalid) {
            return $this->backWith($invalid->getMessage());
        } catch (Throwable $failure) {
            log_message('error', '[engagement] wishlist create failed: {msg}', ['msg' => $failure->getMessage()]);

            return $this->backWith('Creating the wishlist failed. Please try again.');
        }

        return $this->backWith('Wishlist created.');
    }

    /**
     * Public collection view: readable by anyone when PUBLIC; private
     * collections render 404 semantics for everyone but the owner
     * (existence never leaks).
     */
    public function view(int $wishlistId): ResponseInterface|string
    {
        $actor  = $this->currentActor();
        $viewer = $actor?->userId;

        try {
            $wishlist = EngagementServices::wishlistQuery()->findForViewer($wishlistId, $viewer);
        } catch (Throwable $failure) {
            log_message('error', '[engagement] wishlist view failed: {msg}', ['msg' => $failure->getMessage()]);

            return $this->response
                ->setStatusCode(404)
                ->setBody(view('storefront/pages/404', ['title' => 'Wishlist not found']));
        }

        if ($wishlist === null) {
            return $this->response
                ->setStatusCode(404)
                ->setBody(view('storefront/pages/404', ['title' => 'Wishlist not found']));
        }

        return view('storefront/wishlists/view', [
            'title'    => $wishlist->name . ' — Wishlist',
            'wishlist' => $wishlist->toArray(),
            'is_owner' => $actor !== null && $wishlist->ownerId === (int) $actor->userId,
        ]);
    }

    /**
     * Add a published product to an owned wishlist (product floor and
     * duplicates enforced inside the command).
     */
    public function addItem(int $wishlistId): RedirectResponse
    {
        $actor = $this->currentActor();

        if ($actor === null) {
            return redirect()->to('/login');
        }

        $productId = (int) ($this->request->getPost('product_id') ?? 0);

        return $this->addViaCommand($actor, $wishlistId, $productId);
    }

    /**
     * STOREFRONT FM-ST-07: the product detail form's add entry point —
     * BOTH ids arrive in the POST body (the select's wishlist_id + the
     * hidden product_id); the command chain, ownership floor, and
     * exception mapping are IDENTICAL to addItem (the route is
     * session-filtered, so a guest POST never reaches this method — the
     * filter's login redirect is the predictable guest posture).
     */
    public function addItemForProduct(): RedirectResponse
    {
        $actor = $this->currentActor();

        if ($actor === null) {
            return redirect()->to('/login');
        }

        $wishlistId = (int) ($this->request->getPost('wishlist_id') ?? 0);
        $productId  = (int) ($this->request->getPost('product_id') ?? 0);

        return $this->addViaCommand($actor, $wishlistId, $productId);
    }

    /**
     * The ONE shared add path (both presentation entries converge here):
     * the UNCHANGED AddItemToWishlist command + the identical exception
     * mapping. Ownership, the published floor, and duplicates are all
     * enforced INSIDE the command — never in this presentation layer.
     */
    private function addViaCommand(ActorContext $actor, int $wishlistId, int $productId): RedirectResponse
    {
        try {
            EngagementServices::addWishlistItem()->handle($actor, $wishlistId, $productId);
        } catch (AuthorizationDeniedException|WishlistAccessDenied $refused) {
            return $this->notFound();
        } catch (ProductNotWishListable $unavailable) {
            return $this->backWith('That font is not available for wishlists.');
        } catch (DuplicateWishlistItem $conflict) {
            return $this->backWith('That font is already on this wishlist.');
        } catch (\InvalidArgumentException $invalid) {
            return $this->backWith($invalid->getMessage());
        } catch (Throwable $failure) {
            log_message('error', '[engagement] wishlist add failed: {msg}', ['msg' => $failure->getMessage()]);

            return $this->backWith('Adding to the wishlist failed. Please try again.');
        }

        return $this->backWith('Added to your wishlist.');
    }

    /**
     * Remove a product from an owned wishlist (idempotent removal).
     */
    public function removeItem(int $wishlistId, int $productId): RedirectResponse
    {
        $actor = $this->currentActor();

        if ($actor === null) {
            return redirect()->to('/login');
        }

        try {
            EngagementServices::removeWishlistItem()->handle($actor, $wishlistId, $productId);
        } catch (AuthorizationDeniedException|WishlistAccessDenied $refused) {
            return $this->notFound();
        } catch (Throwable $failure) {
            log_message('error', '[engagement] wishlist remove failed: {msg}', ['msg' => $failure->getMessage()]);

            return $this->backWith('Removing from the wishlist failed. Please try again.');
        }

        return $this->backWith('Removed from your wishlist.');
    }

    /**
     * Private/public visibility switch (owner-only; read access changes
     * at read time, never cached at share time).
     */
    public function setVisibility(int $wishlistId): RedirectResponse
    {
        $actor = $this->currentActor();

        if ($actor === null) {
            return redirect()->to('/login');
        }

        $raw = (string) ($this->request->getPost('visibility') ?? '');

        try {
            $visibility = WishlistVisibility::from($raw);
        } catch (\ValueError $unknown) {
            return $this->backWith('Unknown wishlist visibility.');
        }

        try {
            EngagementServices::updateWishlistVisibility()->handle($actor, $wishlistId, $visibility);
        } catch (AuthorizationDeniedException|WishlistAccessDenied $refused) {
            return $this->notFound();
        } catch (Throwable $failure) {
            log_message('error', '[engagement] wishlist visibility failed: {msg}', ['msg' => $failure->getMessage()]);

            return $this->backWith('Changing the wishlist visibility failed. Please try again.');
        }

        return $this->backWith(
            $visibility === WishlistVisibility::PUBLIC
                ? 'Wishlist is now a public collection.'
                : 'Wishlist is now private.',
        );
    }

    // ----------------------------------------------------------------
    // ViewModel helpers (PRD §27.6: explicit view data contracts)
    // ----------------------------------------------------------------

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function viewModel(array $extra, ?string $error): array
    {
        return [
            'title' => 'My wishlists',
            'error' => $error,
        ] + $extra;
    }

    private function backWith(string $message): RedirectResponse
    {
        return redirect()->to('/account/wishlists')->with('message', $message);
    }

    private function notFound(): RedirectResponse
    {
        return redirect()->to('/account/wishlists')->with('error', 'That wishlist is no longer available.');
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
