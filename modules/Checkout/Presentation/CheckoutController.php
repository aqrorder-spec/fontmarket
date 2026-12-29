<?php

declare(strict_types=1);

namespace Modules\Checkout\Presentation;

use CodeIgniter\Controller;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Money\Money;
use Common\State\InvalidTransitionException;
use Modules\Checkout\Application\DTO\CheckoutSessionView;
use Modules\Checkout\Config\CheckoutRules;
use Modules\Checkout\Config\Services as CheckoutServices;
use Modules\Checkout\Infrastructure\PaymentProvider;
use Modules\Checkout\Domain\Exceptions\CartNotCheckable;
use Modules\Checkout\Domain\Exceptions\CheckoutCurrencyMismatch;
use Modules\Checkout\Domain\Exceptions\CheckoutSessionNotFound;
use Modules\Checkout\Domain\Exceptions\CouponNoLongerValid;
use Modules\Checkout\Domain\Exceptions\PaymentHandoffFailed;
use Modules\Checkout\Domain\Exceptions\PaymentRouteRefused;
use Modules\Order\Domain\Exceptions\OrderIdempotencyConflict;
use Modules\Payment\Domain\Exceptions\GatewayUnavailable;
use Modules\Promotion\Domain\Exceptions\InvalidCoupon;
use Throwable;

/**
 * Checkout surface (CHK-001..004; PRD §6.5) behind the `session` filter:
 *
 *   POST /checkout/sessions                 initiate from the cart
 *   POST /checkout/sessions/{ref}/confirm   place order + payment handoff
 *   POST /checkout/sessions/{ref}/coupon     apply a coupon code (MKT)
 *   POST /checkout/sessions/{ref}/coupon/remove  detach the coupon (MKT)
 *   POST /checkout/sessions/{ref}/abandon   buyer-initiated abandon
 *   GET  /checkout/{ref}                     session landing page
 *   GET  /checkout/{ref}/return              provider return landing
 *                                              (capture-on-return, PAY-005 wave 4)
 *
 * Presentation responsibilities only (PRD §27.1/§27.6): validate input,
 * call exactly ONE application service per action, then redirect or
 * render ViewModel arrays — no SQL, no state math. The browser may only
 * send the session ref from the URL — NEVER a price, a total or any
 * identity beyond the session-scoped actor (CHK-002: everything is
 * resolved server-side at read/confirm time). CSRF relies on the global
 * csrf filter (globals on, webhooks excepted) + csrf_input() in the
 * forms.
 *
 * Ownership is inherent: the user id comes from the session-scoped
 * ActorContext (never from input); the use cases re-verify it and read
 * buyer-scoped (IDOR floor — foreign refs are 404s, no data leak).
 *
 * @covers CHK-001 CHK-002 CHK-003 CHK-004
 */
final class CheckoutController extends Controller
{
    // ----------------------------------------------------------------
    // POST /checkout/sessions — initiate (CHK-001/CHK-002)
    // ----------------------------------------------------------------

    public function start(): RedirectResponse
    {
        $userId = $this->currentUserId();

        if ($userId === null) {
            return redirect()->route('auth-login');
        }

        try {
            $view = CheckoutServices::initiateCheckout()->handle($userId);
        } catch (CartNotCheckable $refused) {
            // Domain refusal — surface the reason as the flash error state.
            return redirect()->to('/cart')->with('error', $refused->getMessage());
        } catch (AuthorizationDeniedException $refused) {
            return redirect()->to('/cart')->with('error', $refused->getMessage());
        } catch (Throwable $failure) {
            // Infrastructure failure: log internally, generic flash — never
            // leak SQL/stack to the client (PRD §11.3).
            log_message('error', '[checkout] initiation failed: {msg}', ['msg' => $failure->getMessage()]);

            return redirect()->to('/cart')->with('error', 'Starting checkout failed. Please try again.');
        }

        return redirect()->to('/checkout/' . $view->sessionRef)
            ->with('message', 'Checkout started. Review your order below.');
    }

    // ----------------------------------------------------------------
    // POST /checkout/sessions/{ref}/confirm — confirm (CHK-003/CHK-004)
    // ----------------------------------------------------------------

