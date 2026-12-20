<?php

declare(strict_types=1);

namespace Tests\Support\Catalog;

use Modules\License\Application\Contracts\LicenseOptionQueryInterface;
use Modules\License\Application\DTO\LicenseTemplateSummary;

/**
 * ERN-4 instrumentation: wraps ANY LicenseOptionQueryInterface (the real
 * SQL-backed LicenseOptionQuery or a stub) and counts method invocations,
 * so tests can prove the public detail page resolves license template
 * names through ONE batched seam read (findMany) — never per-option
 * find() fan-out.
 *
 * The real seam's findMany issues exactly ONE statement by construction
 * (LicenseTemplateRepository::findMany), so method-call count is a faithful
 * proxy for SQL statement count on that seam.
 */
final class CountingLicenseOptionQuery implements LicenseOptionQueryInterface
{
    /** @var array<string, int> method name => invocation count */
    public array $calls = [];

    public function __construct(private readonly LicenseOptionQueryInterface $inner)
    {
    }

    public function callsOf(string $method): int
    {
        return $this->calls[$method] ?? 0;
    }

    public function reset(): void
    {
        $this->calls = [];
    }

    private function tap(string $method): void
    {
        $this->calls[$method] = ($this->calls[$method] ?? 0) + 1;
    }

    public function listActive(): array
    {
        $this->tap(__FUNCTION__);

        return $this->inner->listActive();
    }

    public function find(int $id): ?LicenseTemplateSummary
    {
        $this->tap(__FUNCTION__);

        return $this->inner->find($id);
    }

    public function findMany(array $ids): array
    {
        $this->tap(__FUNCTION__);

        return $this->inner->findMany($ids);
    }
}
