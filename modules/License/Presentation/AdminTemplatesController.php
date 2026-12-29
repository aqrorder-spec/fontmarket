<?php

declare(strict_types=1);

namespace Modules\License\Presentation;

use CodeIgniter\HTTP\ResponseInterface;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Permissions;
use Common\Pagination\PageRequest;
use Modules\License\Application\CreateTemplate;
use Modules\License\Application\DeactivateTemplate;
use Modules\License\Application\DTO\LicenseTemplateSummary;
use Modules\License\Application\UpdateTemplate;
use Modules\License\Config\Services as LicenseServices;
use Modules\License\Domain\Exceptions\TemplateNameTaken;
use Modules\License\Domain\Exceptions\TemplateNotFound;
use Modules\License\Domain\ValueObjects\UsageLimit;

/**
 * Admin surface for platform-approved license templates (LIC-001).
 *
 * Presentation responsibilities only (PRD §27.1/27.6): validate input with
 * the framework validation (CI4 4.7 carries the former ValidationTrait
 * behavior — validate()/validator — directly on the base Controller),
 * call exactly ONE application service per action, then render ViewModel
 * arrays. No SQL, no state transitions, no permission math in views.
 *
 * Session filter guards the route group; the authoritative permission check
 * (ADMIN_SETTINGS_MANAGE) fires inside each use case. The controller renders
 * a 403 denied state when the actor lacks the permission for read views.
 *
 * @covers LIC-001
 */
final class AdminTemplatesController extends \CodeIgniter\Controller
{
    /** Sort allowlist for the admin listing (bounded + deterministic, PRD §27.2). */
    private const SORTS = ['name', 'id'];

    /**
     * Validation rules (labels included). Usage-limit columns mirror the
     * PRD §6.7 example dimensions; empty input = limit not set (DEC-013).
     *
     * @var array<string, array{label: string, rules: string}>
     */
    protected array $templateRules = [
        'name'            => ['label' => 'Name', 'rules' => 'required|max_length[191]'],
        'slug'            => ['label' => 'Slug', 'rules' => 'required|max_length[191]|alpha_dash'],
        'description'     => ['label' => 'Description', 'rules' => 'permit_empty|max_length[2000]'],
        'desktop_limit'   => ['label' => 'Desktop limit', 'rules' => 'permit_empty|is_natural|max_length[9]'],
        'webfont_limit'   => ['label' => 'Webfont limit', 'rules' => 'permit_empty|is_natural|max_length[9]'],
        'app_limit'       => ['label' => 'App limit', 'rules' => 'permit_empty|is_natural|max_length[9]'],
        'epub_limit'      => ['label' => 'ePub limit', 'rules' => 'permit_empty|is_natural|max_length[9]'],
        'server_limit'    => ['label' => 'Server limit', 'rules' => 'permit_empty|is_natural|max_length[9]'],
        'broadcast_limit' => ['label' => 'Broadcast limit', 'rules' => 'permit_empty|is_natural|max_length[9]'],
        'is_active'       => ['label' => 'Active', 'rules' => 'permit_empty|in_list[0,1]'],
    ];

    public function index(): string
    {
        if (! $this->canManage()) {
            return $this->renderDenied();
        }

        $pageRequest = $this->pageRequest();
        $scopeAll    = $this->request->getGet('scope') === 'all';

        $page = LicenseServices::licenseOptionQuery()->listForAdmin($pageRequest, $scopeAll);

        $templates = array_map(
            static fn (LicenseTemplateSummary $summary): array => $summary->toArray(),
            $page->items,
        );

        return view('admin/licenses/index', $this->viewModelBase() + [
            'templates'  => $templates,
            'scopeAll'    => $scopeAll,
            'pagination' => [
                'page'        => $page->page,
                'perPage'     => $page->perPage,
                'total'       => $page->total,
                'totalPages' => $page->totalPages(),
                'hasPrevious' => $page->hasPrevious(),
                'hasNext'     => $page->hasNext(),
            ],
        ]);
    }

    public function create(): string
    {
        if (! $this->canManage()) {
            return $this->renderDenied();
        }

        return view('admin/licenses/form', $this->formViewModel(
            $this->formValues($this->postedData(), null),
            [],
            'admin/licenses/store',
            null,
        ));
    }

