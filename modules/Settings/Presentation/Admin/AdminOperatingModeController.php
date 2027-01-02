<?php

declare(strict_types=1);

namespace Modules\Settings\Presentation\Admin;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Permissions;
use Common\Marketplace\CapabilityException;
use Common\Marketplace\MarketplaceKeys;
use Common\Marketplace\OperatingMode;
use Modules\Settings\Config\Services as SettingsServices;
use Modules\Settings\Domain\OperatingMode\InvalidModeTransition;
use Modules\Settings\Domain\OperatingMode\ModeTransitionNotFound;
use Throwable;

/**
 * Admin surface for the marketplace OPERATING MODE (D28-MOM-SURFACE-01 —
 * the register's own D28 remainder): the state machine's HTTP half over
 * the MOM-00..08 spine.
 *
 *   GET  /admin/settings/mode                     the overview (mode,
 *                                                version, open transition,
 *                                                bounded history)
 *   POST /admin/settings/mode/request             request a transition
 *   POST /admin/settings/mode/{id}/cancel          cancel an open one
 *   POST /admin/settings/mode/{id}/approve         the checker's gate
 *   POST /admin/settings/mode/{id}/execute         run the approved one
 *
 * The page read gates on ADMIN_SETTINGS_MANAGE (the SettingsController
 * posture); each ACTION's own command re-checks its authoritative
 * permission (maker-checker: request vs approve are separate). Typed
 * refusals answer flash errors, never 500s. The mode-VERDICT itself is
 * an owner gate — this surface only operates the machine; it never
 * invents which mode the marketplace should be in.
 *
 * @covers MOM-01..08 (the admin HTTP half)
 */
final class AdminOperatingModeController extends Controller
{
    public function index(): ResponseInterface | string
    {
        if (! $this->canManage()) {
            return $this->renderDenied();
        }

        $overview = SettingsServices::operatingModeAdminQuery()->overview(MarketplaceKeys::FONTMARKET);

        return view('admin/settings/mode', $this->viewModelBase() + [
            'configuration'  => $overview['configuration'],
            'openTransition'  => $overview['openTransition'],
            'recent'         => $overview['recent'],
            'modeTargets'    => $this->targetsExcludingCurrent($overview),
        ]);
    }

    public function request(): RedirectResponse
    {
        $actor = $this->currentActor();

        if ($actor === null) {
            return redirect()->to('/login');
        }

        $target = trim((string) $this->request->getPost('target_mode'));
        $reason = trim((string) $this->request->getPost('reason'));

        if ($reason === '') {
            return $this->backWithError('A reason is required to request a mode transition.');
        }

        try {
            $targetMode = OperatingMode::fromStored($target);
        } catch (\Throwable $unknown) {
            return $this->backWithError('Unknown target mode: ' . ($target === '' ? '(empty)' : $target));
        }

        try {
            SettingsServices::requestModeTransition()->handle($actor, $targetMode, $reason);
        } catch (AuthorizationDeniedException $refused) {
            return $this->backWithError($refused->getMessage());
        } catch (CapabilityException $missing) {
            return $this->backWithError($missing->getMessage());
        } catch (InvalidModeTransition $invalid) {
            // A no-op target / an existing open transition / a BLOCKED
            // preflight — valid admin actions the domain refuses typed.
            return $this->backWithError($invalid->getMessage());
        } catch (Throwable $failure) {
            log_message('error', '[settings] mode request failed: {msg}', ['msg' => $failure->getMessage()]);

            return $this->backWithError('Requesting the mode transition failed. Please try again.');
        }

        $this->flashNotice('Mode transition requested — awaiting approval (or blocked with the preflight report).');

        return redirect()->to('admin/settings/mode');
    }

    public function cancel(int $transitionId): RedirectResponse
    {
        $actor = $this->currentActor();

        if ($actor === null) {
            return redirect()->to('/login');
        }

        try {
            SettingsServices::cancelModeTransition()->handle($actor, $transitionId);
        } catch (AuthorizationDeniedException $refused) {
            return $this->backWithError($refused->getMessage());
        } catch (ModeTransitionNotFound $missing) {
            return $this->backWithError($missing->getMessage());
        } catch (InvalidModeTransition $invalid) {
            return $this->backWithError($invalid->getMessage());
        } catch (Throwable $failure) {
            log_message('error', '[settings] mode cancel failed: {msg}', ['msg' => $failure->getMessage()]);

            return $this->backWithError('Cancelling the transition failed. Please try again.');
        }

        $this->flashNotice(sprintf('Transition #%d cancelled.', $transitionId));

        return redirect()->to('admin/settings/mode');
    }

