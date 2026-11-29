<?php

namespace Tests\Unit;

use App\Domain\Receivables\AgingCalculator;
use PHPUnit\Framework\TestCase;

class AgingCalculatorTest extends TestCase
{
    public function test_dilim_sinirlari(): void
    {
        $this->assertSame('not_due', AgingCalculator::bucketFor(-1));
        $this->assertSame('0_30', AgingCalculator::bucketFor(0));
        $this->assertSame('0_30', AgingCalculator::bucketFor(30));
        $this->assertSame('31_60', AgingCalculator::bucketFor(31));
        $this->assertSame('31_60', AgingCalculator::bucketFor(60));
        $this->assertSame('61_90', AgingCalculator::bucketFor(61));
        $this->assertSame('61_90', AgingCalculator::bucketFor(90));
        $this->assertSame('90_plus', AgingCalculator::bucketFor(91));
    }

    public function test_tahsilat_en_eski_borcu_kapatir(): void
    {
        $r = (new AgingCalculator())->age([
            ['id' => 2, 'due_date' => '2026-11-01', 'amount' => 50000],   // 28 gün
            ['id' => 1, 'due_date' => '2026-08-01', 'amount' => 30000],   // 120 gün
            ['id' => 3, 'due_date' => '2026-12-15', 'amount' => 20000],   // vadesi gelmemiş
        ], 40000, '2026-11-29');

        // 40.000 tahsilat önce 30.000'lik en eski borcu, kalan 10.000 ikinciyi kapatır
        $this->assertSame(0, $r['buckets']['90_plus']);
        $this->assertSame(40000, $r['buckets']['0_30']);
        $this->assertSame(20000, $r['buckets']['not_due']);
        $this->assertSame(0, $r['unapplied_credit']);
    }

    public function test_fazla_tahsilat_avans_olarak_kalir(): void
    {
        $r = (new AgingCalculator())->age([['due_date' => '2026-10-01', 'amount' => 10000]], 15000, '2026-11-29');
        $this->assertSame(0, array_sum($r['buckets']));
        $this->assertSame(5000, $r['unapplied_credit']);
    }

    public function test_toplam_acik_bakiye_ile_tutarli(): void
    {
        $debits = [
            ['due_date' => '2025-12-31', 'amount' => 100000],
            ['due_date' => '2026-09-15', 'amount' => 70000],
            ['due_date' => '2026-10-20', 'amount' => 25000],
        ];
        $r = (new AgingCalculator())->age($debits, 60000, '2026-11-29');
        $this->assertSame(195000 - 60000, array_sum($r['buckets']));
        $this->assertSame(40000, $r['buckets']['90_plus']);
        $this->assertSame(70000, $r['buckets']['61_90']);
        $this->assertSame(25000, $r['buckets']['31_60']);
    }
}
