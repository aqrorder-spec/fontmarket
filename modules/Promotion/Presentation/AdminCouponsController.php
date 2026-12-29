<?php

declare(strict_types=1);

namespace Modules\Promotion\Presentation;

use CodeIgniter\Controller;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Money\Money;
use Common\Pagination\PageRequest;
use Modules\Promotion\Application\DTO\CouponView;
use Modules\Promotion\Config\PromotionRules;
use Modules\Promotion\Config\Services as PromotionServices;
use Modules\Promotion\Domain\Enums\DiscountType;
use Modules\Promotion\Domain\Exceptions\DuplicateCoupon;
use RuntimeException;
use Throwable;

/**
 * Admin coupon surface (PRD §6.10 MKT; admin page list includes Coupons)
 * behind the `session` filter — PROMOTIONS_COUPONS_MANAGE (admin only
 * per docs/permission-matrix.md; every command re-checks the gate):
 *
 *   GET  /admin/promotions/coupons                        list + create form
 *   POST /admin/promotions/coupons                        create
 *   POST /admin/promotions/coupons/{id}                   update rules
 *   POST /admin/promotions/coupons/{id}/activate|deactivate lifecycle
 *   GET  /admin/promotions/coupons/{id}/redemptions       usage ledger
 *
 * Presentation responsibilities only (PRD §27.1/§27.6): validate input,
 * call exactly ONE application service per action, then redirect or
 * render ViewModel arrays — no SQL, no state math.
 *
 * @covers MKT-001 MKT-002
 */
final class AdminCouponsController extends Controller
{
    public function index(): ResponseInterface|string
    {
        $actor = $this->currentActor();

        if ($actor === null) {
            return redirect()->to('/login');
        }

        try {
            Authorizer::forActor($actor)->requirePermission(Permissions::PROMOTIONS_COUPONS_MANAGE);
        } catch (AuthorizationDeniedException) {
            return redirect()->to('/admin')->with('error', 'You do not have permission to manage coupons.');
        }

        try {
            // PM5-REM-02 (PM-AUD-05 PM5-PRO-04c): the admin coupon list
            // pages through PageRequest — a bounded, validated `page`
            // (rows past ADMIN_PAGE_SIZE are reachable), never a
            // hardcoded page 1.
            $page = PageRequest::fromQuery((array) service('request')->getGet(), [], 'newest');

            $coupons = PromotionServices::couponQuery()->list($page->page, PromotionRules::ADMIN_PAGE_SIZE);
        } catch (Throwable $failure) {
            log_message('error', '[promotion] coupon list failed: {msg}', ['msg' => $failure->getMessage()]);

            return view('admin/promotions/coupons', $this->viewModel([], 'Loading coupons failed. Please try again.'));
        }

        return view('admin/promotions/coupons', $this->viewModel(
            array_map(static fn (CouponView $view): array => $view->toArray(), $coupons),
            null,
        ));
    }

    public function store(): RedirectResponse
    {
        $actor = $this->currentActor();

        if ($actor === null) {
            return redirect()->to('/login');
        }

        // PM5-REM-02 (PM-AUD-05 PM5-PRO-04d): the permission gate runs
        // BEFORE the form is read — a non-admin posting garbage never
        // reaches DiscountType::from (the pre-fix shape parsed first and
        // answered a \ValueError 500).
        try {
            Authorizer::forActor($actor)->requirePermission(Permissions::PROMOTIONS_COUPONS_MANAGE);
        } catch (AuthorizationDeniedException $refused) {
            return $this->backWithError($refused->getMessage());
        }

        try {
            [$code, $type, $value, $limits, $window] = $this->readForm();

            PromotionServices::createCoupon()->handle(
                $actor,
                $code,
                DiscountType::from($type),
                $value,
                $limits['global'],
                $limits['user'],
                $limits['min_cart'],
                $limits['templates'],
                $window['starts'],
                $window['ends'],
                true,
            );
        } catch (AuthorizationDeniedException $refused) {
            return $this->backWithError($refused->getMessage());
        } catch (DuplicateCoupon $conflict) {
            return $this->backWithError($conflict->getMessage());
        } catch (\InvalidArgumentException $invalid) {
            return $this->backWithError($invalid->getMessage());
        } catch (Throwable $failure) {
            log_message('error', '[promotion] coupon create failed: {msg}', ['msg' => $failure->getMessage()]);

            return $this->backWithError('Creating the coupon failed. Please try again.');
        }

        return redirect()->to('/admin/promotions/coupons')->with('message', 'Coupon created.');
    }

