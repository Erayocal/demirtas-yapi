<?php

namespace Tests\Feature;

use App\Core\Db;
use App\Models\Account;
use App\Models\Product;
use App\Services\DashboardService;
use App\Services\PurchaseService;
use App\Services\SalesException;
use App\Services\SalesService;
use Tests\TestCase;

/**
 * TL alış faturası, tedarikçiye ödeme ve iade belgeleri (müşterinin iade faturası / bizim gider pusulamız).
 */
class PurchaseAndReturnDocsTest extends TestCase
{
    private PurchaseService $p;
    private array $patron;
    private array $muhasebe;
    private array $tedarikci;
    private array $cimento;
    private array $demir;
    private int $merkez;

    protected function setUp(): void
    {
        parent::setUp();
        $this->p = new PurchaseService();
        $this->patron = $this->user('patron');
        $this->muhasebe = $this->user('muhasebe');
        $this->merkez = $this->warehouses['MERKEZ'];
        $this->tedarikci = $this->customer(['code' => '320.01.980', 'type' => 'supplier', 'name' => 'Çimento Fabrikası A.Ş.', 'payment_term_days' => 45]);
        $this->cimento = $this->product(['code' => 'CMN-A', 'name' => 'Çimento', 'unit' => 'TORBA', 'cost_price' => 240_00, 'sale_price' => 300_00], ['KG' => [1, 50]]);
        $this->demir = $this->product(['code' => 'DMR-A', 'name' => 'Demir', 'unit' => 'KG', 'vat_rate' => 20, 'cost_price' => 25_00, 'sale_price' => 30_00], ['TON' => [1000, 1]]);
    }

    private function invoice(array $lines, string $no = 'FAB-001', ?int $wh = -1, ?array $general = null): array
    {
        return $this->p->createInvoice($this->tedarikci, $lines, $no, Db::today(), $wh === -1 ? $this->merkez : $wh, $this->muhasebe, $general);
    }

    private function rejects(callable $fn, string $contains): void
    {
        try { $fn(); $this->fail("Reddedilmesi bekleniyordu: $contains"); }
        catch (SalesException $e) { $this->assertStringContainsString($contains, $e->getMessage()); }
    }

    // ---- Alış faturası ----

    public function test_alis_faturasi_stok_maliyet_ve_tedarikci_alacagi(): void
    {
        // 200 torba × 250 TL %4 iskonto + 2 ton demir × 24.000 TL; KDV %20
        $inv = $this->invoice([
            ['product_id' => $this->cimento['id'], 'unit' => 'TORBA', 'qty' => '200', 'unit_price' => '250', 'discount_pct' => '4'],
            ['product_id' => $this->demir['id'], 'unit' => 'TON', 'qty' => '2', 'unit_price' => '24000'],
        ]);
        // 48.000 + 48.000 = 96.000 matrah, 19.200 KDV, 115.200 toplam
        $this->assertSame(96_000_00, (int) $inv['tax_base_total']);
        $this->assertSame(115_200_00, (int) $inv['grand_total']);
        $this->assertStringStartsWith('ALS-', $inv['number']);
        $this->assertSame('FAB-001', $inv['supplier_document_no']);
        $this->assertSame(date('Y-m-d', strtotime(Db::today() . ' +45 days')), $inv['due_date']);
        // Tedarikçi alacaklı (bakiye eksi = biz borçluyuz)
        $this->assertSame(-115_200_00, Account::balance((int) $this->tedarikci['id']));
        // Stok temel birimde: 200 torba, 2.000 kg
        $this->assertSame(200_000, Product::stock((int) $this->cimento['id'], $this->merkez));
        $this->assertSame(2_000_000, Product::stock((int) $this->demir['id'], $this->merkez));
        // Maliyet = iskontolu KDV hariç fiyat, temel birim başına: 240 TL/torba, 24 TL/kg
        $this->assertSame(240_00, (int) Product::find((int) $this->cimento['id'])['cost_price']);
        $this->assertSame(24_00, (int) Product::find((int) $this->demir['id'])['cost_price']);
        // Satış raporlarına girmez
        $this->assertSame(0, (new DashboardService())->daily(Db::today())['sales']);
    }

