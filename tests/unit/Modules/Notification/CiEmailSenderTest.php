<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Notification;

use CodeIgniter\Email\Email;
use Modules\Notification\Infrastructure\CiEmailSender;
use ReflectionProperty;
use Tests\Support\TestCase;

/**
 * Shared-email-service state isolation (FM-ST-11, storefront re-audit
 * 2026-12-26): the kernel adapter must CLEAR the shared CI4 email service
 * before configuring each message, so no recipients / CC / BCC /
 * reply-to / custom headers / attachments cross messages — including the
 * failed-send posture, where the framework's own auto-clear never runs
 * (CI4 clears only on a successful send, and setTo() replaces recipients
 * while the other channels accumulate).
 *
 * The recording double SUBCLASSES the real framework Email class: only
 * send() is intercepted (the captured snapshot is read through
 * reflection, visibility-proof); every setter / clear mutation runs the
 * REAL vendor code, so the accumulation semantics under test are the
 * framework's own, never a mock's guess.
 *
 * @covers FM-ST-11
 */
final class CiEmailSenderTest extends TestCase
{
    protected function tearDown(): void
    {
        // Do not leak the recording double into the shared service
        // registry for later lanes in the same phpunit process.
        \Config\Services::injectMock('email', new Email());

        parent::tearDown();
    }

    public function testConsecutiveSendsCarryOnlyTheirOwnMessageState(): void
    {
        $email  = new RecordingEmail();
        \Config\Services::injectMock('email', $email);
        $sender = new CiEmailSender();

        $this->assertTrue($sender->send('first@example.test', 'Subject one', '<p>one</p>'));
        $this->assertTrue($sender->send('second@example.test', 'Subject two', '<p>two</p>'));

        $this->assertCount(2, $email->captured);
        $this->assertSame(['first@example.test'], $email->captured[0]['recipients']);
        $this->assertSame('Subject one', $email->captured[0]['subject']);
        $this->assertSame('<p>one</p>', $email->captured[0]['body']);
        $this->assertSame(['second@example.test'], $email->captured[1]['recipients']);
        $this->assertSame('Subject two', $email->captured[1]['subject']);
        $this->assertSame('<p>two</p>', $email->captured[1]['body']);

        // No cross-talk channels on the second message.
        $this->assertSame([], $email->captured[1]['cc']);
        $this->assertSame([], $email->captured[1]['bcc']);
        $this->assertSame([], $email->captured[1]['attachments']);
    }

    public function testLeftoversFromAPriorFailedSendNeverReachTheNextMessage(): void
    {
        $email  = new RecordingEmail();
        \Config\Services::injectMock('email', $email);
        $sender = new CiEmailSender();

        // The PRIOR send failed (false) — the framework's auto-clear does
        // not run on failure, so the full message state stays on the
        // shared service (the exact leak surface FM-ST-11 closes).
        $email->sendResult = false;
        $this->assertFalse($sender->send('first@example.test', 'Subject one', '<p>one</p>'));
        $email->sendResult = true;

        // Stale channels a previous configuration left on the SHARED
        // service between the two sends.
        $email->setCc('cc-stale@example.test');
        $email->setBcc('bcc-stale@example.test');
        $email->setReplyTo('reply-stale@example.test');
        $email->setHeader('X-Custom-Stale', 'leftover');

        $attachment = tempnam(sys_get_temp_dir(), 'fm-email-state');
        file_put_contents($attachment, 'stale attachment');
        $email->attach($attachment);

        $this->assertTrue($sender->send('second@example.test', 'Subject two', '<p>two</p>'));

        $second = $email->captured[1];

        $this->assertSame(['second@example.test'], $second['recipients']);
        $this->assertSame([], $second['cc']);
        $this->assertSame([], $second['bcc']);
        $this->assertSame([], $second['attachments']);
        $this->assertArrayNotHasKey('X-Custom-Stale', $second['headers']);
        $this->assertFalse($second['replyToFlag']);

        unlink($attachment);
    }
}

/**
 * Recording double: the REAL framework Email class; send() captures the
 * full message state (reflection — visibility-proof) and returns the
 * scripted result instead of touching any transport.
 */
final class RecordingEmail extends Email
{
    /** @var list<array<string, mixed>> */
    public array $captured = [];

    public bool $sendResult = true;

    public function send($autoClear = true): bool
    {
        // CI4 stashes the RAW subject in tmpArchive['subject'] and stores
        // the 'Subject' header in MIME Q-encoded form (=?UTF-8?Q?...?=) —
        // the capture reads the raw value the application handed the
        // transport; everything else comes off the real properties.
        $tmpArchive = self::prop($this, 'tmpArchive');
        $subject    = is_array($tmpArchive) ? (string) ($tmpArchive['subject'] ?? '') : '';

        $this->captured[] = [
            'recipients'  => self::prop($this, 'recipients'),
            'cc'          => self::prop($this, 'CCArray'),
            'bcc'         => self::prop($this, 'BCCArray'),
            'subject'     => $subject,
            'body'        => self::prop($this, 'body'),
            'headers'     => self::prop($this, 'headers'),
            'attachments' => self::prop($this, 'attachments'),
            'replyToFlag' => self::prop($this, 'replyToFlag'),
        ];

        return $this->sendResult;
    }

    private static function prop(Email $email, string $name): mixed
    {
        $property = new ReflectionProperty(Email::class, $name);
        $property->setAccessible(true);

        return $property->getValue($email);
    }
}
