<?php

declare(strict_types=1);

namespace Tests\Support\CommerceE2E;

use CodeIgniter\Email\Email;
use RuntimeException;

/**
 * CommerceE2E external boundary (WO §7: "fakes are allowed only at external
 * provider boundaries"): the framework mail transport seam. The PRODUCTION
 * sender (Notification\CiEmailSender) runs for real up to service('email');
 * only the mailer's send() is intercepted, so nothing leaves the process and
 * no SMTP credential exists. Every message the application handed the
 * transport is recorded for assertion.
 */
final class RecordingEmail extends Email
{
    /** @var list<array{to: string, subject: string, body: string}> */
    public array $captured = [];

    /**
     * Two outage postures, both real: an unreachable transport THROWS (here:
     * `->accepts = false`); a rejecting one answers false without throwing
     * (`->rejects = true`). The application treats them differently.
     */
    public bool $accepts = true;

    public bool $rejects = false;

    /** @var array{to: string, subject: string, body: string} */
    private array $draft = ['to' => '', 'subject' => '', 'body' => ''];

    public function setTo($to)
    {
        $this->draft['to'] = is_array($to) ? implode(', ', $to) : (string) $to;

        return parent::setTo($to);
    }

    public function setSubject($subject)
    {
        $this->draft['subject'] = (string) $subject;

        return parent::setSubject($subject);
    }

    public function setMessage($body)
    {
        $this->draft['body'] = (string) $body;

        return parent::setMessage($body);
    }

    public function send($autoClear = true)
    {
        $message       = $this->draft;
        $this->draft   = ['to' => '', 'subject' => '', 'body' => ''];

        if (! $this->accepts) {
            throw new RuntimeException('E2E mail outage: the transport is unreachable.');
        }

        if ($this->rejects) {
            return false;
        }

        $this->captured[] = $message;

        return true;
    }
}
