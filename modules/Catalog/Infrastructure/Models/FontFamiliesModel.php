<?php

declare(strict_types=1);

namespace Modules\Catalog\Infrastructure\Models;

use CodeIgniter\Model;
use Modules\Catalog\Domain\Entities\FontFamily;

/**
 * CI4 persistence model for font_families (CAT-001).
 *
 * Entity has no CI4 parent (Domain stays pure); reconstruction happens
 * through FontFamily::reconstruct() discovered by the DataConverter.
 *
 * @covers CAT-001
 */
final class FontFamiliesModel extends Model
{
    protected $table         = 'font_families';
    protected $primaryKey    = 'id';
    protected $returnType    = FontFamily::class;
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
        'family_name',
        'foundry',
    ];
}