    public function test_mal_kabulde_alinmissa_stok_ikinci_kez_artmaz(): void
    {
        $this->invoice([['product_id' => $this->cimento['id'], 'unit' => 'TORBA', 'qty' => '10', 'unit_price' => '250']], 'FAB-002', null);
        $this->assertSame(0, Product::stock((int) $this->cimento['id']));
        $this->assertSame(-3_000_00, Account::balance((int) $this->tedarikci['id']));
    }

    public function test_alis_faturasi_dogrulamalari(): void
    {
        $line = fn (array $o = []) => [$o + ['product_id' => $this->cimento['id'], 'unit' => 'TORBA', 'qty' => '10', 'unit_price' => '250']];
        $this->invoice($line(), 'FAB-003');
        $this->rejects(fn () => $this->invoice($line(), 'FAB-003'), 'zaten işlenmiş');
        $this->rejects(fn () => $this->invoice($line(['unit_price' => '0']), 'X1'), 'sıfır olamaz');
        $this->rejects(fn () => $this->invoice($line(['discount_pct' => '100']), 'X2'), '%99,99');
        $this->rejects(fn () => $this->invoice($line(['qty' => '1.5']), 'X3'), 'bölünemez');
        $this->rejects(fn () => $this->invoice($line(['unit' => 'LITRE']), 'X4'), 'birimi değil');
        $this->rejects(fn () => $this->invoice($line(['qty' => '-1']), 'X5'), 'miktar geçersiz');
        $this->rejects(fn () => $this->invoice($line(), 'X6', null, ['type' => 'amount', 'value' => '9999']), 'büyük olamaz');
        $this->rejects(fn () => $this->p->createInvoice($this->tedarikci, $line(), 'X7', date('Y-m-d', strtotime(Db::today() . ' +1 day')), null, $this->muhasebe), 'bugünden sonra');
        $this->rejects(fn () => $this->p->createInvoice($this->customer(['code' => '120.01.980']), $line(), 'X8', Db::today(), null, $this->muhasebe), 'tedarikçi');
        $eur = $this->customer(['code' => '320.01.981', 'type' => 'supplier', 'currency' => 'EUR']);
        $this->rejects(fn () => $this->p->createInvoice($eur, $line(), 'X9', Db::today(), null, $this->muhasebe), 'döviz ekranından');
        $this->assertSame(1, $this->rows('invoices', "direction = 'purchase'"));
    }

    public function test_alis_faturasi_web_formu_ve_yetki(): void
    {
        $form = ['account_id' => $this->tedarikci['id'], 'document_no' => 'WEB-1', 'date' => Db::today(), 'warehouse_id' => $this->merkez,
            'general_discount_type' => 'pct', 'general_discount_value' => '',
            'lines' => [['product' => 'CMN-A · Çimento', 'unit' => '', 'qty' => '5', 'unit_price' => '250,00', 'discount_pct' => ''],
                ['product' => '', 'unit' => '', 'qty' => '', 'unit_price' => '']]];
        foreach (['depo', 'emre@demirtas.test'] as $who) $this->http('POST', '/alis-faturalari', $form, $this->user($who))->assertForbidden();
        $this->http('GET', '/alis-faturalari/yeni', [], $this->muhasebe)->assertOk()->assertSee('CMN-A · Çimento');
        $res = $this->http('POST', '/alis-faturalari', $form, $this->muhasebe)->assertRedirect();
        $inv = Db::one("SELECT * FROM invoices WHERE direction = 'purchase'");
        $this->assertNotNull($inv, json_encode([\App\Core\Session::flashed('error'), \App\Core\Session::flashed('_errors')], JSON_UNESCAPED_UNICODE));
        $this->assertSame(1_500_00, (int) $inv['grand_total']);
        $this->http('GET', "/faturalar/{$inv['id']}", [], $this->muhasebe)->assertOk()->assertSee('Alış faturası')->assertSee('WEB-1')->assertDontSee('e-Fatura XML');
        $this->http('GET', "/faturalar/{$inv['id']}/ubl.xml", [], $this->muhasebe)->assertNotFound();
        $this->http('GET', "/faturalar/{$inv['id']}/iade", [], $this->muhasebe)->assertNotFound();
        $this->http('GET', '/alis-faturalari', [], $this->muhasebe)->assertOk()->assertSee('WEB-1');
        // Bilinmeyen ürün kodu anlaşılır hata
        $form['lines'][0]['product'] = 'YOK-999';
        $form['document_no'] = 'WEB-2';
        $this->http('POST', '/alis-faturalari', $form, $this->muhasebe)->assertSessionHasErrors('lines');
    }

