<?php

declare(strict_types=1);

namespace Modules\Notification\Domain\Entities;

/**
 * Versioned email template row (PRD §6.13; DEC-013: no business copy ships —
 * rows are created by administrators; code holds the neutral fallback).
 *
 * UNIQUE(template_key, version): the highest version of a key is the current
 * content; superseded versions are kept inactive as history. render() applies
 * a {token} replacement map to subject and body (tokens come from the event
 * payload — ids/amounts, never PII).
 */
final class NotificationTemplate
{
    public function __construct(
        public readonly ?int $id,
        public readonly string $templateKey,
        public readonly string $name,
        public readonly string $subject,
        public readonly string $bodyHtml,
        public readonly int $version,
        public readonly bool $isActive,
        public readonly string $locale = 'en',
        public readonly ?string $createdAt = null,
        public readonly ?string $updatedAt = null,
    ) {
    }

    /**
     * @param array<string, mixed|null> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: isset($row['id']) ? (int) $row['id'] : null,
            templateKey: (string) ($row['template_key'] ?? ''),
            name: (string) ($row['name'] ?? ''),
            subject: (string) ($row['subject'] ?? ''),
            bodyHtml: (string) ($row['body_html'] ?? ''),
            version: (int) ($row['version'] ?? 1),
            isActive: (bool) ($row['is_active'] ?? false),
            locale: (string) ($row['locale'] ?? 'en'),
            createdAt: isset($row['created_at']) && $row['created_at'] !== null ? (string) $row['created_at'] : null,
            updatedAt: isset($row['updated_at']) && $row['updated_at'] !== null ? (string) $row['updated_at'] : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'           => $this->id,
            'template_key' => $this->templateKey,
            'name'         => $this->name,
            'subject'      => $this->subject,
            'body_html'    => $this->bodyHtml,
            'version'      => $this->version,
            'is_active'    => $this->isActive ? 1 : 0,
            'locale'       => $this->locale,
            'created_at'   => $this->createdAt,
            'updated_at'   => $this->updatedAt,
        ];
    }

    /** Active-flag clone-with (TemplateCrud::toggleActive). */
    public function withActive(bool $isActive): self
    {
        return new self(
            $this->id,
            $this->templateKey,
            $this->name,
            $this->subject,
            $this->bodyHtml,
            $this->version,
            $isActive,
            $this->locale,
            $this->createdAt,
            $this->updatedAt,
        );
    }

    /**
     * Apply a {token} replacement map to subject and body.
     *
     * @param array<string, string> $tokens
     *
     * @return array{0: string, 1: string} [subject, html body]
     */
    public function render(array $tokens): array
    {
        return [
            strtr($this->subject, $tokens),
            strtr($this->bodyHtml, $tokens),
        ];
    }
}
