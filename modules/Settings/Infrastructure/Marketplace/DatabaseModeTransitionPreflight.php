<?php

declare(strict_types=1);

namespace Modules\Settings\Infrastructure\Marketplace;

use Common\Marketplace\OperatingMode;
use Common\Marketplace\MarketplaceKeys;
use Modules\Settings\Domain\Contracts\ModeTransitionPreflightInterface;
use Modules\Settings\Domain\OperatingMode\MarketplaceCapabilityRegistry;
use Modules\Settings\Domain\OperatingMode\PreflightCheck;
use Modules\Settings\Domain\OperatingMode\TransitionPreflight;

/**
 * The mode-transition preflight over the REAL tables of this repository
 * (MOM-05/06 — the SSOT §8.3 single→multi and §8.4 multi→single
 * families). The §8.4 rule holds absolutely: ANY unresolved condition
 * blocks, and blockers are REPORTED — never satisfied by deleting rows,
 * zeroing balances or force-closing payouts.
 *
 * The §8.3 production credential items are recorded as
 * PRODUCTION_VERIFICATION_REQUIRED and NEVER marked passed on mocks (the
 * SSOT's own credentialless-audit rule; they do not block).
 *
 * @covers MOM-05 MOM-06
 */
final class DatabaseModeTransitionPreflight implements ModeTransitionPreflightInterface
{
    public function run(OperatingMode $from, OperatingMode $to): TransitionPreflight
    {
        return $to === OperatingMode::MULTI_VENDOR
            ? $this->singleToMulti()
            : $this->multiToSingle();
    }

    /**
     * §8.4 — multi→single: block if ANY unresolved condition exists.
     * Every check is a REAL query over this repository's real tables.
     *
     * @return TransitionPreflight
     */
    private function multiToSingle(): TransitionPreflight
    {
        $checks = [
            $this->count(
                'active_sellers',
                'creator_stores',
                'every creator store is an active seller with no approved deactivation/disposition policy (an owner decision — DEC/packet)',
            ),
            $this->statusIn(
                'pending_applications',
                'creator_applications',
                ['submitted', 'under_review'],
                'pending or in-review seller applications',
            ),
            $this->statusIn(
                'pending_product_submissions',
                'products',
                ['submitted', 'under_review', 'changes_requested'],
                'product submissions awaiting moderation',
            ),
            $this->sellerOwnedProducts(),
            $this->unsettledCreatorBalances(),
            $this->statusIn(
                'payouts_in_flight',
                'payout_requests',
                ['requested', 'approved'],
                'pending or approved payout requests consuming creator balances',
            ),
            $this->count(
                'open_commission_accruals',
                'commission_rules',
                'an active commission rule keeps accruing revenue-share obligations (deactivate the policy first)',
                'is_active',
            ),
            $this->ordersRequiringAllocation(),
            $this->openRefundRecoveryCases(),
        ];

        return new TransitionPreflight($checks);
    }

    /**
     * §8.3 — single→multi: the credentialless prerequisite set. The
     * production credential items ride as
     * PRODUCTION_VERIFICATION_REQUIRED (never passed on mocks).
     */
    private function singleToMulti(): TransitionPreflight
    {
        $checks = [
            $this->tablePresent('seller_machinery_schema', 'creator_stores', 'the seller module tables must exist (module health)'),
            $this->tablePresent('seller_applications_schema', 'creator_applications', 'onboarding persistence must exist'),
            $this->tablePresent('seller_finance_schema', 'payout_requests', 'the payout/settlement machinery must exist'),
            $this->tablePresent('refund_allocation_schema', 'finance_refund_allocations', 'the refund allocation anchor must exist'),
            $this->tablePresent('outbox_schema', 'outbox_events', 'the transactional outbox must exist'),
            $this->tablePresent('audit_schema', 'audit_logs', 'the immutable audit trail must exist'),
            $this->registrySellerKeys(),
            $this->activeCommissionRule(),
        ];

        return new TransitionPreflight($checks, [
            'payment provider (PayPal) live credential verification — sandbox/mock evidence only',
            'payout/bank provider live credential verification — sandbox/mock evidence only',
            'cloud/S3 storage live credential verification — sandbox/mock evidence only',
        ]);
    }

    // ----------------------------------------------------------------
    // §8.4 multi→single checks
    // ----------------------------------------------------------------

    /** @param list<string> $statuses */
    private function statusIn(string $name, string $table, array $statuses, string $detail): PreflightCheck
    {
        if (! db()->tableExists($table)) {
            return new PreflightCheck($name, 0, $detail . ' (table absent — nothing to block)');
        }

        $count = db()->table($table)->whereIn('status', $statuses)->countAllResults();

        return new PreflightCheck($name, $count, sprintf('%s: %d row(s)', $detail, $count));
    }