    // ---- Tedarikçiye ödeme ----

    public function test_tedarikci_odemesi_borcu_kapatir_fazlasi_avans(): void
    {
        $this->invoice([['product_id' => $this->cimento['id'], 'unit' => 'TORBA', 'qty' => '10', 'unit_price' => '250']]);   // 3.000 TL borç
        $this->http('POST', "/cariler/{$this->tedarikci['id']}/odeme", ['amount' => '2.000,00', 'date' => Db::today(), 'method' => 'transfer'], $this->muhasebe)
            ->assertSessionHas('error');                                       // "2.000,00" biçimi geçersiz: binlik ayıracı yok
        $this->http('POST', "/cariler/{$this->tedarikci['id']}/odeme", ['amount' => '2000', 'date' => Db::today(), 'method' => 'transfer'], $this->muhasebe)->assertRedirect();
        $this->assertSame(-1_000_00, Account::balance((int) $this->tedarikci['id']));
        $this->http('POST', "/cariler/{$this->tedarikci['id']}/odeme", ['amount' => '1500', 'date' => Db::today(), 'method' => 'cash'], $this->muhasebe)->assertRedirect();
        $this->assertStringContainsString('500,00 TL avans', \App\Core\Session::flashed('ok'));
        $this->assertSame(2, $this->rows('payments', "direction = 'out' AND currency = 'TRY'"));
        // Tedarikçi ödemesi tahsilat/çek raporlarına girmez
        $this->assertSame(0, (new DashboardService())->daily(Db::today())['collections']);
    }

    public function test_tedarikci_odemesi_dogrulamalari(): void
    {
        $this->rejects(fn () => $this->p->pay($this->tedarikci, '0', Db::today(), 'cash', $this->muhasebe), 'pozitif');
        $this->rejects(fn () => $this->p->pay($this->tedarikci, 'abc', Db::today(), 'cash', $this->muhasebe), 'geçersiz');
        $this->rejects(fn () => $this->p->pay($this->tedarikci, '10', Db::today(), 'bitcoin', $this->muhasebe), 'ödeme şekli');
        $this->rejects(fn () => $this->p->pay($this->tedarikci, '10', '2099-01-01', 'cash', $this->muhasebe), 'bugünden sonra');
        $this->rejects(fn () => $this->p->pay($this->customer(['code' => '120.01.982']), '10', Db::today(), 'cash', $this->muhasebe), 'tedarikçi');
        $this->http('POST', "/cariler/{$this->tedarikci['id']}/odeme", ['amount' => '10', 'date' => Db::today(), 'method' => 'cash'], $this->user('depo'))->assertForbidden();
        $this->assertSame(0, $this->rows('payments'));
    }

    public function test_alis_ve_satis_birlikte_kar_dogru(): void
    {
        // 240'tan alınan çimento 300'den satılır: kâr 60 TL/torba, maliyet alış faturasından
        $this->invoice([['product_id' => $this->cimento['id'], 'unit' => 'TORBA', 'qty' => '10', 'unit_price' => '240']]);
        $c = $this->customer(['code' => '120.01.983', 'risk_limit' => 1_000_000_00]);
        $s = new SalesService();
        $o = $s->createOrder($c, [['product_id' => $this->cimento['id'], 'qty' => 10]], $this->patron, $this->merkez);
        $s->shipAllAndInvoice($o, $this->patron);
        $prof = (new DashboardService())->profitability(Db::today(), Db::today());
        $this->assertSame(600_00, $prof['total_profit']);
        $this->assertSame(0, Product::stock((int) $this->cimento['id']));
    }

    // ---- İade belgeleri ----

    private function soldInvoice(string $taxType = 'VKN'): array
    {
        $c = $this->customer(['code' => '120.01.984', 'risk_limit' => 1_000_000_00, 'tax_id_type' => $taxType, 'tax_id' => $taxType === 'VKN' ? '1234567808' : '10000000146']);
        $this->invoice([['product_id' => $this->cimento['id'], 'unit' => 'TORBA', 'qty' => '20', 'unit_price' => '240']], 'STOK-' . $taxType);
        $s = new SalesService();
        $o = $s->createOrder($c, [['product_id' => $this->cimento['id'], 'qty' => 5]], $this->patron, $this->merkez);
        return $s->shipAllAndInvoice($o, $this->patron);
    }

