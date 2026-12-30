<?php

declare(strict_types=1);

namespace Modules\Notification\Application;

use Modules\Notification\Domain\Contracts\NotificationTemplateRepositoryInterface;
use Modules\Notification\Domain\Entities\NotificationTemplate;

/**
 * Subject/body composition for notification emails (PRD §6.13).
 *
 * Two sources, in order:
 *   1. the latest ACTIVE template row for the key (admin-managed content),
 *      rendered through a {token} replacement map built from the event
 *      payload (ids/amounts — never PII, kernel contract);
 *   2. the code-side NEUTRAL fallback (DEC-013: the module ships with no
 *      invented business copy; a factual placeholder notice is rendered
 *      until an administrator registers real template content).
 *
 * Static and framework-free on purpose: the admin preview reuses the exact
 * token machinery with canned SAMPLE values.
 */
final class EmailComposer
{
    private function __construct()
    {
    }

    /**
     * @param array<string, string> $tokens
     *
     * @return array{0: string, 1: string} [subject, html body]
     */
    public static function renderTemplate(NotificationTemplate $template, array $tokens): array
    {
        return $template->render($tokens);
    }

    /**
     * Compose for a replayed event: active template row if present, else the
     * neutral fallback.
     *
     * @return array{0: string, 1: string} [subject, html body]
     */
    public static function compose(
        NotificationTemplateRepositoryInterface $templates,
        string $templateKey,
        ReplayedDomainEvent $event,
    ): array {
        $template = $templates->findActive($templateKey);

        if ($template !== null) {
            return $template->render(self::tokens($event->eventName(), (string) $event->aggregateId(), $event->payload()));
        }

        return self::neutral($templateKey, $event);
    }

    /**
     * Token map for {placeholder} replacement. Payload values participate
     * only when scalar (nested structures are not renderable tokens).
     *
     * PM-RIDER-01 (PM-AUD-05 §1.6a, 2026-12-30): token values are
     * HTML-ESCAPED at the composer — the body renders as HTML, so any
     * future string payload field is safe by default (today only
     * operator-controlled refs reach the map, but the sink was an
     * HTML-injection hazard by default). The subject tokens carry the
     * same escaped form: the mapped payloads are ids/refs (no special
     * characters in practice), and a subject sink must never be the one
     * place raw payload bytes survive.
     *
     * @param array<string, mixed> $payload
     *
     * @return array<string, string>
     */
    public static function tokens(string $eventName, string $aggregateId, array $payload): array
    {
        $tokens = [
            '{event_name}'   => self::e($eventName),
            '{aggregate_id}' => self::e($aggregateId),
        ];

        foreach ($payload as $key => $value) {
            if ($key === '' || ! is_scalar($value)) {
                continue;
            }

            $tokens['{' . $key . '}'] = self::e((string) $value);
        }

        return $tokens;
    }

    /**
     * Neutral fallback (DEC-013): a plain, factual notice — no invented
     * business copy. Same shape as a rendered template row.
     *
     * @return array{0: string, 1: string} [subject, html body]
     */
    public static function neutral(string $templateKey, ReplayedDomainEvent $event): array
    {
        $subject = sprintf('Notification: %s', $event->eventName());

        $body = sprintf(
            '<p>An automated notification was triggered by the event '
            . '<code>%s</code> (reference <code>%s</code>).</p>'
            . '<p>No customized template is configured for <code>%s</code> yet; '
            . 'this is a neutral placeholder message.</p>',
            self::e($event->eventName()),
            self::e((string) $event->aggregateId()),
            self::e($templateKey),
        );

        return [$subject, $body];
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