    public function confirm(string $sessionRef): RedirectResponse
    {
        $userId = $this->currentUserId();

        if ($userId === null) {
            return redirect()->route('auth-login');
        }

        if (! $this->isValidRef($sessionRef)) {
            throw PageNotFoundException::forPageNotFound();
        }

        try {
            $result = CheckoutServices::confirmCheckout()->handle($userId, $sessionRef);
        } catch (CheckoutSessionNotFound) {
            // Unknown or foreign session: indistinguishable 404 (IDOR).
            throw PageNotFoundException::forPageNotFound();
        } catch (InvalidTransitionException $refused) {
            // Already confirmed/terminal — the landing page shows the
            // placed order's state; CHK-004: no second order was created.
            return redirect()->to('/checkout/' . $sessionRef)
                ->with('error', 'This checkout session was already processed.');
        } catch (CartNotCheckable | CheckoutCurrencyMismatch $refused) {
            return redirect()->to('/cart')->with('error', $refused->getMessage());
        } catch (PaymentRouteRefused $refused) {
            // session-17 P0/P1: unsupported provider x currency route,
            // refused BEFORE any order row exists — the domain message is
            // BUYER-SAFE by construction (names the currency, states no
            // order was placed / nothing was charged, directs to support);
            // provider capability lists and provider ids stay in the log
            // lane only (the use case logged the original refusal).
            return redirect()->to('/checkout/' . $sessionRef)
                ->with('error', $refused->getMessage());
        } catch (PaymentHandoffFailed $failure) {
            // session-17 P1: order placed, but the gateway could not open
            // the payment session — buyer-safe message (no internals);
            // the provider failure detail rides in ->reason() for THIS log
            // lane only. The session stays 'initiated' so the retry replays
            // the SAME order — never a second one.
            log_message('error', '[checkout] payment handoff failed for {ref}: {reason}', [
                'ref'    => $sessionRef,
                'reason' => $failure->reason(),
            ]);

            return redirect()->to('/checkout/' . $sessionRef)
                ->with('error', $failure->getMessage());
        } catch (GatewayUnavailable $refused) {
            // session-17 P1 (regression lane caught this): the configured
            // provider id has no registered adapter — the refusal can
            // surface either at the PRE-ORDER preflight (translated inside
            // the use case) or HERE, at the payment seam RESOLUTION
            // (thrown while the confirm service itself is being built,
            // before the use case runs — so no order row exists either
            // way). Same buyer-safe vocabulary as the preflight refusal;
            // the provider id and registry internals stay in the log lane.
            log_message('error', '[checkout] payment seam refused for {ref}: {msg}', [
                'ref' => $sessionRef,
                'msg' => $refused->getMessage(),
            ]);

            return redirect()->to('/checkout/' . $sessionRef)
                ->with('error', PaymentRouteRefused::forUnavailableProvider()->getMessage());
        } catch (CouponNoLongerValid $refused) {
            // Loud refusal: the buyer removes the coupon and confirms again
            // — the price never changes silently (PRD §6.10).
            return redirect()->to('/checkout/' . $sessionRef)
                ->with('error', $refused->getMessage());
        } catch (OrderIdempotencyConflict $conflict) {
            // PM5-REM-01 (PM-AUD-05 PM5-PRO-02): this session's key already
            // placed an order with DIFFERENT contents (a crash between the
            // placement and the session's confirmed move, then a changed
            // cart) — a retry here can only refuse again, so the buyer is
            // pointed at the order that exists; nothing new was placed.
            // The key stays in the log lane only.
            log_message('error', '[checkout] idempotent replay refused for {ref}: {msg}', [
                'ref' => $sessionRef,
                'msg' => $conflict->getMessage(),
            ]);

            return redirect()->route('orders-index')
                ->with('error', 'An order for this checkout was already placed with different details. Nothing new was placed — please review it under your orders.');
        } catch (AuthorizationDeniedException $refused) {
            return redirect()->to('/cart')->with('error', $refused->getMessage());
        } catch (Throwable $failure) {
            log_message('error', '[checkout] confirmation failed for {ref}: {msg}', [
                'ref' => $sessionRef,
                'msg' => $failure->getMessage(),
            ]);

            return redirect()->to('/checkout/' . $sessionRef)
                ->with('error', 'Confirming your order failed. Please try again.');
        }

        if ($result->paymentRedirectUrl !== null) {
            // Hand the browser to the provider-hosted payment page (or the
            // MVP fake adapter's sandbox page). The browser landing back is
            // NOT proof of payment — the return page reads the payment-side
            // status through the seam (PRD §6.6).
            return redirect()->to($result->paymentRedirectUrl);
        }

        return redirect()->route('orders-index')
            ->with('message', sprintf('Order %s placed. Check its payment status in your orders.', $result->orderNumber));
    }

