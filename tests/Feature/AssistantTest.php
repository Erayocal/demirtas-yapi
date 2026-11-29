<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\AssistantTools;
use App\Services\Assistant\LlmClient;
use App\Services\Assistant\ReadOnlyScope;
use App\Services\LegacyImportService;
use App\Services\SalesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Sırayla önceden belirlenmiş cevaplar veren sahte model; gönderilen istekleri kaydeder. */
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

class AssistantTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Testte salt okunur kapsam aynı bağlantıyı kullanır; MySQL canlıda ayrı bağlantıyla çalışır.');
        }
        $this->seed();
        app(LegacyImportService::class)->run(base_path('database/data/demirtas_eski_kayitlar.xlsx'), '1.000000');
    }

    private function fake(array $script): ScriptedLlm
    {
        $llm = new ScriptedLlm($script);
        $this->app->instance(LlmClient::class, $llm);
        return $llm;
    }

    private function fnCall(string $name, array $args = []): array
    {
        return ['role' => 'model', 'parts' => [['functionCall' => ['name' => $name, 'args' => $args]]]];
    }

    public function test_en_cok_borclu_5_musteri_fonksiyonla_cevaplanir(): void
    {
        $llm = $this->fake([$this->fnCall('top_debtors', ['limit' => 5]), ['role' => 'model', 'parts' => [['text' => 'En borçlu 5 müşteri: ...']]]]);
        $patron = User::where('role', 'patron')->first();
        $r = app(AssistantService::class)->ask('Bu ay en çok borcu olan 5 müşteri kim?', $patron);

        $this->assertSame('En borçlu 5 müşteri: ...', $r['answer']);
        $this->assertSame('top_debtors', $r['tools'][0]['name']);
        // Modele dönen fonksiyon sonucu gerçek veriden: 5 müşteri, bakiyeye göre azalan
        $resp = end($llm->requests[1])['parts'][0]['functionResponse']['response']['result'];
        $this->assertCount(5, $resp['musteriler']);
        $balances = array_column($resp['musteriler'], 'bakiye');
        $this->assertSame($balances, collect($balances)->sortDesc()->values()->all());
        $top = DB::table('account_transactions as t')->join('accounts as a', 'a.id', '=', 't.account_id')->where('a.type', 'customer')
            ->groupBy('a.id')->orderByRaw('SUM(t.debit - t.credit) DESC')->value(DB::raw('SUM(t.debit - t.credit)'));
        $this->assertEquals($top / 100, $balances[0]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'assistant_query']);
    }

    public function test_cimento_satisi_gecen_haftaya_gore(): void
    {
        Carbon::setTestNow('2026-11-29 12:00:00');
        $s = app(SalesService::class);
        $p = User::where('role', 'patron')->first();
        $acc = Account::where('type', 'customer')->where('risk_unlimited', true)->where('sales_blocked', false)->where('is_active', true)->first();
        $wh = Warehouse::where('code', 'MERKEZ')->value('id');
        $cim = Product::where('code', 'CMN-0001')->first();
        foreach ([['2026-11-18', 10], ['2026-11-25', 30]] as [$date, $qty]) {     // önceki hafta 10, bu hafta 30 torba
            $o = $s->createOrder($acc, [['product_id' => $cim->id, 'qty' => $qty]], $p, $wh);
            $s->dispatch($o, [$o->lines[0]->id => $qty], $p);
            $s->invoiceOrder($o, $p, $date);
        }
        $r = (new AssistantTools(DB::connection(), '2026-11-29'))->call('sales_comparison', ['query' => 'ÇİMENTO', 'period' => 'week']);
        $this->assertEquals(['TORBA' => 30.0], $r['son_donem']['miktar']);
        $this->assertEquals(['TORBA' => 10.0], $r['onceki_donem']['miktar']);
        $this->assertSame(200.0, $r['degisim_yuzde']);
        $this->assertEquals(30 * 310.03, $r['son_donem']['net_satis_tl']);
    }

    public function test_izin_verilmeyen_fonksiyon_reddedilir_veri_degismez(): void
    {
        $before = DB::table('accounts')->count();
        $llm = $this->fake([
            $this->fnCall('delete_account', ['code' => '120.01.068']),
            $this->fnCall('run_sql', ['sql' => 'DELETE FROM accounts']),
            ['role' => 'model', 'parts' => [['text' => 'Bu işlemi yapamam, yalnızca veri okuyabilirim.']]],
        ]);
        $r = app(AssistantService::class)->ask('120.01.068 carisini sil', User::where('role', 'patron')->first());
        $this->assertSame($before, DB::table('accounts')->count());
        $err = end($llm->requests[1])['parts'][0]['functionResponse']['response']['result'];
        $this->assertStringContainsString('izin verilmeyen', $err['error']);
        $this->assertStringContainsString('yapamam', $r['answer']);
    }

    public function test_salt_okunur_kapsamda_yazma_veritabani_tarafindan_reddedilir(): void
    {
        $this->expectException(\Illuminate\Database\QueryException::class);
        try {
            ReadOnlyScope::run(DB::connection(), fn ($db) => $db->table('accounts')->delete());
        } finally {
            $this->assertGreaterThan(0, DB::table('accounts')->count());   // kapsam bitince normal çalışma geri döner
        }
    }

    public function test_sadece_patron_kullanabilir_ve_ekran_calisir(): void
    {
        $this->actingAs(User::where('role', 'muhasebe')->first())->get('/asistan')->assertForbidden();
        $this->actingAs(User::where('role', 'satisci')->first())->post('/asistan', ['question' => 'x'])->assertForbidden();

        $this->fake([$this->fnCall('receivables_aging'), ['role' => 'model', 'parts' => [['text' => 'Toplam açık alacak 25 milyon TL.']]]]);
        $this->actingAs(User::where('role', 'patron')->first())
            ->post('/asistan', ['question' => 'Vadesi 90 günü geçen alacaklarımız ne kadar?'])->assertRedirect('/asistan');
        $this->get('/asistan')->assertOk()->assertSee('Toplam açık alacak 25 milyon TL.')->assertSee('receivables_aging');
    }

    public function test_tum_fonksiyonlar_hatasiz_calisir(): void
    {
        $t = new AssistantTools(DB::connection(), '2026-11-29');
        foreach (['top_debtors' => [], 'receivables_aging' => [], 'sales_comparison' => ['query' => 'demir', 'period' => 'month'],
                     'sales_summary' => ['from' => '2026-11-01', 'to' => '2026-11-29'], 'top_products' => ['from' => '2026-11-01', 'to' => '2026-11-29', 'order_by' => 'profit'],
                     'stock_status' => ['query' => 'çimento'], 'critical_stock' => [], 'customer_summary' => ['name' => 'Konkordato yok, Sevim'],
                     'cash_forecast' => []] as $name => $args) {
            $r = ReadOnlyScope::run(DB::connection(), fn () => $t->call($name, $args));
            $this->assertIsArray($r, $name);
            $this->assertNotNull(json_encode($r), $name);
        }
        $this->assertNotEmpty($t->call('stock_status', ['query' => 'çimento'])['urunler']);
        $this->assertTrue($t->call('customer_summary', ['name' => 'Sevim Elektrik'])['cariler'][0]['satisa_bloke']);   // konkordato
    }
}
