<?php

declare(strict_types=1);

namespace Tests\Support\Catalog;

use Modules\Catalog\Domain\Contracts\FontStyleRepositoryInterface;
use Modules\Catalog\Domain\Entities\FontStyle;

/**
 * ERN-4 instrumentation: wraps ANY FontStyleRepositoryInterface (the real
 * SQL repository or a fake) and counts method invocations, so tests can
 * prove the public detail page reads the family's style rows exactly ONCE
 * regardless of how many styles the family carries.
 */
final class CountingFontStyleRepository implements FontStyleRepositoryInterface
{
    /** @var array<string, int> method name => invocation count */
    public array $calls = [];

    public function __construct(private readonly FontStyleRepositoryInterface $inner)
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

    public function insert(FontStyle $style): int
    {
        $this->tap(__FUNCTION__);

        return $this->inner->insert($style);
    }

    public function updateSortOrder(int $styleId, int $sortOrder): void
    {
        $this->tap(__FUNCTION__);

        $this->inner->updateSortOrder($styleId, $sortOrder);
    }

    public function findById(int $id): ?FontStyle
    {
        $this->tap(__FUNCTION__);

        return $this->inner->findById($id);
    }

    public function listByFamily(int $fontFamilyId): array
    {
        $this->tap(__FUNCTION__);

        return $this->inner->listByFamily($fontFamilyId);
    }

    public function maxSortOrder(int $fontFamilyId): int
    {
        $this->tap(__FUNCTION__);

        return $this->inner->maxSortOrder($fontFamilyId);
    }

    public function remove(int $styleId): void
    {
        $this->tap(__FUNCTION__);

        $this->inner->remove($styleId);
    }
}
