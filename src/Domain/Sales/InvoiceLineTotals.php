<?php

namespace App\Domain\Sales;

/** Bir fatura satırının hesaplanmış tutarları (hepsi kuruş). */
final class InvoiceLineTotals
{
    public function __construct(
        public readonly int $gross,
        public readonly int $lineDiscount,
        public readonly int $generalDiscountShare,
        public readonly int $taxBase,
        public readonly int $vatRate,
        public readonly int $vat,
    ) {}

    public function total(): int
    {
        return $this->taxBase + $this->vat;
    }
}
