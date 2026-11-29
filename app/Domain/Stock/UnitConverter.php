<?php

namespace App\Domain\Stock;

use App\Domain\Support\Quantity;

/**
 * Birim dönüşümü. Her ürünün bir TEMEL birimi vardır; stok daima temel birimde tutulur.
 * Ek birimler "1 ek birim = X temel birim" katsayısıyla tanımlanır.
 *
 *   Çimento 50 kg : temel TORBA, ek KG  (1 KG = 0,02 TORBA)  -> katsayı ondalık olabilir
 *   İnşaat demiri : temel KG,    ek TON (1 TON = 1000 KG)
 *
 * Katsayılar rasyonel sayı (pay/payda) olarak tutulur ki 1/50 gibi değerlerde kayıp olmasın.
 */
final class UnitConverter
{
    /** @var array<string, array{0:int,1:int}> birim => [pay, payda]  (1 birim = pay/payda temel birim) */
    private array $factors;

    public function __construct(private readonly string $baseUnit, array $altUnits = [])
    {
        $this->factors = [$baseUnit => [1, 1]];
        foreach ($altUnits as $unit => $factor) {
            $this->factors[$unit] = is_array($factor) ? $factor : [$factor, 1];
        }
    }

    /** "1 torba = 50 kg" (temel torba) gibi tanım: kg için katsayı 1/50 */
    public static function bagged(string $bagUnit, int $kgPerBag): self
    {
        return new self($bagUnit, ['KG' => [1, $kgPerBag]]);
    }

    public function baseUnit(): string { return $this->baseUnit; }

    /** milli-birim miktarı bir birimden diğerine çevirir (yarım-yukarı yuvarlar). */
    public function convert(int $qtyMilli, string $from, string $to): int
    {
        [$fn, $fd] = $this->factor($from);
        [$tn, $td] = $this->factor($to);
        // qty * (fn/fd) / (tn/td) = qty * fn * td / (fd * tn)
        $num = $qtyMilli * $fn * $td;
        $den = $fd * $tn;
        $sign = $num < 0 ? -1 : 1;
        return $sign * intdiv(2 * abs($num) + $den, 2 * $den);
    }

    public function toBase(string|int|float $qty, string $unit): int
    {
        return $this->convert(Quantity::toMilli($qty), $unit, $this->baseUnit);
    }

    private function factor(string $unit): array
    {
        $u = mb_strtoupper($unit);
        return $this->factors[$u] ?? throw new \InvalidArgumentException("Tanımsız birim: $unit");
    }
}