    // ----------------------------------------------------------------
    // POST /checkout/sessions/{ref}/coupon — apply coupon (MKT-001)
    // ----------------------------------------------------------------

    public function applyCoupon(string $sessionRef): RedirectResponse
    {
        $userId = $this->currentUserId();

        if ($userId === null) {
            return redirect()->route('auth-login');
        }

        if (! $this->isValidRef($sessionRef)) {
            throw PageNotFoundException::forPageNotFound();
        }

        $couponCode = strtoupper(trim((string) (service('request')->getPost('coupon_code') ?? '')));

        try {
            CheckoutServices::applyCouponToCheckout()->handle($userId, $sessionRef, $couponCode);
        } catch (CheckoutSessionNotFound) {
            throw PageNotFoundException::forPageNotFound();
        } catch (InvalidTransitionException $refused) {
            return redirect()->to('/checkout/' . $sessionRef)
                ->with('error', 'This checkout session was already processed.');
        } catch (InvalidCoupon $refused) {
            // PM5-REM-02 (PM-AUD-05 PM5-PRO-04a): the machine reason
            // (not_found/expired/...) NEVER reaches the buyer — the flash
            // carries ONE buyer-safe message, the log carries the reason.
            log_message('info', '[checkout] coupon refused for {ref}: {reason}', [
                'ref'    => $sessionRef,
                'reason' => $refused->reason,
            ]);

            return redirect()->to('/checkout/' . $sessionRef)
                ->with('error', 'This coupon code is not valid.');
        } catch (AuthorizationDeniedException $refused) {
            return redirect()->to('/cart')->with('error', $refused->getMessage());
        } catch (Throwable $failure) {
            log_message('error', '[checkout] coupon apply failed for {ref}: {msg}', [
                'ref' => $sessionRef,
                'msg' => $failure->getMessage(),
            ]);

            return redirect()->to('/checkout/' . $sessionRef)
                ->with('error', 'Applying the coupon failed. Please try again.');
        }

        return redirect()->to('/checkout/' . $sessionRef)
            ->with('message', 'Coupon applied. The order total below reflects the discount.');
    }

    // ----------------------------------------------------------------
    // POST /checkout/sessions/{ref}/coupon/remove — detach coupon (MKT-001)
    // ----------------------------------------------------------------

    public function removeCoupon(string $sessionRef): RedirectResponse
    {
        $userId = $this->currentUserId();

        if ($userId === null) {
            return redirect()->route('auth-login');
        }

        if (! $this->isValidRef($sessionRef)) {
            throw PageNotFoundException::forPageNotFound();
        }

        try {
            CheckoutServices::removeCouponFromCheckout()->handle($userId, $sessionRef);
        } catch (CheckoutSessionNotFound) {
            throw PageNotFoundException::forPageNotFound();
        } catch (InvalidTransitionException $refused) {
            return redirect()->to('/checkout/' . $sessionRef)
                ->with('error', 'This checkout session was already processed.');
        } catch (AuthorizationDeniedException $refused) {
            return redirect()->to('/cart')->with('error', $refused->getMessage());
        } catch (Throwable $failure) {
            log_message('error', '[checkout] coupon remove failed for {ref}: {msg}', [
                'ref' => $sessionRef,
                'msg' => $failure->getMessage(),
            ]);

            return redirect()->to('/checkout/' . $sessionRef)
                ->with('error', 'Removing the coupon failed. Please try again.');
        }

        return redirect()->to('/checkout/' . $sessionRef)
            ->with('message', 'Coupon removed.');
    }

    // ----------------------------------------------------------------
    // POST /checkout/sessions/{ref}/abandon — buyer-initiated abandon (CHK-004)
    // ----------------------------------------------------------------

