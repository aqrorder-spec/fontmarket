<?php

declare(strict_types=1);

namespace Tests\Support\Search;

use CodeIgniter\Database\BaseBuilder;

/**
 * Recording fake query builder (unit-lane fake-builder seam for the Search
 * filter/sort composition tests — SRC-002/SRC-003).
 *
 * Extends BaseBuilder so the projection's typed composition surfaces accept
 * it, but neutralizes the database side: the parent constructor is never
 * invoked and every method the projection composes with is overridden to
 * RECORD the call and stay chainable. No SQL is built or executed.
 *
 * @todo NEEDS_REVIEW (ADR-0014-style): BaseBuilder method signatures are
 *       written against the documented CI4 4.7 public API; verify against
 *       the installed vendor at the owner gate — fixes are local to this
 *       file (WAV-01: authored, never executed here).
 */
class FakeBuilder extends BaseBuilder
{
    /** @var list<array<string, mixed>> recorded composition calls */
    public array $calls = [];

    /** Parent constructor intentionally NOT called — no connection needed. */
    public function __construct()
    {
    }

    public function select($select = '*', ?bool $escape = null): self
    {
        $this->calls[] = ['method' => 'select', 'args' => [$select, $escape]];

        return $this;
    }

    public function where($key, $value = null, ?bool $escape = null): self
    {
        $this->calls[] = ['method' => 'where', 'args' => [$key, $value, $escape]];

        return $this;
    }

    public function orWhere($key, $value = null, ?bool $escape = null): self
    {
        $this->calls[] = ['method' => 'orWhere', 'args' => [$key, $value, $escape]];

        return $this;
    }

    public function join(string $table, $condition, string $type = '', ?bool $escape = null): self
    {
        $this->calls[] = ['method' => 'join', 'args' => [$table, $condition, $type]];

        return $this;
    }

    public function orderBy(string $orderBy, string $dir = '', ?bool $escape = null): self
    {
        $this->calls[] = ['method' => 'orderBy', 'args' => [$orderBy, $dir]];

        return $this;
    }

    public function limit(?int $to = null, ?int $offset = 0): self
    {
        $this->calls[] = ['method' => 'limit', 'args' => [$to, $offset]];

        return $this;
    }

    public function groupStart(): self
    {
        $this->calls[] = ['method' => 'groupStart', 'args' => []];

        return $this;
    }

    public function groupEnd(): self
    {
        $this->calls[] = ['method' => 'groupEnd', 'args' => []];

        return $this;
    }

    public function like($column, string $value = '', string $side = 'both', ?bool $escape = null, bool $insensitiveSearch = false): self
    {
        $this->calls[] = ['method' => 'like', 'args' => [$column, $value, $side]];

        return $this;
    }

    public function orLike($column, string $value = '', string $side = 'both', ?bool $escape = null, bool $insensitiveSearch = false): self
    {
        $this->calls[] = ['method' => 'orLike', 'args' => [$column, $value, $side]];

        return $this;
    }

    /**
     * @return list<array<string, mixed>> recorded calls for one method
     */
    public function callsFor(string $method): array
    {
        return array_values(array_filter(
            $this->calls,
            static fn (array $call): bool => $call['method'] === $method,
        ));
    }

    /**
     * @return list<mixed> first argument of every recorded call for a method
     */
    public function firstArgs(string $method): array
    {
        return array_map(
            static fn (array $call): mixed => $call['args'][0],
            $this->callsFor($method),
        );
    }
}