    public function test_mukellef_musterinin_iade_faturasi_numarasi_kaydedilir_tekrar_kullanilamaz(): void
    {
        $inv = $this->soldInvoice();
        $line = Db::one('SELECT id FROM invoice_lines WHERE invoice_id = ?', [(int) $inv['id']]);
        $s = new SalesService();
        $this->rejects(fn () => $s->returnInvoice($inv, [$line['id'] => 1], $this->merkez, $this->muhasebe, 'Hasarlı', 'invoice', ''), 'numarasını yazın');
        $ret = $s->returnInvoice($inv, [$line['id'] => 1], $this->merkez, $this->muhasebe, 'Hasarlı', 'invoice', 'MUS2026000000007');
        $this->assertSame('invoice', $ret['return_document_type']);
        $this->assertSame('MUS2026000000007', $ret['return_document_no']);
        $this->rejects(fn () => $s->returnInvoice($inv, [$line['id'] => 1], $this->merkez, $this->muhasebe, 'Hasarlı', 'invoice', 'MUS2026000000007'), 'zaten işlenmiş');
        $this->http('GET', "/faturalar/{$ret['id']}", [], $this->muhasebe)->assertOk()->assertSee('müşterinin iade faturası')->assertSee('MUS2026000000007');
        $this->http('GET', "/faturalar/{$ret['id']}/gider-pusulasi.pdf", [], $this->muhasebe)->assertNotFound();
        $this->assertSame(1, $this->rows('account_transactions', "type = 'sales_return' AND description LIKE '%müşterinin iade faturası MUS2026000000007%'"));
    }

