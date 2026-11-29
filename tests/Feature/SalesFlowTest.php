<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\SalesException;
use App\Services\SalesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SalesFlowTest extends TestCase
{
    use RefreshDatabase;

    private SalesService $sales;
    private User $patron;
    private User $emre;
    private Warehouse $merkez;
    private Account $musteri;
    private Product $cimento;
    private Product $demir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->sales = app(SalesService::class);
        $this->patron = User::where('role', 'patron')->first();
        $this->emre = User::where('email', 'emre@demirtas.test')->first();
        $this->merkez = Warehouse::create(['code' => 'MERKEZ', 'name' => 'Merkez']);
        $this->musteri = Account::create(['code' => '120.01.900', 'type' => 'customer', 'name' => 'Test İnşaat',
            'risk_limit' => 100_000_00, 'salesperson_id' => $this->emre->id, 'payment_term_days' => 30]);

        // Çimento: temel TORBA, 1 KG = 1/50 TORBA, 300 TL/torba, %20 KDV
        $this->cimento = Product::create(['code' => 'CMN-T', 'name' => 'Çimento 50 kg', 'category' => 'Çimento', 'unit' => 'TORBA',
            'vat_rate' => 20, 'cost_price' => 240_00, 'sale_price' => 300_00]);
        $this->cimento->units()->create(['unit' => 'KG', 'factor_num' => 1, 'factor_den' => 50]);
        // Demir: temel KG, 1 TON = 1000 KG, 30 TL/kg, %20 KDV
        $this->demir = Product::create(['code' => 'DMR-T', 'name' => 'Demir Ø12', 'category' => 'İnşaat Demiri', 'unit' => 'KG',
            'vat_rate' => 20, 'cost_price' => 25_00, 'sale_price' => 30_00]);
        $this->demir->units()->create(['unit' => 'TON', 'factor_num' => 1000, 'factor_den' => 1]);

        foreach ([[$this->cimento, 500_000], [$this->demir, 10_000_000]] as [$p, $q]) {
            DB::table('stock_movements')->insert(['product_id' => $p->id, 'warehouse_id' => $this->merkez->id, 'qty' => $q,
                'type' => 'opening', 'moved_at' => '2025-12-31 23:59:59', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function test_kismi_sevk_fatura_stok_ve_cari(): void
    {
        // 100 torba, %5 satır iskontosu, %10 genel iskonto
        $order = $this->sales->createOrder($this->musteri, [
            ['product_id' => $this->cimento->id, 'qty' => 100, 'discount_pct' => 5],
        ], $this->emre, $this->merkez->id, ['type' => 'pct', 'value' => 10]);
        // 100×300 = 30.000; -%5 = 28.500; -%10 = 25.650; KDV 5.130; toplam 30.780
        $this->assertSame(30_780_00, $order->total);
        $this->assertSame('approved', $order->status);

        // Bugün 60 torba
        $line = $order->lines->first();
        $this->sales->dispatch($order, [$line->id => 60], $this->patron);
        $this->assertSame(440_000, $this->cimento->stock($this->merkez->id));
        $this->assertSame('partially_shipped', $order->fresh()->status);

        $inv1 = $this->sales->invoiceOrder($order, $this->patron);
        // 60×300 = 18.000; -%5 = 17.100; -%10 = 15.390; KDV 3.078; toplam 18.468
        $this->assertSame(15_390_00, $inv1->tax_base_total);
        $this->assertSame(18_468_00, $inv1->grand_total);
        $this->assertSame(18_468_00, $this->musteri->balance());

        // Kalan 40 torba sonra
        $inv2 = $this->sales->shipAllAndInvoice($order->fresh(), $this->patron);
        $this->assertSame(400_000, $this->cimento->stock($this->merkez->id));
        $this->assertSame('shipped', $order->fresh()->status);
        // İki faturanın toplamı siparişin toplamına kuruşu kuruşuna eşit
        $this->assertSame($order->total, $inv1->grand_total + $inv2->grand_total);
        $this->assertSame($order->total, $this->musteri->balance());
    }

    public function test_tutar_genel_iskonto_kismi_faturalara_kurus_kaybi_olmadan_dagilir(): void
    {
        $order = $this->sales->createOrder($this->musteri, [
            ['product_id' => $this->cimento->id, 'qty' => 3],
        ], $this->patron, $this->merkez->id, ['type' => 'amount', 'value' => '100.00']);
        $line = $order->lines->first();
        $i1 = $this->sales->dispatch($order, [$line->id => 1], $this->patron) ? $this->sales->invoiceOrder($order, $this->patron) : null;
        $i2 = $this->sales->dispatch($order->fresh(), [$line->id => 1], $this->patron) ? $this->sales->invoiceOrder($order, $this->patron) : null;
        $i3 = $this->sales->shipAllAndInvoice($order->fresh(), $this->patron);
        // İskonto ve matrah toplamı kuruşu kuruşuna tutar: 3 × 300 − 100 = 800
        $this->assertSame(100_00, $i1->general_discount_total + $i2->general_discount_total + $i3->general_discount_total);
        $this->assertSame(800_00, $i1->tax_base_total + $i2->tax_base_total + $i3->tax_base_total);
        // KDV her faturada kendi matrahından yuvarlanır (VUK): 266,67/266,67/266,66 -> 53,33 × 3 = 159,99.
        // Siparişteki 160,00 KDV bir tahmindir; cari faturalar toplamı kadar borçlanır.
        $this->assertSame([53_33, 53_33, 53_33], [$i1->vat_total, $i2->vat_total, $i3->vat_total]);
        $this->assertSame($i1->grand_total + $i2->grand_total + $i3->grand_total, $this->musteri->balance());
    }

    public function test_karisik_birimler_ton_ve_kg(): void
    {
        // 2,5 TON demir = 2500 kg × 30 = 75.000 + %20 KDV = 90.000 ; ayrıca 150 KG çimento = 3 torba
        $order = $this->sales->createOrder($this->musteri, [
            ['product_id' => $this->demir->id, 'unit' => 'TON', 'qty' => '2.5'],
            ['product_id' => $this->cimento->id, 'unit' => 'KG', 'qty' => 150],
        ], $this->patron, $this->merkez->id);
        $this->assertSame(2_500_000, $order->lines[0]->base_qty);
        $this->assertSame(30_000_00, $order->lines[0]->unit_price);     // ton fiyatı
        $this->assertSame(3_000, $order->lines[1]->base_qty);           // 3 torba
        $this->assertSame(6_00, $order->lines[1]->unit_price);          // kg fiyatı = 300 / 50
    }

    public function test_risk_limiti_asan_siparis_patron_onayina_duser(): void
    {
        // Limit 100.000; 300 torba × 300 = 90.000 + KDV = 108.000 > limit
        $order = $this->sales->createOrder($this->musteri, [['product_id' => $this->cimento->id, 'qty' => 300]], $this->emre, $this->merkez->id);
        $this->assertSame('pending_approval', $order->status);
        $this->assertStringContainsString('Risk limiti', $order->approval_reason);

        $this->expectException(SalesException::class);
        $this->sales->dispatch($order, [$order->lines[0]->id => 1], $this->patron);   // onaysız sevk edilemez
    }

    public function test_cek_portfoyde_iken_risk_dusmez(): void
    {
        $this->sales->shipAllAndInvoice($this->sales->createOrder($this->musteri, [['product_id' => $this->cimento->id, 'qty' => 200]], $this->patron, $this->merkez->id), $this->patron);
        $this->sales->receivePayment($this->musteri, ['method' => 'cheque', 'amount' => '72000', 'cheque_due_date' => now()->addDays(20)->toDateString(), 'cheque_number' => 'A1'], $this->patron);
        $this->assertSame(0, $this->musteri->balance());                // cari kapandı
        $this->assertSame(72_000_00, app(\App\Services\RiskService::class)->exposure($this->musteri)); // risk sürüyor
    }

    public function test_karsiliksiz_cek_cariyi_tekrar_borclandirir(): void
    {
        $p = $this->sales->receivePayment($this->musteri, ['method' => 'cheque', 'amount' => 500, 'cheque_due_date' => '2026-12-20'], $this->patron);
        $this->assertSame(-500_00, $this->musteri->balance());
        $this->sales->settleCheque($p, false, $this->patron);
        $this->assertSame(0, $this->musteri->balance());
    }

    public function test_ayni_client_uuid_iki_siparis_olusturmaz(): void
    {
        $uuid = '7f1c2a8e-1111-4c1a-9a8e-000000000001';
        $a = $this->sales->createOrder($this->musteri, [['product_id' => $this->cimento->id, 'qty' => 1]], $this->emre, $this->merkez->id, null, $uuid, 'mobile');
        $b = $this->sales->createOrder($this->musteri, [['product_id' => $this->cimento->id, 'qty' => 1]], $this->emre, $this->merkez->id, null, $uuid, 'mobile');
        $this->assertSame($a->id, $b->id);
        $this->assertSame(1, DB::table('orders')->count());
    }

    public function test_bloke_cariye_siparis_girilemez(): void
    {
        $this->musteri->update(['sales_blocked' => true, 'note' => 'Konkordato']);
        $this->expectException(SalesException::class);
        $this->sales->createOrder($this->musteri, [['product_id' => $this->cimento->id, 'qty' => 1]], $this->patron, $this->merkez->id);
    }

    public function test_stoktan_fazla_sevk_edilemez(): void
    {
        $order = $this->sales->createOrder($this->musteri, [['product_id' => $this->demir->id, 'unit' => 'TON', 'qty' => 2]], $this->patron, $this->merkez->id);
        DB::table('stock_movements')->insert(['product_id' => $this->demir->id, 'warehouse_id' => $this->merkez->id, 'qty' => -9_000_000,
            'type' => 'count_adjustment', 'moved_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->expectException(SalesException::class);
        $this->sales->dispatch($order, [$order->lines[0]->id => 2], $this->patron);
    }

    public function test_satisci_baskasinin_carisine_siparis_giremez(): void
    {
        $mehmet = User::where('email', 'mehmet@demirtas.test')->first();
        $this->expectException(SalesException::class);
        $this->sales->createOrder($this->musteri, [['product_id' => $this->cimento->id, 'qty' => 1]], $mehmet, $this->merkez->id);
    }

    public function test_islem_kaydi_tutulur(): void
    {
        $this->actingAs($this->patron);
        $this->musteri->update(['risk_limit' => 5_000_00]);
        $log = DB::table('audit_logs')->where('auditable_type', Account::class)->where('event', 'updated')->latest('id')->first();
        $this->assertSame($this->patron->id, $log->user_id);
        $this->assertSame(['risk_limit' => 5_000_00], json_decode($log->new_values, true));
        $this->assertSame(['risk_limit' => 100_000_00], json_decode($log->old_values, true));
    }
}
