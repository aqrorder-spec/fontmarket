<?php

declare(strict_types=1);

namespace Modules\Payment\Infrastructure\Models;

use CodeIgniter\Model;

/**
 * CI4 persistence model for payment_webhook_events (PAY-003/PAY-004/
 * PAY-005).
 *
 * Insert-only child: useTimestamps=false (received_at written
 * explicitly by the repository), the sole later write is the
 * processed_at disposition marker. payload_redacted carries the
 * whitelist-rebuilt sanitized copy ONLY (PAY-005).
 *
 * @covers PAY-003 PAY-004 PAY-005
 */
final class PaymentWebhookEventModel extends Model
{
    protected $table         = 'payment_webhook_events';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $useSoftDeletes = false;

    protected $useTimestamps = false;

    protected $protectFields = true;

    /** @var list<string> */
    protected $allowedFields = [
        'provider',
        'provider_event_id',
        'event_type',
        'payload_redacted',
        'signature_valid',
        'received_at',
        'processed_at',
    ];

    /**
     * Read-side casts; datetimes stay raw strings.
     *
     * @var array<string, string>
     */
    protected array $casts = [
        'signature_valid' => 'int',
    ];
}