    public function update(int $couponId): RedirectResponse
    {
        $actor = $this->currentActor();

        if ($actor === null) {
            return redirect()->to('/login');
        }

        // PM5-REM-02 (PM-AUD-05 PM5-PRO-04d): the permission gate runs
        // BEFORE the form is read (the same store() discipline).
        try {
            Authorizer::forActor($actor)->requirePermission(Permissions::PROMOTIONS_COUPONS_MANAGE);
        } catch (AuthorizationDeniedException $refused) {
            return $this->backWithError($refused->getMessage());
        }

        try {
            [$code, $type, $value, $limits, $window] = $this->readForm();

            PromotionServices::updateCoupon()->handle(
                $actor,
                $couponId,
                $code,
                DiscountType::from($type),
                $value,
                $limits['global'],
                $limits['user'],
                $limits['min_cart'],
                $limits['templates'],
                $window['starts'],
                $window['ends'],
            );
        } catch (AuthorizationDeniedException $refused) {
            return $this->backWithError($refused->getMessage());
        } catch (DuplicateCoupon $conflict) {
            return $this->backWithError($conflict->getMessage());
        } catch (RuntimeException $missing) {
            throw PageNotFoundException::forPageNotFound();
        } catch (\InvalidArgumentException $invalid) {
            return $this->backWithError($invalid->getMessage());
        } catch (Throwable $failure) {
            log_message('error', '[promotion] coupon update failed: {msg}', ['msg' => $failure->getMessage()]);

            return $this->backWithError('Updating the coupon failed. Please try again.');
        }

        return redirect()->to('/admin/promotions/coupons')->with('message', 'Coupon updated.');
    }

    public function activate(int $couponId): RedirectResponse
    {
        return $this->setActive($couponId, true);
    }

    public function deactivate(int $couponId): RedirectResponse
    {
        return $this->setActive($couponId, false);
    }

    public function redemptions(int $couponId): ResponseInterface|string
    {
        $actor = $this->currentActor();

        if ($actor === null) {
            return redirect()->to('/login');
        }

        try {
            Authorizer::forActor($actor)->requirePermission(Permissions::PROMOTIONS_COUPONS_MANAGE);
        } catch (AuthorizationDeniedException) {
            return redirect()->to('/admin')->with('error', 'You do not have permission to manage coupons.');
        }

        $coupon = PromotionServices::couponQuery()->find($couponId);

        if ($coupon === null) {
            throw PageNotFoundException::forPageNotFound();
        }

        try {
            // PM5-REM-02 (PM-AUD-05 PM5-PRO-04c): the redemption ledger
            // pages through PageRequest — the same bounded `page` as the
            // coupon list.
            $page = PageRequest::fromQuery((array) service('request')->getGet(), [], 'newest');

            $rows = PromotionServices::couponQuery()->redemptionsFor(
                $couponId,
                $page->page,
                PromotionRules::REDEMPTION_PAGE_SIZE,
            );
        } catch (Throwable $failure) {
            log_message('error', '[promotion] redemption list failed: {msg}', ['msg' => $failure->getMessage()]);

            $rows = null;
        }

        return view('admin/promotions/coupons/redemptions', [
            'title'    => 'Coupon redemptions',
            'coupon'   => $coupon->toArray(),
            'coupon_id' => $couponId,
            'rows'     => $rows,
        ]);
    }

    // ----------------------------------------------------------------
    // ViewModel helpers (PRD §27.6: explicit view data contracts)
    // ----------------------------------------------------------------

