<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Asset;

use Common\Authorization\ActorContext;
use Modules\Asset\Application\Commands\InitiateUploadSession;
use Modules\Asset\Domain\Enums\AssetVisibility;
use Tests\Support\Asset\FakeUploadSessionRepository;
use Tests\Support\Creator\FixedClock;
use Tests\Support\TestCase;

/**
 * S3-M07 (work order §5; AST-S3-03 P1): the cross-field visibility
 * policy — ONE server-side map from the trusted kind to the allowed
 * final classes. A paid master (font-file/source-bundle) can no longer
 * be INTENDED as public/derived; display kinds cannot be private;
 * unknown kinds reject up front (fail closed).
 *
 * @covers S3-M07 (AST-S3-03)
 */
final class CrossFieldPolicyTest extends TestCase
{
    private FakeUploadSessionRepository $sessions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sessions = new FakeUploadSessionRepository();
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    public static function validCombinationsProvider(): array
    {
        return [
            ['private-master', 'font-file'],
            ['private-master', 'source-bundle'],
            ['private-master', 'readme'],
            ['private-master', 'license-attachment'],
            ['private-master', 'buyer-download'],
            ['public', 'cover'],
            ['derived', 'cover'],
            ['public', 'preview-image'],
            ['derived', 'gallery-image'],
            ['derived', 'marketing-asset'],
        ];
    }

    /**
     * @dataProvider validCombinationsProvider
     */
    public function testValidCombinationsInitiate(string $finalClass, string $kind): void
    {
        $session = $this->command()->handle($this->actor(), $finalClass, $kind, 'otf');

        self::assertSame(AssetVisibility::from($finalClass), $session->finalClass);
        self::assertSame($kind, $session->kind);
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    public static function invalidClassCombinationsProvider(): array
    {
        return [
            ['public', 'font-file'],
            ['derived', 'font-file'],
            ['public', 'source-bundle'],
            ['derived', 'buyer-download'],
            ['private-master', 'cover'],
            ['private-master', 'preview-image'],
            ['private-master', 'marketing-asset'],
        ];
    }

    /**
     * @dataProvider invalidClassCombinationsProvider
     */
    public function testInvalidClassCombinationsFailClosed(string $finalClass, string $kind): void
    {
        try {
            $this->command()->handle($this->actor(), $finalClass, $kind, 'otf');
            self::fail(sprintf('The (%s, %s) combination must fail closed.', $finalClass, $kind));
        } catch (\InvalidArgumentException $rejected) {
            self::assertStringContainsString('not an allowed final class for kind', $rejected->getMessage());
        }

        self::assertSame([], $this->sessions->rows, 'No session row is created for an invalid combination.');
    }

    public function testUnknownKindsFailClosed(): void
    {
        try {
            $this->command()->handle($this->actor(), 'public', 'totally-unknown-kind', 'otf');
            self::fail('An unknown kind must fail closed.');
        } catch (\InvalidArgumentException $rejected) {
            self::assertStringContainsString('not in the kind vocabulary', $rejected->getMessage());
        }

        self::assertSame([], $this->sessions->rows, 'No session row is created for an unknown kind.');
    }

    private function command(): InitiateUploadSession
    {
        return new InitiateUploadSession($this->sessions, new FixedClock());
    }

    private function actor(): ActorContext
    {
        return new ActorContext(7, 'creator@example.test', ['creator'], ['assets.upload'], 'req_test');
    }
}
