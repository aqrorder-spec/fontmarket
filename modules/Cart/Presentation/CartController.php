<?php

declare(strict_types=1);

namespace Modules\Cart\Presentation;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\RedirectResponse;
use Common\Authorization\ActorContext;
use Modules\Cart\Application\DTO\CartView;
use Modules\Cart\Config\CartRules;
use Modules\Cart\Config\Services as CartServices;
use Modules\Cart\Domain\Exceptions\CartItemNotFound;
use Modules\Cart\Domain\Exceptions\CurrencyMismatch;
use Modules\Cart\Domain\Exceptions\ProductNotPurchasable;
use Modules\Cart\Domain\Exceptions\QuantityOutOfRange;
use Throwable;

/**
 * Cart page surface (CHK-001..005; PRD §6.5) behind the `session` filter:
 *
 *   GET  /cart                     view (live server-resolved prices)
 *   POST /cart/items               add (product_slug + license_option_id + quantity)
 *   POST /cart/items/{id}/quantity update (quantity; 0 deletes the item)
 *   POST /cart/items/{id}/remove   remove one item
 *   POST /cart/clear               empty the cart
 *
 * Presentation responsibilities only (PRD §27.1/§27.6): validate input with
 * the framework validation (bounds sourced from CartRules so the
 * presentation rules and the domain floor can never drift), call exactly
 * ONE application service per action, then redirect to /cart with a flash
 * message. The browser may only send IDENTIFIERS + QUANTITY — never a
 * price (CHK-002: prices are resolved server-side at read time; there is
 * no price input field to trust or ignore). CSRF relies on the global csrf
 * filter (globals on, webhooks excepted) + csrf_input() in the forms.
 *
 * Ownership is inherent: the user id comes from the session-scoped
 * ActorContext (never from input); the use cases re-verify it (IDOR floor).
 *
 * @covers CHK-001 CHK-002 CHK-003 CHK-004 CHK-005
 */
final class CartController extends Controller
{
    // ----------------------------------------------------------------
    // GET /cart — view (ViewModel only; PRD §27.3)
    // ----------------------------------------------------------------

    public function index(): string|RedirectResponse
    {
        $userId = $this->currentUserId();

        if ($userId === null) {
            return redirect()->route('auth-login');
        }

        $view = CartServices::cartReadQuery()->forUser($userId);

        return view('account/cart/view', $this->viewModel($view));
    }

    // ----------------------------------------------------------------
    // POST /cart/items — add (CHK-001/CHK-003)
    // ----------------------------------------------------------------

    public function addItem(): RedirectResponse
    {
        $userId = $this->currentUserId();

        if ($userId === null) {
            return redirect()->route('auth-login');
        }

        if (! $this->validate($this->addItemRules())) {
            return redirect()->to('/cart')->with('error', implode(' ', $this->validator->getErrors()));
        }

        try {
            CartServices::addItemToCart()->handle(
                $userId,
                trim((string) $this->request->getPost('product_slug')),
                (int) $this->request->getPost('license_option_id'),
                (int) $this->request->getPost('quantity'),
            );
        } catch (ProductNotPurchasable | CurrencyMismatch | QuantityOutOfRange $refused) {
            // Domain refusal — surface the reason as the flash error state.
            return redirect()->to('/cart')->with('error', $refused->getMessage());
        } catch (Throwable $failure) {
            // Infrastructure failure: log internally, generic flash — never
            // leak SQL/stack to the client (PRD §11.3).
            log_message('error', '[cart] add item failed: {msg}', ['msg' => $failure->getMessage()]);

            return redirect()->to('/cart')->with('error', 'Adding the item failed. Please try again.');
        }

        return redirect()->to('/cart')->with('message', 'Item added to your cart.');
    }

    // ----------------------------------------------------------------
    // POST /cart/items/{id}/quantity — update (CHK-003/CHK-004)
    // ----------------------------------------------------------------

