<?php

namespace Tests\Unit;

use App\Domain\Stock\StockLedger;
use App\Domain\Stock\UnitConverter;
use App\Domain\Support\Quantity;
use PHPUnit\Framework\TestCase;

class StockTest extends TestCase
{
    public function test_ton_kg_donusumu(): void
    {
        $demir = new UnitConverter('KG', ['TON' => [1000, 1]]);
        $this->assertSame(Quantity::toMilli('2500'), $demir->toBase('2.5', 'TON'));
        $this->assertSame(Quantity::toMilli('1.75'), $demir->convert(Quantity::toMilli(1750), 'KG', 'TON'));
    }

    public function test_torba_kg_donusumu(): void
    {
        $cimento = UnitConverter::bagged('TORBA', 50);
        $this->assertSame(Quantity::toMilli(3), $cimento->toBase(150, 'KG'));        // 150 kg = 3 torba
        $this->assertSame(Quantity::toMilli(500), $cimento->convert(Quantity::toMilli(10), 'TORBA', 'KG'));
        $this->assertSame(Quantity::toMilli('0.5'), $cimento->toBase(25, 'KG'));     // yarım torba
    }

    public function test_tanimsiz_birim_reddedilir(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new UnitConverter('ADET'))->toBase(1, 'TON');
    }

    public function test_gecmis_tarihli_stok_ve_transfer(): void
    {
        $m = [
            ['warehouse' => 'MERKEZ', 'qty' => 100000, 'date' => '2025-12-31'],      // açılış 100
            ['warehouse' => 'MERKEZ', 'qty' => -60000, 'date' => '2026-01-10'],      // satış 60
            ...StockLedger::transfer('MERKEZ', 'OSB', 20000, '2026-01-15'),          // 20 transfer
        ];
        $this->assertSame(100000, StockLedger::balanceAt($m, 'MERKEZ', '2026-01-05'));
        $this->assertSame(40000, StockLedger::balanceAt($m, 'MERKEZ', '2026-01-12'));
        $this->assertSame(20000, StockLedger::balanceAt($m, 'MERKEZ', '2026-01-20'));
        $this->assertSame(20000, StockLedger::balanceAt($m, 'OSB', '2026-01-20'));
        // transfer toplam stoğu değiştirmez
        $this->assertSame(40000, StockLedger::balanceAt($m, 'MERKEZ', '2026-12-31') + StockLedger::balanceAt($m, 'OSB', '2026-12-31'));
    }

    public function test_ayni_depoya_transfer_reddedilir(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        StockLedger::transfer('OSB', 'OSB', 1000, '2026-01-01');
    }
}
