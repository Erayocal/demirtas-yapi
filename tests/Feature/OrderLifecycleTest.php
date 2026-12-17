<?php

namespace Tests\Feature;

use App\Core\Db;
use App\Models\Account;
use App\Models\Order;
use App\Models\Product;
use App\Services\DashboardService;
use App\Services\RiskService;
use App\Services\SalesException;
use App\Services\SalesService;
use Tests\TestCase;

/**
 * Siparişin yaşam döngüsü: iptal, risk (sevk edilmiş ama faturalanmamış mal, karışık birimli sipariş),
 * satış iadesi (stok + cari + kârlılık), eşzamanlılık kilitleri ve sevk kuralları.
 */
class OrderLifecycleTest extends TestCase
{
    private SalesService $sales;
    private RiskService $risk;
    private array $patron;
    private array $muhasebe;
    private array $musteri;
    private array $cimento;
    private array $demir;
    private int $merkez;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sales = new SalesService();
        $this->risk = new RiskService();
        $this->patron = $this->user('patron');
        $this->muhasebe = $this->user('muhasebe');
        $this->merkez = $this->warehouses['MERKEZ'];
        $this->musteri = $this->customer(['code' => '120.01.960', 'salesperson_id' => (int) $this->user('emre@demirtas.test')['id'], 'risk_limit' => 10_000_000_00]);
        $this->cimento = $this->product(['code' => 'CMN-L', 'name' => 'Çimento', 'unit' => 'TORBA', 'cost_price' => 240_00, 'sale_price' => 300_00],
            ['KG' => [1, 50]], ['MERKEZ' => 500_000]);
        $this->demir = $this->product(['code' => 'DMR-L', 'name' => 'Demir', 'unit' => 'KG', 'cost_price' => 25_00, 'sale_price' => 30_00],
            ['TON' => [1000, 1]], ['MERKEZ' => 20_000_000]);
    }

    private function order(array $lines, ?array $general = null): array
    {
        return $this->sales->createOrder($this->musteri, $lines, $this->patron, $this->merkez, $general);
    }

    private function lineIds(array $order): array { return array_column(Order::lines((int) $order['id']), 'id'); }
    private function balance(): int { return Account::balance((int) $this->musteri['id']); }

    // ---- Risk ----

    public function test_sevk_edilmis_ama_faturalanmamis_mal_riskte_kalir(): void
    {
        $o = $this->order([['product_id' => $this->cimento['id'], 'qty' => 10]]);          // 3.600 TL
        $this->assertSame(3_600_00, $this->risk->exposure($this->musteri));
        [$l] = $this->lineIds($o);
        $this->sales->dispatch($o, [$l => 10], $this->patron);                             // tamamı sevk, fatura yok
        $this->assertSame('shipped', Order::find((int) $o['id'])['status']);
        $this->assertSame(3_600_00, $this->risk->exposure($this->musteri), 'Mal müşteride ama fatura yok: risk sıfırlanmamalı');
        $this->sales->invoiceOrder(Order::find((int) $o['id']), $this->muhasebe);
        $this->assertSame(3_600_00, $this->risk->exposure($this->musteri));               // artık bakiye olarak
        $this->assertSame(3_600_00, $this->balance());
    }

    public function test_karisik_birimli_sipariste_kalan_risk_tutara_gore(): void
    {
        // 1 torba (360 TL) + 1.000 kg demir (36.000 TL). Eski hesap miktarları topluyordu: demir sevk edilince
        // kalan oran 1/1001 sanılıp risk 36 TL görünüyordu; doğrusu kalan torbanın değeri 360 TL.
        $o = $this->order([['product_id' => $this->cimento['id'], 'qty' => 1], ['product_id' => $this->demir['id'], 'qty' => 1000]]);
        $this->assertSame(36_360_00, (int) $o['total']);
        [$c, $d] = $this->lineIds($o);
        $this->sales->dispatch($o, [$d => 1000], $this->patron);
        $this->sales->invoiceOrder(Order::find((int) $o['id']), $this->muhasebe);
        $this->assertSame(36_000_00 + 360_00, $this->risk->exposure($this->musteri));
    }

    public function test_iptal_edilen_siparis_riskten_cikar(): void
    {
        $o = $this->order([['product_id' => $this->cimento['id'], 'qty' => 10]]);
        $this->assertSame(3_600_00, $this->risk->exposure($this->musteri));
        $this->sales->cancel($o, $this->muhasebe, 'Müşteri vazgeçti');
        $this->assertSame('cancelled', Order::find((int) $o['id'])['status']);
        $this->assertSame(0, $this->risk->exposure($this->musteri));
    }

    // ---- İptal ----

    public function test_kismi_sevkli_siparis_kapatilir_sevk_edilen_kalir(): void
    {
        $o = $this->order([['product_id' => $this->cimento['id'], 'qty' => 10]]);
        [$l] = $this->lineIds($o);
        $this->sales->dispatch($o, [$l => 4], $this->patron);
        $this->sales->cancel(Order::find((int) $o['id']), $this->muhasebe, 'Kalanı istemiyor');
        $o = Order::find((int) $o['id']);
        $this->assertSame('closed', $o['status']);
        $this->assertStringContainsString('[İptal: Kalanı istemiyor', $o['note']);
        // Sevk edilen 4 torba risk/fatura bekliyor; kalan 6 torba riskten düştü
        $this->assertSame(1_440_00, $this->risk->exposure($this->musteri));
        $this->expectException(SalesException::class);
        $this->sales->dispatch($o, [$l => 1], $this->patron);
    }

    public function test_kapatilan_siparisin_sevk_edilen_kismi_faturalanabilir(): void
    {
        $o = $this->order([['product_id' => $this->cimento['id'], 'qty' => 10]]);
        [$l] = $this->lineIds($o);
        $this->sales->dispatch($o, [$l => 4], $this->patron);
        $this->sales->cancel(Order::find((int) $o['id']), $this->muhasebe, 'Kalanı istemiyor');
        $inv = $this->sales->invoiceOrder(Order::find((int) $o['id']), $this->muhasebe);
        $this->assertSame(1_440_00, (int) $inv['grand_total']);
        $this->assertSame(1_440_00, $this->risk->exposure($this->musteri));
    }

    public function test_iptal_kurallari_ve_yetki(): void
    {
        $o = $this->order([['product_id' => $this->cimento['id'], 'qty' => 2]]);
        $this->http('POST', "/siparisler/{$o['id']}/iptal", ['gerekce' => 'x'], $this->user('emre@demirtas.test'))->assertForbidden();
        $this->http('POST', "/siparisler/{$o['id']}/iptal", ['gerekce' => 'x'], $this->user('depo'))->assertForbidden();
        $this->http('POST', "/siparisler/{$o['id']}/iptal", ['gerekce' => ''], $this->muhasebe)->assertRedirect()->assertSessionHas('error');
        $this->assertSame('approved', Order::find((int) $o['id'])['status']);
        $this->http('POST', "/siparisler/{$o['id']}/iptal", ['gerekce' => 'Yanlış cari'], $this->muhasebe)->assertRedirect();
        $this->assertSame('cancelled', Order::find((int) $o['id'])['status']);
        // İptal edilmiş tekrar iptal edilemez; tamamen sevk edilmiş iptal edilemez
        $this->http('POST', "/siparisler/{$o['id']}/iptal", ['gerekce' => 'Tekrar'], $this->muhasebe)->assertSessionHas('error');
        $o2 = $this->order([['product_id' => $this->cimento['id'], 'qty' => 2]]);
        $this->sales->shipAllAndInvoice($o2, $this->patron);
        $this->http('POST', "/siparisler/{$o2['id']}/iptal", ['gerekce' => 'Geç kaldı'], $this->muhasebe)->assertSessionHas('error');
        $this->assertSame(1, $this->rows('audit_logs', "event = 'cancelled'"));
    }

    public function test_bloke_cari_icin_bekleyen_siparis_onaylanamaz(): void
    {
        $dar = $this->customer(['code' => '120.01.961', 'risk_limit' => 0]);
        $o = $this->sales->createOrder($dar, [['product_id' => $this->cimento['id'], 'qty' => 1]], $this->patron, $this->merkez);
        $this->assertSame('pending_approval', $o['status']);
        Db::run('UPDATE accounts SET sales_blocked = 1 WHERE id = ?', [(int) $dar['id']]);
        $this->expectException(SalesException::class);
        $this->sales->approve($o, $this->patron);
    }

    // ---- Sevk ----

    public function test_sevkte_bolunemeyen_birim_ve_gecersiz_depo(): void
    {
        $o = $this->order([['product_id' => $this->cimento['id'], 'qty' => 10]]);
        [$l] = $this->lineIds($o);
        try { $this->sales->dispatch($o, [$l => '2.5'], $this->patron); $this->fail(); } catch (SalesException $e) { $this->assertStringContainsString('bölünemez', $e->getMessage()); }
        try { $this->sales->dispatch($o, [$l => 1], $this->patron, 99999); $this->fail(); } catch (SalesException $e) { $this->assertStringContainsString('Depo', $e->getMessage()); }
        $this->assertSame(500_000, Product::stock((int) $this->cimento['id']));
        $this->assertSame(0, $this->rows('dispatches'));
    }

    public function test_iki_siparis_ayni_stogu_birlikte_tuketemez(): void
    {
        // Stok 500 torba; iki ayrı sipariş 300'er torba. İkinci sevk, ilkinin düşürdüğü stokla kontrol edilir.
        $a = $this->order([['product_id' => $this->cimento['id'], 'qty' => 300]]);
        $b = $this->order([['product_id' => $this->cimento['id'], 'qty' => 300]]);
        $this->sales->dispatch($a, [$this->lineIds($a)[0] => 300], $this->patron);
        try { $this->sales->dispatch($b, [$this->lineIds($b)[0] => 300], $this->patron); $this->fail('Negatif stok oluştu'); }
        catch (SalesException $e) { $this->assertStringContainsString('yeterli stok yok', $e->getMessage()); }
        $this->assertSame(200_000, Product::stock((int) $this->cimento['id']));
    }

    // ---- Satış iadesi ----

    public function test_tam_iade_faturayi_kurusu_kurusuna_sifirlar_ve_stogu_geri_alir(): void
    {
        // İskontolu, iki KDV oranlı, tutar genel iskontolu fatura
        $kitap = $this->product(['code' => 'KTP-1', 'name' => 'Katalog', 'unit' => 'ADET', 'vat_rate' => 10, 'cost_price' => 10_00, 'sale_price' => 33_33], [], ['MERKEZ' => 100_000]);
        $o = $this->order([['product_id' => $this->cimento['id'], 'qty' => 7, 'discount_pct' => '3.5'],
            ['product_id' => $kitap['id'], 'qty' => 3]], ['type' => 'amount', 'value' => '100.01']);
        $inv = $this->sales->shipAllAndInvoice($o, $this->patron);
        $balanceAfterInvoice = $this->balance();
        $lines = Db::all('SELECT * FROM invoice_lines WHERE invoice_id = ? ORDER BY id', [(int) $inv['id']]);
        // Üç parça halinde iade: 2 + 2 + kalan 3 torba, kitap tek seferde
        $r1 = $this->sales->returnInvoice($inv, [$lines[0]['id'] => 2], $this->merkez, $this->muhasebe, 'Hasarlı');
        $r2 = $this->sales->returnInvoice($inv, [$lines[0]['id'] => 2, $lines[1]['id'] => 3], $this->merkez, $this->muhasebe, 'Hasarlı');
        $r3 = $this->sales->returnInvoice($inv, [$lines[0]['id'] => 3], $this->merkez, $this->muhasebe, 'Hasarlı');
        $sum = fn (string $col) => (int) $r1[$col] + (int) $r2[$col] + (int) $r3[$col];
        foreach (['grand_total', 'tax_base_total', 'vat_total', 'gross_total', 'line_discount_total', 'general_discount_total'] as $col) {
            $this->assertSame((int) $inv[$col], $sum($col), "$col iadelerin toplamı faturaya eşit olmalı");
        }
        $this->assertSame($balanceAfterInvoice - (int) $inv['grand_total'], $this->balance());
        $this->assertSame(0, $this->balance());
        $this->assertSame(500_000, Product::stock((int) $this->cimento['id']));
        $this->assertSame(100_000, Product::stock((int) $kitap['id']));
        $this->assertSame(4, $this->rows('stock_movements', "type = 'return'"));   // 2. iade iki satırlı
    }

    public function test_iade_miktari_kalani_asamaz_ve_iade_iade_edilemez(): void
    {
        $o = $this->order([['product_id' => $this->cimento['id'], 'qty' => 5]]);
        $inv = $this->sales->shipAllAndInvoice($o, $this->patron);
        $line = Db::one('SELECT id FROM invoice_lines WHERE invoice_id = ?', [(int) $inv['id']]);
        $this->sales->returnInvoice($inv, [$line['id'] => 3], $this->merkez, $this->muhasebe, 'Fazla geldi');
        try { $this->sales->returnInvoice($inv, [$line['id'] => 3], $this->merkez, $this->muhasebe, 'Tekrar'); $this->fail(); }
        catch (SalesException $e) { $this->assertStringContainsString('kalan miktarı (2', $e->getMessage()); }
        try { $this->sales->returnInvoice($inv, [$line['id'] => '0.5'], $this->merkez, $this->muhasebe, 'Yarım'); $this->fail(); }
        catch (SalesException $e) { $this->assertStringContainsString('bölünemez', $e->getMessage()); }
        try { $this->sales->returnInvoice($inv, [$line['id'] => 1], $this->merkez, $this->muhasebe, ''); $this->fail(); }
        catch (SalesException $e) { $this->assertStringContainsString('gerekçe', $e->getMessage()); }
        $ret = Db::one("SELECT * FROM invoices WHERE direction = 'return'");
        $this->expectException(SalesException::class);
        $this->sales->returnInvoice($ret, [], $this->merkez, $this->muhasebe, 'İadenin iadesi');
    }

    public function test_iade_web_akisi_yetki_ve_ubl(): void
    {
        $o = $this->order([['product_id' => $this->cimento['id'], 'qty' => 5]]);
        $inv = $this->sales->shipAllAndInvoice($o, $this->patron);
        $line = Db::one('SELECT id FROM invoice_lines WHERE invoice_id = ?', [(int) $inv['id']]);
        $this->http('GET', "/faturalar/{$inv['id']}/iade", [], $this->muhasebe)->assertOk()->assertSee('İade miktarı');
        foreach (['depo', 'emre@demirtas.test'] as $who) {
            $this->http('POST', "/faturalar/{$inv['id']}/iade", ['qty' => [$line['id'] => 1], 'warehouse_id' => $this->merkez, 'reason' => 'x y z', 'document_type' => 'expense_slip'], $this->user($who))->assertForbidden();
        }
        $this->http('POST', "/faturalar/{$inv['id']}/iade", ['qty' => [$line['id'] => 1], 'warehouse_id' => $this->merkez, 'reason' => 'Kırık torba', 'document_type' => 'expense_slip'], $this->muhasebe)->assertRedirect();
        $ret = Db::one("SELECT * FROM invoices WHERE direction = 'return'");
        $this->assertStringStartsWith('IAD-', $ret['number']);
        $this->assertSame(360_00, (int) $ret['grand_total']);
        $this->http('GET', "/faturalar/{$ret['id']}", [], $this->muhasebe)->assertOk()->assertSee('faturasının iadesidir')->assertSee('Kırık torba');
        $this->http('GET', "/faturalar/{$ret['id']}/ubl.xml", [], $this->muhasebe)->assertNotFound();
        $this->http('GET', "/faturalar/{$inv['id']}", [], $this->muhasebe)->assertSee($ret['number']);
    }

    public function test_iade_net_satis_ve_karliliktan_duser(): void
    {
        $o = $this->order([['product_id' => $this->cimento['id'], 'qty' => 10]]);
        $inv = $this->sales->shipAllAndInvoice($o, $this->patron);
        $line = Db::one('SELECT id FROM invoice_lines WHERE invoice_id = ?', [(int) $inv['id']]);
        $this->sales->returnInvoice($inv, [$line['id'] => 4], $this->merkez, $this->muhasebe, 'İade');
        $today = Db::today();
        $d = new DashboardService();
        $this->assertSame(3_600_00 - 1_440_00, $d->daily($today)['sales']);
        $p = $d->profitability($today, $today);
        // Net 6 torba: ciro 1.800, maliyet 1.440, kâr 360
        $this->assertSame(1_800_00, $p['total_revenue']);
        $this->assertSame(360_00, $p['total_profit']);
    }
}