    public function updateItemQuantity(int $itemId): RedirectResponse
    {
        $userId = $this->currentUserId();

        if ($userId === null) {
            return redirect()->route('auth-login');
        }

        if (! $this->validate($this->updateRules())) {
            return redirect()->to('/cart')->with('error', implode(' ', $this->validator->getErrors()));
        }

        $quantity = (int) $this->request->getPost('quantity');

        try {
            CartServices::updateItemQuantity()->handle($userId, $itemId, $quantity);
        } catch (QuantityOutOfRange | CartItemNotFound $refused) {
            return redirect()->to('/cart')->with('error', $refused->getMessage());
        } catch (Throwable $failure) {
            log_message('error', '[cart] update item failed: {msg}', ['msg' => $failure->getMessage()]);

            return redirect()->to('/cart')->with('error', 'Updating the item failed. Please try again.');
        }

        return redirect()->to('/cart')->with(
            'message',
            $quantity === 0 ? 'Item removed from your cart.' : 'Cart updated.',
        );
    }

    // ----------------------------------------------------------------
    // POST /cart/items/{id}/remove — remove one item (CHK-004)
    // ----------------------------------------------------------------

    public function removeItem(int $itemId): RedirectResponse
    {
        $userId = $this->currentUserId();

        if ($userId === null) {
            return redirect()->route('auth-login');
        }

        try {
            CartServices::removeItemFromCart()->handle($userId, $itemId);
        } catch (CartItemNotFound $refused) {
            return redirect()->to('/cart')->with('error', $refused->getMessage());
        } catch (Throwable $failure) {
            log_message('error', '[cart] remove item failed: {msg}', ['msg' => $failure->getMessage()]);

            return redirect()->to('/cart')->with('error', 'Removing the item failed. Please try again.');
        }

        return redirect()->to('/cart')->with('message', 'Item removed from your cart.');
    }

    // ----------------------------------------------------------------
    // POST /cart/clear — empty the cart (CHK-004)
    // ----------------------------------------------------------------

    public function clear(): RedirectResponse
    {
        $userId = $this->currentUserId();

        if ($userId === null) {
            return redirect()->route('auth-login');
        }

        try {
            CartServices::clearCart()->handle($userId);
        } catch (Throwable $failure) {
            log_message('error', '[cart] clear failed: {msg}', ['msg' => $failure->getMessage()]);

            return redirect()->to('/cart')->with('error', 'Clearing your cart failed. Please try again.');
        }

        return redirect()->to('/cart')->with('message', 'Your cart has been cleared.');
    }

    // ----------------------------------------------------------------
    // ViewModel helpers (PRD §27.6: explicit view data contracts)
    // ----------------------------------------------------------------

    /**
     * Validation rules; bounds are sourced from CartRules so presentation
     * validation and the domain floor can never drift (SearchController
     * pattern).
     *
     * @return array<string, array{label: string, rules: string}>
     */
    private function addItemRules(): array
    {
        return [
            'product_slug' => [
                'label' => 'Product',
                'rules' => 'required|max_length[191]',
            ],
            'license_option_id' => [
                'label' => 'License option',
                'rules' => 'required|is_natural_not_zero',
            ],
            'quantity' => [
                'label' => 'Quantity',
                'rules' => 'required|is_natural_not_zero|less_than_equal_to[' . CartRules::QUANTITY_MAX . ']',
            ],
        ];
    }

    /**
     * @return array<string, array{label: string, rules: string}>
     */
    private function updateRules(): array
    {
        return [
            'quantity' => [
                'label' => 'Quantity',
                'rules' => 'required|is_natural|less_than_equal_to[' . CartRules::QUANTITY_MAX . ']',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function viewModel(CartView $view): array
    {
        $items = array_map(
            static fn (\Modules\Cart\Application\DTO\CartItemView $item): array => $item->toArray(),
            $view->items,
        );

        return [
            'title'        => 'Your cart',
            'items'        => $items,
            'subtotalMinor' => $view->subtotalMinor,
            'currency'     => $view->currency,
            'itemCount'    => $view->itemCount,
            'hasInactive'   => array_any($items, static fn (array $item): bool => (bool) $item['inactive']),
        ];
    }

    /**
     * Session-scoped actor id (built once per request by the
     * ActorContextFilter — RBAC-REQ-01); null only when the session filter
     * did not run, treated as guest → login (ProfileController pattern).
     */
    private function currentUserId(): ?int
    {
        $actor = service('actorContext');

        if ($actor instanceof ActorContext && $actor->userId !== null) {
            return (int) $actor->userId;
        }

        return null;
    }
}
