<?php

declare(strict_types=1);

namespace Tests\Support\Notification;

use Modules\Notification\Domain\Contracts\NotificationTemplateRepositoryInterface;
use Modules\Notification\Domain\Entities\NotificationTemplate;

/**
 * In-memory notification_templates repository (unit lane): stores rows by
 * id, resolves "latest version per key" like the production repository.
 */
final class InMemoryTemplateRepository implements NotificationTemplateRepositoryInterface
{
    /** @var array<int, array<string, mixed>> */
    private array $rows = [];

    private int $sequence = 0;

    public function insert(NotificationTemplate $template): int
    {
        $id = ++$this->sequence;

        $this->rows[$id] = [
            'id'           => $id,
            'template_key' => $template->templateKey,
            'name'         => $template->name,
            'subject'      => $template->subject,
            'body_html'    => $template->bodyHtml,
            'version'      => $template->version,
            'is_active'    => $template->isActive ? 1 : 0,
            'locale'       => $template->locale,
            'created_at'   => '2026-12-18 12:00:00',
            'updated_at'   => '2026-12-18 12:00:00',
        ];

        return $id;
    }

    public function findLatest(string $templateKey): ?NotificationTemplate
    {
        $latest = null;

        foreach ($this->rows as $row) {
            if ($row['template_key'] !== $templateKey) {
                continue;
            }

            if ($latest === null || $row['version'] > $latest['version']) {
                $latest = $row;
            }
        }

        return $latest === null ? null : NotificationTemplate::fromRow($latest);
    }

    public function findActive(string $templateKey): ?NotificationTemplate
    {
        $latest = null;

        foreach ($this->rows as $row) {
            if ($row['template_key'] !== $templateKey || (int) $row['is_active'] !== 1) {
                continue;
            }

            if ($latest === null || $row['version'] > $latest['version']) {
                $latest = $row;
            }
        }

        return $latest === null ? null : NotificationTemplate::fromRow($latest);
    }

    public function listLatestVersions(): array
    {
        $latestByKey = [];

        foreach ($this->rows as $row) {
            $key = (string) $row['template_key'];

            if (! isset($latestByKey[$key]) || $row['version'] > $latestByKey[$key]['version']) {
                $latestByKey[$key] = $row;
            }
        }

        ksort($latestByKey);

        return array_map(
            static fn (array $row): NotificationTemplate => NotificationTemplate::fromRow($row),
            array_values($latestByKey),
        );
    }

    public function deactivate(int $id): void
    {
        $this->setActive($id, false);
    }

    public function setActive(int $id, bool $active): void
    {
        if (! isset($this->rows[$id])) {
            return;
        }

        $this->rows[$id]['is_active']  = $active ? 1 : 0;
        $this->rows[$id]['updated_at'] = '2026-12-18 12:00:00';
    }
}
