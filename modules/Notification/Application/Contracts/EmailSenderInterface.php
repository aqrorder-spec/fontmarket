<?php

declare(strict_types=1);

namespace Modules\Notification\Application\Contracts;

/**
 * Email transport seam (PRD §6.13): the production implementation wraps the
 * CI4 email service (Infrastructure\CiEmailSender); tests fake it (SpyEmail)
 * so DispatchEmailNotification stays unit-testable without SMTP.
 *
 * Returns true when the transport accepted the message, false when it
 * rejected it; transport-level exceptions propagate (the handler records
 * them as a 'failed' attempt — never re-throws into the drain).
 */
interface EmailSenderInterface
{
    public function send(string $to, string $subject, string $htmlBody): bool;
}
