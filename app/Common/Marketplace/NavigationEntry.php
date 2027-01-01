<?php

declare(strict_types=1);

namespace Common\Marketplace;

/**
 * One projected navigation entry (MOM-04, the SSOT §5 "Navigation": the
 * nav is generated server-side from registered pages, effective
 * capabilities and actor permissions — and is UX ONLY: endpoints keep
 * enforcing through the capability guards, never through visibility).
 */
final class NavigationEntry
{
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly string $href,
    ) {
    }
}