    public function store(): string|ResponseInterface
    {
        // PM5-REM-02 (PM-AUD-05 PM5-ADM-04, the behavioral gate lane's
        // exposure): the permission gate runs BEFORE the form is validated
        // — a non-admin's POST never renders the 200 form back (the
        // pre-fix shape validated first and answered HTTP 200).
        if (! $this->canManage()) {
            return $this->renderDenied();
        }

        if (! $this->validate($this->templateRules)) {
            return view('admin/licenses/form', $this->formViewModel(
                $this->formValues($this->postedData(), null),
                $this->validator->getErrors(),
                'admin/licenses/store',
                null,
            ));
        }

        try {
            (new CreateTemplate(LicenseServices::licenseTemplateRepository()))
                ->handle($this->templateInput());
        } catch (TemplateNameTaken $exception) {
            return view('admin/licenses/form', $this->formViewModel(
                $this->formValues($this->postedData(), null),
                ['name' => $exception->getMessage()],
                'admin/licenses/store',
                null,
            ));
        } catch (AuthorizationDeniedException) {
            return $this->renderDenied();
        }

        $this->flashNotice('License template created.');

        return redirect()->to('admin/licenses');
    }

    public function edit(int $id): string|ResponseInterface
    {
        if (! $this->canManage()) {
            return $this->renderDenied();
        }

        $summary = LicenseServices::licenseOptionQuery()->find($id);

        if ($summary === null) {
            $this->flashError('License template not found.');

            return redirect()->to('admin/licenses');
        }

        return view('admin/licenses/form', $this->formViewModel(
            $this->formValues($this->postedData(), $summary),
            [],
            'admin/licenses/' . $id . '/update',
            $id,
        ));
    }

    public function update(int $id): string|ResponseInterface
    {
        // PM5-REM-02 (PM-AUD-05 PM5-ADM-04, the behavioral gate lane's
        // exposure): the same gate-before-validate discipline as store().
        if (! $this->canManage()) {
            return $this->renderDenied();
        }

        if (! $this->validate($this->templateRules)) {
            return view('admin/licenses/form', $this->formViewModel(
                $this->formValues($this->postedData(), null),
                $this->validator->getErrors(),
                'admin/licenses/' . $id . '/update',
                $id,
            ));
        }

        try {
            (new UpdateTemplate(LicenseServices::licenseTemplateRepository()))
                ->handle($id, $this->templateInput());
        } catch (TemplateNameTaken $exception) {
            return view('admin/licenses/form', $this->formViewModel(
                $this->formValues($this->postedData(), null),
                ['name' => $exception->getMessage()],
                'admin/licenses/' . $id . '/update',
                $id,
            ));
        } catch (TemplateNotFound) {
            $this->flashError('License template not found.');

            return redirect()->to('admin/licenses');
        } catch (AuthorizationDeniedException) {
            return $this->renderDenied();
        }

        $this->flashNotice('License template updated.');

        return redirect()->to('admin/licenses');
    }

    public function deactivate(int $id): string|ResponseInterface
    {
        try {
            (new DeactivateTemplate(LicenseServices::licenseTemplateRepository()))->handle($id);
        } catch (TemplateNotFound) {
            $this->flashError('License template not found.');

            return redirect()->to('admin/licenses');
        } catch (AuthorizationDeniedException) {
            return $this->renderDenied();
        }

        $this->flashNotice('License template deactivated (records are kept).');

        return redirect()->to('admin/licenses');
    }

    // --------------------------------------------------------------------
    // ViewModel helpers (PRD §27.6: explicit view data contracts)
    // --------------------------------------------------------------------

    private function canManage(): bool
    {
        // permission binding decision: ADMIN_SETTINGS_MANAGE (no dedicated license key in matrix)
        return service('authorizer')->can(Permissions::ADMIN_SETTINGS_MANAGE);
    }

    /**
     * @return array<string, mixed>
     */
    private function viewModelBase(): array
    {
        return [
            'title'            => 'License templates',
            'canManageLicenses' => $this->canManage(),
            'permissionDenied'  => false,
            'notice'            => $this->flashMessage('licenseAdminNotice'),
            'noticeError'       => $this->flashMessage('licenseAdminError'),
        ];
    }

    /**
     * @param array<string, string|bool>    $form
     * @param array<string, string>        $errors
     *
     * @return array<string, mixed>
     */
    private function formViewModel(array $form, array $errors, string $action, ?int $templateId): array
    {
        return $this->viewModelBase() + [
            'form'        => $form,
            'errors'      => $errors,
            'action'      => $action,
            'templateId'  => $templateId,
            'submitLabel' => $templateId === null ? 'Create template' : 'Save changes',
            'limitFields' => self::limitFields(),
        ];
    }

