<?php

declare(strict_types=1);

namespace Modules\Notification\Application\Commands;

use Common\Events\DomainEvent;
use Common\Time\Clock;
use Common\Contracts\EmailSenderInterface;
use Modules\Notification\Application\Contracts\OrderRecipientQueryInterface;
use Modules\Notification\Application\EmailComposer;
use Modules\Notification\Application\ReplayedDomainEvent;
use Modules\Notification\Config\NotificationRules;
use Modules\Notification\Domain\Contracts\NotificationAttemptRepositoryInterface;
use Modules\Notification\Domain\Contracts\NotificationTemplateRepositoryInterface;
use Modules\Notification\Domain\Entities\NotificationAttempt;
use Modules\Notification\Domain\Enums\AttemptStatus;
use Modules\Identity\Application\Contracts\UserQueryInterface;
use Throwable;

/**
 * Outbox-replayed event → transactional email (PRD §6.13 NOT).
 *
 * Subscribed per event name by Modules\Notification\Config\Services::register()
 * (explicit list, NOT a wildcard). Resolution order per event:
 *   1. template key from NotificationRules::MAP (event name → template key);
 *   2. recipient user id from the payload keys buyer_id | user_id |
 *      creator_id | actor_id (Identity UserQuery — cross-module seam), or,
 *      when the payload names an ORDER instead, the order's buyer through
 *      OrderRecipientQueryInterface (PM5-REM-01: payment and refund events
 *      carry only an order id and were `skipped` on every delivery);
 *   3. subject/body from the active template row, or the code-side neutral
 *      fallback when no row exists (DEC-013 — no invented business copy);
 *   4. transport via the EmailSenderInterface seam;
 *   5. EVERY outcome is recorded as a notification_attempts row
 *      (sent / failed / skipped).
 *
 * Dispatch resilience: email failures are recorded attempts — they are NEVER
 * re-thrown into the OutboxProcessor, so one bad recipient can never re-fail
 * (and re-deliver) an outbox row. The only exception class that escapes is a
 * repository failure while recording the attempt itself (a DB-level problem
 * the drain should legitimately retry).
 */
final class DispatchEmailNotification
{
    /** Payload keys that may carry the recipient user id, resolution order. */
    private const RECIPIENT_KEYS = ['buyer_id', 'user_id', 'creator_id', 'actor_id'];

    public function __construct(
        private readonly NotificationTemplateRepositoryInterface $templates,
        private readonly NotificationAttemptRepositoryInterface $attempts,
        private readonly UserQueryInterface $users,
        private readonly EmailSenderInterface $email,
        private readonly Clock $clock,
        private readonly OrderRecipientQueryInterface $orders,
    ) {
    }

    /** EventDispatcher handler (subscribed per mapped event name). */
    public function handle(DomainEvent $event): void
    {
        if (! $event instanceof ReplayedDomainEvent) {
            // Only replayed (post-commit, durable) events are emailed; live
            // in-transaction dispatches carry no outbox row to bookkeep.
            log_message(
                'debug',
                '[notification] email skipped for non-replayed event: {name}',
                ['name' => $event->eventName()],
            );

            return;
        }

        $templateKey = NotificationRules::MAP[$event->eventName()] ?? null;

        if ($templateKey === null) {
            // Unreachable through the explicit subscriptions; kept defensive.
            $this->record($event->outboxEventId, null, '', AttemptStatus::Skipped, sprintf(
                'event "%s" is not mapped to a template key',
                $event->eventName(),
            ));

            return;
        }

        $payload = $event->payload();
        $userId  = $this->recipientIdFrom($payload)
            ?? $this->buyerFromOrder($payload);

        if ($userId === null) {
            $this->record($event->outboxEventId, $templateKey, '', AttemptStatus::Skipped, sprintf(
                'payload carries no recipient id key (%s) and no resolvable order buyer',
                implode('|', self::RECIPIENT_KEYS),
            ));

            return;
        }

        $user = $this->users->find($userId);

        if ($user === null || $user->email === '') {
            $this->record($event->outboxEventId, $templateKey, '', AttemptStatus::Skipped, sprintf(
                'recipient user #%d not found',
                $userId,
            ));

            return;
        }

        [$subject, $bodyHtml] = EmailComposer::compose($this->templates, $templateKey, $event);

        try {
            $sent = $this->email->send($user->email, $subject, $bodyHtml);
        } catch (Throwable $failure) {
            // Transport exception: recorded, never re-thrown into the drain.
            $this->record($event->outboxEventId, $templateKey, $user->email, AttemptStatus::Failed, self::truncate($failure->getMessage()));

            return;
        }

        $this->record(
            $event->outboxEventId,
            $templateKey,
            $user->email,
            $sent ? AttemptStatus::Sent : AttemptStatus::Failed,
            $sent ? null : 'email transport rejected the message (see application logs)',
        );
    }

    /**
     * PM5-REM-01 (PM5-NOT-03): an ORDER-derived payload names the order, not
     * the addressee — the buyer behind that order is the recipient.
     *
     * @param array<string, mixed> $payload
     */
    private function buyerFromOrder(array $payload): ?int
    {
        $orderId = (int) ($payload['order_id'] ?? 0);

        return $orderId > 0 ? $this->orders->buyerIdForOrder($orderId) : null;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function recipientIdFrom(array $payload): ?int
    {
        foreach (self::RECIPIENT_KEYS as $key) {
            if (! isset($payload[$key])) {
                continue;
            }

            $id = (int) $payload[$key];

            if ($id > 0) {
                return $id;
            }
        }

        return null;
    }

    private function record(int $outboxEventId, ?string $templateKey, string $recipient, AttemptStatus $status, ?string $error): void
    {
        $this->attempts->insert(new NotificationAttempt(
            id: null,
            outboxEventId: $outboxEventId,
            recipient: $recipient,
            status: $status,
            templateKey: $templateKey,
            channel: 'email',
            providerStatus: null,
            error: $error,
            createdAt: $this->clock->now()->format('Y-m-d H:i:s'),
        ));
    }

    private static function truncate(string $message): string
    {
        return mb_substr($message, 0, 500);
    }
}
