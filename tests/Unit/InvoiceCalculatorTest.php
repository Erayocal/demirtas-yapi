<?php

namespace Tests\Unit;

use App\Domain\Sales\InvoiceCalculator;
use PHPUnit\Framework\TestCase;

class InvoiceCalculatorTest extends TestCase
{
    private InvoiceCalculator $calc;

    protected function setUp(): void
    {
        $this->calc = new InvoiceCalculator();
    }

    public function test_tek_satir_kdv_20(): void
    {
        $t = $this->calc->calculate([['qty' => 10, 'unit_price' => '310.03', 'vat_rate' => 20]]);
        $this->assertSame(310030, $t->taxBase());   // 3.100,30
        $this->assertSame(62006, $t->vat());        // 620,06
        $this->assertSame(372036, $t->grandTotal());
    }

    public function test_satir_iskontosu(): void
    {
        // 100 torba × 300 TL, %5 satır iskontosu -> 30.000 - 1.500 = 28.500, KDV 5.700
        $t = $this->calc->calculate([['qty' => 100, 'unit_price' => 300, 'discount_pct' => 5, 'vat_rate' => 20]]);
        $this->assertSame(3000000, $t->gross());
        $this->assertSame(150000, $t->lineDiscounts());
        $this->assertSame(2850000, $t->taxBase());
        $this->assertSame(570000, $t->vat());
    }

    public function test_karisik_kdv_ayni_faturada(): void
    {
        $t = $this->calc->calculate([
            ['qty' => 1, 'unit_price' => 1000, 'vat_rate' => 20],
            ['qty' => 1, 'unit_price' => 1000, 'vat_rate' => 10],
            ['qty' => 1, 'unit_price' => 1000, 'vat_rate' => 1],
        ]);
        $this->assertSame(['base' => 100000, 'vat' => 20000], $t->byVatRate[20]);
        $this->assertSame(['base' => 100000, 'vat' => 10000], $t->byVatRate[10]);
        $this->assertSame(['base' => 100000, 'vat' => 1000], $t->byVatRate[1]);
        $this->assertSame(331000, $t->grandTotal());
    }

    public function test_genel_iskonto_kdvden_once_oransal_dagitilir(): void
    {
        // Matrahlar 2000 (%20) ve 1000 (%10), %10 genel iskonto = 300 TL
        // %20 grubuna 200, %10 grubuna 100 düşer -> KDV = 1800×20% + 900×10% = 360 + 90
        $t = $this->calc->calculate([
            ['qty' => 2, 'unit_price' => 1000, 'vat_rate' => 20],
            ['qty' => 1, 'unit_price' => 1000, 'vat_rate' => 10],
        ], ['type' => 'pct', 'value' => 10]);
        $this->assertSame(30000, $t->generalDiscount);
        $this->assertSame(['base' => 180000, 'vat' => 36000], $t->byVatRate[20]);
        $this->assertSame(['base' => 90000, 'vat' => 9000], $t->byVatRate[10]);
        $this->assertSame(315000, $t->grandTotal());
    }

    public function test_satir_ve_genel_iskonto_birlikte(): void
    {
        // Satır: 50 × 200 = 10.000, %10 satır isk. -> 9.000; tutar olarak 500 TL genel iskonto -> matrah 8.500
        $t = $this->calc->calculate([['qty' => 50, 'unit_price' => 200, 'discount_pct' => 10, 'vat_rate' => 20]], ['type' => 'amount', 'value' => 500]);
        $this->assertSame(850000, $t->taxBase());
        $this->assertSame(170000, $t->vat());
        $this->assertSame(1020000, $t->grandTotal());
    }

    public function test_genel_iskonto_kurus_kaybi_olmadan_dagitilir(): void
    {
        // 100,00 TL'yi 3 eşit satıra dağıt: 33,34 + 33,33 + 33,33 = 100,00 (kuruş kaybolmaz)
        $t = $this->calc->calculate([
            ['qty' => 1, 'unit_price' => 1000, 'vat_rate' => 20],
            ['qty' => 1, 'unit_price' => 1000, 'vat_rate' => 20],
            ['qty' => 1, 'unit_price' => 1000, 'vat_rate' => 20],
        ], ['type' => 'amount', 'value' => 100]);
        $shares = array_map(fn ($l) => $l->generalDiscountShare, $t->lines);
        $this->assertSame(10000, array_sum($shares));
        $this->assertSame([3334, 3333, 3333], array_values($shares));
    }

    public function test_kg_bazli_kusuratli_miktar_yuvarlama(): void
    {
        // 1.250,5 kg demir × 31,79 TL = 39.753,4 -> 39.753,40
        $t = $this->calc->calculate([['qty' => '1250.5', 'unit_price' => '31.79', 'vat_rate' => 20]]);
        $this->assertSame(3975340, $t->gross());
    }

    public function test_yarim_kurus_yukari_yuvarlanir(): void
    {
        // 0,125 × 1 TL = 0,125 -> 0,13
        $t = $this->calc->calculate([['qty' => '0.125', 'unit_price' => 1, 'vat_rate' => 0]]);
        $this->assertSame(13, $t->gross());
    }

    public function test_gecersiz_kdv_orani_reddedilir(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->calc->calculate([['qty' => 1, 'unit_price' => 10, 'vat_rate' => 18]]);
    }

    public function test_genel_iskonto_toplami_asamaz(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->calc->calculate([['qty' => 1, 'unit_price' => 10, 'vat_rate' => 20]], ['type' => 'amount', 'value' => 11]);
    }

    public function test_iskonto_yuzde_100_u_asamaz(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->calc->calculate([['qty' => 1, 'unit_price' => 10, 'discount_pct' => 101, 'vat_rate' => 20]]);
    }
}