    public function abandon(string $sessionRef): RedirectResponse
    {
        $userId = $this->currentUserId();

        if ($userId === null) {
            return redirect()->route('auth-login');
        }

        if (! $this->isValidRef($sessionRef)) {
            throw PageNotFoundException::forPageNotFound();
        }

        try {
            CheckoutServices::abandonCheckout()->handle($userId, $sessionRef);
        } catch (CheckoutSessionNotFound) {
            throw PageNotFoundException::forPageNotFound();
        } catch (InvalidTransitionException $refused) {
            return redirect()->to('/checkout/' . $sessionRef)
                ->with('error', 'This checkout session was already processed.');
        } catch (AuthorizationDeniedException $refused) {
            return redirect()->to('/cart')->with('error', $refused->getMessage());
        } catch (Throwable $failure) {
            log_message('error', '[checkout] abandon failed for {ref}: {msg}', [
                'ref' => $sessionRef,
                'msg' => $failure->getMessage(),
            ]);

            return redirect()->to('/checkout/' . $sessionRef)
                ->with('error', 'Abandoning this checkout failed. Please try again.');
        }

        return redirect()->to('/cart')->with('message', 'Checkout session abandoned.');
    }

    // ----------------------------------------------------------------
    // GET /checkout/{ref} and GET /checkout/{ref}/return — landing (CHK-003 read side)
    // ----------------------------------------------------------------

    /**
     * @throws PageNotFoundException unknown/foreign session ref (404)
     */
    public function show(string $sessionRef): string|RedirectResponse
    {
        $userId = $this->currentUserId();

        if ($userId === null) {
            return redirect()->route('auth-login');
        }

        if (! $this->isValidRef($sessionRef)) {
            throw PageNotFoundException::forPageNotFound();
        }

        try {
            $view = CheckoutServices::checkoutSessionQuery()->findForBuyer($userId, $sessionRef);
        } catch (Throwable $failure) {
            log_message('error', '[checkout] session lookup failed for {ref}: {msg}', [
                'ref' => $sessionRef,
                'msg' => $failure->getMessage(),
            ]);

            return view('account/checkout/session', $this->viewModel(null, null,
                'Your checkout session is temporarily unavailable. Please try again shortly.'));
        }

        // Unknown or FOREIGN session refs are indistinguishable: 404.
        if ($view === null) {
            throw PageNotFoundException::forPageNotFound();
        }

        return view('account/checkout/session', $this->viewModelFor($view));
    }

    // ----------------------------------------------------------------
    // GET /checkout/{ref}/return — provider return landing (CHK-004 +
    // PAY-005 wave 4: capture-on-return)
    // ----------------------------------------------------------------

    /**
     * The buyer landed back from the provider's approve page. Orders-v2
     * providers move the money ONLY when the merchant backend POSTs the
     * capture (PAY-005), so the landing triggers the server-side capture
     * for the placed order's pending attempt through the Payment seam —
     * OPPORTUNISTICALLY: any refusal (a buyer who returned without
     * approving, a provider outage) is logged and the page still renders
     * the payment status. The browser landing was never proof of payment
     * (PRD §6.6) and still is not: the webhook lane stays authoritative,
     * and the hourly reconciliation sweep is the safety net.
     *
     * @throws PageNotFoundException unknown/foreign session ref (404)
     */
    public function return(string $sessionRef): string|RedirectResponse
    {
        $userId = $this->currentUserId();

        if ($userId === null) {
            return redirect()->route('auth-login');
        }

        if (! $this->isValidRef($sessionRef)) {
            throw PageNotFoundException::forPageNotFound();
        }

        try {
            $view = CheckoutServices::checkoutSessionQuery()->findForBuyer($userId, $sessionRef);
        } catch (Throwable $failure) {
            log_message('error', '[checkout] return-landing lookup failed for {ref}: {msg}', [
                'ref' => $sessionRef,
                'msg' => $failure->getMessage(),
            ]);

            return view('account/checkout/session', $this->viewModel(null, null,
                'Your checkout session is temporarily unavailable. Please try again shortly.'));
        }

        if ($view === null) {
            throw PageNotFoundException::forPageNotFound();
        }

        if ($view->orderId !== null) {
            try {
                PaymentProvider::capturePendingPayment()->captureForOrder((int) $view->orderId);
            } catch (Throwable $failure) {
                // Refusals here are EXPECTED operational states (buyer
                // returned before approving -> provider 422; provider
                // outage): logged, never surfaced, landing stays safe.
                log_message('error', '[checkout] capture-on-return refused for {ref}: {msg}', [
                    'ref' => $sessionRef,
                    'msg' => $failure->getMessage(),
                ]);
            }

            // Re-read AFTER the capture attempt so the rendered payment
            // block reflects the post-capture state (captured attempt,
            // verified transaction) instead of the pre-landing snapshot.
            try {
                $view = CheckoutServices::checkoutSessionQuery()->findForBuyer($userId, $sessionRef) ?? $view;
            } catch (Throwable $failure) {
                log_message('error', '[checkout] return-landing re-read failed for {ref}: {msg}', [
                    'ref' => $sessionRef,
                    'msg' => $failure->getMessage(),
                ]);
            }
        }

        return view('account/checkout/session', $this->viewModelFor($view));
    }

