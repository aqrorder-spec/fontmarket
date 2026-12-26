<?php

declare(strict_types=1);

namespace Modules\Notification\Infrastructure;

use Common\Contracts\EmailSenderInterface;

/**
 * Production email transport (kernel contract — promoted from the
 * module-local interface by the AUTH-002 batch): wraps the CI4 email service
 * (service('email') = \Config\Services::email()). Each send CLEARS the
 * shared service first (clear(true): recipients, CC, BCC, reply-to, custom
 * headers AND attachments — FM-ST-11, storefront re-audit 2026-12-26) and
 * then re-configures the full message state, so no state crosses messages
 * even when a prior send FAILED (the framework's own auto-clear only runs
 * on a successful send, and setTo() replaces recipients while the other
 * channels accumulate).
 *
 * Returns the transport's accept/reject boolean. provider_status stays NULL
 * on attempt rows for this adapter — CI4's Email does not expose a stable
 * provider receipt id (TBD PRD-silent; the column is the seam for one).
 */
final class CiEmailSender implements EmailSenderInterface
{
    public function send(string $to, string $subject, string $htmlBody): bool
    {
        $email = service('email');

        // FM-ST-11: reset the shared service BEFORE configuring this
        // message — a failed prior send leaves its full state behind.
        $email->clear(true);

        $email->setTo($to);
        $email->setSubject($subject);
        $email->setMessage($htmlBody);
        $email->setMailType('html');

        return (bool) $email->send();
    }
}
