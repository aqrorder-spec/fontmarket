<?php

declare(strict_types=1);

namespace Modules\Identity\Presentation\Account;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\RedirectResponse;
use Modules\Identity\Config\Services;

/**
 * Authenticated verification-email resend (PRD AUTH-002): POST /account/verify
 * behind the `session` filter (AUTH-004). The recipient is ALWAYS the
 * session's own user — never an input value (self-service surface).
 *
 * Already-verified users get an informational flash; the command itself
 * is idempotent for them (no token row is issued).
 *
 * @covers PRD AUTH-002 AUTH-004
 */
final class ResendVerificationController extends Controller
{
    public function resend(): RedirectResponse
    {
        $actor = service('actorContext');

        if ($actor === null || $actor->userId === null) {
            return redirect()->route('auth-login');
        }

        $profile = Services::userProfileRepository()->findByUserId($actor->userId);

        if ($profile !== null && $profile->emailVerifiedAt !== null) {
            return redirect()->route('account-profile')
                ->with('message', 'Your email address is already verified.');
        }

        $sent = Services::requestEmailVerification()->handle($actor->userId);

        if (! $sent) {
            // Generic wording only: no transport internals, no enumeration.
            return redirect()->route('account-profile')
                ->with('error', 'The verification email could not be sent right now. Please try again later.');
        }

        return redirect()->route('account-profile')
            ->with('message', 'A new verification email has been sent to your address.');
    }
}
