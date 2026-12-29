<?php

declare(strict_types=1);

namespace Tests\Unit\Common\Authorization;

use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Tests\Support\TestCase;

/**
 * PM5-REM-02 (PM-AUD-05 PM5-ADM-03): a denial is 403 BY CONSTRUCTION —
 * both factories construct the exception carrying code 403 and the
 * CodeIgniter HTTPExceptionInterface, so every present and future
 * UNCAUGHT denial renders 403 in production (Exceptions::determineCodes
 * reads getCode() on the HTTPExceptionInterface arm), never a 500.
 *
 * @covers PM5-ADM-03
 */
final class AuthorizationDeniedStatusTest extends TestCase
{
    public function testBothFactoriesCarryThe403Code(): void
    {
        $actor = new ActorContext(7, 'buyer@example.test', ['buyer'], [], 'req_403');

        $forPermission = AuthorizationDeniedException::forPermission('admin.audit.read', $actor);
        $forResource    = AuthorizationDeniedException::forResource($actor);

        self::assertInstanceOf(
            \CodeIgniter\Exceptions\HTTPExceptionInterface::class,
            $forPermission,
            'the denial implements the HTTP exception interface',
        );
        self::assertInstanceOf(\CodeIgniter\Exceptions\HTTPExceptionInterface::class, $forResource);

        self::assertSame(403, $forPermission->getCode(), 'the permission denial carries the 403 status code');
        self::assertSame(403, $forResource->getCode(), 'the resource denial carries the 403 status code');

        // Guest denials carry the same 403 semantics.
        $guest = AuthorizationDeniedException::forPermission('admin.users.manage', null);
        self::assertSame(403, $guest->getCode());
    }

    public function testTheProductionHandlerMapsADenialTo403(): void
    {
        // The production renderer's protected determineCodes() (the arm
        // vendor/…/Debug/Exceptions.php:468-474) reads getCode() on the
        // HTTPExceptionInterface arm — a 403-carrying denial must map to
        // [403, EXIT_ERROR].
        $handler = new \CodeIgniter\Debug\Exceptions(config(\Config\Exceptions::class));

        $actor = new ActorContext(7, 'buyer@example.test', ['buyer'], [], 'req_403');

        $denial = AuthorizationDeniedException::forPermission('admin.audit.read', $actor);

        $codes = \Closure::bind(
            fn (): array => $handler->determineCodes($denial),
            $handler,
            \CodeIgniter\Debug\Exceptions::class,
        )();

        self::assertSame(403, $codes[0], 'PM5-ADM-03: an uncaught denial renders as 403 in production — never a 500.');
        self::assertSame(EXIT_ERROR, $codes[1]);
    }
}
