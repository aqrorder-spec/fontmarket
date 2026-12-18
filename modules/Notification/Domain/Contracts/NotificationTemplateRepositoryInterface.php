<?php

declare(strict_types=1);

namespace Modules\Notification\Domain\Contracts;

use Modules\Notification\Domain\Entities\NotificationTemplate;

/**
 * Persistence contract for notification_templates rows (PRD §6.13; DEC-013:
 * the module ships with NO template content — rows appear only through admin
 * TemplateCrud and the code neutral fallback covers absence).
 */
interface NotificationTemplateRepositoryInterface
{
    /** Insert a version row; returns the allocated id. */
    public function insert(NotificationTemplate $template): int;

    /** Latest version row for the key, regardless of active flag. */
    public function findLatest(string $templateKey): ?NotificationTemplate;

    /** Latest ACTIVE version row — the render source. */
    public function findActive(string $templateKey): ?NotificationTemplate;

    /**
     * Latest version row of every key (admin listing).
     *
     * @return list<NotificationTemplate>
     */
    public function listLatestVersions(): array;

    /** Flag a superseded version row inactive (history is kept, never deleted). */
    public function deactivate(int $id): void;

    /** Set the active flag on one row (TemplateCrud::toggleActive). */
    public function setActive(int $id, bool $active): void;
}