    /**
     * @param list<array<string, mixed>> $coupons
     *
     * @return array<string, mixed>
     */
    private function viewModel(array $coupons, ?string $error): array
    {
        $rows = [];

        foreach ($coupons as $coupon) {
            $row = $coupon;

            $row['value_display'] = $coupon['discount_type'] === DiscountType::PERCENTAGE->value
                ? $coupon['discount_value'] . '%'
                : money_fmt(Money::fromMinor((int) $coupon['discount_value'], 'USD'));

            $row['min_cart_display'] = $coupon['min_cart_amount_minor'] !== null
                ? money_fmt(Money::fromMinor((int) $coupon['min_cart_amount_minor'], 'USD'))
                : null;

            $row['templates_display'] = is_array($coupon['eligible_template_ids'])
                ? implode(', ', array_map('strval', $coupon['eligible_template_ids']))
                : null;

            $rows[] = $row;
        }

        return [
            'title'  => 'Coupons',
            'coupons' => $rows,
            'error'  => $error,
        ];
    }

    /**
     * Read + normalize the shared create/update form fields.
     *
     * @return array{0: string, 1: string, 2: int, 3: array{global: ?int, user: ?int, min_cart: ?int, templates: ?array}, 4: array{starts: ?string, ends: ?string}}
     */
    private function readForm(): array
    {
        $request = service('request');

        $code  = strtoupper(trim((string) ($request->getPost('code') ?? '')));
        $type  = (string) ($request->getPost('discount_type') ?? DiscountType::PERCENTAGE->value);
        $value = (int) ($request->getPost('discount_value') ?? 0);

        $global   = $this->nullablePostInt('usage_limit_global');
        $user     = $this->nullablePostInt('usage_limit_per_user');
        $minCart  = $this->nullablePostInt('min_cart_amount');
        $templates = $this->nullablePostIntList('eligible_template_ids');

        $starts = trim((string) ($request->getPost('starts_at') ?? ''));
        $ends   = trim((string) ($request->getPost('ends_at') ?? ''));

        return [
            $code,
            $type,
            $value,
            [
                'global'    => $global,
                'user'      => $user,
                'min_cart'  => $minCart,
                'templates' => $templates,
            ],
            [
                'starts' => $starts === '' ? null : $starts,
                'ends'   => $ends === '' ? null : $ends,
            ],
        ];
    }

    private function nullablePostInt(string $field): ?int
    {
        $raw = trim((string) (service('request')->getPost($field) ?? ''));

        // PM5-REM-02 (PM-AUD-05 PM5-PRO-04e): null ONLY for an ABSENT/empty
        // field — 0 and negatives reach the entity's < 1 refusal and
        // surface as a form error (before the fix a 0 was erased to null:
        // an admin's typo silently created an UNLIMITED coupon).
        if ($raw === '') {
            return null;
        }

        return (int) $raw;
    }

    /**
     * @return list<int>|null
     */
    private function nullablePostIntList(string $field): ?array
    {
        $raw = trim((string) (service('request')->getPost($field) ?? ''));

        if ($raw === '') {
            return null;
        }

        $ids = array_filter(
            array_map('intval', explode(',', $raw)),
            static fn (int $id): bool => $id > 0,
        );

        return $ids === [] ? null : array_values($ids);
    }

    private function setActive(int $couponId, bool $isActive): RedirectResponse
    {
        $actor = $this->currentActor();

        if ($actor === null) {
            return redirect()->to('/login');
        }

        try {
            PromotionServices::setCouponActive()->handle($actor, $couponId, $isActive);
        } catch (AuthorizationDeniedException $refused) {
            return $this->backWithError($refused->getMessage());
        } catch (RuntimeException $missing) {
            throw PageNotFoundException::forPageNotFound();
        } catch (Throwable $failure) {
            log_message('error', '[promotion] coupon activation failed: {msg}', ['msg' => $failure->getMessage()]);

            return $this->backWithError('Changing the coupon state failed. Please try again.');
        }

        return redirect()->to('/admin/promotions/coupons')
            ->with('message', $isActive ? 'Coupon activated.' : 'Coupon deactivated.');
    }

    private function backWithError(string $message): RedirectResponse
    {
        return redirect()->to('/admin/promotions/coupons')->with('error', $message);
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
