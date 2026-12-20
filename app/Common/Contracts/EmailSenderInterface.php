<?php

declare(strict_types=1);

namespace Common\Contracts;

/**
 * Email transport seam (shared kernel contract).
 *
 * Origin: the interface lived at Modules\Notification\Application\Contracts
 * (PRD §6.13 lane); promoted to the shared kernel when the Identity module
 * started consuming it for security emails (AUTH-002 email-verification +
 * password-reset delivery, 2026-12-20) — the exact outbox/audit kernel
 * pattern (Common\Contracts\OutboxInterface / AuditWriterInterface): a
 * cross-module contract belongs to the kernel, never module-to-module.
 *
 * Implementations:
 *   - Common\Email\NullEmailSender (kernel fallback);
 *   - Modules\Notification\Infrastructure\CiEmailSender (production,
 *     wraps service('email')).
 *
 * Security-email delivery policy (AUTH-002): the raw one-time token value
 * must exist ONLY in the sent message body — it is never persisted in
 * plaintext (hashed at rest; PRD AUTH-002 acceptance criteria). That is
 * why these sends go DIRECTLY through this seam, not through the
 * transactional outbox: an outbox row would persist the raw token in
 * its payload column.
 *
 * Returns true when the transport accepted the message, false when it
 * rejected it; transport-level exceptions propagate to the caller (the
 * notification dispatch records them as a 'failed' attempt; the Identity
 * security-email commands log-and-continue).
 */
interface EmailSenderInterface
{
    public function send(string $to, string $subject, string $htmlBody): bool;
}
