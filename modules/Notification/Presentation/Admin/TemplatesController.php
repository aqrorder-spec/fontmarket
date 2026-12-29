<?php

declare(strict_types=1);

namespace Modules\Notification\Presentation\Admin;

use CodeIgniter\HTTP\ResponseInterface;
use Common\Authorization\Permissions;
use Modules\Notification\Application\EmailComposer;
use Modules\Notification\Application\Queries\TemplateAdminQuery;
use Modules\Notification\Config\Services as NotificationServices;
use Modules\Notification\Domain\Entities\NotificationTemplate;

/**
 * Admin surface for notification email templates (PRD §6.13 NOT).
 *
 * Presentation responsibilities only (PRD §27.1/27.6): validate input with
 * the framework validation, call exactly ONE application service per action,
 * render ViewModel arrays (no SQL / permission math in the view).
 *
 * The session filter guards the route group; the authoritative
 * NOTIFICATION_TEMPLATES_MANAGE check fires here (the application command
 * stays permission-free by design and takes actorId only for the audit
 * trail). Non-authorized readers receive a 403 denied state.
 */
final class TemplatesController extends \CodeIgniter\Controller
{
    /**
     * Canned preview values — clearly marked SAMPLE in the view; they never
     * touch real event data (the preview is a rendering check, not a send).
     *
     * @var array<string, int|string>
     */
    private const SAMPLE_PAYLOAD = [
        'order_id'       => 1001,
        'buyer_id'       => 42,
        'user_id'        => 42,
        'creator_id'     => 7,
        'product_id'     => 55,
        'entitlement_id' => 9001,
        'payout_id'      => 314,
        'amount'         => 12500,
        'currency'       => 'USD',
    ];

    /**
     * Validation rules (labels included).
     *
     * @var array<string, array{label: string, rules: string}>
     */
    protected array $templateRules = [
        'template_key' => ['label' => 'Template key', 'rules' => 'required|max_length[191]|regex_match[/^[a-z0-9]+[a-z0-9._-]*$/]'],
        'name'         => ['label' => 'Name', 'rules' => 'required|max_length[191]'],
        'subject'      => ['label' => 'Subject', 'rules' => 'required|max_length[191]'],
        'body_html'    => ['label' => 'Body (HTML)', 'rules' => 'required'],
        'is_active'    => ['label' => 'Active', 'rules' => 'permit_empty|in_list[0,1]'],
    ];

    /**
     * GET admin/notifications/templates — template listing + optional
     * sample preview (?preview=<template_key>).
     */
    public function index(): string
    {
        if (! $this->canManage()) {
            return $this->renderDenied();
        }

        return view('admin/notifications/templates', $this->viewModelBase() + [
            'templates' => $this->templateRows(),
            'preview'   => $this->preview(),
            'form'      => $this->formValues($this->postedData()),
            'errors'    => [],
        ]);
    }

    /**
     * POST admin/notifications/templates — upsert one template (new version
     * on update; history rows are kept inactive).
     */
    public function upsert(): string|ResponseInterface
    {
        if (! $this->canManage()) {
            return $this->renderDenied();
        }

        if (! $this->validate($this->templateRules)) {
            return view('admin/notifications/templates', $this->viewModelBase() + [
                'templates' => $this->templateRows(),
                'preview'   => null,
                'form'      => $this->formValues($this->postedData()),
                'errors'    => $this->validator->getErrors(),
            ]);
        }

        $post = $this->postedData();

        // PM5-REM-02 (PM-AUD-05 PM5-ADM-04): the command owns the gate —
        // the upsert takes the ACTOR CONTEXT (a bare actorId string
        // carried no groups).
        $actor = service('actorContext');

        if ($actor === null) {
            return redirect()->to('/login');
        }

        NotificationServices::templateCrud()->upsert(
            actor: $actor,
            templateKey: (string) ($post['template_key'] ?? ''),
            name: (string) ($post['name'] ?? ''),
            subject: (string) ($post['subject'] ?? ''),
            bodyHtml: (string) ($post['body_html'] ?? ''),
            isActive: isset($post['is_active']) && $post['is_active'] !== '0',
        );

        $this->flashNotice('Notification template saved (new version row).');

        return redirect()->to('admin/notifications/templates');
    }