    // ----------------------------------------------------------------
    // ViewModel helpers (PRD §27.6: explicit view data contracts)
    // ----------------------------------------------------------------

    /**
     * Session-ref shape floor (schema bound from CheckoutRules — the
     * opaque "CO-<22 base62>" refs always fit; malformed refs 404).
     */
    private function isValidRef(string $sessionRef): bool
    {
        return preg_match('/^[A-Za-z0-9-]{1,' . CheckoutRules::SESSION_REF_MAX_LENGTH . '}+$/', $sessionRef) === 1;
    }

    /**
     * @param array<string, mixed>|null $session
     *
     * @return array<string, mixed>
     */
    private function viewModel(?array $session, ?array $payment, ?string $error): array
    {
        return [
            'title'        => 'Checkout',
            'session'      => $session,
            'payment'      => $payment,
            'sessionError' => $error,
        ];
    }

    /**
     * Session ViewModel: display money strings, item rows with display
     * prices, payment block, status badge — all presentation mapping
     * stays OUT of the view (OrdersController pattern).
     */
    private function viewModelFor(CheckoutSessionView $view): array
    {
        $data = $view->toArray();

        $currency = $view->currency;

        $data['title'] = 'Checkout';

        foreach (['subtotal', 'discount', 'fee', 'tax', 'total'] as $field) {
            $data[$field . '_display'] = money_fmt(
                Money::fromMinor((int) $data[$field . '_minor'], $currency),
            );
        }

        $items = [];

        foreach ($view->items as $item) {
            $row = $item;

            if (isset($row['unit_price_minor']) && $row['unit_price_minor'] !== null) {
                $row['unit_price_display'] = money_fmt(
                    Money::fromMinor((int) $row['unit_price_minor'], $currency),
                );
            } else {
                $row['unit_price_display'] = null;
            }

            if (isset($row['line_total_minor']) && $row['line_total_minor'] !== null) {
                $row['line_total_display'] = money_fmt(
                    Money::fromMinor((int) $row['line_total_minor'], $currency),
                );
            } else {
                $row['line_total_display'] = null;
            }

            $items[] = $row;
        }

        $data['items'] = $items;
        $data['status_class'] = $this->statusClass($view->status);

        // Confirm button shows only while the session is actionable; the
        // TTL expiry note replaces it when the window elapsed (the sweep
        // command stamps the status shortly after).
        $data['expired'] = $view->expiresAt !== null
            && strtotime((string) $view->expiresAt) < time();
        $data['can_confirm'] = $view->status === 'initiated' && ! $data['expired'];
        $data['can_abandon'] = in_array($view->status, ['initiated', 'confirmed'], true);

        $payment = $view->paymentStatus;

        $paymentBlock = null;

        if ($payment !== null) {
            $paymentBlock = $payment;
            $paymentBlock['amount_display'] = money_fmt(
                Money::fromMinor((int) ($payment['amount_minor'] ?? 0), (string) ($payment['currency'] ?? $currency)),
            );
            $paymentBlock['status_class'] = $this->paymentStatusClass((string) ($payment['attempt_status'] ?? ''));
        }

        return $this->viewModel($data, $paymentBlock, null);
    }

    /**
     * Session status -> badge modifier (display only; never logic).
     */
    private function statusClass(string $status): string
    {
        return match ($status) {
            'confirmed', 'completed' => 'fm-badge--ok',
            'initiated'               => 'fm-badge--info',
            'failed'                  => 'fm-badge--muted',
            'abandoned'               => 'fm-badge--warn',
            default                   => 'fm-badge',
        };
    }

    /**
     * Payment attempt status -> badge modifier (display only).
     */
    private function paymentStatusClass(string $status): string
    {
        return match ($status) {
            'paid', 'succeeded', 'captured' => 'fm-badge--ok',
            'pending', 'requires_action'     => 'fm-badge--info',
            'failed', 'cancelled'           => 'fm-badge--muted',
            default                          => 'fm-badge',
        };
    }

    /**
     * Session-scoped actor id (built once per request by the
     * ActorContextFilter — RBAC-REQ-01); null only when the session
     * filter did not run, treated as guest → login (CartController
     * pattern).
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