    /**
     * Field labels for the usage-limit dimensions (PRD §6.7 example list;
     * labels are technical capacity fields, not business license terms —
     * DEC-013 keeps terms data-driven).
     *
     * @return list<array{field: string, label: string}>
     */
    private static function limitFields(): array
    {
        $labels = [
            UsageLimit::KIND_DESKTOP   => 'Desktop',
            UsageLimit::KIND_WEBFONT   => 'Webfont',
            UsageLimit::KIND_APP       => 'App',
            UsageLimit::KIND_EPUB      => 'ePub',
            UsageLimit::KIND_SERVER    => 'Server',
            UsageLimit::KIND_BROADCAST => 'Broadcast',
        ];

        $fields = [];

        foreach (UsageLimit::LIMIT_COLUMNS as $kind => $column) {
            $fields[] = ['field' => $column, 'label' => $labels[$kind] ?? $kind];
        }

        return $fields;
    }

    private function renderDenied(): string
    {
        $this->response->setStatusCode(403);

        // NOT viewModelBase() + [...]: the array union keeps the LEFT
        // operand's 'permissionDenied' => false and silently discards the
        // override (the 2026-12-19 CI audit "denied state never renders").
        $viewModel = $this->viewModelBase();
        $viewModel['permissionDenied'] = true;
        $viewModel['templates']  = [];
        $viewModel['scopeAll']   = false;
        $viewModel['pagination'] = [
            'page'        => 1,
            'perPage'     => 0,
            'total'       => 0,
            'totalPages'  => 1,
            'hasPrevious' => false,
            'hasNext'     => false,
        ];

        return view('admin/licenses/index', $viewModel);
    }

    /**
     * Form values: POST (validation failure keeps old input) over the
     * persisted summary (edit), over defaults (create).
     *
     * @param array<string, mixed>|null $post
     * @param LicenseTemplateSummary|null $summary
     *
     * @return array<string, string|bool>
     */
    private function formValues(?array $post, ?LicenseTemplateSummary $summary): array
    {
        $values = [
            'name'        => '',
            'slug'        => '',
            'description' => '',
            'is_active'   => true,
        ];

        foreach (UsageLimit::LIMIT_COLUMNS as $column) {
            $values[$column] = '';
        }

        if ($summary !== null) {
            $values['name']        = $summary->name;
            $values['slug']        = $summary->slug;
            $values['description'] = $summary->description;
            $values['is_active']   = $summary->isActive;

            foreach ($summary->usageLimits as $limit) {
                $values[$limit->column()] = (string) $limit->limit;
            }
        }

        if ($post === null) {
            return $values;
        }

        foreach (array_keys($values) as $key) {
            if (array_key_exists($key, $post) && $key !== 'is_active') {
                $values[$key] = (string) $post[$key];
            }
        }

        if (array_key_exists('is_active', $post)) {
            $values['is_active'] = $post['is_active'] !== '0';
        }

        return $values;
    }

    /**
     * POST -> application command array (identifiers only; server-side
     * interpretation, PRD §27.1 rule 4).
     *
     * @return array{name: string, slug: string, description: string, is_active: bool, usageLimits: array<string, int|null>}
     */
    private function templateInput(): array
    {
        $post = $this->postedData();

        $usageLimits = [];

        foreach (UsageLimit::LIMIT_COLUMNS as $kind => $column) {
            $value              = $post[$column] ?? null;
            $usageLimits[$kind] = ($value === null || $value === '') ? null : (int) $value;
        }

        return [
            'name'        => (string) ($post['name'] ?? ''),
            'slug'        => (string) ($post['slug'] ?? ''),
            'description' => (string) ($post['description'] ?? ''),
            'is_active'   => isset($post['is_active']) && $post['is_active'] !== '0',
            'usageLimits' => $usageLimits,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function postedData(): array
    {
        $post = $this->request->getPost();

        return is_array($post) ? $post : [];
    }

    private function pageRequest(): PageRequest
    {
        try {
            return PageRequest::fromQuery($this->request->getGet(), self::SORTS, 'name');
        } catch (\InvalidArgumentException) {
            // Unknown sort falls back to the default rather than a 500.
            return PageRequest::fromQuery([], self::SORTS, 'name');
        }
    }

    private function flashNotice(string $message): void
    {
        service('session')->setFlashdata('licenseAdminNotice', $message);
    }

    private function flashError(string $message): void
    {
        service('session')->setFlashdata('licenseAdminError', $message);
    }

    private function flashMessage(string $key): ?string
    {
        $message = service('session')->getFlashdata($key);

        return $message === null ? null : (string) $message;
    }
}
