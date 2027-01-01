<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\OperatingMode;

/**
 * The transition preflight result (MOM-05/06 — the SSOT §8.2 step 5):
 * the named checks, the production-verification items that stay open on
 * the owner side (§8.3: recorded, NEVER marked passed on mocks), and the
 * pass verdict — blocked on ANY unresolved condition (§8.4).
 *
 * The snapshot JSON is the immutable record persisted with the
 * transition row.
 *
 * @covers MOM-05 MOM-06
 */
final class TransitionPreflight
{
    /**
     * @param list<PreflightCheck> $checks
     * @param list<string>         $productionVerificationRequired
     */
    public function __construct(
        public readonly array $checks,
        public readonly array $productionVerificationRequired = [],
    ) {
    }

    public function passes(): bool
    {
        foreach ($this->checks as $check) {
            if ($check->blocked && $check->count > 0) {
                return false;
            }
        }

        return true;
    }

    /** @return list<PreflightCheck> the blockers (named, with counts) */
    public function blockers(): array
    {
        return array_values(array_filter(
            $this->checks,
            static fn (PreflightCheck $check): bool => $check->blocked && $check->count > 0,
        ));
    }

    /** The canonical snapshot JSON (schema v1). */
    public function snapshotJson(): string
    {
        return json_encode([
            'schema' => 'transition-preflight/1',
            'checks' => array_map(static fn (PreflightCheck $check): array => $check->toArray(), $this->checks),
            'production_verification_required' => $this->productionVerificationRequired,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