    // --------------------------------------------------------------------
    // ViewModel helpers (PRD §27.6: explicit view data contracts)
    // --------------------------------------------------------------------

    private function canManage(): bool
    {
        return service('authorizer')->can(Permissions::NOTIFICATION_TEMPLATES_MANAGE);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function templateRows(): array
    {
        return array_map(
            static fn (NotificationTemplate $template): array => $template->toArray(),
            NotificationServices::templateAdminQuery()->listTemplates(),
        );
    }

    /**
     * Sample preview of one template: the persisted subject/body rendered
     * through the SAME token machinery the dispatcher uses, with canned
     * SAMPLE values (marked in the view — never real event data).
     *
     * @return array{key: string, subject: string, bodyHtml: string}|null
     */
    private function preview(): ?array
    {
        $key = (string) ($this->request->getGet('preview') ?? '');

        if ($key === '') {
            return null;
        }

        $template = NotificationServices::templateAdminQuery()->findTemplate($key);

        if ($template === null) {
            return null;
        }

        $tokens = EmailComposer::tokens('SAMPLE.event_name', 'SAMPLE-AGGREGATE', self::SAMPLE_PAYLOAD);

        [$subject, $bodyHtml] = EmailComposer::renderTemplate($template, $tokens);

        return [
            'key'      => $key,
            'subject'  => $subject,
            'bodyHtml' => $bodyHtml,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function viewModelBase(): array
    {
        return [
            'title'                 => 'Notification templates',
            'canManageTemplates'    => $this->canManage(),
            'permissionDenied'      => false,
            'notice'                => $this->flashMessage('notificationAdminNotice'),
            'noticeError'           => $this->flashMessage('notificationAdminError'),
        ];
    }

    /**
     * Repopulate the form after a validation failure (old input wins).
     *
     * @param array<string, mixed>|null $post
     *
     * @return array<string, string|bool>
     */
    private function formValues(?array $post): array
    {
        $values = [
            'template_key' => '',
            'name'         => '',
            'subject'      => '',
            'body_html'    => '',
            'is_active'    => true,
        ];

        if ($post === null) {
            return $values;
        }

        foreach (['template_key', 'name', 'subject', 'body_html'] as $key) {
            if (array_key_exists($key, $post)) {
                $values[$key] = (string) $post[$key];
            }
        }

        if (array_key_exists('is_active', $post)) {
            $values['is_active'] = $post['is_active'] !== '0';
        }

        return $values;
    }

    private function renderDenied(): string
    {
        $this->response->setStatusCode(403);

        // NOT viewModelBase() + [...]: the array union keeps the LEFT
        // operand's 'permissionDenied' => false and silently discards the
        // override (the 2026-12-19 CI audit "denied state never renders").
        $viewModel = $this->viewModelBase();
        $viewModel['permissionDenied'] = true;
        $viewModel['templates'] = [];
        $viewModel['preview']   = null;
        $viewModel['form']     = [
            'template_key' => '', 'name' => '', 'subject' => '', 'body_html' => '', 'is_active' => true,
        ];
        $viewModel['errors']   = [];

        return view('admin/notifications/templates', $viewModel);
    }

    private function actorId(): string
    {
        $context = service('actorContext');

        return $context === null ? 'system' : (string) $context->userId;
    }

    /**
     * @return array<string, mixed>
     */
    private function postedData(): array
    {
        $post = $this->request->getPost();

        return is_array($post) ? $post : [];
    }

    private function flashNotice(string $message): void
    {
        service('session')->setFlashdata('notificationAdminNotice', $message);
    }

    private function flashMessage(string $key): ?string
    {
        $message = service('session')->getFlashdata($key);

        return $message === null ? null : (string) $message;
    }
}
