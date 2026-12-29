<?php

declare(strict_types=1);

namespace Modules\Admin\Infrastructure\Audit;

use Common\Authorization\ActorContext;
use Common\Contracts\AuditWriterInterface;
use Common\Time\Clock;
use JsonException;
use Modules\Admin\Config\AdminRules;
use Modules\Admin\Domain\Contracts\AuditLogRepositoryInterface;
use Modules\Admin\Domain\Entities\AuditLogEntry;

/**
 * THE audit writer implementation (ADR-0012; PRD §8.3, invariant 13; this
 * module owns audit_logs).
 *
 * record() builds an AuditLogEntry from the CURRENT ActorContext (actor id,
 * groups, correlation id; null-context when guest), SCRUBS the context
 * (unset keys matching AdminRules::CONTEXT_SCRUB_PATTERN — recursively —
 * plus the MAX_CONTEXT_BYTES length guard) and appends it through the
 * repository, which inserts via the SHARED database connection: the insert
 * joins the caller's open transaction, and if the business write rolls
 * back, the audit row rolls back with it.
 *
 * There is deliberately NO try/catch here — swallowing an insert failure
 * would desynchronize the audit trail from the business write it guards
 * (invariant 15 analogue; DatabaseOutbox precedent).
 *
 * KERNEL WIRING NOTE: `service('auditWriter')` still resolves
 * NullAuditWriter until app/Config/Services::auditWriter() is rewired by
 * the kernel owner (main agent) to Modules\Admin\Config\Services::auditWriter()
 * — the module's own Config\Services registers the factory; it must NOT
 * edit the kernel file (mirror of the DatabaseOutbox outbox() note).
 *
 * @covers ADM (audit writer)
 */
final class DatabaseAuditWriter implements AuditWriterInterface
{
    public function __construct(
        private readonly AuditLogRepositoryInterface $repository,
        private readonly Clock $clock,
        private readonly ?ActorContext $actorContext,
    ) {
    }

    /**
     * Record a sensitive-action audit event.
     *
     * @param array<string, mixed> $context
     */
    public function record(
        string $action,
        string $targetType,
        int|string|null $targetId,
        array $context = [],
    ): void {
        $now   = $this->clock->now();
        $actor = $this->actorContext;

        $entry = new AuditLogEntry(
            null,
            $now,
            $actor?->userId,
            $actor?->groups ?? [],
            $action,
            $targetType,
            $targetId === null ? null : (string) $targetId,
            self::encodeContext($context, $action),
            $actor?->correlationId,
            $now,
        );

        // Insert failures propagate on purpose: they roll back WITH the
        // caller's transaction (invariant 13/15 analogue).
        $this->repository->insert($entry);
    }

    /**
     * Scrub sensitive key names (recursively), then serialize with a hard
     * byte budget. Null for empty context.
     *
     * @param array<string, mixed> $context
     */
    private static function encodeContext(array $context, string $action): ?string
    {
        $scrubbed = self::scrub($context);

        if ($scrubbed === []) {
            return null;
        }

        try {
            $json = (string) json_encode(
                $scrubbed,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );
        } catch (JsonException) {
            // Non-serializable context is a contract violation; storing a
            // lossless marker keeps the trail appendable without leaking
            // the unserializable payload.
            return '{"_scrubbed":"context-not-serializable"}';
        }

        if (strlen($json) > AdminRules::MAX_CONTEXT_BYTES) {
            log_message(
                'info',
                '[audit] context truncated to {bytes} bytes for action {action}',
                ['bytes' => AdminRules::MAX_CONTEXT_BYTES, 'action' => $action],
            );

            // PM5-REM-02 (PM-AUD-05 PM5-ADM-02): the stored value stays
            // DECODABLE JSON on a CHARACTER boundary — an oversized
            // context is re-encoded as the envelope
            // {"_truncated": true, "preview": <mb_strcut prefix>}, the
            // preview shrinking until the whole envelope fits the budget
            // (a raw substr prefix could split a multibyte character and
            // MySQL strict mode rejects that row with `Incorrect string
            // value` — the audit row lost, the caller's transaction
            // poisoned).
            return self::truncateContext($json);
        }

        return $json;
    }

    /**
     * Re-encode an over-budget context JSON as the decodable truncation
     * envelope, shrinking the preview until the envelope fits the byte
     * budget (mb_strcut never splits a character).
     */
    private static function truncateContext(string $json): string
    {
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

        $previewBytes = AdminRules::MAX_CONTEXT_BYTES - 64;

        do {
            try {
                $envelope = (string) json_encode(
                    ['_truncated' => true, 'preview' => mb_strcut($json, 0, $previewBytes, 'UTF-8')],
                    $flags,
                );
            } catch (JsonException) {
                return '{"_truncated":true,"preview":""}';
            }

            $previewBytes -= 64;
        } while (strlen($envelope) > AdminRules::MAX_CONTEXT_BYTES && $previewBytes > 0);

        return $envelope;
    }

    /**
     * Strip keys whose NAME matches the scrub pattern, at every depth.
     *
     * @param array<array-key, mixed> $context
     *
     * @return array<array-key, mixed>
     */
    private static function scrub(array $context): array
    {
        $clean = [];

        foreach ($context as $key => $value) {
            if (is_string($key) && preg_match(AdminRules::CONTEXT_SCRUB_PATTERN, $key) === 1) {
                // Sensitive key — drop the value entirely (never store it,
                // PRD §14.1 L6).
                continue;
            }

            $clean[$key] = is_array($value) ? self::scrub($value) : $value;
        }

        return $clean;
    }
}