    public function approve(int $transitionId): RedirectResponse
    {
        $actor = $this->currentActor();

        if ($actor === null) {
            return redirect()->to('/login');
        }

        try {
            SettingsServices::approveModeTransition()->handle($actor, $transitionId);
        } catch (AuthorizationDeniedException $refused) {
            return $this->backWithError($refused->getMessage());
        } catch (ModeTransitionNotFound $missing) {
            return $this->backWithError($missing->getMessage());
        } catch (InvalidModeTransition $invalid) {
            return $this->backWithError($invalid->getMessage());
        } catch (Throwable $failure) {
            log_message('error', '[settings] mode approve failed: {msg}', ['msg' => $failure->getMessage()]);

            return $this->backWithError('Approving the transition failed. Please try again.');
        }

        $this->flashNotice(sprintf('Transition #%d approved.', $transitionId));

        return redirect()->to('admin/settings/mode');
    }

    public function execute(int $transitionId): RedirectResponse
    {
        $actor = $this->currentActor();

        if ($actor === null) {
            return redirect()->to('/login');
        }

        try {
            SettingsServices::executeModeTransition()->handle($actor, $transitionId);
        } catch (AuthorizationDeniedException $refused) {
            return $this->backWithError($refused->getMessage());
        } catch (ModeTransitionNotFound $missing) {
            return $this->backWithError($missing->getMessage());
        } catch (InvalidModeTransition $invalid) {
            // A FAILED execution reports typed with its failure code —
            // the machine's own vocabulary, surfaced as the flash.
            return $this->backWithError($invalid->getMessage());
        } catch (Throwable $failure) {
            log_message('error', '[settings] mode execute failed: {msg}', ['msg' => $failure->getMessage()]);

            return $this->backWithError('Executing the transition failed. Please try again.');
        }

        $this->flashNotice(sprintf('Transition #%d completed — the operating mode has moved.', $transitionId));

        return redirect()->to('admin/settings/mode');
    }

    // --------------------------------------------------------------------
    // ViewModel helpers (PRD §27.6: explicit view data contracts)
    // --------------------------------------------------------------------

    /**
     * The request form's target options — every mode except the CURRENT
     * one (a no-op request is refused by the domain; the form simply
     * never offers it).
     *
     * @param array<string, mixed> $overview
     *
     * @return list<string>
     */
    private function targetsExcludingCurrent(array $overview): array
    {
        $current = (string) ($overview['configuration']['operating_mode'] ?? '');

        return array_values(array_filter(
            array_map(static fn (OperatingMode $mode): string => $mode->value, OperatingMode::cases()),
            static fn (string $mode): bool => $mode !== $current,
        ));
    }

    private function canManage(): bool
    {
        return service('authorizer')->can(Permissions::ADMIN_SETTINGS_MANAGE);
    }

    /**
     * @return array<string, mixed>
     */
    private function viewModelBase(): array
    {
        return [
            'title'       => 'Marketplace operating mode',
            'canManage'   => $this->canManage(),
            'permissionDenied' => false,
            'notice'      => $this->flashMessage('momAdminNotice'),
            'noticeError' => $this->flashMessage('momAdminError'),
        ];
    }

    private function renderDenied(): string
    {
        $this->response->setStatusCode(403);

        $viewModel = $this->viewModelBase();
        $viewModel['permissionDenied'] = true;
        $viewModel['configuration']    = null;
        $viewModel['openTransition']   = null;
        $viewModel['recent']            = [];
        $viewModel['modeTargets']       = [];

        return view('admin/settings/mode', $viewModel);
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

    private function backWithError(string $message): RedirectResponse
    {
        $this->flashError($message);

        return redirect()->to('admin/settings/mode');
    }

    private function flashNotice(string $message): void
    {
        service('session')->setFlashdata('momAdminNotice', $message);
    }

    private function flashError(string $message): void
    {
        service('session')->setFlashdata('momAdminError', $message);
    }

    private function flashMessage(string $key): ?string
    {
        $message = service('session')->getFlashdata($key);

        return $message === null ? null : (string) $message;
    }
}
