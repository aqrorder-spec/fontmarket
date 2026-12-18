<?php

declare(strict_types=1);

namespace Tests\Unit\Common;

use Common\Authorization\ActorContext;
use Common\Authorization\Authorizer;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Permissions;
use Tests\Support\TestCase;

/**
 * Request-scoped RBAC behavior (PRD §3.2, §27.5).
 *
 * @covers PRD RBAC-REQ-03 RBAC-REQ-04
 */
final class AuthorizerTest extends TestCase
{
    public function testGuestCanOnlyReadPublicCatalog(): void
    {
        $authorizer = Authorizer::forGuest();

        $this->assertFalse($authorizer->can(Permissions::CHECKOUT_EXECUTE));
        $this->assertFalse($authorizer->can(Permissions::ADMIN_AUDIT_READ));

        $guest = new ActorContext(null, '', [], [], 'req_x');
        $this->assertTrue($guest->can(Permissions::CATALOG_PUBLIC_READ));
        $this->assertTrue($guest->isGuest());
        $this->assertFalse($guest->owns(1));
    }

    public function testRequirePermissionThrowsForMissingPermission(): void
    {
        $context = new ActorContext(7, 'c@example.test', ['buyer'], [Permissions::CHECKOUT_EXECUTE], 'req_x');
        $authorizer = Authorizer::forActor($context);

        $authorizer->requirePermission(Permissions::CHECKOUT_EXECUTE);

        $this->expectException(AuthorizationDeniedException::class);
        $authorizer->requirePermission(Permissions::MODERATION_PRODUCTS_DECIDE);
    }

    public function testWildcardGrantsEverything(): void
    {
        $context = new ActorContext(1, 'a@example.test', ['admin'], ['*'], 'req_x');

        $this->assertTrue($context->can(Permissions::ADMIN_SETTINGS_MANAGE));
        $this->assertTrue($context->can('anything.else'));
    }

    public function testOwnershipCheckPreventsIdor(): void
    {
        $context = new ActorContext(7, 'c@example.test', ['creator'], [Permissions::CATALOG_PRODUCTS_MANAGE], 'req_x');
        $authorizer = Authorizer::forActor($context);

        $authorizer->requireOwnership(7);

        $this->expectException(AuthorizationDeniedException::class);
        $authorizer->requireOwnership(99);
    }

    public function testCapabilityFlagsAreDerivedFromSnapshot(): void
    {
        $context = new ActorContext(7, 'c@example.test', ['creator'], [Permissions::CATALOG_PRODUCTS_MANAGE], 'req_x');
        $authorizer = Authorizer::forActor($context);

        $flags = $authorizer->capabilityFlags([Permissions::CATALOG_PRODUCTS_MANAGE, Permissions::FINANCE_PAYOUTS_APPROVE]);

        $this->assertTrue($flags['canCatalogProductsManage']);
        $this->assertFalse($flags['canFinancePayoutsApprove']);
    }
}
