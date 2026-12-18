<?php

declare(strict_types=1);

namespace Modules\License\Infrastructure\Models;

use CodeIgniter\Model;
use Modules\License\Domain\Entities\LicenseTemplate;

/**
 * CI4 persistence model for license_templates (LIC-001).
 *
 * - $allowedFields exhaustive (PRD §14.1 L3 mass-assignment guard); id and
 *   timestamps are framework-managed and intentionally excluded.
 * - $returnType is the domain entity: CI4 4.7's DataConverter discovers the
 *   entity's static reconstruct() and rehydrates it from casted rows. The
 *   repository also maps explicit query-builder rows via LicenseTemplate::fromRow().
 * - useSoftDeletes = false: templates are platform config; deactivation is
 *   an is_active flag and rows are never removed (records preserved).
 * - Entity class has no CI4 parent: Domain stays pure PHP and reconstruction
 *   happens through the static seam above (ARCHITECTURE.md layering).
 *
 * @covers LIC-001
 */
final class LicenseTemplatesModel extends Model
{
    protected $table         = 'license_templates';
    protected $primaryKey    = 'id';
    protected $returnType    = LicenseTemplate::class;
    protected $useSoftDeletes = false;

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';

    protected $protectFields = true;

    /**
     * Exhaustive field allowlist (DEC-013: usage-limit columns mirror the
     * PRD §6.7 example dimensions; semantics/units TBD pending PO ratification).
     *
     * @var list<string>
     */
    protected $allowedFields = [
        'name',
        'slug',
        'description',
        'desktop_limit',
        'webfont_limit',
        'app_limit',
        'epub_limit',
        'server_limit',
        'broadcast_limit',
        'is_active',
    ];

    /**
     * Read-side casts: bool flag + nullable integer limits. Datetimes stay
     * raw strings so the pure domain entity can parse them itself.
     *
     * @var array<string, string>
     */
    protected array $casts = [
        'is_active'      => 'int-bool',
        'desktop_limit'  => '?integer',
        'webfont_limit'  => '?integer',
        'app_limit'      => '?integer',
        'epub_limit'     => '?integer',
        'server_limit'   => '?integer',
        'broadcast_limit' => '?integer',
    ];
}
