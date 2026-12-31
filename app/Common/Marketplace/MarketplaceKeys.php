<?php

declare(strict_types=1);

namespace Common\Marketplace;

/**
 * The marketplace configuration scope keys (the SSOT §6.2: one active
 * configuration per marketplace/scope; global single-store today — no
 * tenant complexity without a demonstrated requirement).
 */
final class MarketplaceKeys
{
    /** The single global marketplace configuration scope. */
    public const FONTMARKET = 'fontmarket';

    /** The single global scope discriminator (scope_key stays deterministic non-null). */
    public const SCOPE_GLOBAL = 'GLOBAL';
}
