<?php

declare(strict_types=1);

namespace Modules\Notification\Application\Queries;

use Modules\Notification\Application\Contracts\TemplateAdminQueryInterface;
use Modules\Notification\Domain\Contracts\NotificationTemplateRepositoryInterface;
use Modules\Notification\Domain\Entities\NotificationTemplate;

/**
 * Admin read-side for notification templates (PRD §6.13).
 *
 * Any-scope (no permission math inside — the boundary controller gates with
 * NOTIFICATION_TEMPLATES_MANAGE per PRD §27.5 rule 5).
 */
final class TemplateAdminQuery implements TemplateAdminQueryInterface
{
    public function __construct(
        private readonly NotificationTemplateRepositoryInterface $templates,
    ) {
    }

    /**
     * Latest version row of every template key.
     *
     * @return list<NotificationTemplate>
     */
    public function listTemplates(): array
    {
        return $this->templates->listLatestVersions();
    }

    public function findTemplate(string $templateKey): ?NotificationTemplate
    {
        return $this->templates->findLatest($templateKey);
    }
}
