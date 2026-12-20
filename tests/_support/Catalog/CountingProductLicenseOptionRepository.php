<?php

declare(strict_types=1);

namespace Tests\Support\Catalog;

use Modules\Catalog\Domain\Contracts\ProductLicenseOptionRepositoryInterface;
use Modules\Catalog\Domain\Entities\ProductLicenseOption;

/**
 * ERN-4 instrumentation: wraps ANY ProductLicenseOptionRepositoryInterface
 * (the real SQL repository or a fake) and counts method invocations, so
 * tests can prove the public detail page reads the product's option rows
 * exactly ONCE regardless of how many options the product carries.
 */
final class CountingProductLicenseOptionRepository implements ProductLicenseOptionRepositoryInterface
{
    /** @var array<string, int> method name => invocation count */
    public array $calls = [];

    public function __construct(private readonly ProductLicenseOptionRepositoryInterface $inner)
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

    public function replaceForProduct(int $productId, array $options): void
    {
        $this->tap(__FUNCTION__);

        $this->inner->replaceForProduct($productId, $options);
    }

    public function listByProduct(int $productId, bool $activeOnly = false): array
    {
        $this->tap(__FUNCTION__);

        return $this->inner->listByProduct($productId, $activeOnly);
    }

    public function findByIdForProduct(int $productId, int $optionId): ?ProductLicenseOption
    {
        $this->tap(__FUNCTION__);

        return $this->inner->findByIdForProduct($productId, $optionId);
    }
}
