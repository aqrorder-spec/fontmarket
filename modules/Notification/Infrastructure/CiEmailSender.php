<?php

declare(strict_types=1);

namespace Modules\Notification\Infrastructure;

use Common\Contracts\EmailSenderInterface;

/**
 * Production email transport (kernel contract — promoted from the
 * module-local interface by the AUTH-002 batch): wraps the CI4 email service
 * (service('email') = \Config\Services::email()). Each send re-sets the
 * full recipient/subject/body state on the shared Email instance, so no
 * state leaks between messages.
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

        $email->setTo($to);
        $email->setSubject($subject);
        $email->setMessage($htmlBody);
        $email->setMailType('html');

        return (bool) $email->send();
    }
}
