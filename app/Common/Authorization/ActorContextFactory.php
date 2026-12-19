<?php

declare(strict_types=1);

namespace Common\Authorization;

use Common\Log\CorrelationId;

/**
 * Builds the ActorContext once per request from Shield's session state.
 *
 * Permission snapshot is resolved here (groups -> Permissions::GROUP_MATRIX)
 * so no per-row permission lookup happens later (PRD §27.5 rules 1-3).
 *
 * ERN-2 instrumentation: $builds counts build() invocations in this
 * process. The ActorContextFilter must call build() exactly once per
 * request and rebind both seams (actorContext + authorizer) so consumers
 * share that instance; the feature-lane counter test asserts the
 * invocation bound. Zero behavior change otherwise.
 */
final class ActorContextFactory
{
    /** @var int ERN-2 instrumentation: process-wide build() counter. */
    private static int $builds = 0;

    public static function build(): ActorContext
    {
        ++self::$builds;

        $correlationId = CorrelationId::current();

        // Shield 1.5 Auth::check() requires an argument; loggedIn() is the
        // stable argless API across Shield 1.x for "is there a session user".
        if (! function_exists('auth') || ! auth()->loggedIn()) {
            return new ActorContext(null, '', [], [], $correlationId);
        }

        $user = auth()->user();
        assert($user !== null);

        $groups = method_exists($user, 'getGroups')
            ? (array) $user->getGroups()
            : [];

        $permissions = self::resolvePermissions($groups);

        return new ActorContext(
            (int) $user->id,
            (string) $user->email,
            $groups,
            $permissions,
            $correlationId,
        );
    }

    /**
     * ERN-2 instrumentation: build() invocations in this process so far.
     */
    public static function buildCount(): int
    {
        return self::$builds;
    }

    /**
     * ERN-2 instrumentation: reset the counter (test seams only).
     */
    public static function resetBuildCount(): void
    {
        self::$builds = 0;
    }

    /**
     * @param list<string> $groups
     * @return list<string>
     */
    private static function resolvePermissions(array $groups): array
    {
        // Config\AuthGroups is the single runtime source of the matrix
        // (auth_groups() helper does not exist in Shield 1.2; config() is
        // the framework-native accessor for the shared config instance).
        $authGroups = config(\Config\AuthGroups::class);
        $matrix = ($authGroups->matrix ?? null) ?: Permissions::GROUP_MATRIX;

        $permissions = [];

        foreach ($groups as $group) {
            foreach ($matrix[$group] ?? [] as $permission) {
                $permissions[] = $permission;
            }
        }

        return array_values(array_unique($permissions));
    }
}
