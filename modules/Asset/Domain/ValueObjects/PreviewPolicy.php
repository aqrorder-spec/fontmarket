<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\ValueObjects;

use Modules\Asset\Config\AssetRules;

/**
 * The binary-preview policy (S3-M06 / AST-S3-09): whether WOFF2 binary
 * previews may be generated at all. Disabled -> the derivative row
 * records `disabled` and NO object is written; static specimens are
 * the owner's alternative surface per the work order.
 *
 * The default comes from AssetRules::PREVIEW_BINARY_ENABLED (the
 * conservative posture: the pipeline stays INERT until the owner pins
 * a toolchain AND approves the delivery surface — S3-M07's lane).
 *
 * @covers S3-M06
 */
final class PreviewPolicy
{
    public function __construct(
        public readonly bool $binaryEnabled,
    ) {
    }

    /** The deploy default (AssetRules::PREVIEW_BINARY_ENABLED). */
    public static function default(): self
    {
        return new self(AssetRules::PREVIEW_BINARY_ENABLED);
    }
}
