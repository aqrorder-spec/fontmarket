<?php

declare(strict_types=1);

namespace Modules\Localization\Domain\Entities;

/**
 * One immutable FX-rate snapshot (DEC-022): an operator-entered mid-rate
 * for a (base, quote) pair, effective inside its window. There is no
 * mutation path anywhere — supersession is a NEW row; the id is filled
 * by the repository after the append.
 */
final class FxRateSnapshot
{
    public ?int $id = null;

    public function __construct(
        public readonly string $source,
        public readonly string $baseCurrency,
        public readonly string $quoteCurrency,
        public readonly int $rateScaled,
        public readonly string $validFrom,
        public readonly ?string $validUntil,
        public readonly int $recordedBy,
        public readonly string $createdAt,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (string) $row['source'],
            (string) $row['base_currency'],
            (string) $row['quote_currency'],
            (int) $row['rate_scaled'],
            (string) $row['valid_from'],
            $row['valid_until'] === null ? null : (string) $row['valid_until'],
            (int) $row['recorded_by'],
            (string) $row['created_at'],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toRow(): array
    {
        return [
            'source'         => $this->source,
            'base_currency'  => $this->baseCurrency,
            'quote_currency' => $this->quoteCurrency,
            'rate_scaled'    => $this->rateScaled,
            'valid_from'     => $this->validFrom,
            'valid_until'    => $this->validUntil,
            'recorded_by'    => $this->recordedBy,
            'created_at'     => $this->createdAt,
        ];
    }

    /**
     * The DEC-022 effective-window verdict at $asOf ('Y-m-d H:i:s'):
     * true when the snapshot is usable, false when the window expired.
     */
    public function effectiveAt(string $asOf): bool
    {
        if ($asOf < $this->validFrom) {
            return false;
        }

        return $this->validUntil === null || $asOf < $this->validUntil;
    }
}
