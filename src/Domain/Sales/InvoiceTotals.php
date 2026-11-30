<?php

namespace App\Domain\Sales;

/** Fatura toplamları (hepsi kuruş). */
final class InvoiceTotals
{
    /**
     * @param array<int|string, InvoiceLineTotals> $lines
     * @param array<int, array{base: int, vat: int}> $byVatRate  KDV oranı => matrah/KDV
     */
    public function __construct(
        public readonly array $lines,
        public readonly array $byVatRate,
        public readonly int $generalDiscount,
    ) {}

    public function gross(): int { return array_sum(array_map(fn ($l) => $l->gross, $this->lines)); }
    public function lineDiscounts(): int { return array_sum(array_map(fn ($l) => $l->lineDiscount, $this->lines)); }
    public function taxBase(): int { return array_sum(array_column($this->byVatRate, 'base')); }
    public function vat(): int { return array_sum(array_column($this->byVatRate, 'vat')); }
    public function grandTotal(): int { return $this->taxBase() + $this->vat(); }
}