    public function test_mukellef_olmayana_gider_pusulasi_uretilir_pdf_iner(): void
    {
        $inv = $this->soldInvoice('TCKN');
        $line = Db::one('SELECT id FROM invoice_lines WHERE invoice_id = ?', [(int) $inv['id']]);
        $this->http('GET', "/faturalar/{$inv['id']}/iade", [], $this->muhasebe)->assertOk()->assertSee('Gider pusulası');
        $this->http('POST', "/faturalar/{$inv['id']}/iade", ['qty' => [$line['id'] => 2], 'warehouse_id' => $this->merkez, 'reason' => 'Fazla alınmış',
            'document_type' => 'expense_slip', 'document_no' => ''], $this->muhasebe)->assertRedirect();
        $ret = Db::one("SELECT * FROM invoices WHERE direction = 'return'");
        $this->assertStringStartsWith('GPS-', $ret['return_document_no']);
        $res = $this->http('GET', "/faturalar/{$ret['id']}/gider-pusulasi.pdf", [], $this->muhasebe)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $res->body());
        $this->http('GET', "/faturalar/{$ret['id']}", [], $this->muhasebe)->assertSee('gider pusulası')->assertSee($ret['return_document_no']);
        // Geçersiz belge türü
        $this->http('POST', "/faturalar/{$inv['id']}/iade", ['qty' => [$line['id'] => 1], 'warehouse_id' => $this->merkez, 'reason' => 'abc',
            'document_type' => 'baska'], $this->muhasebe)->assertSessionHasErrors('document_type');
    }

    // ---- Kendi çekimiz ----

    public function test_kendi_cekimizle_odeme_odendi_ve_karsiliksiz(): void
    {
        $this->invoice([['product_id' => $this->cimento['id'], 'unit' => 'TORBA', 'qty' => '10', 'unit_price' => '250']]);   // 3.000 TL borç
        $due = date('Y-m-d', strtotime(Db::today() . ' +45 days'));
        $this->rejects(fn () => $this->p->pay($this->tedarikci, '1000', Db::today(), 'cheque', $this->muhasebe, null, ['due_date' => $due]), 'Çek no');
        $this->rejects(fn () => $this->p->pay($this->tedarikci, '1000', Db::today(), 'cheque', $this->muhasebe, null,
            ['due_date' => date('Y-m-d', strtotime(Db::today() . ' -1 day')), 'number' => 'K1']), 'önce olamaz');
        $c1 = $this->p->pay($this->tedarikci, '1000', Db::today(), 'cheque', $this->muhasebe, null, ['due_date' => $due, 'number' => 'K1', 'bank' => 'Vakıf']);
        $this->rejects(fn () => $this->p->pay($this->tedarikci, '500', Db::today(), 'cheque', $this->muhasebe, null, ['due_date' => $due, 'number' => 'K1']), 'zaten kayıtlı');
        $c2 = $this->p->pay($this->tedarikci, '2000', Db::today(), 'cheque', $this->muhasebe, null, ['due_date' => $due, 'number' => 'K2']);
        $this->assertSame(0, Account::balance((int) $this->tedarikci['id']));
        $this->assertSame('given', $c1['cheque_status']);
        // Ekran: müşteri portföyünde görünmez, "verdiğimiz çekler"de görünür; 30 gün uyarısı
        $this->http('GET', '/cekler', [], $this->muhasebe)->assertOk()->assertDontSee('K1');
        $this->http('GET', '/cekler?yon=verilen', [], $this->muhasebe)->assertOk()->assertSee('K1')->assertDontSee('30 gün içinde');
        $this->http('POST', "/cekler/{$c1['id']}", ['sonuc' => 'odendi'], $this->muhasebe)->assertRedirect();
        $this->assertSame('paid', Db::find('payments', (int) $c1['id'])['cheque_status']);
        $this->http('POST', "/cekler/{$c2['id']}", ['sonuc' => 'karsiliksiz'], $this->muhasebe)->assertRedirect();
        $this->assertSame(-2_000_00, Account::balance((int) $this->tedarikci['id']));     // borç geri yazıldı
        $this->http('POST', "/cekler/{$c2['id']}", ['sonuc' => 'odendi'], $this->muhasebe)->assertSessionHas('error');
        // Müşteri tahsilatı/çek raporları etkilenmez
        $this->assertSame(0, (new DashboardService())->daily(Db::today())['collections']);
    }

    // ---- Tedarikçiye iade ----

    public function test_tedarikciye_iade_stok_cari_ve_kurus(): void
    {
        $inv = $this->invoice([
            ['product_id' => $this->cimento['id'], 'unit' => 'TORBA', 'qty' => '7', 'unit_price' => '251,37', 'discount_pct' => '3.5'],
            ['product_id' => $this->demir['id'], 'unit' => 'KG', 'qty' => '333', 'unit_price' => '24,11'],
        ], 'DMR2026000000123', -1, ['type' => 'amount', 'value' => '17.03']);
        $lines = Db::all('SELECT id FROM invoice_lines WHERE invoice_id = ? ORDER BY id', [(int) $inv['id']]);
        $r1 = $this->p->returnToSupplier($inv, [$lines[0]['id'] => 2, $lines[1]['id'] => '100.5'], $this->merkez, $this->muhasebe, 'Kusurlu');
        $r2 = $this->p->returnToSupplier($inv, [$lines[0]['id'] => 5, $lines[1]['id'] => '232.5'], $this->merkez, $this->muhasebe, 'Kusurlu');
        foreach (['grand_total', 'tax_base_total', 'vat_total', 'gross_total', 'line_discount_total', 'general_discount_total'] as $col) {
            $this->assertSame((int) $inv[$col], (int) $r1[$col] + (int) $r2[$col], "$col iadelerin toplamı faturaya eşit olmalı");
        }
        $this->assertSame(0, Account::balance((int) $this->tedarikci['id']));
        $this->assertSame(0, Product::stock((int) $this->cimento['id']));
        $this->assertSame(0, Product::stock((int) $this->demir['id']));
        $this->assertMatchesRegularExpression('/^DMR2026\d{9}$/', $r1['number']);   // bizim e-Fatura serimiz
        $this->rejects(fn () => $this->p->returnToSupplier($inv, [$lines[0]['id'] => 1], $this->merkez, $this->muhasebe, 'Tekrar'), 'kalanı');
    }

    public function test_tedarikciye_iade_stok_yoksa_reddedilir(): void
    {
        $inv = $this->invoice([['product_id' => $this->cimento['id'], 'unit' => 'TORBA', 'qty' => '10', 'unit_price' => '250']]);
        $c = $this->customer(['code' => '120.01.985', 'risk_limit' => 1_000_000_00]);
        $s = new SalesService();
        $s->shipAllAndInvoice($s->createOrder($c, [['product_id' => $this->cimento['id'], 'qty' => 8]], $this->patron, $this->merkez), $this->patron);
        $line = Db::one('SELECT id FROM invoice_lines WHERE invoice_id = ?', [(int) $inv['id']]);
        $this->rejects(fn () => $this->p->returnToSupplier($inv, [$line['id'] => 5], $this->merkez, $this->muhasebe, 'Kusurlu'), 'yeterli stok yok');
        $this->p->returnToSupplier($inv, [$line['id'] => 2], $this->merkez, $this->muhasebe, 'Kusurlu');
        $this->assertSame(0, Product::stock((int) $this->cimento['id']));
    }

    public function test_iade_e_faturasi_gib_semasina_uygun_ve_atifli(): void
    {
        Db::run("UPDATE accounts SET tax_id = '1234567808', tax_id_type = 'VKN', tax_office = 'Sivas', city = 'Sivas', district = 'Merkez' WHERE id = ?", [(int) $this->tedarikci['id']]);
        $inv = $this->invoice([['product_id' => $this->cimento['id'], 'unit' => 'TORBA', 'qty' => '10', 'unit_price' => '250']], 'ABC2026000000077');
        $line = Db::one('SELECT id FROM invoice_lines WHERE invoice_id = ?', [(int) $inv['id']]);
        $this->http('GET', "/faturalar/{$inv['id']}/tedarikci-iade", [], $this->muhasebe)->assertOk();
        $this->http('POST', "/faturalar/{$inv['id']}/tedarikci-iade", ['qty' => [$line['id'] => 3], 'warehouse_id' => $this->merkez, 'reason' => 'Islak torbalar'], $this->muhasebe)->assertRedirect();
        $ret = Db::one("SELECT * FROM invoices WHERE direction = 'p_return'");
        $res = $this->http('GET', "/faturalar/{$ret['id']}/ubl.xml", [], $this->muhasebe)->assertOk();
        $d = new \DOMDocument();
        $d->loadXML($res->body());
        libxml_use_internal_errors(true);
        $ok = $d->schemaValidate(__DIR__ . '/../fixtures/ubltr-xsd/maindoc/UBL-Invoice-2.1.xsd');
        $errors = array_map(fn ($e) => trim($e->message), libxml_get_errors());
        libxml_clear_errors();
        $this->assertTrue($ok, implode("\n", $errors));
        $x = new \DOMXPath($d);
        $x->registerNamespace('cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
        $x->registerNamespace('cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
        $this->assertSame('IADE', $x->evaluate('string(//cbc:InvoiceTypeCode)'));
        $this->assertSame('TEMELFATURA', $x->evaluate('string(//cbc:ProfileID)'));
        $this->assertSame('ABC2026000000077', $x->evaluate('string(//cac:BillingReference/cac:InvoiceDocumentReference/cbc:ID)'));
        $this->assertSame('IADE', $x->evaluate('string(//cac:BillingReference/cac:InvoiceDocumentReference/cbc:DocumentTypeCode)'));
        $this->assertSame('1234567808', $x->evaluate('string(//cac:AccountingCustomerParty//cac:PartyIdentification/cbc:ID)'));
        $this->assertSame('900.00', $x->evaluate('string(//cac:LegalMonetaryTotal/cbc:PayableAmount)'));
        // Tedarikçinin faturası e-Fatura değilse (16 hane yok) XML üretilmez, anlaşılır mesaj
        $paper = $this->invoice([['product_id' => $this->cimento['id'], 'unit' => 'TORBA', 'qty' => '1', 'unit_price' => '250']], 'KAGIT-55');
        $pl = Db::one('SELECT id FROM invoice_lines WHERE invoice_id = ?', [(int) $paper['id']]);
        $pr = $this->p->returnToSupplier($paper, [$pl['id'] => 1], $this->merkez, $this->muhasebe, 'Kusurlu');
        $this->http('GET', "/faturalar/{$pr['id']}/ubl.xml", [], $this->muhasebe)->assertRedirect()->assertSessionHas('error');
        $this->http('POST', "/faturalar/{$inv['id']}/tedarikci-iade", ['qty' => [$line['id'] => 1], 'warehouse_id' => $this->merkez, 'reason' => 'x y z'], $this->user('depo'))->assertForbidden();
    }
}
