<?php

declare(strict_types=1);

namespace Modules\Settings\Presentation\Admin;

use CodeIgniter\HTTP\ResponseInterface;
use Common\Authorization\Permissions;
use Modules\Settings\Config\Services as SettingsServices;
use Modules\Settings\Config\SettingsCatalog;
use Modules\Settings\Domain\Exceptions\InvalidSettingValue;

/**
 * Admin surface for marketplace runtime settings (PRD §6.14 SET tail,
 * §13.1/§13.2; REA-MAP §3 module 18).
 *
 * Presentation responsibilities only (PRD §27.1/27.6): the session filter
 * guards the route group, the authoritative ADMIN_SETTINGS_MANAGE check
 * fires here, input is validated with the framework validation (shape) and
 * the SettingsService domain floor (bounds/allow-lists), and the view is a
 * ViewModel-only array. Settings NEVER hold secrets (PRD §13.1) — the
 * catalog is business values only.
 */
final class SettingsController extends \CodeIgniter\Controller
{
    /**
     * Validation rules: catalog-derived per-key shape rules + the mandatory
     * audit reason (alasan, PRD §13.2 last bullet). Numeric bounds are
     * enforced authoritatively in SettingsService (domain floor).
     *
     * @return array<string, array{label: string, rules: string}>
     */
    private function settingRules(): array
    {
        $rules = SettingsCatalog::validationRules();

        $rules['reason'] = ['label' => 'Reason', 'rules' => 'required|max_length[500]'];

        return $rules;
    }

    /**
     * GET admin/settings — the bulk update form with current values.
     */
    public function index(): string
    {
        if (! $this->canManage()) {
            return $this->renderDenied();
        }

        return view('admin/settings/index', $this->viewModelBase() + [
            'fields' => SettingsServices::settingsAdminQuery()->all(),
            'errors' => [],
        ]);
    }

    /**
     * POST admin/settings — bulk update: validate each present field per
     * catalog rules (CI4 shape), then SettingsService->update() per field
     * (authoritative domain floor) with the form's reason. Flashes
     * success/errors and redirects back.
     */
    public function update(): string|ResponseInterface
    {
        if (! $this->canManage()) {
            return $this->renderDenied();
        }

        if (! $this->validate($this->settingRules())) {
            $this->flashError($this->validationErrorsMessage($this->validator?->getErrors() ?? []));

            return redirect()->to('admin/settings');
        }

        $post   = $this->postedData();
        $reason = trim((string) ($post['reason'] ?? ''));

        // PM5-REM-02 (PM-AUD-05 PM5-ADM-04): the service owns the gate —
        // the update takes the ACTOR CONTEXT (a bare actorId carried no
        // groups); the controller's duplicate check is gone.
        $actor = service('actorContext');

        if ($actor === null) {
            return redirect()->to('/login');
        }

        $failures = [];

        foreach (SettingsCatalog::keys() as $key) {
            $value = $this->fieldValue($post, $key);

            try {
                SettingsServices::settingsService()->update($actor, $key, $value, $reason);
            } catch (InvalidSettingValue $invalid) {
                $failures[] = $invalid->getMessage();
            }
        }

        if ($failures !== []) {
            $this->flashError(implode(' ', $failures));

            return redirect()->to('admin/settings');
        }

        $this->flashNotice('Marketplace settings saved.');

        return redirect()->to('admin/settings');
    }

    // --------------------------------------------------------------------
    // ViewModel helpers (PRD §27.6: explicit view data contracts)
    // --------------------------------------------------------------------

    private function canManage(): bool
    {
        return service('authorizer')->can(Permissions::ADMIN_SETTINGS_MANAGE);
    }

    /**
     * Checkbox semantics: an unchecked maintenanceMode never POSTs, so a
     * missing bool field means "off" — every other field reads its posted
     * value (the bulk form always posts all inputs).
     *
     * @param array<string, mixed> $post
     */
    private function fieldValue(array $post, string $key): mixed
    {
        if ($key === 'maintenanceMode') {
            return isset($post[$key]) && $post[$key] !== '0' ? '1' : '0';
        }

        return $post[$key] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    private function viewModelBase(): array
    {
        return [
            'title'       => 'Marketplace settings',
            'canManage'   => $this->canManage(),
            'permissionDenied' => false,
            'notice'      => $this->flashMessage('settingsAdminNotice'),
            'noticeError' => $this->flashMessage('settingsAdminError'),
            'action'      => 'admin/settings',
        ];
    }

    private function renderDenied(): string
    {
        $this->response->setStatusCode(403);

        // NOT viewModelBase() + [...]: the array union keeps the LEFT
        // operand's 'permissionDenied' => false and silently discards the
        // override (the 2026-12-19 CI audit "denied state never renders").
        $viewModel = $this->viewModelBase();
        $viewModel['permissionDenied'] = true;
        $viewModel['fields'] = [];
        $viewModel['errors'] = [];

        return view('admin/settings/index', $viewModel);
    }

    /**
     * ActorContext id for the audit trail (0 = system/no actor context).
     */
    private function actorId(): int
    {
        $context = service('actorContext');

        return $context === null ? 0 : (int) $context->userId;
    }

    /**
     * @return array<string, mixed>
     */
    private function postedData(): array
    {
        $post = $this->request->getPost();

        return is_array($post) ? $post : [];
    }

    /**
     * @param array<string, string> $errors
     */
    private function validationErrorsMessage(array $errors): string
    {
        $parts = [];

        foreach ($errors as $field => $message) {
            $parts[] = sprintf('%s: %s', $field, $message);
        }

        return 'Settings not saved — ' . implode(' ', $parts);
    }

    private function flashNotice(string $message): void
    {
        service('session')->setFlashdata('settingsAdminNotice', $message);
    }

    private function flashError(string $message): void
    {
        service('session')->setFlashdata('settingsAdminError', $message);
    }

    private function flashMessage(string $key): ?string
    {
        $message = service('session')->getFlashdata($key);

        return $message === null ? null : (string) $message;
    }
}
