<?php

declare(strict_types=1);

namespace Modules\Content\Domain;

/**
 * Article lifecycle states (D05-BUILD-01; CNT-001).
 *
 * The MINIMAL honest lifecycle: draft → published, published →
 * unpublished, unpublished → published again. A distinct 'scheduled'
 * STATUS is the multi-stage editorial workflow — DEC-021 policy, staged
 * (a future-dated published_at on a published row IS the deterministic
 * scheduled publish the SSOT gate itself words).
 *
 * VARCHAR in the schema, validated here (the baseline's CHECK-free
 * posture; the TransitionGuard pattern).
 */
enum ArticleStatus: string
{
    case DRAFT       = 'draft';
    case PUBLISHED   = 'published';
    case UNPUBLISHED = 'unpublished';

    /** @var array<string, list<string>> */
    public const TRANSITIONS = [
        'draft'       => ['published'],
        'published'   => ['unpublished'],
        'unpublished' => ['published'],
    ];

    public function value(): string
    {
        return $this->value;
    }
}
