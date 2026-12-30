<?php

declare(strict_types=1);

namespace Modules\Identity\Infrastructure;

use CodeIgniter\Shield\Entities\User;
use Throwable;

/**
 * THE ONLY class in the Identity module that touches Shield APIs directly
 * (ADR-0005; ADR-0014 install gate). Every Shield-specific call lives
 * here, so vendor drift is a one-file fix. Application/domain/presentation
 * code depends on this seam's neutral surface only — no Shield entity or
 * guard type ever crosses it.
 *
 * Allowed stable surface (documented Shield 1.2 API):
 *   service('auth') / auth()->check() / auth()->user() / auth()->logout()
 *   auth()->getProvider() (the Shield UserModel) + CI4 Model methods.
 *
 * @todo NEEDS_REVIEW (ADR-0014): Shield 1.2 has no local vendor source in
 *       this workspace; the @todo-marked calls below carry best-known
 *       signatures and MUST be verified at the composer install gate.
 */
final class ShieldUserRepository
{
    /**
     * Credential check + session login (AUTH-001/AUTH-003).
     *
     * The caller (LoginController) renders one generic error for FALSE —
     * never a reason-specific one (no user enumeration).
     *
     * @todo NEEDS_REVIEW (ADR-0014): `attempt()` on Shield's session guard;
     *       expected to return an auth result object with isOK(). Shield
     *       regenerates the session id on successful login (AUTH-003).
     */
    public function attemptLogin(string $email, string $password): bool
    {
        try {
            $result = service('auth')->attempt(['email' => $email, 'password' => $password], false);

            if (is_object($result) && method_exists($result, 'isOK')) {
                return $result->isOK();
            }

            return (bool) $result;
        } catch (Throwable $failure) {
            // Backend failure is logged with the correlation id (already in
            // the log context via Common\Log\CorrelationId middleware);
            // never expose internals to the caller.
            log_message('error', '[identity] login backend failure: {msg}', [
                'msg' => $failure->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Creates the Shield user (AUTH-001: password hashed by the framework —
     * Shield hashes on save; the plaintext is never stored or logged).
     *
     * @return int new users.id
     *
     * @throws Throwable rethrows persistence/validation failures so the
     *         RegisterUser transaction rolls back
     */
    public function createUser(string $email, string $username, string $password): int
    {
        $provider = service('auth')->getProvider();

        $user = new User();
        $user->fill([
            'username' => $username,
            'email'    => $email,
            'password' => $password,
        ]);

        $provider->save($user);

        return (int) $provider->getInsertID();
    }

    /**
     * Idempotent group grant. Returns TRUE when newly added, FALSE when the
     * user already has the group (or does not exist) — callers treat both
     * as success (see GrantCreatorGroup / RegisterUser).
     *
     * @todo NEEDS_REVIEW (ADR-0014): Shield User entity group API
     *       (addGroup/getGroups) — verify exact method names at install.
     */
    public function addToGroup(int $userId, string $group): bool
    {
        try {
            $provider = service('auth')->getProvider();

            $user = $provider->find($userId);

            if ($user === null) {
                log_message('warning', '[identity] group grant for missing user skipped: {id}', ['id' => $userId]);

                return false;
            }

            $groups = method_exists($user, 'getGroups') ? (array) $user->getGroups() : [];

            if (in_array($group, $groups, true)) {
                return false; // idempotent no-op
            }

            $user->addGroup($group);

            return true;
        } catch (Throwable $failure) {
            log_message('error', '[identity] group grant failed for user#{id}: {msg}', [
                'id'  => $userId,
                'msg' => $failure->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Whether the user holds the group — read FRESH from Shield (PM5-REM-01):
     * the verification GrantCreatorGroup leans on after a swallowed grant.
     */
    public function hasGroup(int $userId, string $group): bool
    {
        $user = service('auth')->getProvider()->find($userId);

        return $user !== null && $user->inGroup($group);
    }

    /**
     * @return string|null account email, null when the user does not exist
     */
    public function emailOf(int $userId): ?string
    {
        $user = service('auth')->getProvider()->find($userId);

        return $user === null ? null : (string) $user->email;
    }

    /**
     * PM-RIDER-01 (PM-AUD-05 PM5-CRE-04c, 2026-12-30): credential
     * RE-VERIFICATION for privileged changes (the payout-profile save) —
     * reads the stored bcrypt hash from the `auth_identities` row Shield's
     * own login verification reads (`email_password`'s secret2) and
     * answers a bare boolean: FALSE for a wrong password OR an unknown
     * user (no existence oracle). No rehash, no session side effects —
     * the actor is already authenticated; this is the second factor of
     * intent, never a login.
     */
    public function verifyPassword(int $userId, string $password): bool
    {
        $row = db()->table('auth_identities')
            ->select('secret2')
            ->where('user_id', $userId)
            ->where('type', 'email_password')
            ->limit(1)
            ->get()
            ->getRowArray();

        $hash = $row['secret2'] ?? null;

        if ($hash === null || $hash === '') {
            return false;
        }

        return password_verify($password, (string) $hash);
    }

    /**
     * @return list<string> Shield group names (empty for missing users)
     */
    public function groupsOf(int $userId): array
    {
        $user = service('auth')->getProvider()->find($userId);

        if ($user === null || ! method_exists($user, 'getGroups')) {
            return [];
        }

        return (array) $user->getGroups();
    }

    /**
     * @return int|null id of the currently authenticated user, null for guests
     */
    public function currentUserId(): ?int
    {
        $auth = service('auth');

        if (! $auth->check() || $auth->user() === null) {
            return null;
        }

        return (int) $auth->user()->id;
    }

    /**
     * AUTH-003: logout invalidates the session (Shield's logout clears the
     * session identity and regenerates).
     */
    public function logoutCurrentUser(): void
    {
        service('auth')->logout();
    }

    /**
     * AUTH-002 password-reset seam: user id lookup by email (the reset
     * surface must not reveal WHICH check failed — unknown email and bad
     * token produce the same generic FALSE at the application layer).
     *
     * @return int|null users.id, null when no user owns the address
     */
    public function userIdByEmail(string $email): ?int
    {
        try {
            // findByCredentials(['email' => …]) is Shield's documented
            // email→user lookup (joins the email identity, case-insensitive).
            $user = service('auth')->getProvider()->findByCredentials(['email' => $email]);

            return $user === null ? null : (int) $user->id;
        } catch (Throwable $failure) {
            log_message('error', '[identity] user lookup failure: {msg}', [
                'msg' => $failure->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * AUTH-002 password change: Shield re-hashes on entity save — the
     * `fill(['password' => …])` + `save()` path routes through Shield's
     * afterUpdate email-identity hook, which stores the new hash in the
     * `auth_identities` row (verified against Shield 1.2 vendor source
     * 2026-12-20; the plaintext is never stored or logged).
     *
     * NOTE: the historical requestPasswordReset()/resetPassword() methods
     * that lived here called Shield User APIs that DO NOT EXIST
     * (generateResetToken/verifyResetToken — Shield 1.2 has no such
     * methods; the calls were silently swallowed by the catch below and
     * the flow was a no-op). The real token mechanism is Identity-owned:
     * Application\Commands\{RequestPasswordReset,ResetPassword} + the
     * identity_tokens table. Session invalidation on password change is
     * PRD-silent and deliberately NOT done (owner-side hardening item).
     *
     * @return bool TRUE when the new password was persisted
     */
    public function changePassword(int $userId, string $newPassword): bool
    {
        try {
            $provider = service('auth')->getProvider();

            $user = $provider->find($userId);

            if ($user === null) {
                return false;
            }

            $user->fill(['password' => $newPassword]);
            $provider->save($user);

            return true;
        } catch (Throwable $failure) {
            log_message('error', '[identity] password change failed for user#{id}: {msg}', [
                'id'  => $userId,
                'msg' => $failure->getMessage(),
            ]);

            return false;
        }
    }
}
