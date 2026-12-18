<?php

declare(strict_types=1);

namespace Modules\Notification\Application\Contracts;

use Modules\Notification\Domain\Entities\NotificationTemplate;

/**
 * Admin read contract for notification templates (PRD §6.13).
 *
 * Any-scope by design: the CALLER gates access with the
 * NOTIFICATION_TEMPLATES_MANAGE permission (PRD §27.5 rule 5 — the boundary
 * controller authorizes, the query stays scope-free).
 */
interface TemplateAdminQueryInterface
{
    /**
     * Latest version row of every template key.
     *
     * @return list<NotificationTemplate>
     */
    public function listTemplates(): array;

    /** Latest version row for one key (render + edit form source). */
    public function findTemplate(string $templateKey): ?NotificationTemplate;
}
