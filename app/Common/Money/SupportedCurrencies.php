<?php

declare(strict_types=1);

namespace Common\Money;

use InvalidArgumentException;

/**
 * Marketplace supported-currency allowlist (owner decision 2026-12-22,
 * session 15: IDR + USD only).
 *
 * THE confirmed set for every amount persisted by Catalog pricing, Cart,
 * Checkout sessions, Orders, Payment attempts/transactions, Finance
 * payables/ledger/payouts, and related reporting. Server-side enforcement
 * point for PRD §6.9 (no floats, ISO-4217 codes) — front-end validation
 * is UX only and never replaces this gate.
 *
 * Scope guard (recorded in docs/audit/EXTERNAL-INTEGRATION-PLAN.md):
 *   - This is the MARKETPLACE supported set (what the store may price,
 *     cart, order, and persist) — NOT a payment-provider capability set.
 *   - Each payment adapter declares its OWN provider-supported currency
 *     set and refuses currencies the provider cannot actually process
 *     (fail-closed) — e.g. the PayPal adapter checks PayPal's official
 *     REST-API currency list before creating a payment session.
 *   - Display conversion is NOT settlement: no exchange-rate source,
 *     conversion, or settlement policy is invented here; DEC-008
 *     (default currency) stays TBD until the owner ratifies it.
 *
 * Precision policy (explicit, per the same owner decision):
 *   - minor units = major * 100 for BOTH IDR and USD (2 decimals; Money VO
 *     invariant). IDR sen subunits are not used in practice — amounts are
 *     still stored in sen-consistent minor units so every record keeps
 *     the same integer scale; rounding policy is therefore identical for
 *     both currencies (money_fmt renders 2 decimals).
 *   - Decimal input from any client is rejected beyond 2 fraction digits
 *     (Money::fromDecimal) — never silently truncated.
 */
final class SupportedCurrencies
{
    /**
     * The closed marketplace allowlist (owner decision 2026-12-22).
     * EUR was removed from the former catalog list — unsupported now.
     */
    public const ALL = ['IDR', 'USD'];

    /** @return list<string> case values (validation allowlist input). */
    public static function caseValues(): array
    {
        return self::ALL;
    }

    public static function isSupported(string $currency): bool
    {
        return in_array(strtoupper(trim($currency)), self::ALL, true);
    }

    /**
     * Fail-loud gate for persisted currencies.
     *
     * @throws InvalidArgumentException unsupported code (caller maps to its module's exception vocabulary)
     */
    public static function assertSupported(string $currency): string
    {
        $normalized = strtoupper(trim($currency));

        if ($normalized === '' || ! in_array($normalized, self::ALL, true)) {
            throw new InvalidArgumentException(sprintf(
                'Unsupported marketplace currency "%s" (supported: %s).',
                $currency,
                implode(', ', self::ALL),
            ));
        }

        return $normalized;
    }

    /** CSV form for CodeIgniter validation in_list rules. */
    public static function inListRule(): string
    {
        return 'in_list[' . implode(',', self::ALL) . ']';
    }
}
