<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Identity;

use DateTimeImmutable;
use Modules\Identity\Domain\Events\UserRegistered;
use Tests\Support\TestCase;

/**
 * UserRegistered domain event contract: stable event name, aggregate id,
 * PII-safe payload (user id + coarse email-domain hash — NO raw email,
 * PRD §6.12), deterministic domain hash, schema version carried by the
 * Common\Events\DomainEvent base.
 *
 * @covers PRD AUTH-001 (registration event) and §6.12 (payload hygiene)
 */
final class UserRegisteredEventTest extends TestCase
{
    public function testEventContractShape(): void
    {
        $at     = new DateTimeImmutable('2026-12-18 00:00:00 UTC');
        $event = new UserRegistered(42, 'abc123def4567890', $at);

        $this->assertSame('identity.user_registered', $event->eventName());
        $this->assertSame(42, $event->aggregateId());
        $this->assertSame(
            ['user_id' => 42, 'email_domain_hash' => 'abc123def4567890'],
            $event->payload(),
        );
        $this->assertSame($at, $event->occurredAt());
        $this->assertSame(1, $event->schemaVersion);
    }

    public function testPayloadCarriesNoRawEmail(): void
    {
        $event = new UserRegistered(
            7,
            UserRegistered::hashEmailDomain('persona@example.test'),
        );

        $serialized = json_encode($event->payload(), JSON_THROW_ON_ERROR);

        $this->assertStringNotContainsString('persona@example.test', $serialized);
        $this->assertStringNotContainsString('persona', $serialized);
    }

    public function testDomainHashIsDeterministicAndLowerCased(): void
    {
        $this->assertSame(
            UserRegistered::hashEmailDomain('a@Example.TEST'),
            UserRegistered::hashEmailDomain('b@example.test'),
        );
    }

    public function testDomainHashIsTruncatedAndDoesNotLeakTheDomain(): void
    {
        $hash = UserRegistered::hashEmailDomain('someone@sensitive-domain.test');

        $this->assertSame(16, strlen($hash));
        $this->assertMatchesRegularExpression('/^[a-f0-9]{16}$/', $hash);
        $this->assertStringNotContainsString('sensitive-domain', $hash);
    }

    public function testMalformedEmailHashesToFixedShape(): void
    {
        $this->assertSame(16, strlen(UserRegistered::hashEmailDomain('not-an-email')));
    }
}
