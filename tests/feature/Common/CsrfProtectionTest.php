<?php

declare(strict_types=1);

namespace Tests\Feature\Common;

use CodeIgniter\Security\Exceptions\SecurityException;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\TestCase;

/**
 * Global CSRF boundary (PRD §14.1 "CSRF ... berjalan"; SECURITY-HARNESS
 * layer C; E2E-ESC "CSRF: browser POST without token" — P0):
 *
 *  - A state-changing browser POST WITHOUT the CSRF token is rejected by
 *    the global csrf filter (SecurityException aborts the request BEFORE
 *    the controller — the feature lane surfaces the filter abort as a
 *    thrown exception, same convention as SpecimenInteractionTest) and
 *    leaves NO database state change (a token-less registration creates
 *    no user row).
 *  - The webhooks/* surface is the ONLY CSRF exemption (app/Config/
 *    Filters.php globals): a token-less webhook POST is NOT rejected by
 *    CSRF — it falls through to the signature gate, which rejects it
 *    with 401 (provider-identity boundary; WebhookRouteTest covers the
 *    signature lanes in depth).
 *
 * @covers PRD-14.1
 */
final class CsrfProtectionTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = null;

    public function testStateChangingPostWithoutTokenIsRejectedWithNoStateChange(): void
    {
        $email = 'csrf-negative-lane@example.test';

        $usersBefore = db()->table('users')->where('email', $email)->countAllResults();

        $rejected = false;

        try {
            // Deliberately NO csrfHeader(): the global CSRF filter must
            // abort before the controller.
            $this->post('auth/register', [
                'email'    => $email,
                'username' => 'csrf-negative-lane',
                'password' => 'Sup3rSecret!!',
                'password_confirm' => 'Sup3rSecret!!',
            ]);

            $this->fail('The global CSRF filter must reject token-less registration posts.');
        } catch (SecurityException) {
            $rejected = true;
        }

        $this->assertTrue($rejected, 'the token-less POST must have been aborted by the CSRF filter');

        $usersAfter = db()->table('users')->where('email', $email)->countAllResults();

        $this->assertSame(
            $usersBefore,
            $usersAfter,
            'a token-less registration must not create a user row',
        );
    }

    public function testWebhookSurfaceIsTheOnlyCsrfExemptionAndStillRejectsUnsignedPosts(): void
    {
        // No CSRF token here either — but webhooks/* are exempt from the
        // global csrf filter, so no SecurityException may be thrown; the
        // rejection must come from the SIGNATURE gate (401), proving the
        // exemption is real AND that the boundary is the provider
        // signature, not an open POST.
        $response = $this->post('webhooks/payments/fake', ['event' => 'payment.succeeded']);

        $response->assertStatus(401);
    }
}
