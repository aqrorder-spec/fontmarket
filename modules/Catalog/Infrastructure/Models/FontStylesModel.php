<?php

declare(strict_types=1);

namespace Modules\Catalog\Infrastructure\Models;

use CodeIgniter\Model;
use Modules\Catalog\Domain\Entities\FontStyle;

/**
 * CI4 persistence model for font_styles (CAT-002). Soft deletes stay off:
 * style removal is an explicit draft-time row delete (traceable through
 * product_versions snapshots).
 *
 * @covers CAT-002
 */
final class FontStylesModel extends Model
{
    protected $table         = 'font_styles';
    protected $primaryKey    = 'id';
    protected $returnType    = FontStyle::class;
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
        'name',
        'weight',
        'width',
        'slant',
        'style',
        'sort_order',
    ];

    /**
     * @var array<string, string>
     */
    protected array $casts = [
        'font_family_id' => 'integer',
        'sort_order'     => 'integer',
    ];
}
