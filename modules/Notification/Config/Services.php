<?php

declare(strict_types=1);

namespace Modules\Notification\Config;

use Common\Events\DomainEvent;
use Modules\Notification\Infrastructure\DatabaseProvider;
use Throwable;

/**
 * Notification module service registration (PRD §6.13 NOT; REA-MAP §3 module
 * 15; ADR-0011), invoked once at pre_system by Config\Services::registerModules().
 *
 * register() may only register shared services/factories and subscribe
 * handlers on service('eventDispatcher') (Identity/Search/License pattern).
 * It must NOT edit kernel files.
 *
 * ################################################################################
 * KERNEL WIRING — COMPLETED (recorded by PM-RIDER-01 §1.6e, 2026-12-30):
 * the step below landed long ago and the stale instruction is retired.
 *
 *   app/Config/Services::outbox() resolves the REAL implementation
 *   (\Modules\Notification\Config\Services::databaseOutbox(), guarded by
 *   class_exists) with NullOutbox applying only when the module tree is
 *   absent; app/Config/Routes.php includes this module's routes file with
 *   every other module's. This module still never edits kernel files
 *   (ADR-0012) — the kernel owner did the wiring.
 * ################################################################################
 *
 * Domain-event subscriptions (PRD §8.3/§8.4 — notification delivery flow):
 * every event name in NotificationRules::MAP is subscribed EXPLICITLY (no
 * wildcard — a full list keeps the coupling visible) to the email dispatch
 * handler. Handler failures are logged and swallowed: a notification failure
 * must never re-fail the OutboxProcessor row that delivered the event — the
 * attempt outcome is recorded in notification_attempts instead.
 *
 * @covers PRD §6.13 (NOT) — module delivery bullets
 */
final class Services
{
    /** @var array<string, \Closure(): object> lazy factories by service name */
    private static array $factories = [];

    /** @var array<string, object> resolved shared instances */
    private static array $shared = [];

    public static function register(): void
    {
        self::factory(
            'outboxEventRepository',
            static fn (): \Modules\Notification\Domain\Contracts\OutboxEventRepositoryInterface
                => DatabaseProvider::outboxEventRepository(),
        );

        self::factory(
            'notificationTemplateRepository',
            static fn (): \Modules\Notification\Domain\Contracts\NotificationTemplateRepositoryInterface
                => DatabaseProvider::notificationTemplateRepository(),
        );

        self::factory(
            'notificationAttemptRepository',
            static fn (): \Modules\Notification\Domain\Contracts\NotificationAttemptRepositoryInterface
                => DatabaseProvider::notificationAttemptRepository(),
        );

        self::factory(
            'databaseOutbox',
            static fn (): \Modules\Notification\Infrastructure\Outbox\DatabaseOutbox
                => DatabaseProvider::databaseOutbox(),
        );

        self::factory(
            'outboxProcessor',
            static fn (): \Modules\Notification\Application\OutboxProcessor
                => DatabaseProvider::outboxProcessor(),
        );

        self::factory(
            'replayOutboxEvent',
            static fn (): \Modules\Notification\Application\ReplayOutboxEvent
                => DatabaseProvider::replayOutboxEvent(),
        );

        self::factory(
            'dispatchEmailNotification',
            static fn (): \Modules\Notification\Application\Commands\DispatchEmailNotification
                => DatabaseProvider::dispatchEmailNotification(),
        );

        self::factory(
            'emailSender',
            static fn (): \Common\Contracts\EmailSenderInterface
                => DatabaseProvider::emailSender(),
        );

        self::factory(
            'templateAdminQuery',
            static fn (): \Modules\Notification\Application\Contracts\TemplateAdminQueryInterface
                => DatabaseProvider::templateAdminQuery(),
        );

        self::factory(
            'templateCrud',
            static fn (): \Modules\Notification\Application\Commands\TemplateCrud
                => DatabaseProvider::templateCrud(),
        );

        // ------------------------------------------------------------
        // Email dispatch subscriptions — one per mapped event name
        // (explicit list, NOT subscribeToAll: the coupling stays visible).
        // ------------------------------------------------------------

        $emailHandler = static function (DomainEvent $event): void {
            try {
                self::dispatchEmailNotification()->handle($event);
            } catch (Throwable $failure) {
                // Dispatch resilience: recorded inside the handler for email
                // failures; anything that still escapes is logged so the
                // OutboxProcessor row is not re-failed by a notification bug.
                log_message(
                    'error',
                    '[notification] email dispatch failed for event {name}: {msg}',
                    ['name' => $event->eventName(), 'msg' => $failure->getMessage()],
                );
            }
        };

        foreach (NotificationRules::MAP as $eventName => $templateKey) {
            service('eventDispatcher')->subscribe($eventName, $emailHandler);
        }
    }

