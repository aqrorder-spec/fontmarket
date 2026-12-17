<?php

declare(strict_types=1);

namespace Modules\Identity\Domain\Events;

use Common\Events\DomainEvent;
use DateTimeImmutable;

/**
 * Committed fact: a new account was created (registration succeeded).
 *
 * PII rule (PRD §6.12): NO raw email or other personal data in the payload —
 * only the user id and a coarse, non-identifying email-domain hash usable for
 * aggregate analytics. The event is appended to the outbox inside the same
 * DB transaction as the user/profile/group writes (invariant 15).
 *
 * @covers PRD AUTH-001 (registration) and §6.12 (event payload hygiene)
 */
final class UserRegistered extends DomainEvent
{
    public const NAME = 'identity.user_registered';

    public function __construct(
        private readonly int $userId,
        private readonly string $emailDomainHash,
        ?DateTimeImmutable $occurredAt = null,
    ) {
        parent::__construct($occurredAt);
    }

    /**
     * Coarse aggregate key derived from the registrant's email domain:
     * truncated SHA-256 of the lowercased domain — NOT the raw email, NOT
     * reversible into the local part (PII rule, PRD §6.12).
     */
    public static function hashEmailDomain(string $email): string
    {
        $parts = explode('@', $email);
        $domain = strtolower((string) (count($parts) > 1 ? $parts[count($parts) - 1] : ''));

        return substr(hash('sha256', $domain), 0, 16);
    }

    public function eventName(): string
    {
        return self::NAME;
    }

    public function aggregateId(): int
    {
        return $this->userId;
    }

    /**
     * @return array{user_id: int, email_domain_hash: string}
     */
    public function payload(): array
    {
        return [
            'user_id'          => $this->userId,
            'email_domain_hash' => $this->emailDomainHash,
        ];
    }
}
