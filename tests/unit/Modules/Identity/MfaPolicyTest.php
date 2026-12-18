<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Identity;

use Modules\Identity\Domain\MfaPolicy;
use Tests\Support\TestCase;

/**
 * AUTH-006 MFA policy seam (PRD: MFA for privileged accounts, SHOULD).
 * Shield 1.2 ships no MFA mechanism; this policy only decides which
 * config-listed groups would require it — default empty, nothing enforced.
 *
 * @covers PRD AUTH-006
 */
final class MfaPolicyTest extends TestCase
{
    public function testEmptyDefaultRequiresNothing(): void
    {
        $policy = MfaPolicy::none();

        $this->assertFalse($policy->requiresFor('admin'));
        $this->assertFalse($policy->requiresFor('finance'));
        $this->assertSame([], $policy->requiredGroups());
    }

    public function testConfiguredGroupsRequireMfa(): void
    {
        $policy = MfaPolicy::fromGroups(['admin', 'finance']);

        $this->assertTrue($policy->requiresFor('admin'));
        $this->assertTrue($policy->requiresFor('finance'));
        $this->assertFalse($policy->requiresFor('buyer'));
        $this->assertFalse($policy->requiresFor('creator'));
    }

    public function testGroupMatchIsCaseInsensitive(): void
    {
        $policy = MfaPolicy::fromGroups(['ADMIN']);

        $this->assertTrue($policy->requiresFor('admin'));
        $this->assertTrue($policy->requiresFor('Admin'));
    }

    public function testDuplicateGroupsAreCollapsed(): void
    {
        $policy = MfaPolicy::fromGroups(['admin', 'admin', 'finance']);

        $this->assertSame(['admin', 'finance'], $policy->requiredGroups());
    }

    public function testUnknownGroupsNeverRequireMfa(): void
    {
        $policy = MfaPolicy::fromGroups(['admin']);

        $this->assertFalse($policy->requiresFor('moderator'));
        $this->assertFalse($policy->requiresFor(''));
    }
}
