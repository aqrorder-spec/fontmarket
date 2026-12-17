<?php

declare(strict_types=1);

namespace Tests\Support;

use CodeIgniter\Test\CIUnitTestCase;

/**
 * Base test case for all FontMarket tests (unit lane default).
 *
 * Feature/integration tests extend this and use CI4's testing traits.
 * Test DB access uses the `tests` SQLite in-memory group declared in
 * Config\Database::$tests.
 */
abstract class TestCase extends CIUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Deterministic clock injection seam for domain services under test.
        \Config\Services::clock(false);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        \Common\Log\CorrelationId::clear();
    }

    /** Convenience: build an ActorContext for tests. */
    protected function actorContext(
        ?int $userId = 1,
        array $groups = ['buyer'],
        array $permissions = [],
        string $correlationId = 'req_test',
    ): \Common\Authorization\ActorContext {
        return new \Common\Authorization\ActorContext(
            $userId,
            'test-user@example.test',
            $groups,
            $permissions,
            $correlationId,
        );
    }
}
