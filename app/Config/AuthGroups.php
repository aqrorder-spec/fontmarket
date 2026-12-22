<?php

declare(strict_types=1);

namespace Config;

use Common\Authorization\Permissions;
use CodeIgniter\Shield\Config\AuthGroups as ShieldAuthGroups;

/**
 * Shield groups + permission matrix (single source mirrors
 * Common\Authorization\Permissions::GROUP_MATRIX; keep both in sync - the
 * Common kernel copy is authoritative for tests, this one for Shield runtime).
 */
class AuthGroups extends ShieldAuthGroups
{
    public array $groups = [
        'buyer' => [
            'title'       => 'Buyer',
            'description' => 'Purchases fonts and manages own library.',
        ],
        'creator' => [
            'title'       => 'Creator',
            'description' => 'Owns a store, publishes font families.',
        ],
        'moderator' => [
            'title'       => 'Moderator',
            'description' => 'Reviews products and creator applications.',
        ],
        'finance' => [
            'title'       => 'Finance Operator',
            'description' => 'Monitors transactions, refunds, payouts.',
        ],
        'admin' => [
            'title'       => 'Administrator',
            'description' => 'Full platform operations.',
        ],
    ];

    public string $defaultGroup = 'buyer';

    public array $matrix = Permissions::GROUP_MATRIX;

    public array $permissions = [
        Permissions::CATALOG_PUBLIC_READ                  => 'View the public catalog.',
        Permissions::CATALOG_PRODUCTS_MANAGE              => 'Create/edit own font family products.',
        Permissions::CATALOG_PRODUCTS_VIEW_OWN            => 'List own products with moderation state.',
        Permissions::CATALOG_TAXONOMY_MANAGE               => 'Manage categories, tags, classifications.',
        Permissions::MODERATION_PRODUCTS_DECIDE            => 'Approve/reject/request-changes on products.',
        Permissions::MODERATION_PRODUCTS_SUSPEND           => 'Suspend/restore published products.',
        Permissions::CREATOR_APPLICATIONS_DECIDE           => 'Approve/reject/suspend creators.',
        Permissions::CREATOR_SELF_READ                     => 'Read own store/sales data.',
        Permissions::ORDERS_SELF_READ                      => 'Read own orders.',
        Permissions::ORDERS_ANY_READ                       => 'Read any order (monitoring).',
        Permissions::CHECKOUT_EXECUTE                     => 'Execute checkout.',
        Permissions::ENTITLEMENTS_SELF_READ                => 'Read own entitlements/library.',
        Permissions::DOWNLOADS_REQUEST                     => 'Request downloads for own entitlements.',
        Permissions::FINANCE_LEDGER_READ                   => 'Read finance ledger and statements.',
        Permissions::FINANCE_PAYOUTS_REQUEST               => 'Request own payouts.',
        Permissions::FINANCE_PAYOUTS_APPROVE                => 'Approve payouts.',
        Permissions::FINANCE_REFUNDS_PROCESS               => 'Process refunds/disputes.',
        Permissions::ADMIN_USERS_MANAGE                    => 'Manage users and role grants.',
        Permissions::ADMIN_SETTINGS_MANAGE                 => 'Manage platform settings.',
        Permissions::ADMIN_AUDIT_READ                     => 'Read audit logs.',
        Permissions::ANALYTICS_READ                       => 'Read analytics dashboards.',
        Permissions::ASSETS_UPLOAD                        => 'Upload assets for own products.',
        Permissions::NOTIFICATION_TEMPLATES_MANAGE         => 'Manage notification templates.',
        Permissions::ENGAGEMENT_REVIEWS_MODERATE           => 'Moderate buyer reviews and resolve review reports (ADR-0026).',
    ];
}
