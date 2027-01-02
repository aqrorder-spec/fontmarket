<?php

declare(strict_types=1);

namespace Modules\Content\Domain;

/**
 * The CNT-001 slug rule: lowercase letters, digits and hyphens, 1..191
 * (the column width), leading/trailing hyphens refused — the article's
 * public identity under /blog/:slug.
 */
final class ArticleSlug
{
    private const PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    /**
     * @throws \Modules\Content\Domain\Exceptions\InvalidArticleState
     */
    public static function assertValid(string $slug): void
    {
        $slug = trim($slug);

        if ($slug === '' || strlen($slug) > 191 || preg_match(self::PATTERN, $slug) !== 1) {
            throw \Modules\Content\Domain\Exceptions\InvalidArticleState::forSlug($slug);
        }
    }

    public static function normalize(string $slug): string
    {
        $slug = strtolower(trim($slug));

        return preg_replace('/[^a-z0-9]+/', '-', $slug) ?? $slug;
    }
}
