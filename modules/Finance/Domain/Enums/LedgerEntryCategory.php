<?php

declare(strict_types=1);

namespace Modules\Finance\Domain\Enums;

/**
 * Ledger entry categories (FIN-001..003). Plain string consts — the set is
 * fixed by the schema/migration and consumed by the settlement, refund,
 * payout and aggregation queries; no state machine applies (entries are
 * append-only facts, invariant 9).
 *
 * Payable semantics (credits - debits on the creator's accounts):
 *   gross_sales   credit  (+ earnings)
 *   platform_fee  debit   (- commission withheld)
 *   refund        debit   (- refunded gross)
 *   adjustment    debit   (- manual adjustments)
 *   payout        debit   (- paid out)
 *   creator_payable credit (platform-side liability mirror only — never
 *                          booked on creator accounts)
 *   promotion_expense debit (PLATFORM-ONLY — F-03: the platform's cost of
 *                          funding a platform-funded coupon discount; never
 *                          booked on creator accounts, never in the creator
 *                          payable computation)
 *
 * @covers FIN-001 FIN-002 FIN-003
 */
final class LedgerEntryCategory
{
    public const GROSS_SALES    = 'gross_sales';
    public const PLATFORM_FEE   = 'platform_fee';
    public const CREATOR_PAYABLE = 'creator_payable';
    public const REFUND         = 'refund';
    public const ADJUSTMENT     = 'adjustment';
    public const PAYOUT         = 'payout';

    /** F-03 (financial P0 wave): platform-funded coupon subsidy expense (platform accounts only). */
    public const PROMOTION_EXPENSE = 'promotion_expense';

    /** D17-BUILD-01 (TAX-001, the owner-supplied 11% rate): the tax the platform collected and owes onward — a LIABILITY held on the platform account, never revenue, never mixed with creator royalty. */
    public const TAX_LIABILITY = 'tax_liability';

    /** @return list<string> */
    public const ALL = [
        self::GROSS_SALES,
        self::PLATFORM_FEE,
        self::CREATOR_PAYABLE,
        self::REFUND,
        self::ADJUSTMENT,
        self::PAYOUT,
        self::PROMOTION_EXPENSE,
        self::TAX_LIABILITY,
    ];

    /** Categories that increase a creator's payable balance (credits). */
    public const CREDIT_CATEGORIES = [
        self::GROSS_SALES,
        self::CREATOR_PAYABLE,
        self::TAX_LIABILITY,
    ];

    /** Categories that decrease a creator's payable balance (debits). */
    public const DEBIT_CATEGORIES = [
        self::PLATFORM_FEE,
        self::REFUND,
        self::ADJUSTMENT,
        self::PAYOUT,
    ];
}
