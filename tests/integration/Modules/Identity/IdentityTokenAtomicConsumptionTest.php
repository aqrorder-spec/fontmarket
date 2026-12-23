<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Identity;

use Modules\Identity\Domain\Entities\IdentityToken;
use Modules\Identity\Infrastructure\Repositories\DatabaseIdentityTokenRepository;
use Modules\Identity\Infrastructure\Models\IdentityTokenModel;
use Tests\Support\TestCase;

/**
 * Atomic single-use token consumption (audit AUTH-001, wave 3): the
 * markConsumed write is a conditional `WHERE consumed_at IS NULL` —
 * exactly ONE of two parallel requests with the same one-time token
 * lands the consumption; the loser gets false and surfaces "token
 * unusable" (the password change / verification already happened
 * through the winner).
 *
 * @covers AUTH-001
 */
final class IdentityTokenAtomicConsumptionTest extends TestCase
{
    private DatabaseIdentityTokenRepository $tokens;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tokens = new DatabaseIdentityTokenRepository(
            model(IdentityTokenModel::class),
        );

        db()->table('identity_tokens')->where('token_hash', str_repeat('a', 64))->delete();
    }

    protected function tearDown(): void
    {
        db()->table('identity_tokens')->where('token_hash', str_repeat('a', 64))->delete();
        db()->table('users')->where('email', 'identity-token-atomic@example.test')->delete();

        parent::tearDown();
    }

    public function testTheFirstConsumptionLandsAndTheSecondIsRefused(): void
    {
        $token = $this->stageToken();

        // Two parallel requests carrying the SAME token: both read the
        // row unconsumed, both attempt the consumption — the conditional
        // write lets exactly ONE land.
        $first  = $this->tokens->markConsumed($token->id, '2026-12-23 12:00:01');
        $second = $this->tokens->markConsumed($token->id, '2026-12-23 12:00:02');

        $this->assertTrue($first, 'The first consumption lands.');
        $this->assertFalse($second, 'The parallel second consumption is refused atomically.');

        // The stored consumption timestamp is the WINNER's.
        $row = db()->table('identity_tokens')->where('id', $token->id)->get()->getRowArray();

        $this->assertSame('2026-12-23 12:00:01', $row['consumed_at']);
    }

    private function stageToken(): IdentityToken
    {
        // FK parent: identity_tokens.user_id -> users.id — stage a
        // minimal Shield users row (the consumption semantics under test
        // do not depend on which user owns the token).
        db()->table('users')->insert([
            'email'    => 'identity-token-atomic@example.test',
            'username' => 'identity-token-atomic',
            'active'   => 1,
        ]);

        $userId = (int) db()->insertID();

        db()->table('identity_tokens')->insert([
            'user_id'    => $userId,
            'purpose'    => 'password_reset',
            'token_hash' => str_repeat('a', 64),
            'expires_at' => '2026-12-31 12:00:00',
            'consumed_at' => null,
        ]);

        $id = (int) db()->insertID();

        return IdentityToken::fromRow([
            'id'          => $id,
            'user_id'     => $userId,
            'purpose'     => 'password_reset',
            'token_hash'  => str_repeat('a', 64),
            'expires_at'  => '2026-12-31 12:00:00',
            'consumed_at' => null,
        ]);
    }
}
