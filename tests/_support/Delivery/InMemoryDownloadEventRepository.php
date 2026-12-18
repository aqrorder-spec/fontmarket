<?php

declare(strict_types=1);

namespace Tests\Support\Delivery;

use Modules\Delivery\Domain\Contracts\DownloadEventRepositoryInterface;
use Modules\Delivery\Domain\Entities\DownloadEvent;

/**
 * In-memory download-event repository (STR-009 unit lane): append + the
 * two bounded reads, mirroring the newest-first ordering of the SQL
 * repository.
 */
final class InMemoryDownloadEventRepository implements DownloadEventRepositoryInterface
{
    /** @var list<array<string, mixed>> */
    private array $rows = [];

    private int $nextId = 1;

    public function __construct(array $events = [])
    {
        foreach ($events as $event) {
            $this->append($event);
        }
    }

    public function append(DownloadEvent $event): void
    {
        $row        = $event->toRow();
        $row['id']  = $this->nextId++;
        $row['created_at'] = $event->createdAt ?? '2026-12-18 10:00:00';

        $this->rows[] = $row;
    }

    public function listForEntitlement(int $entitlementId, int $limit = 50): array
    {
        $selected = array_values(array_filter(
            $this->rows,
            static fn (array $row): bool => (int) ($row['entitlement_id'] ?? -1) === $entitlementId,
        ));

        usort($selected, static fn (array $a, array $b): int => (int) $b['id'] <=> (int) $a['id']);

        return array_map(
            static fn (array $row): DownloadEvent => DownloadEvent::fromRow($row),
            array_slice($selected, 0, max(1, $limit)),
        );
    }

    public function recent(int $limit = 50): array
    {
        $newest = $this->rows;
        usort($newest, static fn (array $a, array $b): int => (int) $b['id'] <=> (int) $a['id']);

        return array_map(
            static fn (array $row): DownloadEvent => DownloadEvent::fromRow($row),
            array_slice($newest, 0, max(1, $limit)),
        );
    }

    /**
     * Raw row exposure for test assertions.
     *
     * @return list<array<string, mixed>>
     */
    public function rows(): array
    {
        return $this->rows;
    }
}
