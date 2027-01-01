<?php

declare(strict_types=1);

namespace Modules\Identity\Presentation\Account;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\RedirectResponse;
use Common\Authorization\ActorContext;
use Modules\Identity\Config\Services;

/**
 * Account profile surface (PRD §4.1 "Profile dan pengaturan akun") —
 * GET/POST /account behind the `session` filter (AUTH-004: the server-side
 * gate is the filter + ActorContext; this controller performs no
 * permission computation of its own beyond the session ownership
 * inherent to the use case).
 *
 * Presentation-only: validate, ONE application-service call
 * (UpdateProfile), ViewModel rendering.
 *
 * @covers PRD AUTH-001 AUTH-004 AUTH-005
 */
final class ProfileController extends Controller
{
    /** @var array<string, string> */
    private const RULES = [
        // TBD (PRD silent on user_profiles columns §10.1): display name is
        // the one editable profile field in this branch.
        'display_name' => 'permit_empty|max_length[100]',
    ];

    /**
     * GET /account — ViewModel only (PRD §27.3).
     */
    public function show(): string|RedirectResponse
    {
        $actor = $this->actor();

        if ($actor === null) {
            return redirect()->route('auth-login');
        }

        $profile = Services::userProfileRepository()->findByUserId($actor->userId);

        // MOM-04 (the SSOT §5 "Navigation" + the F-14 finding): the
        // seller-area entries projected server-side from the code-defined
        // page registry + effective capabilities + this actor's
        // permission snapshot — through the KERNEL binding (this module
        // never imports Settings internals). UX only: the routes keep
        // enforcing through their own guards.
        $sellerNav = service('marketplaceNavigation')->sellerEntries($actor);

        return view('account/profile', [
            'title'          => 'Your account',
            'email'          => $actor->email,
            'groups'         => $actor->groups,
            'displayName'    => $profile?->displayName ?? '',
            'emailVerified'  => $profile?->emailVerifiedAt !== null,
            'errors'         => is_array(session('errors')) ? session('errors') : [],
            'sellerNav'      => $sellerNav,
        ]);
    }

    /**
     * POST /account — self-service update (ownership inherent: the actor
     * id comes from the session-scoped ActorContext, never from input).
     */
    public function update(): RedirectResponse
    {
        $actor = $this->actor();

        if ($actor === null) {
            return redirect()->route('auth-login');
        }

        if (! $this->validate(self::RULES)) {
            return redirect()->route('account-profile')
                ->withInput()
                ->with('errors', $this->validator->getErrors());
        }

        $displayName = trim((string) $this->request->getPost('display_name'));

        Services::updateProfile()->handle(
            $actor->userId,
            $displayName === '' ? null : $displayName,
        );

        return redirect()->route('account-profile')
            ->with('message', 'Your profile has been updated.');
    }

    /**
     * Request-scoped actor snapshot (built once by the ActorContextFilter —
     * RBAC-REQ-01). Null is possible only when the session filter did not
     * run; treat as guest → login.
     */
    private function actor(): ?ActorContext
    {
        $actor = service('actorContext');

        if ($actor === null || $actor->userId === null) {
            return null;
        }

        return $actor;
    }
}
