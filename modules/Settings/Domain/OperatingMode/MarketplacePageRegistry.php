<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\OperatingMode;

/**
 * THE code-defined seller-surface page registry (MOM-04 — the SSOT §5
 * "Navigation": server-side nav from registered pages, effective
 * capabilities and actor permissions). Every page inventories a REAL
 * route of this repository (the SSOT §4.1 discipline carried to pages:
 * no invented pages) and pairs it with the capability that governs it
 * and the permission that filters it.
 *
 * The permission strings are the Permissions:: constants' values; the
 * registry validates the capability keys against the capability registry
 * at load time (a broken page registry fails closed, never loads).
 *
 * @covers MOM-04
 */
final class MarketplacePageRegistry
{
    /**
     * The five REAL seller surfaces:
     *  - Creator module routes: apply (onboarding), store, payout;
     *  - Catalog module route: the products editor area;
     *  - Asset module route: the assets/upload area.
     */
    private const PAGES = [
        // Creator onboarding entry (the seller_onboarding exemplar's other half).
        ['key' => 'creator_apply', 'label' => 'Apply to sell fonts', 'href' => '/creator/apply', 'capability' => 'seller_onboarding', 'permission' => 'creator.self.read'],
        // Store profile (creator_stores).
        ['key' => 'creator_store', 'label' => 'Your store', 'href' => '/creator/store', 'capability' => 'seller_management', 'permission' => 'creator.self.read'],
        // Payout profile (creator_payout_profiles).
        ['key' => 'creator_payout', 'label' => 'Payout details', 'href' => '/creator/payout', 'capability' => 'seller_payout', 'permission' => 'finance.payouts.request'],
        // Products editor (Catalog's /creator/products).
        ['key' => 'creator_products', 'label' => 'My products', 'href' => '/creator/products', 'capability' => 'seller_product_submission', 'permission' => 'catalog.products.view-own'],
        // Assets/upload (Asset's /creator/assets).
        ['key' => 'creator_assets', 'label' => 'Upload assets', 'href' => '/creator/assets', 'capability' => 'seller_product_submission', 'permission' => 'assets.upload'],
    ];

    /** @var list<MarketplacePage>|null */
    private static ?array $parsed = null;

    /**
     * @return list<MarketplacePage>
     */
    public static function all(): array
    {
        if (self::$parsed === null) {
            self::$parsed = [];

            foreach (self::PAGES as $definition) {
                self::$parsed[] = new MarketplacePage(
                    (string) $definition['key'],
                    (string) $definition['label'],
                    (string) $definition['href'],
                    (string) $definition['capability'],
                    (string) $definition['permission'],
                );
            }
        }

        return self::$parsed;
    }

    /**
     * Load-time validation: every page's capability key is REGISTERED and
     * every field is non-empty — a broken page registry fails closed,
     * never loads.
     */
    public static function validate(): void
    {
        $seen = [];

        foreach (self::all() as $page) {
            if ($page->key === '' || $page->label === '' || $page->href === '' || $page->permission === '') {
                throw InvalidPageDefinition::blankField($page->key);
            }

            if (isset($seen[$page->key])) {
                throw InvalidPageDefinition::duplicateKey($page->key);
            }

            $seen[$page->key] = true;

            // Fail closed on unregistered capability keys (the §4.1 rule).
            try {
                MarketplaceCapabilityRegistry::get($page->capabilityKey);
            } catch (UnknownCapability $e) {
                throw InvalidPageDefinition::unknownCapability($page->key, $page->capabilityKey);
            }
        }
    }

    /**
     * The DISTINCT capability keys the pages reference — the one batched
     * resolver call covers them all (the SSOT performance note: no
     * per-menu-item queries).
     *
     * @return list<string>
     */
    public static function distinctCapabilityKeys(): array
    {
        $keys = [];

        foreach (self::all() as $page) {
            $keys[$page->capabilityKey] = true;
        }

        return array_keys($keys);
    }
}
