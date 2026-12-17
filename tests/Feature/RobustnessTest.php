<?php

namespace Tests\Feature;

use App\Controllers\AssistantController;
use App\Core\Db;
use App\Core\Kernel;
use App\Models\Order;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\LlmClient;
use App\Services\LegacyImportService;
use App\Services\SalesService;
use App\Support\Permissions;
use Tests\TestCase;

/**
 * Tarayıcı + bulanık (fuzz) testi, gerçek aktarım verisiyle:
 *  1) Uygulamadaki HER GET adresi, HER rol ile (ve oturumsuz) açılır: hiçbir sayfa 500 vermez; yetki haritası
 *     izin veriyorsa 200, vermiyorsa 403, oturum yoksa /login'e yönlendirme.
 *  2) HER POST adresine boş, yanlış tipte, negatif, aşırı büyük, SQL enjeksiyonu ve script içeren girdiler gönderilir:
 *     hiçbiri 500 vermez (test ortamında beklenmeyen hata doğrudan test hatasıdır), veritabanına
 *     geçersiz kayıt düşmez ve muhasebe değişmezleri (bakiye = hareket toplamı, stok >= 0) bozulmaz.
 */
class RobustnessTest extends TestCase
{
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        (new LegacyImportService())->run(dirname(__DIR__, 2) . '/database/data/demirtas_eski_kayitlar.xlsx', '50.3765');
        // Asistan dışarıya (Gemini) çıkmasın
        AssistantController::$service = new AssistantService(new class implements LlmClient {
            public function generate(array $contents, array $functionDeclarations, string $systemInstruction): array
            {
                return ['role' => 'model', 'parts' => [['text' => 'Test cevabı.']]];
            }
        });
        $this->seedActivity();
    }

    protected function tearDown(): void
    {
        AssistantController::$service = null;
        parent::tearDown();
    }

    /** Her ekranda veri olsun: sipariş (çeşitli durumlarda), irsaliye, fatura, iade, çek, döviz faturası, demo talebi */
    private function seedActivity(): void
    {
        $s = new SalesService();
        $patron = $this->user('patron');
        $emre = $this->user('emre@demirtas.test');
        $acc = Db::one('SELECT * FROM accounts WHERE salesperson_id = ? AND is_active = 1 AND sales_blocked = 0 AND type = ? ORDER BY id LIMIT 1', [(int) $emre['id'], 'customer']);
        $prod = Db::one("SELECT p.* FROM products p JOIN stock_movements m ON m.product_id = p.id WHERE p.sale_price IS NOT NULL AND p.unit = 'TORBA'
            GROUP BY p.id HAVING SUM(m.qty) >= 100000 ORDER BY p.id LIMIT 1");
        $line = fn ($q) => [['product_id' => (int) $prod['id'], 'qty' => $q]];
        $merkez = (int) Db::value("SELECT warehouse_id FROM stock_movements WHERE product_id = ? GROUP BY warehouse_id ORDER BY SUM(qty) DESC LIMIT 1", [(int) $prod['id']]);
        $pending = $s->createOrder(['risk_limit' => 0, 'risk_unlimited' => 0] + $acc, $line(5), $emre, $merkez);
        $open = $s->createOrder(['risk_unlimited' => 1, 'cash_only' => 0] + $acc, $line(10), $patron, $merkez);
        $s->dispatch($open, [Order::lines((int) $open['id'])[0]['id'] => 3], $patron);
        $done = $s->createOrder(['risk_unlimited' => 1, 'cash_only' => 0] + $acc, $line(4), $patron, $merkez);
        $inv = $s->shipAllAndInvoice($done, $patron);
        $il = Db::one('SELECT id FROM invoice_lines WHERE invoice_id = ?', [(int) $inv['id']]);
        $ret = $s->returnInvoice($inv, [$il['id'] => 1], $merkez, $patron, 'Test iadesi');
        $cheque = $s->receivePayment($acc, ['method' => 'cheque', 'amount' => '100', 'date' => Db::today(),
            'cheque_due_date' => date('Y-m-d', strtotime(Db::today() . ' +20 days')), 'cheque_number' => 'T-1', 'cheque_bank' => 'Ziraat'], $patron);
        $tl = $this->customer(['code' => '320.09.001', 'type' => 'supplier', 'name' => 'TL Tedarikçi']);
        $purchase = (new \App\Services\PurchaseService())->createInvoice($tl, [['product_id' => (int) $prod['id'], 'unit' => $prod['unit'], 'qty' => '10', 'unit_price' => '200']],
            'ALIS-1', Db::today(), $merkez, $patron);
        (new \App\Services\PurchaseService())->pay($tl, '500', Db::today(), 'transfer', $patron);
        (new \App\Services\PurchaseService())->pay($tl, '300', Db::today(), 'cheque', $patron, null, ['due_date' => date('Y-m-d', strtotime(Db::today() . ' +10 days')), 'number' => 'KND-1']);
        $pl = Db::one('SELECT id FROM invoice_lines WHERE invoice_id = ?', [(int) $purchase['id']]);
        (new \App\Services\PurchaseService())->returnToSupplier($purchase, [$pl['id'] => 1], $merkez, $patron, 'Test alış iadesi');
        Db::insert('demo_requests', ['name' => '<script>alert(1)</script>', 'company' => 'Firma', 'phone' => '05321234567', 'city' => 'Sivas', 'kvkk_consent' => 1, 'ip' => '1.1.1.1']);
        $this->ids = [
            'account' => (int) $acc['id'], 'supplier' => (int) Db::value("SELECT id FROM accounts WHERE type = 'supplier' AND currency = 'EUR' LIMIT 1"),
            'product' => (int) $prod['id'], 'order' => (int) $open['id'], 'pending' => (int) $pending['id'], 'invoice' => (int) $inv['id'],
            'return' => (int) $ret['id'], 'payment' => (int) $cheque['id'], 'tlsupplier' => (int) $tl['id'], 'purchase' => (int) $purchase['id'], 'user' => (int) $emre['id'], 'warehouse' => $merkez,
        ];
    }

    /** /cariler/{id} -> gerçek bir kayda işaret eden adres */
    private function url(string $path): string
    {
        $map = [
            '/cariler/{id}' => 'account', '/cariler/{id}/duzenle' => 'account', '/cariler/{id}/ekstre.pdf' => 'account',
            '/cariler/{id}/doviz-fatura' => 'supplier', '/cariler/{id}/doviz-odeme' => 'supplier',
            '/urunler/{id}' => 'product', '/urunler/{id}/duzenle' => 'product', '/urunler/{id}/transfer' => 'product',
            '/urunler/{id}/sayim' => 'product', '/urunler/{id}/mal-kabul' => 'product',
            '/siparisler/{id}' => 'order', '/siparisler/{id}/onay' => 'pending', '/siparisler/{id}/sevk' => 'order',
            '/siparisler/{id}/fatura' => 'order', '/siparisler/{id}/iptal' => 'order',
            '/faturalar/{id}' => 'invoice', '/faturalar/{id}/ubl.xml' => 'invoice', '/faturalar/{id}/iade' => 'invoice',
            '/cekler/{id}' => 'payment', '/faturalar/{id}/gider-pusulasi.pdf' => 'return', '/faturalar/{id}/tedarikci-iade' => 'purchase', '/cariler/{id}/odeme' => 'tlsupplier', '/kullanicilar/{id}/duzenle' => 'user', '/kullanicilar/{id}' => 'user',
        ];
        return isset($map[$path]) ? str_replace('{id}', (string) $this->ids[$map[$path]], $path) : $path;
    }

    private function ability(array $mw): ?string
    {
        foreach ($mw as $m) if (str_starts_with($m, 'can:')) return substr($m, 4);
        return null;
    }

    private function request(string $method, string $url, array $data, ?array $as): \Tests\TestResponse
    {
        try {
            return $this->http($method, $url, $data, $as);
        } catch (\Throwable $e) {
            $this->fail(sprintf("500 HATASI: %s %s (%s) girdi=%s\n%s: %s @ %s:%d", $method, $url, $as['email'] ?? 'oturumsuz',
                mb_substr(json_encode($data, JSON_UNESCAPED_UNICODE), 0, 300), $e::class, $e->getMessage(), $e->getFile(), $e->getLine()));
        }
    }

    public function test_her_sayfa_her_rolde_500_vermez_ve_yetki_haritasina_uyar(): void
    {
        $users = array_merge([null], array_map(fn ($r) => $this->user($r), array_keys(Permissions::ROLES)));
        $checked = 0;
        foreach (Kernel::router()->routes() as $route) {
            if (!in_array('GET', $route['methods'], true) || in_array('api', $route['mw'], true)) continue;
            $url = $this->url($route['path']);
            foreach ($users as $u) {
                if ($u === null) \App\Core\Session::put('user_id', null);     // gerçekten oturumsuz
                $res = $this->request('GET', $url, [], $u);
                $status = $res->status();
                $this->assertNotSame(500, $status, "$url");
                $ability = $this->ability($route['mw']);
                if ($u === null && in_array('auth', $route['mw'], true)) {
                    $this->assertSame(302, $status, "$url oturumsuz açılmamalı");
                } elseif ($u !== null && $ability !== null) {
                    $allowed = Permissions::allows($u['role'], $ability);
                    // Satışçı başka satışçının kaydını göremez (403); depo/satışçının izinli sayfaları 200
                    if (!$allowed) $this->assertSame(403, $status, "$url {$u['role']} için 403 olmalı");
                    else $this->assertContains($status, [200, 403], "$url {$u['role']}");
                }
                $checked++;
            }
        }
        $this->assertGreaterThan(150, $checked);
    }

    public function test_izinli_ekranlar_gercek_veriyle_200_doner(): void
    {
        $patron = $this->user('patron');
        foreach (Kernel::router()->routes() as $route) {
            if (!in_array('GET', $route['methods'], true) || in_array('api', $route['mw'], true) || in_array('guest', $route['mw'], true)) continue;
            $res = $this->request('GET', $this->url($route['path']), [], $patron);
            $this->assertContains($res->status(), [200, 302], $route['path'] . ' patron için açılmalı');
        }
        // Satışçı kendi siparişini görür, başkasınınkini görmez
        $this->http('GET', "/siparisler/{$this->ids['order']}", [], $this->user('emre@demirtas.test'))->assertOk();
        $this->http('GET', "/siparisler/{$this->ids['order']}", [], $this->user('mehmet@demirtas.test'))->assertForbidden();
        $this->http('GET', "/cariler/{$this->ids['account']}", [], $this->user('mehmet@demirtas.test'))->assertForbidden();
    }

    /** Kötü niyetli / hatalı girdiler */
    private function payloads(): array
    {
        $evil = ["' OR 1=1 --", '<script>alert(1)</script>', '-1', '0', '1e99', '99999999999999999999', 'NaN', '١٢٣', str_repeat('A', 5000), "\0", '../../etc/passwd'];
        $out = [[], ['x' => 'y']];
        foreach ($evil as $v) {
            $out[] = array_fill_keys(['account_id', 'warehouse_id', 'amount', 'date', 'qty', 'unit', 'method', 'from', 'to', 'document_no', 'unit_cost',
                'name', 'code', 'email', 'role', 'password', 'gerekce', 'reason', 'karar', 'sonuc', 'question', 'buying', 'selling',
                'sale_price', 'cost_price', 'vat_rate', 'category', 'type', 'currency', 'payment_term_days', 'risk_limit', 'tax_id',
                'general_discount_type', 'general_discount_value', 'cheque_due_date', 'client_uuid', 'phone', 'company', 'city', 'kvkk'], $v);
        }
        // Dizi beklenen alanlara metin, metin beklenenlere dizi
        $out[] = ['lines' => 'abc', 'qty' => 'abc', 'units' => 'abc'];
        $out[] = ['lines' => [['product_id' => $this->ids['product'], 'qty' => '-5', 'unit' => 'TORBA', 'discount_pct' => '100']],
            'account_id' => $this->ids['account'], 'warehouse_id' => $this->ids['warehouse'], 'amount' => ['x'], 'date' => ['2026-01-01']];
        $out[] = ['qty' => [$this->ids['order'] => '-3', 99999 => '1', 'abc' => '1e9'], 'warehouse_id' => $this->ids['warehouse'], 'reason' => 'abc'];
        $out[] = ['lines' => [['product_id' => "1 OR 1=1", 'qty' => '1', 'unit' => "' OR '1'='1"]], 'account_id' => "1; DROP TABLE accounts", 'warehouse_id' => '1'];
        return $out;
    }

    public function test_her_post_adresi_bozuk_girdide_500_vermez_ve_muhasebe_tutarli_kalir(): void
    {
        $patron = $this->user('patron');
        $before = ['accounts' => $this->rows('accounts'), 'products' => $this->rows('products'), 'users' => $this->rows('users')];
        $routes = array_filter(Kernel::router()->routes(), fn ($r) => in_array('POST', $r['methods'], true) && !in_array('api', $r['mw'], true)
            && !in_array($r['path'], ['/logout', '/login'], true));
        $sent = 0;
        foreach ($routes as $route) {
            foreach ($this->payloads() as $data) {
                Db::run('DELETE FROM rate_limits');       // sınır testleri ayrı; burada her girdi işlensin
                $res = $this->request('POST', $this->url($route['path']), $data, $patron);
                $this->assertNotSame(500, $res->status(), $route['path']);
                $sent++;
            }
        }
        $this->assertGreaterThan(400, $sent);
        // Bozuk girdi hiçbir ana kayıt oluşturmamalı
        $this->assertSame($before['accounts'], $this->rows('accounts'));
        $this->assertSame($before['products'], $this->rows('products'));
        $this->assertSame($before['users'], $this->rows('users'));
        $this->assertInvariants();
    }

    public function test_mobil_api_bozuk_girdide_500_vermez(): void
    {
        $token = $this->json('POST', '/api/mobile/login', ['email' => 'emre@demirtas.test', 'password' => 'Demirtas!2026', 'device_name' => 't'])->json('token');
        $orders = $this->rows('orders');
        foreach ($this->payloads() as $data) {
            Db::run('DELETE FROM rate_limits');
            foreach ([['POST', '/api/mobile/orders'], ['POST', '/api/mobile/payments'], ['POST', '/api/mobile/login'], ['GET', '/api/mobile/sync']] as [$m, $p]) {
                try {
                    $status = $this->json($m, $p, $data, $p === '/api/mobile/login' ? null : $token)->status();
                } catch (\Throwable $e) {
                    $this->fail("500 HATASI: $m $p " . $e->getMessage());
                }
                $this->assertNotSame(500, $status);
            }
        }
        $this->assertSame($orders, $this->rows('orders'));
    }

    public function test_xss_ve_sql_enjeksiyonu_ekrana_kacislanmis_yansir(): void
    {
        $patron = $this->user('patron');
        $this->http('GET', '/demo-talepleri', [], $patron)->assertOk()->assertDontSee('<script>alert(1)</script>')->assertSee('&lt;script&gt;');
        $this->http('GET', "/cariler?q=" . urlencode("' OR 1=1 --"), [], $patron)->assertOk();
        $this->http('GET', "/urunler?q=" . urlencode("%' UNION SELECT password FROM users --"), [], $patron)->assertOk()->assertDontSee('$2y$');
        $this->http('GET', "/cariler/{$this->ids['account']}?from=2026-01-01'&to=x", [], $patron)->assertNotFound();
    }

    /** Muhasebe değişmezleri: her yazma işleminden sonra doğru olmalı */
    private function assertInvariants(): void
    {
        $this->assertSame(0, (int) Db::value('SELECT COUNT(*) FROM (SELECT product_id, warehouse_id FROM stock_movements GROUP BY product_id, warehouse_id HAVING SUM(qty) < 0) x'),
            'Negatif stok oluştu');
        $this->assertSame(0, $this->rows('orders', 'total <= 0'), 'Sıfır/negatif tutarlı sipariş');
        $this->assertSame(0, $this->rows('invoices', 'grand_total <= 0'), 'Sıfır/negatif tutarlı fatura');
        $this->assertSame(0, $this->rows('order_lines', 'shipped_base_qty > base_qty OR shipped_base_qty < 0'));
        // Fatura toplamı = satırlarının toplamı; cari borç = fatura toplamı
        foreach (Db::all('SELECT i.id, i.grand_total, i.direction, (SELECT SUM(tax_base + vat) FROM invoice_lines l WHERE l.invoice_id = i.id) AS lines_total,
                (SELECT COALESCE(SUM(debit - credit), 0) FROM account_transactions t WHERE t.document_type = \'invoice\' AND t.document_id = i.id) AS posted FROM invoices i') as $i) {
            $this->assertSame((int) $i['grand_total'], (int) $i['lines_total'], "Fatura #{$i['id']} satır toplamı");
            $this->assertSame((int) $i['grand_total'] * (in_array($i['direction'], ['return', 'purchase'], true) ? -1 : 1), (int) $i['posted'], "Fatura #{$i['id']} cari kaydı");
        }
        // Her iade satırı orijinal satırın kalanını aşmaz
        $this->assertSame(0, (int) Db::value('SELECT COUNT(*) FROM invoice_lines o WHERE (SELECT COALESCE(SUM(r.qty), 0) FROM invoice_lines r WHERE r.return_of_line_id = o.id) > o.qty'));
    }

    public function test_degismezler_baslangicta_ve_tum_akistan_sonra_saglanir(): void
    {
        $this->assertInvariants();
    }
}
