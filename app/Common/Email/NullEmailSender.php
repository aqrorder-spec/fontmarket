<?php

declare(strict_types=1);

namespace Common\Email;

use Common\Contracts\EmailSenderInterface;

/**
 * Fallback email transport binding (mirror of Common\Outbox\NullOutbox and
 * Common\Audit\NullAuditWriter): drops the message after logging — honest
 * no-op so callers need no null checks. Resolved by the kernel
 * service('emailSender') only when the Notification module tree is absent
 * (pruned deployment); the CiEmailSender implementation is otherwise the
 * production binding.
 */
final class NullEmailSender implements EmailSenderInterface
{
    public function send(string $to, string $subject, string $htmlBody): bool
    {
        log_message(
            'info',
            '[email.null] message dropped (Notification module not installed): subject={subject}',
            ['subject' => $subject],
        );

        return false;
    }
}
