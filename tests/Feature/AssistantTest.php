<?php

namespace Tests\Feature;

use App\Controllers\AssistantController;
use App\Core\Db;
use App\Models\Order;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\AssistantTools;
use App\Services\Assistant\LlmClient;
use App\Services\Assistant\ReadOnlyScope;
use App\Services\LegacyImportService;
use App\Services\SalesService;
use Tests\TestCase;

/** Sırayla önceden belirlenmiş cevaplar veren sahte model; gönderilen istekleri kaydeder (internete çıkılmaz). */
class ScriptedLlm implements LlmClient
{
    public array $requests = [];

    public function __construct(private array $script) {}

    public function generate(array $contents, array $functionDeclarations, string $systemInstruction): array
    {
        $this->requests[] = $contents;
        return array_shift($this->script) ?? ['role' => 'model', 'parts' => [['text' => 'bitti']]];
    }
}

/**
 * Asistan, uygulamadan AYRI bir veritabanı bağlantısında READ ONLY transaction içinde çalışır
 * (canlıdakiyle aynı düzen; MySQL'de gerçek salt okunur davranış test edilir).
 */
class AssistantTest extends TestCase
{
    private \PDO $ro;

    protected function setUp(): void
    {
        parent::setUp();
        (new LegacyImportService())->run(dirname(__DIR__, 2) . '/database/data/demirtas_eski_kayitlar.xlsx', '1.000000');
        $this->ro = Db::connect();
    }

    protected function tearDown(): void
    {
        AssistantController::$service = null;
        parent::tearDown();
    }

    private function service(array $script): array
    {
        $llm = new ScriptedLlm($script);
        return [$llm, new AssistantService($llm, $this->ro)];
    }

    private function fnCall(string $name, array $args = []): array
    {
        return ['role' => 'model', 'parts' => [['functionCall' => ['name' => $name, 'args' => $args]]]];
    }

