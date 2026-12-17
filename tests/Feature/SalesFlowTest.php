<?php

namespace Tests\Feature;

use App\Core\Auth;
use App\Core\Db;
use App\Models\Account;
use App\Models\Order;
use App\Models\Product;
use App\Services\RiskService;
use App\Services\SalesException;
use App\Services\SalesService;
use Tests\TestCase;

class SalesFlowTest extends TestCase
{
    private SalesService $sales;
    private array $patron;
    private array $emre;
    private int $merkez;
    private array $musteri;
    private array $cimento;
    private array $demir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sales = new SalesService();
        $this->patron = $this->user('patron');
        $this->emre = $this->user('emre@demirtas.test');
        $this->merkez = $this->warehouses['MERKEZ'];
        $this->musteri = $this->customer(['code' => '120.01.900', 'salesperson_id' => (int) $this->emre['id']]);
        // Çimento: temel TORBA, 1 KG = 1/50 TORBA, 300 TL/torba, %20 KDV — 500 torba stok
        $this->cimento = $this->product(['code' => 'CMN-T', 'name' => 'Çimento 50 kg', 'category' => 'Çimento', 'unit' => 'TORBA',
            'cost_price' => 240_00, 'sale_price' => 300_00], ['KG' => [1, 50]], ['MERKEZ' => 500_000]);
        // Demir: temel KG, 1 TON = 1000 KG, 30 TL/kg — 10 ton stok
        $this->demir = $this->product(['code' => 'DMR-T', 'name' => 'Demir Ø12', 'category' => 'İnşaat Demiri', 'unit' => 'KG',
            'cost_price' => 25_00, 'sale_price' => 30_00], ['TON' => [1000, 1]], ['MERKEZ' => 10_000_000]);
    }

    private function lines(array $order): array { return Order::lines((int) $order['id']); }
    private function fresh(array $order): array { return Order::find((int) $order['id']); }
    private function balance(): int { return Account::balance((int) $this->musteri['id']); }

    public function test_kismi_sevk_fatura_stok_ve_cari(): void
    {
        // 100 torba, %5 satır iskontosu, %10 genel iskonto
        $order = $this->sales->createOrder($this->musteri, [
            ['product_id' => $this->cimento['id'], 'qty' => 100, 'discount_pct' => 5],
        ], $this->user('muhasebe'), $this->merkez, ['type' => 'pct', 'value' => 10]);   // toplam indirim %14,5 < muhasebe sınırı %20
        // 100×300 = 30.000; -%5 = 28.500; -%10 = 25.650; KDV 5.130; toplam 30.780
        $this->assertSame(30_780_00, (int) $order['total']);
        $this->assertSame('approved', $order['status']);

        // Bugün 60 torba
        $line = $this->lines($order)[0];
        $this->sales->dispatch($order, [$line['id'] => 60], $this->patron);
        $this->assertSame(440_000, Product::stock((int) $this->cimento['id'], $this->merkez));
        $this->assertSame('partially_shipped', $this->fresh($order)['status']);

        $inv1 = $this->sales->invoiceOrder($order, $this->patron);
        // 60×300 = 18.000; -%5 = 17.100; -%10 = 15.390; KDV 3.078; toplam 18.468
        $this->assertSame(15_390_00, (int) $inv1['tax_base_total']);
        $this->assertSame(18_468_00, (int) $inv1['grand_total']);
        $this->assertSame(18_468_00, $this->balance());

        // Kalan 40 torba sonra
        $inv2 = $this->sales->shipAllAndInvoice($this->fresh($order), $this->patron);
        $this->assertSame(400_000, Product::stock((int) $this->cimento['id'], $this->merkez));
        $this->assertSame('shipped', $this->fresh($order)['status']);
        // İki faturanın toplamı siparişin toplamına kuruşu kuruşuna eşit
        $this->assertSame((int) $order['total'], (int) $inv1['grand_total'] + (int) $inv2['grand_total']);
        $this->assertSame((int) $order['total'], $this->balance());
    }

    public function test_tutar_genel_iskonto_kismi_faturalara_kurus_kaybi_olmadan_dagilir(): void
    {
        $order = $this->sales->createOrder($this->musteri, [['product_id' => $this->cimento['id'], 'qty' => 3]],
            $this->patron, $this->merkez, ['type' => 'amount', 'value' => '100.00']);
        $line = $this->lines($order)[0];
        $this->sales->dispatch($order, [$line['id'] => 1], $this->patron);
        $i1 = $this->sales->invoiceOrder($order, $this->patron);
        $this->sales->dispatch($this->fresh($order), [$line['id'] => 1], $this->patron);
        $i2 = $this->sales->invoiceOrder($order, $this->patron);
        $i3 = $this->sales->shipAllAndInvoice($this->fresh($order), $this->patron);
        $sum = fn (string $k) => (int) $i1[$k] + (int) $i2[$k] + (int) $i3[$k];
        // İskonto ve matrah toplamı kuruşu kuruşuna tutar: 3 × 300 − 100 = 800
        $this->assertSame(100_00, $sum('general_discount_total'));
        $this->assertSame(800_00, $sum('tax_base_total'));
        // KDV her faturada kendi matrahından yuvarlanır (VUK): 266,67/266,67/266,66 -> 53,33 × 3 = 159,99.
        $this->assertSame([53_33, 53_33, 53_33], [(int) $i1['vat_total'], (int) $i2['vat_total'], (int) $i3['vat_total']]);
        $this->assertSame($sum('grand_total'), $this->balance());
    }

    public function test_karisik_birimler_ton_ve_kg(): void
    {
        // 2,5 TON demir ; ayrıca 150 KG çimento = 3 torba
        $order = $this->sales->createOrder($this->musteri, [
            ['product_id' => $this->demir['id'], 'unit' => 'TON', 'qty' => '2.5'],
            ['product_id' => $this->cimento['id'], 'unit' => 'KG', 'qty' => 150],
        ], $this->patron, $this->merkez);
        $l = $this->lines($order);
        $this->assertSame(2_500_000, (int) $l[0]['base_qty']);
        $this->assertSame(30_000_00, (int) $l[0]['unit_price']);     // ton fiyatı
        $this->assertSame(3_000, (int) $l[1]['base_qty']);           // 3 torba
        $this->assertSame(6_00, (int) $l[1]['unit_price']);          // kg fiyatı = 300 / 50
    }

    public function test_risk_limiti_asan_siparis_patron_onayina_duser(): void
    {
        // Limit 100.000; 300 torba × 300 = 90.000 + KDV = 108.000 > limit
        $order = $this->sales->createOrder($this->musteri, [['product_id' => $this->cimento['id'], 'qty' => 300]], $this->emre, $this->merkez);
        $this->assertSame('pending_approval', $order['status']);
        $this->assertStringContainsString('Risk limiti', $order['approval_reason']);

        $this->expectException(SalesException::class);
        $this->sales->dispatch($order, [$this->lines($order)[0]['id'] => 1], $this->patron);   // onaysız sevk edilemez
    }

    public function test_cek_portfoyde_iken_risk_dusmez(): void
    {
        $o = $this->sales->createOrder($this->musteri, [['product_id' => $this->cimento['id'], 'qty' => 200]], $this->patron, $this->merkez);
        $this->sales->shipAllAndInvoice($o, $this->patron);
        $this->sales->receivePayment($this->musteri, ['method' => 'cheque', 'amount' => '72000',
            'cheque_due_date' => date('Y-m-d', strtotime('+20 days')), 'cheque_number' => 'A1'], $this->patron);
        $this->assertSame(0, $this->balance());                                              // cari kapandı
        $this->assertSame(72_000_00, (new RiskService())->exposure($this->musteri));         // risk sürüyor
    }

    public function test_karsiliksiz_cek_cariyi_tekrar_borclandirir(): void
    {
        $p = $this->sales->receivePayment($this->musteri, ['method' => 'cheque', 'amount' => 500, 'cheque_due_date' => '2026-12-20'], $this->patron);
        $this->assertSame(-500_00, $this->balance());
        $this->sales->settleCheque($p, false, $this->patron);
        $this->assertSame(0, $this->balance());
    }

    public function test_ayni_client_uuid_iki_siparis_olusturmaz(): void
    {
        $uuid = '7f1c2a8e-1111-4c1a-9a8e-000000000001';
        $a = $this->sales->createOrder($this->musteri, [['product_id' => $this->cimento['id'], 'qty' => 1]], $this->emre, $this->merkez, null, $uuid, 'mobile');
        $b = $this->sales->createOrder($this->musteri, [['product_id' => $this->cimento['id'], 'qty' => 1]], $this->emre, $this->merkez, null, $uuid, 'mobile');
        $this->assertSame($a['id'], $b['id']);
        $this->assertSame(1, $this->rows('orders'));
    }

    public function test_bloke_cariye_siparis_girilemez(): void
    {
        $blocked = Db::update('accounts', (int) $this->musteri['id'], ['sales_blocked' => 1, 'note' => 'Konkordato']);
        $this->expectException(SalesException::class);
        $this->sales->createOrder($blocked, [['product_id' => $this->cimento['id'], 'qty' => 1]], $this->patron, $this->merkez);
    }

    public function test_stoktan_fazla_sevk_edilemez(): void
    {
        $order = $this->sales->createOrder($this->musteri, [['product_id' => $this->demir['id'], 'unit' => 'TON', 'qty' => 2]], $this->patron, $this->merkez);
        Db::insert('stock_movements', ['product_id' => $this->demir['id'], 'warehouse_id' => $this->merkez, 'qty' => -9_000_000,
            'type' => 'count_adjustment', 'moved_at' => Db::now()], false);
        $this->expectException(SalesException::class);
        $this->sales->dispatch($order, [$this->lines($order)[0]['id'] => 2], $this->patron);
    }

    public function test_hata_olursa_hicbir_sey_yazilmaz(): void
    {
        // 2. satır stok yetmez: 1. satırın irsaliyesi ve stok düşüşü de geri alınmalı (tek transaction)
        $order = $this->sales->createOrder($this->musteri, [['product_id' => $this->cimento['id'], 'qty' => 10],
            ['product_id' => $this->demir['id'], 'unit' => 'TON', 'qty' => 11]], $this->patron, $this->merkez);
        $l = $this->lines($order);
        try {
            $this->sales->dispatch($order, [$l[0]['id'] => 10, $l[1]['id'] => 11], $this->patron);
            $this->fail('Stok yetersizliği bekleniyordu');
        } catch (SalesException) {
        }
        $this->assertSame(500_000, Product::stock((int) $this->cimento['id']));
        $this->assertSame(0, $this->rows('dispatches'));
        $this->assertSame(0, (int) $this->lines($order)[0]['shipped_base_qty']);
    }

    public function test_satisci_baskasinin_carisine_siparis_giremez(): void
    {
        $this->expectException(SalesException::class);
        $this->sales->createOrder($this->musteri, [['product_id' => $this->cimento['id'], 'qty' => 1]], $this->user('mehmet@demirtas.test'), $this->merkez);
    }

    public function test_satisci_liste_fiyatini_degistiremez(): void
    {
        $o = $this->sales->createOrder($this->musteri, [['product_id' => $this->cimento['id'], 'qty' => 1, 'unit_price' => '0.01']], $this->emre, $this->merkez);
        $this->assertSame(300_00, (int) $this->lines($o)[0]['unit_price']);
    }

    public function test_islem_kaydi_tutulur(): void
    {
        Auth::setUser($this->patron);
        Db::update('accounts', (int) $this->musteri['id'], ['risk_limit' => 5_000_00]);
        $log = Db::one("SELECT * FROM audit_logs WHERE auditable_type = 'accounts' AND event = 'updated' ORDER BY id DESC LIMIT 1");
        $this->assertSame((int) $this->patron['id'], (int) $log['user_id']);
        $this->assertSame(['risk_limit' => 5_000_00], json_decode($log['new_values'], true));
        $this->assertSame(['risk_limit' => 100_000_00], json_decode($log['old_values'], true));
    }
}
