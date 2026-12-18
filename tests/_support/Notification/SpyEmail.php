<?php

declare(strict_types=1);

namespace Tests\Support\Notification;

use Modules\Notification\Application\Contracts\EmailSenderInterface;
use Throwable;

/**
 * Spy email transport (the EmailSenderInterface seam): configurable
 * accept/reject/throw behavior; every accepted message is recorded for
 * assertion (to / subject / body).
 */
final class SpyEmail implements EmailSenderInterface
{
    /** @var list<array{to: string, subject: string, body: string}> */
    public array $sent = [];

    /** When set, send() throws this instead of returning. */
    public ?Throwable $exception = null;

    public function __construct(
        private readonly bool $accepts = true,
    ) {
    }

    public function send(string $to, string $subject, string $htmlBody): bool
    {
        if ($this->exception !== null) {
            throw $this->exception;
        }

        if (! $this->accepts) {
            return false;
        }

        $this->sent[] = ['to' => $to, 'subject' => $subject, 'body' => $htmlBody];

        return true;
    }
}