    // ----------------------------------------------------------------
    // Module services (lazy factories; accessors below resolve them)
    // ----------------------------------------------------------------

    public static function outboxEventRepository(bool $fresh = false): \Modules\Notification\Domain\Contracts\OutboxEventRepositoryInterface
    {
        return self::resolve(
            'outboxEventRepository',
            \Modules\Notification\Domain\Contracts\OutboxEventRepositoryInterface::class,
            $fresh,
        );
    }

    public static function notificationTemplateRepository(bool $fresh = false): \Modules\Notification\Domain\Contracts\NotificationTemplateRepositoryInterface
    {
        return self::resolve(
            'notificationTemplateRepository',
            \Modules\Notification\Domain\Contracts\NotificationTemplateRepositoryInterface::class,
            $fresh,
        );
    }

    public static function notificationAttemptRepository(bool $fresh = false): \Modules\Notification\Domain\Contracts\NotificationAttemptRepositoryInterface
    {
        return self::resolve(
            'notificationAttemptRepository',
            \Modules\Notification\Domain\Contracts\NotificationAttemptRepositoryInterface::class,
            $fresh,
        );
    }

    /**
     * The real Common\Contracts\OutboxInterface implementation (ADR-0011).
     * The kernel binding service('outbox') resolves this only AFTER the main
     * agent rewires app/Config/Services::outbox() — see the docblock above.
     */
    public static function databaseOutbox(bool $fresh = false): \Modules\Notification\Infrastructure\Outbox\DatabaseOutbox
    {
        return self::resolve(
            'databaseOutbox',
            \Modules\Notification\Infrastructure\Outbox\DatabaseOutbox::class,
            $fresh,
        );
    }

    /** The drain processor behind `spark outbox:process`. */
    public static function outboxProcessor(bool $fresh = false): \Modules\Notification\Application\OutboxProcessor
    {
        return self::resolve(
            'outboxProcessor',
            \Modules\Notification\Application\OutboxProcessor::class,
            $fresh,
        );
    }

    /** PM-RIDER-03 (PM5-NOT-04): the operator replay use case behind `spark outbox:replay`. */
    public static function replayOutboxEvent(bool $fresh = false): \Modules\Notification\Application\ReplayOutboxEvent
    {
        return self::resolve(
            'replayOutboxEvent',
            \Modules\Notification\Application\ReplayOutboxEvent::class,
            $fresh,
        );
    }

    /** Email dispatch command (subscribed per MAP event name). */
    public static function dispatchEmailNotification(bool $fresh = false): \Modules\Notification\Application\Commands\DispatchEmailNotification
    {
        return self::resolve(
            'dispatchEmailNotification',
            \Modules\Notification\Application\Commands\DispatchEmailNotification::class,
            $fresh,
        );
    }

    /**
     * Email transport (kernel contract since the AUTH-002 batch — the
     * kernel service('emailSender') resolves this; Identity's security
     * email commands consume the same seam).
     */
    public static function emailSender(bool $fresh = false): \Common\Contracts\EmailSenderInterface
    {
        return self::resolve(
            'emailSender',
            \Common\Contracts\EmailSenderInterface::class,
            $fresh,
        );
    }

    public static function templateAdminQuery(bool $fresh = false): \Modules\Notification\Application\Contracts\TemplateAdminQueryInterface
    {
        return self::resolve(
            'templateAdminQuery',
            \Modules\Notification\Application\Contracts\TemplateAdminQueryInterface::class,
            $fresh,
        );
    }

    public static function templateCrud(bool $fresh = false): \Modules\Notification\Application\Commands\TemplateCrud
    {
        return self::resolve(
            'templateCrud',
            \Modules\Notification\Application\Commands\TemplateCrud::class,
            $fresh,
        );
    }

    // ----------------------------------------------------------------

    private static function factory(string $name, \Closure $make): void
    {
        self::$factories[$name] = $make;
    }

    private static function resolve(string $name, string $expected, bool $fresh): object
    {
        if ($fresh) {
            unset(self::$shared[$name]);
        }

        if (! isset(self::$shared[$name])) {
            $make = self::$factories[$name] ?? null;

            if ($make === null) {
                throw new \RuntimeException(sprintf('Service "%s" is not registered.', $name));
            }

            self::$shared[$name] = $make();
        }

        $service = self::$shared[$name];

        if (! $service instanceof $expected) {
            throw new \RuntimeException(sprintf('Service "%s" does not implement %s.', $name, $expected));
        }

        return $service;
    }
}
