<?php

declare(strict_types=1);

namespace Modules\Notification\Infrastructure;

use Common\Contracts\AuditWriterInterface;
use Common\Time\Clock;
use Modules\Notification\Application\Commands\DispatchEmailNotification;
use Modules\Notification\Application\Commands\TemplateCrud;
use Modules\Notification\Application\Contracts\TemplateAdminQueryInterface;
use Modules\Notification\Application\OutboxProcessor;
use Modules\Notification\Application\ReplayOutboxEvent;
use Modules\Notification\Application\Queries\TemplateAdminQuery;
use Modules\Notification\Domain\Contracts\NotificationAttemptRepositoryInterface;
use Modules\Notification\Domain\Contracts\NotificationTemplateRepositoryInterface;
use Modules\Notification\Domain\Contracts\OutboxEventRepositoryInterface;
use Modules\Notification\Infrastructure\Outbox\DatabaseOutbox;
use Modules\Notification\Infrastructure\Repositories\NotificationAttemptRepository;
use Modules\Notification\Infrastructure\Repositories\NotificationTemplateRepository;
use Modules\Notification\Infrastructure\Repositories\OutboxEventRepository;

/**
 * Notification module infrastructure factory (License/Search pattern).
 *
 * All constructors run through the shared db() connection (CI4 singleton),
 * so the outbox append and every repository write join whatever transaction
 * the caller has open (transactional outbox, invariant 15).
 */
final class DatabaseProvider
{
    public static function outboxEventRepository(): OutboxEventRepositoryInterface
    {
        return new OutboxEventRepository(db(), service('clock'));
    }

    public static function notificationTemplateRepository(): NotificationTemplateRepositoryInterface
    {
        return new NotificationTemplateRepository(db(), service('clock'));
    }

    public static function notificationAttemptRepository(): NotificationAttemptRepositoryInterface
    {
        return new NotificationAttemptRepository(db(), service('clock'));
    }

    public static function databaseOutbox(): DatabaseOutbox
    {
        return new DatabaseOutbox(db(), service('clock'));
    }

    public static function outboxProcessor(): OutboxProcessor
    {
        return new OutboxProcessor(
            self::outboxEventRepository(),
            service('eventDispatcher'),
            service('clock'),
        );
    }

    /**
     * PM-RIDER-03 (PM5-NOT-04 tooling half): the operator replay use case
     * (spark outbox:replay) — the gated + audited wrapper over the
     * processor's single-row path.
     */
    public static function replayOutboxEvent(): ReplayOutboxEvent
    {
        /** @var \Common\Contracts\AuditWriterInterface $auditWriter */
        $auditWriter = service('auditWriter');

        return new ReplayOutboxEvent(
            self::outboxEventRepository(),
            self::outboxProcessor(),
            $auditWriter,
        );
    }

    public static function dispatchEmailNotification(): DispatchEmailNotification
    {
        return new DispatchEmailNotification(
            self::notificationTemplateRepository(),
            self::notificationAttemptRepository(),
            UserQueryProvider::userQuery(),
            self::emailSender(),
            service('clock'),
            new OrderRecipientProvider(),
        );
    }

    /**
     * Email transport (Common\Contracts\EmailSenderInterface since the
     * AUTH-002 batch — the kernel contract the Identity security-email
     * commands consume too). CiEmailSender re-reads service('email') per
     * send, so no state leaks between messages.
     */
    public static function emailSender(): \Common\Contracts\EmailSenderInterface
    {
        return new CiEmailSender();
    }

    public static function templateAdminQuery(): TemplateAdminQueryInterface
    {
        return new TemplateAdminQuery(self::notificationTemplateRepository());
    }

    public static function templateCrud(): TemplateCrud
    {
        /** @var AuditWriterInterface $auditWriter */
        $auditWriter = service('auditWriter');

        return new TemplateCrud(self::notificationTemplateRepository(), $auditWriter);
    }
}