    private function count(string $name, string $table, string $detail, ?string $activeFlag = null): PreflightCheck
    {
        if (! db()->tableExists($table)) {
            return new PreflightCheck($name, 0, $detail . ' (table absent — nothing to block)');
        }

        $builder = db()->table($table);

        if ($activeFlag !== null && $table === 'commission_rules') {
            $builder->where('is_active', 1);
        }

        $count = $builder->countAllResults();

        return new PreflightCheck($name, $count, sprintf('%s: %d row(s)', $detail, $count));
    }

    private function sellerOwnedProducts(): PreflightCheck
    {
        // Seller-owned products not terminally disposed (archived/rejected
        // are the terminal dispositions available today).
        $count = db()->table('products')
            ->where('creator_id IS NOT NULL', null, false)
            ->whereNotIn('status', ['archived', 'rejected'])
            ->countAllResults();

        return new PreflightCheck(
            'seller_owned_active_products',
            $count,
            sprintf('seller-owned products without an ownership disposition: %d row(s)', $count),
        );
    }

    private function unsettledCreatorBalances(): PreflightCheck
    {
        // Per creator ledger account: credit - debit != 0 (the settled
        // ledger nets to zero; the same arithmetic PayableQuery uses —
        // and the same QueryBuilder shape, so the DBPrefix applies).
        $rows = db()->table('ledger_entries e')
            ->select("a.id AS account_id, COALESCE(SUM(CASE WHEN e.direction = 'credit' THEN e.amount_minor ELSE -e.amount_minor END), 0) AS net")
            ->join('ledger_accounts a', 'a.id = e.ledger_account_id')
            ->where('a.owner_type', 'creator')
            ->groupBy('a.id')
            ->get()
            ->getResultArray();

        $count = count(array_filter($rows, static fn (array $row): bool => (int) $row['net'] !== 0));

        return new PreflightCheck(
            'unsettled_creator_balances',
            $count,
            sprintf('creator ledger accounts with a non-zero net (unsettled balance): %d account(s)', $count),
        );
    }

    private function ordersRequiringAllocation(): PreflightCheck
    {
        $count = db()->table('orders')
            ->whereIn('status', ['paid', 'partially_refunded', 'disputed'])
            ->countAllResults();

        return new PreflightCheck(
            'orders_requiring_allocation',
            $count,
            sprintf('orders still requiring seller/refund allocation or support (paid, partially_refunded, disputed): %d row(s)', $count),
        );
    }

    private function openRefundRecoveryCases(): PreflightCheck
    {
        if (! db()->tableExists('refund_recovery_cases')) {
            return new PreflightCheck('open_disputes', 0, 'refund recovery cases (table absent — nothing to block)');
        }

        $open = db()->table('refund_recovery_cases')
            ->whereIn('status', ['open', 'in_review'])
            ->countAllResults();

        $disputed = db()->tableExists('orders')
            ? db()->table('orders')->where('status', 'disputed')->countAllResults()
            : 0;

        return new PreflightCheck(
            'open_disputes',
            $open + $disputed,
            sprintf('open refund recovery cases (%d) + disputed orders (%d)', $open, $disputed),
        );
    }

    // ----------------------------------------------------------------
    // §8.3 single→multi checks
    // ----------------------------------------------------------------

    private function tablePresent(string $name, string $table, string $detail): PreflightCheck
    {
        $present = db()->tableExists($table);

        return new PreflightCheck(
            $name,
            $present ? 0 : 1,
            sprintf('%s: %s', $detail, $present ? 'present' : 'MISSING'),
        );
    }

    private function registrySellerKeys(): PreflightCheck
    {
        // The code-defined registry's seller capability keys + dependency
        // graph must validate (load-time validation runs on demand here).
        try {
            MarketplaceCapabilityRegistry::validateGraph();

            $missing = array_filter(
                ['seller_management', 'seller_onboarding', 'seller_payout'],
                static fn (string $key): bool => ! MarketplaceCapabilityRegistry::has($key),
            );

            $count = count($missing);
        } catch (\RuntimeException) {
            return new PreflightCheck('registry_seller_keys', 1, 'the capability registry fails its dependency validation');
        }

        return new PreflightCheck(
            'registry_seller_keys',
            $count,
            sprintf('the capability registry\'s seller keys with a valid dependency graph: %s', $count === 0 ? 'OK' : 'missing ' . implode(', ', $missing)),
        );
    }

    private function activeCommissionRule(): PreflightCheck
    {
        if (! db()->tableExists('commission_rules')) {
            return new PreflightCheck('commission_rule_configured', 1, 'no commission rules table — the revenue-share policy is unconfigured');
        }

        $count = db()->table('commission_rules')->where('is_active', 1)->countAllResults();
        $blocked = $count === 0 ? 1 : 0;

        return new PreflightCheck(
            'commission_rule_configured',
            $blocked,
            sprintf('an ACTIVE commission rule with effective dates: %s', $count > 0 ? 'configured' : 'MISSING (a real prerequisite — T-01)'),
        );
    }
}
