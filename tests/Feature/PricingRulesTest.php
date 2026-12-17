<?php

namespace Tests\Feature;

use App\Core\Db;
use App\Services\SalesException;
use App\Services\SalesService;
use Tests\TestCase;

/**
 * Fiyat ve iskonto kuralları: %100 iskonto ile bedelsiz satış (değerlendirmede bildirilen hata) ve yakın varyantları.
 *  - satır iskontosu ve yüzde genel iskonto %100 olamaz; tutar genel iskonto satır toplamına eşit/büyük olamaz
 *  - fiyat 0 olamaz; sipariş toplamı ve her satırın matrahı sıfırdan büyük olmalı
 *  - satışçı (%10) ve muhasebe (%20) liste fiyatına göre toplam indirim sınırını aşarsa sipariş patron onayına düşer
 *  - maliyetin altına inen satır patron onayına düşer; patronun kendi siparişi bu iki kurala takılmaz (risk kuralı yine geçerli)
 *  - birim, miktar ve tam sayı birim (torba, adet) kuralları; geçersiz girdi 500 değil anlaşılır hata verir
 */
class PricingRulesTest extends TestCase
{
    private SalesService $sales;
    private array $emre;
    private array $musteri;
    private array $cimento;
    private array $demir;
    private int $merkez;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sales = new SalesService();
        $this->emre = $this->user('emre@demirtas.test');
        $this->merkez = $this->warehouses['MERKEZ'];
        $this->musteri = $this->customer(['code' => '120.01.950', 'salesperson_id' => (int) $this->emre['id'], 'risk_limit' => 10_000_000_00]);
        // 300 TL/torba, maliyet 240 TL (marj %20)
        $this->cimento = $this->product(['code' => 'CMN-P', 'name' => 'Çimento 50 kg', 'unit' => 'TORBA', 'cost_price' => 240_00, 'sale_price' => 300_00],
            ['KG' => [1, 50]], ['MERKEZ' => 1_000_000]);
        $this->demir = $this->product(['code' => 'DMR-P', 'name' => 'Demir', 'unit' => 'KG', 'cost_price' => 25_00, 'sale_price' => 30_00],
            ['TON' => [1000, 1]], ['MERKEZ' => 50_000_000]);
    }

    private function order(array $lines, array $by, ?array $general = null): array
    {
        return $this->sales->createOrder($this->musteri, $lines, $by, $this->merkez, $general);
    }

    private function cim(string|int $qty = 10, string|int|float $disc = 0, array $extra = []): array
    {
        return ['product_id' => (int) $this->cimento['id'], 'qty' => $qty, 'discount_pct' => $disc] + $extra;
    }

    private function assertRejected(callable $fn, string $contains): void
    {
        try {
            $fn();
            $this->fail("Reddedilmesi bekleniyordu: $contains");
        } catch (SalesException $e) {
            $this->assertStringContainsString($contains, $e->getMessage());
        }
    }

    // ---- Bildirilen hata: %100 iskonto ----

    public function test_web_formunda_yuzde_100_satir_iskontosu_reddedilir_siparis_olusmaz(): void
    {
        foreach (['patron', 'muhasebe', 'emre@demirtas.test'] as $who) {
            $this->http('POST', '/siparisler', ['account_id' => $this->musteri['id'], 'warehouse_id' => $this->merkez,
                'lines' => [['product_id' => $this->cimento['id'], 'unit' => 'TORBA', 'qty' => '10', 'discount_pct' => '100']]], $this->user($who))
                ->assertRedirect()->assertSessionHasErrors('lines.0.discount_pct');
        }
        $this->assertSame(0, $this->rows('orders'));
    }

    public function test_servis_seviyesinde_de_yuzde_100_iskonto_reddedilir(): void
    {
        // Web/mobil doğrulaması atlanırsa bile iş kuralı katmanı izin vermez
        foreach (['patron', 'muhasebe'] as $role) {
            $this->assertRejected(fn () => $this->order([$this->cim(10, 100)], $this->user($role)), '%99,99');
            $this->assertRejected(fn () => $this->order([$this->cim(10, '150')], $this->user($role)), '%99,99');
            $this->assertRejected(fn () => $this->order([$this->cim(10, -5)], $this->user($role)), '%99,99');
        }
        $this->assertSame(0, $this->rows('orders'));
    }

    public function test_yuzde_100_genel_iskonto_ve_tutari_sifirlayan_genel_iskonto_reddedilir(): void
    {
        $patron = $this->user('patron');
        $this->assertRejected(fn () => $this->order([$this->cim()], $patron, ['type' => 'pct', 'value' => 100]), 'Genel iskonto');
        // 10 torba × 300 = 3.000 TL; 3.000 TL genel iskonto = bedelsiz
        $this->assertRejected(fn () => $this->order([$this->cim()], $patron, ['type' => 'amount', 'value' => '3000']), 'sıfır olamaz');
        // Satır toplamından büyük tutar 500 hatası değil, iş kuralı mesajı
        $this->assertRejected(fn () => $this->order([$this->cim()], $patron, ['type' => 'amount', 'value' => '5000']), 'büyük olamaz');
        $this->assertSame(0, $this->rows('orders'));
    }

    public function test_mobil_apiden_yuzde_100_iskonto_ve_fiyat_gonderimi(): void
    {
        $token = $this->json('POST', '/api/mobile/login', ['email' => 'emre@demirtas.test', 'password' => 'Demirtas!2026', 'device_name' => 't'])->json('token');
        $payload = fn (string $uuid, array $line, array $extra = []) => ['client_uuid' => $uuid, 'account_id' => $this->musteri['id'],
            'warehouse_id' => $this->merkez, 'lines' => [$line + ['product_id' => $this->cimento['id'], 'unit' => 'TORBA', 'qty' => '10']]] + $extra;
        $this->json('POST', '/api/mobile/orders', $payload(uuid4(), ['discount_pct' => '100']), $token)->assertStatus(422);
        $this->json('POST', '/api/mobile/orders', $payload(uuid4(), [], ['general_discount_type' => 'pct', 'general_discount_value' => '100']), $token)->assertStatus(422);
        $this->json('POST', '/api/mobile/orders', $payload(uuid4(), [], ['general_discount_type' => 'amount', 'general_discount_value' => '3000']), $token)->assertStatus(422);
        $this->assertSame(0, $this->rows('orders'));
        // Mobilden gönderilen fiyat yok sayılır (0,01 TL gönderilse bile liste fiyatı)
        $r = $this->json('POST', '/api/mobile/orders', $payload(uuid4(), ['unit_price' => '0.01']), $token)->assertStatus(201);
        $this->assertSame(3_600_00, $r->json('order.total'));
    }

    public function test_elle_sifir_fiyat_girilemez_dusuk_fiyat_onaya_duser(): void
    {
        $this->http('POST', '/siparisler', ['account_id' => $this->musteri['id'], 'warehouse_id' => $this->merkez,
            'lines' => [['product_id' => $this->cimento['id'], 'unit' => 'TORBA', 'qty' => '10', 'unit_price' => '0']]], $this->user('muhasebe'))
            ->assertSessionHasErrors('lines.0.unit_price');
        $this->assertRejected(fn () => $this->order([$this->cim(10, 0, ['unit_price' => '0'])], $this->user('patron')), 'sıfır olamaz');
        // 0,01 TL: iskonto sınırı da maliyet de aşılır -> kaydedilir ama patron onayına düşer (muhasebe fiyatı elle düşürerek sınırı aşamaz)
        $o = $this->order([$this->cim(10, 0, ['unit_price' => '0.01'])], $this->user('muhasebe'));
        $this->assertSame('pending_approval', $o['status']);
        $this->assertStringContainsString('toplam indirim', $o['approval_reason']);
        $this->assertStringContainsString('Maliyetin altında satış: CMN-P', $o['approval_reason']);
    }

    // ---- Rol bazında iskonto sınırı ----

    public function test_satisci_yuzde_10_a_kadar_onaysiz_ustu_patron_onayina(): void
    {
        $this->assertSame('approved', $this->order([$this->cim(10, 10)], $this->emre)['status']);
        $o = $this->order([$this->cim(10, '10.5')], $this->emre);
        $this->assertSame('pending_approval', $o['status']);
        $this->assertStringContainsString('%10,50', $o['approval_reason']);
        $this->assertStringContainsString('Satışçı sınırı %10', $o['approval_reason']);
        // Satır %5 + genel %6 = toplam %10,7 -> birlikte değerlendirilir
        $this->assertSame('pending_approval', $this->order([$this->cim(10, 5)], $this->emre, ['type' => 'pct', 'value' => 6])['status']);
        // Tutar olarak genel iskonto da sayılır: 3.000 TL'de 301 TL = %10,03
        $this->assertSame('pending_approval', $this->order([$this->cim(10)], $this->emre, ['type' => 'amount', 'value' => '301'])['status']);
        $this->assertSame('approved', $this->order([$this->cim(10)], $this->emre, ['type' => 'amount', 'value' => '300'])['status']);
    }

    public function test_muhasebe_sinir_yuzde_20_ve_maliyet_alti(): void
    {
        $muh = $this->user('muhasebe');
        $this->assertSame('approved', $this->order([$this->cim(10, 20)], $muh)['status']);     // 240 TL = maliyete eşit, altında değil
        $o = $this->order([$this->cim(10, 21)], $muh);                                           // 237 TL < 240 TL maliyet
        $this->assertSame('pending_approval', $o['status']);
        $this->assertStringContainsString('Muhasebe sınırı %20', $o['approval_reason']);
        $this->assertStringContainsString('Maliyetin altında satış: CMN-P', $o['approval_reason']);
    }

    public function test_maliyet_alti_satis_iskonto_siniri_icinde_olsa_da_onaya_duser(): void
    {
        // Liste fiyatı maliyetin altında olan ürün: satışçı hiç iskonto yapmasa da onaya düşer
        $zararina = $this->product(['code' => 'ZRR-1', 'name' => 'Zararına ürün', 'unit' => 'ADET', 'cost_price' => 100_00, 'sale_price' => 90_00], [], ['MERKEZ' => 100_000]);
        $o = $this->order([['product_id' => $zararina['id'], 'qty' => 5]], $this->emre);
        $this->assertSame('pending_approval', $o['status']);
        $this->assertStringContainsString('Maliyetin altında satış: ZRR-1', $o['approval_reason']);
        $this->assertStringNotContainsString('toplam indirim', $o['approval_reason']);
    }

    public function test_patron_iskonto_ve_maliyet_kuralina_takilmaz_ama_risk_kurali_gecerli(): void
    {
        $patron = $this->user('patron');
        $this->assertSame('approved', $this->order([$this->cim(10, 50)], $patron)['status']);
        $dar = $this->customer(['code' => '120.01.951', 'risk_limit' => 100_00]);
        $o = $this->sales->createOrder($dar, [$this->cim(10, 50)], $patron, $this->merkez);
        $this->assertSame('pending_approval', $o['status']);
        $this->assertStringStartsWith('Risk limiti aşılıyor', $o['approval_reason']);
    }

    public function test_cok_satirli_siparis_toplam_iskonto_dogru_agirliklanir(): void
    {
        // Çimento %30 (900 TL indirim) + demir 1 ton %0 (30.000 TL): toplam indirim 900 / 33.000 = %2,7 < %10
        // ama çimento satırı maliyetin altında (210 < 240) -> yalnızca maliyet gerekçesi
        $o = $this->order([$this->cim(10, 30), ['product_id' => $this->demir['id'], 'unit' => 'TON', 'qty' => '1']], $this->emre);
        $this->assertSame('pending_approval', $o['status']);
        $this->assertSame('Maliyetin altında satış: CMN-P', $o['approval_reason']);
    }

    public function test_onay_gerekcesi_255_karakteri_asmaz(): void
    {
        $lines = [];
        for ($i = 0; $i < 30; $i++) {
            $p = $this->product(['code' => "UZN-$i-" . str_repeat('X', 8), 'name' => "Ürün $i", 'unit' => 'ADET', 'cost_price' => 100_00, 'sale_price' => 50_00], [], ['MERKEZ' => 10_000]);
            $lines[] = ['product_id' => $p['id'], 'qty' => 1];
        }
        $o = $this->order($lines, $this->emre);
        $this->assertSame('pending_approval', $o['status']);
        $this->assertLessThanOrEqual(255, mb_strlen($o['approval_reason']));
    }

    // ---- Birim ve miktar ----

    public function test_tanimsiz_birim_500_degil_anlasilir_hata(): void
    {
        $this->assertRejected(fn () => $this->order([$this->cim(10, 0, ['unit' => 'LITRE'])], $this->emre), "'LITRE' bu ürünün birimi değil");
        $this->http('POST', '/siparisler', ['account_id' => $this->musteri['id'], 'warehouse_id' => $this->merkez,
            'lines' => [['product_id' => $this->cimento['id'], 'unit' => 'LITRE', 'qty' => '10']]], $this->emre)
            ->assertRedirect()->assertSessionHas('error');
        $token = $this->json('POST', '/api/mobile/login', ['email' => 'emre@demirtas.test', 'password' => 'Demirtas!2026', 'device_name' => 't'])->json('token');
        $this->json('POST', '/api/mobile/orders', ['client_uuid' => uuid4(), 'account_id' => $this->musteri['id'], 'warehouse_id' => $this->merkez,
            'lines' => [['product_id' => $this->cimento['id'], 'unit' => 'LITRE', 'qty' => '10']]], $token)->assertStatus(422);
        $this->assertSame(0, $this->rows('orders'));
    }

    public function test_bolunemeyen_birimler_tam_sayi_olmali(): void
    {
        $this->assertRejected(fn () => $this->order([$this->cim('1.5')], $this->emre), 'TORBA bölünemez');
        // 50 kg'lık torbadan 25 kg = yarım torba
        $this->assertRejected(fn () => $this->order([$this->cim('25', 0, ['unit' => 'KG'])], $this->emre), 'tam TORBA etmiyor');
        // 1.000 kg = 20 torba: kabul
        $o = $this->order([$this->cim('1000', 0, ['unit' => 'KG'])], $this->user('patron'));
        $this->assertSame(20_000, (int) Db::value('SELECT base_qty FROM order_lines WHERE order_id = ?', [(int) $o['id']]));
        // KG/TON bölünebilir
        $this->assertSame('approved', $this->order([['product_id' => $this->demir['id'], 'unit' => 'KG', 'qty' => '12.5']], $this->emre)['status']);
        $this->assertSame('approved', $this->order([['product_id' => $this->demir['id'], 'unit' => 'TON', 'qty' => '0.25']], $this->emre)['status']);
    }

    public function test_miktar_ve_fiyat_ust_siniri_tasma_yapmaz(): void
    {
        $this->http('POST', '/siparisler', ['account_id' => $this->musteri['id'], 'warehouse_id' => $this->merkez,
            'lines' => [['product_id' => $this->cimento['id'], 'unit' => 'TORBA', 'qty' => '99999999999']]], $this->emre)->assertSessionHasErrors('lines.0.qty');
        $this->http('POST', '/siparisler', ['account_id' => $this->musteri['id'], 'warehouse_id' => $this->merkez,
            'lines' => [['product_id' => $this->cimento['id'], 'unit' => 'TORBA', 'qty' => '1', 'unit_price' => '999999999999']]], $this->user('patron'))
            ->assertSessionHasErrors('lines.0.unit_price');
        $this->assertRejected(fn () => $this->order([$this->cim('2000000')], $this->emre), 'çok büyük');
        $this->assertSame(0, $this->rows('orders'));
    }

    public function test_pasif_urun_satilamaz(): void
    {
        Db::run('UPDATE products SET is_active = 0 WHERE id = ?', [(int) $this->cimento['id']]);
        $this->assertRejected(fn () => $this->order([$this->cim()], $this->user('patron')), 'satışa kapalı');
    }

    public function test_faturada_matrah_ve_kdv_iskontodan_sonra_dogru(): void
    {
        // %99,99 iskonto patronda mümkün ama tutar sıfıra inmez: 10 × 300 × 0,0001 = 0,30 TL
        $o = $this->order([$this->cim(10, '99.99')], $this->user('patron'));
        $this->assertSame(36, (int) $o['total']);          // 0,30 + %20 KDV = 0,36 TL
        $inv = $this->sales->shipAllAndInvoice($o, $this->user('patron'));
        $this->assertSame(30, (int) $inv['tax_base_total']);
        $this->assertSame(6, (int) $inv['vat_total']);
        $this->assertSame(2_999_70, (int) $inv['line_discount_total']);
    }
}
