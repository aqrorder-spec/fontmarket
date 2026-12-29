<?php

declare(strict_types=1);

namespace Modules\Notification\Application\Commands;

use Common\Authorization\ActorContext;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Contracts\AuditWriterInterface;
use Common\Tx\AtomicTransaction;
use Modules\Notification\Domain\Contracts\NotificationTemplateRepositoryInterface;
use Modules\Notification\Domain\Entities\NotificationTemplate;
use Modules\Notification\Domain\Exceptions\TemplateNotFound;
use RuntimeException;

/**
 * Admin write-side for notification templates (PRD §6.13).
 *
 * Permission gating is the CALLER's job (admin controller checks
 * NOTIFICATION_TEMPLATES_MANAGE per PRD §27.5 rule 5); this command takes
 * the acting admin's id solely for the audit trail (ADR-0012, invariant 13).
 *
 * Versioning: an upsert of an existing key writes a NEW row with version++
 * (UNIQUE(template_key, version)) and deactivates the superseded row — the
 * latest version of a key wins and history is never deleted.
 */
final class TemplateCrud
{
    public function __construct(
        private readonly NotificationTemplateRepositoryInterface $templates,
        private readonly AuditWriterInterface $audit,
    ) {
    }

    /**
     * Create the first version of a key, or a new version of an existing one.
     *
     * PM5-REM-02 (PM-AUD-05 PM5-ADM-04): the command OWNS its permission
     * gate — NOTIFICATION_TEMPLATES_MANAGE from the actor context (a
     * bare actorId string carried no groups).
     *
     * @return NotificationTemplate the persisted latest row
     */
    public function upsert(
        ActorContext $actor,
        string $templateKey,
        string $name,
        string $subject,
        string $bodyHtml,
        bool $isActive = true,
    ): NotificationTemplate {
        Authorizer::forActor($actor)->requirePermission(Permissions::NOTIFICATION_TEMPLATES_MANAGE);

        // PM5-REM-02 (PM-AUD-05 PM5-ADM-01): the versioned template
        // writes and the audit row share ONE AtomicTransaction boundary
        // — a failing audit write rolls the whole upsert back (before the
        // fix the writes landed first and the audit row appended after).
        return AtomicTransaction::run(
            'notification.template_upsert#' . $templateKey,
            function () use ($actor, $templateKey, $name, $subject, $bodyHtml, $isActive): NotificationTemplate {
                $latest = $this->templates->findLatest($templateKey);

                $version = 1;

                if ($latest !== null) {
                    $version = $latest->version + 1;

                    // Superseded version: kept as inactive history (never deleted).
                    $this->templates->deactivate((int) $latest->id);
                }

                $this->templates->insert(new NotificationTemplate(
                    id: null,
                    templateKey: $templateKey,
                    name: $name,
                    subject: $subject,
                    bodyHtml: $bodyHtml,
                    version: $version,
                    isActive: $isActive,
                    locale: $latest?->locale ?? 'en',
                ));

                $persisted = $this->templates->findLatest($templateKey);

                if ($persisted === null) {
                    throw new RuntimeException(sprintf('Template "%s" disappeared after upsert.', $templateKey));
                }

                $this->audit->record('notification.template_upserted', 'notification_template', $templateKey, [
                    'actor_id' => $actor->userId,
                    'version'  => $version,
                ]);

                return $persisted;
            },
        );
    }

    /**
     * Flip the active flag on the LATEST version row of a key.
     *
     * @return NotificationTemplate the persisted latest row
     */
    public function toggleActive(ActorContext $actor, string $templateKey, bool $active): NotificationTemplate
    {
        // PM5-REM-02 (PM-AUD-05 PM5-ADM-04): the command owns the gate —
        // the same NOTIFICATION_TEMPLATES_MANAGE discipline as upsert.
        Authorizer::forActor($actor)->requirePermission(Permissions::NOTIFICATION_TEMPLATES_MANAGE);

        // PM5-REM-02 (PM-AUD-05 PM5-ADM-01): the flag flip and the audit
        // row share ONE AtomicTransaction boundary — a failing audit
        // write rolls the toggle back.
        return AtomicTransaction::run(
            'notification.template_toggle#' . $templateKey,
            function () use ($actor, $templateKey, $active): NotificationTemplate {
                $latest = $this->templates->findLatest($templateKey);

                if ($latest === null) {
                    throw TemplateNotFound::forKey($templateKey);
                }

                $this->templates->setActive((int) $latest->id, $active);

                $persisted = $this->templates->findLatest($templateKey);

                if ($persisted === null) {
                    throw new RuntimeException(sprintf('Template "%s" disappeared after toggle.', $templateKey));
                }

                $this->audit->record('notification.template_toggled', 'notification_template', $templateKey, [
                    'actor_id' => $actor->userId,
                    'active'   => $active,
                ]);

                return $persisted;
            },
        );
    }
}