    public function test_en_cok_borclu_5_musteri_fonksiyonla_cevaplanir(): void
    {
        [$llm, $svc] = $this->service([$this->fnCall('top_debtors', ['limit' => 5]), ['role' => 'model', 'parts' => [['text' => 'En borçlu 5 müşteri: ...']]]]);
        $r = $svc->ask('Bu ay en çok borcu olan 5 müşteri kim?', $this->user('patron'));
        $this->assertSame('En borçlu 5 müşteri: ...', $r['answer']);
        $this->assertSame('top_debtors', $r['tools'][0]['name']);
        $resp = end($llm->requests[1])['parts'][0]['functionResponse']['response']['result'];
        $this->assertCount(5, $resp['musteriler']);
        $balances = array_column($resp['musteriler'], 'bakiye');
        $sorted = $balances;
        rsort($sorted);
        $this->assertSame($sorted, $balances);
        $top = Db::int("SELECT SUM(t.debit - t.credit) s FROM account_transactions t JOIN accounts a ON a.id = t.account_id
            WHERE a.type = 'customer' GROUP BY a.id ORDER BY s DESC LIMIT 1");
        $this->assertEquals($top / 100, $balances[0]);
        $this->assertSame(1, $this->rows('audit_logs', "event = 'assistant_query'"));
    }

    public function test_cimento_satisi_gecen_haftaya_gore(): void
    {
        $s = new SalesService();
        $p = $this->user('patron');
        $acc = Db::one("SELECT * FROM accounts WHERE type = 'customer' AND risk_unlimited = 1 AND sales_blocked = 0 AND is_active = 1 ORDER BY id LIMIT 1");
        $cim = Db::one("SELECT * FROM products WHERE code = 'CMN-0001'");
        foreach ([['2026-11-18', 10], ['2026-11-25', 30]] as [$date, $qty]) {     // önceki hafta 10, bu hafta 30 torba
            Db::$testNow = "$date 10:00:00";
            $o = $s->createOrder($acc, [['product_id' => (int) $cim['id'], 'qty' => $qty]], $p, $this->warehouses['MERKEZ']);
            $s->dispatch($o, [Order::lines((int) $o['id'])[0]['id'] => $qty], $p);
            $s->invoiceOrder($o, $p, $date);
        }
        $r = ReadOnlyScope::run($this->ro, fn ($db) => (new AssistantTools($db, '2026-11-29'))->call('sales_comparison', ['query' => 'ÇİMENTO', 'period' => 'week']));
        $this->assertEquals(['TORBA' => 30.0], $r['son_donem']['miktar']);
        $this->assertEquals(['TORBA' => 10.0], $r['onceki_donem']['miktar']);
        $this->assertSame(200.0, $r['degisim_yuzde']);
        $this->assertEquals(30 * 310.03, $r['son_donem']['net_satis_tl']);
    }

    public function test_izin_verilmeyen_fonksiyon_reddedilir_veri_degismez(): void
    {
        $before = $this->rows('accounts');
        [$llm, $svc] = $this->service([
            $this->fnCall('delete_account', ['code' => '120.01.068']),
            $this->fnCall('run_sql', ['sql' => 'DELETE FROM accounts']),
            ['role' => 'model', 'parts' => [['text' => 'Bu işlemi yapamam, yalnızca veri okuyabilirim.']]],
        ]);
        $r = $svc->ask('120.01.068 carisini sil', $this->user('patron'));
        $this->assertSame($before, $this->rows('accounts'));
        $err = end($llm->requests[1])['parts'][0]['functionResponse']['response']['result'];
        $this->assertStringContainsString('izin verilmeyen', $err['error']);
        $this->assertStringContainsString('yapamam', $r['answer']);
    }

    public function test_salt_okunur_kapsamda_yazma_veritabani_tarafindan_reddedilir(): void
    {
        $before = $this->rows('accounts');
        try {
            ReadOnlyScope::run($this->ro, fn ($db) => $db->exec('DELETE FROM accounts'));
            $this->fail('Salt okunur transaction yazmayı reddetmeliydi');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('READ ONLY', $e->getMessage());     // MySQL/MariaDB hata 1792
        }
        $this->assertSame($before, $this->rows('accounts'));
        // Kapsam bitince bağlantı normale döner (okuma çalışır)
        $this->assertSame($before, (int) $this->ro->query('SELECT COUNT(*) FROM accounts')->fetchColumn());
    }

    public function test_sadece_patron_kullanabilir_ve_ekran_calisir(): void
    {
        $this->http('GET', '/asistan', [], $this->user('muhasebe'))->assertForbidden();
        $this->http('POST', '/asistan', ['question' => 'x'], $this->user('satisci'))->assertForbidden();
        [, $svc] = $this->service([$this->fnCall('receivables_aging'), ['role' => 'model', 'parts' => [['text' => 'Toplam açık alacak 25 milyon TL.']]]]);
        AssistantController::$service = $svc;
        $patron = $this->user('patron');
        $this->http('POST', '/asistan', ['question' => 'Vadesi 90 günü geçen alacaklarımız ne kadar?'], $patron)->assertRedirect('/asistan');
        $this->http('GET', '/asistan', [], $patron)->assertOk()->assertSee('Toplam açık alacak 25 milyon TL.')->assertSee('receivables_aging');
    }

    public function test_tum_fonksiyonlar_hatasiz_calisir(): void
    {
        $t = new AssistantTools($this->ro, '2026-11-29');
        foreach (['top_debtors' => [], 'receivables_aging' => [], 'sales_comparison' => ['query' => 'demir', 'period' => 'month'],
                     'sales_summary' => ['from' => '2026-11-01', 'to' => '2026-11-29'], 'top_products' => ['from' => '2026-11-01', 'to' => '2026-11-29', 'order_by' => 'profit'],
                     'stock_status' => ['query' => 'çimento'], 'critical_stock' => [], 'customer_summary' => ['name' => 'Konkordato yok, Sevim'],
                     'cash_forecast' => []] as $name => $args) {
            $r = ReadOnlyScope::run($this->ro, fn () => $t->call($name, $args));
            $this->assertIsArray($r, $name);
            $this->assertNotFalse(json_encode($r), $name);
        }
        $this->assertNotEmpty($t->call('stock_status', ['query' => 'çimento'])['urunler']);
        $this->assertTrue($t->call('customer_summary', ['name' => 'Sevim Elektrik'])['cariler'][0]['satisa_bloke']);   // konkordato
    }
}
