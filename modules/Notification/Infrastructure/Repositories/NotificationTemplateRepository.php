<?php

declare(strict_types=1);

namespace Modules\Notification\Infrastructure\Repositories;

use CodeIgniter\Database\BaseConnection;
use Common\Time\Clock;
use Modules\Notification\Domain\Contracts\NotificationTemplateRepositoryInterface;
use Modules\Notification\Domain\Entities\NotificationTemplate;

/**
 * Query-Builder repository for notification_templates. "Latest version" is
 * the highest (version) row of a key; history rows are kept inactive.
 */
final class NotificationTemplateRepository implements NotificationTemplateRepositoryInterface
{
    public function __construct(
        private readonly BaseConnection $db,
        private readonly Clock $clock,
    ) {
    }

    public function insert(NotificationTemplate $template): int
    {
        $row = $template->toArray();
        unset($row['id']);

        $now = $this->clock->now()->format('Y-m-d H:i:s');
        $row['created_at'] = $now;
        $row['updated_at'] = $now;

        $this->db->table('notification_templates')->insert($row);

        return (int) $this->db->insertID();
    }

    public function findLatest(string $templateKey): ?NotificationTemplate
    {
        $row = $this->db->table('notification_templates')
            ->where('template_key', $templateKey)
            ->orderBy('version', 'DESC')
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : NotificationTemplate::fromRow($row);
    }

    public function findActive(string $templateKey): ?NotificationTemplate
    {
        $row = $this->db->table('notification_templates')
            ->where('template_key', $templateKey)
            ->where('is_active', 1)
            ->orderBy('version', 'DESC')
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : NotificationTemplate::fromRow($row);
    }

    public function listLatestVersions(): array
    {
        // Highest id per key = the latest version row (ids are monotonic and
        // versions only grow); portable across MySQL and SQLite.
        $latestIds = array_map(
            static fn (array $row): int => (int) $row['latest_id'],
            $this->db->table('notification_templates')
                ->select('MAX(id) AS latest_id')
                ->groupBy('template_key')
                ->get()
                ->getResultArray(),
        );

        if ($latestIds === []) {
            return [];
        }

        $rows = $this->db->table('notification_templates')
            ->whereIn('id', $latestIds)
            ->orderBy('template_key', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(
            static fn (array $row): NotificationTemplate => NotificationTemplate::fromRow($row),
            $rows,
        );
    }

    public function deactivate(int $id): void
    {
        $this->setActive($id, false);
    }

    public function setActive(int $id, bool $active): void
    {
        $this->db->table('notification_templates')
            ->where('id', $id)
            ->update([
                'is_active'   => $active ? 1 : 0,
                'updated_at' => $this->clock->now()->format('Y-m-d H:i:s'),
            ]);
    }
}
