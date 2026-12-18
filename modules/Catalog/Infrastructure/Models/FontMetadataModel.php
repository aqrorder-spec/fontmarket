<?php

declare(strict_types=1);

namespace Modules\Catalog\Infrastructure\Models;

use CodeIgniter\Model;
use Modules\Catalog\Domain\Entities\FontMetadata;

/**
 * CI4 persistence model for font_metadata (CAT-004). One row per family
 * (UNIQUE font_family_id); JSON TEXT columns stay raw strings — the pure
 * entity + use case own validation/decoding.
 *
 * @covers CAT-004
 */
final class FontMetadataModel extends Model
{
    protected $table         = 'font_metadata';
    protected $primaryKey    = 'id';
    protected $returnType    = FontMetadata::class;
    protected $useSoftDeletes = false;

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';

    protected $protectFields = true;

    /**
     * @var list<string>
     */
    protected $allowedFields = [
        'font_family_id',
        'classification',
        'variable_axes',
        'supported_scripts',
        'supported_languages',
        'glyph_coverage',
        'opentype_features',
        'metadata_source',
    ];

    /**
     * @var array<string, string>
     */
    protected array $casts = [
        'font_family_id' => 'integer',
    ];
}
