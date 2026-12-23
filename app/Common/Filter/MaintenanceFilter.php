<?php

declare(strict_types=1);

namespace Common\Filter;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Modules\Settings\Application\Contracts\SettingsServiceInterface;
use Modules\Settings\Config\Services as SettingsServices;
use Throwable;

/**
 * Maintenance-mode gate (SET-001 wave 4; PRD §6.14 "feature flags dan
 * maintenance mode" + §13.2 Marketplace.maintenanceMode): while the
 * persisted setting is ON, the SHOPPING surfaces answer 503 with the
 * maintenance page — admin, auth, and account areas stay reachable so
 * the operator can log in and flip the mode back off.
 *
 * Wired URI-pattern-wise (Config\Filters::$filters), NOT per module
 * route group: one wiring point, no cross-module route churn. The
 * catalog's own description of the switch is the contract — "When on,
 * the storefront shows the maintenance page instead of shopping
 * routes."
 *
 * Read posture: the setting is read through the Settings module's typed
 * service (cache-aside over the store, invalidated on write — the
 * documented dynamic-settings posture, ADR-0018). A settings READ
 * failure degrades to mode OFF (the storefront stays UP): maintenance
 * is an operator's deliberate act; a broken settings store must not
 * take the whole site down — the failure is logged, never silent.
 */
final class MaintenanceFilter implements FilterInterface
{
    /**
     * @param list<string>|null $arguments
     */
    public function before(RequestInterface $request, $arguments = null)
    {
        if (! $this->maintenanceMode()) {
            return null;
        }

        $response = service('response');

        return $response->setStatusCode(503)
            ->setBody(view('storefront/pages/maintenance', [
                'title'       => 'Maintenance',
                'retryHint'   => 'The marketplace is briefly unavailable while we perform maintenance. Please check back soon.',
            ]));
    }

    /**
     * @param list<string>|null $arguments
     */
    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        // Display-only pass-through (the 503 body is complete).
    }

    private function maintenanceMode(): bool
    {
        try {
            $settings = SettingsServices::settingsService();

            return $settings instanceof SettingsServiceInterface && $settings->maintenanceMode();
        } catch (Throwable $failure) {
            log_message(
                'error',
                '[maintenance] settings read failed; maintenance mode stays off: {msg}',
                ['msg' => $failure->getMessage()],
            );

            return false;
        }
    }
}
