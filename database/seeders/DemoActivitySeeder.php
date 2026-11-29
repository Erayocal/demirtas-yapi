<?php

namespace Database\Seeders;

use App\Models\Account;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\FxService;
use App\Services\SalesService;
use App\Services\SalesException;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * SADECE yerel demo/ekran görüntüsü için: son 5 haftaya yayılmış gerçekçi işlem geçmişi üretir.
 * Canlı ortamda ÇALIŞTIRILMAZ (değerlendiricilerin kendi senaryoları temiz veride çalışsın diye).
 *   php artisan db:seed --class=DemoActivitySeeder
 */
class DemoActivitySeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->error('Bu seeder canlı ortamda çalıştırılmaz.');
            return;
        }
        mt_srand(2026);
        $sales = app(SalesService::class);
        $patron = User::where('role', 'patron')->first();
        $merkez = Warehouse::where('code', 'MERKEZ')->value('id');
        $osb = Warehouse::where('code', 'OSB')->value('id');
        $customers = Account::customers()->where('is_active', true)->where('sales_blocked', false)->where('cash_only', false)->orderBy('id')->get();
        $popular = Product::whereIn('category', ['Çimento', 'İnşaat Demiri', 'Harç ve Yapıştırıcı', 'Boya', 'Tesisat', 'Hırdavat'])
            ->whereNotNull('sale_price')->whereNotNull('cost_price')->get()->groupBy('category');
        $today = Carbon::parse('2026-11-29');

        // Satışçıların hesaplarında risk limiti olmayan müşterilere de demo satış yapılabilsin diye birkaçını limitsiz yap
        $customers->take(25)->each(fn ($c) => $c->update(['risk_unlimited' => true]));

        for ($d = 34; $d >= 0; $d--) {
            $day = $today->copy()->subDays($d);
            if ($day->isSunday()) continue;
            Carbon::setTestNow($day->copy()->setTime(9 + mt_rand(0, 8), mt_rand(0, 59)));
            $orders = mt_rand(2, 5) + ($d <= 6 ? 2 : 0);   // son hafta daha yoğun (çimento sezonu)
            for ($i = 0; $i < $orders; $i++) {
                $c = $customers[mt_rand(0, min(24, $customers->count() - 1))];
                $lines = [];
                $cats = ['Çimento', 'Çimento', 'İnşaat Demiri', 'Harç ve Yapıştırıcı', 'Boya', 'Tesisat', 'Hırdavat'];
                foreach ((array) array_rand(array_flip($cats), mt_rand(1, 3)) as $cat) {
                    $p = $popular[$cat]->random();
                    $unit = $p->unit;
                    $qty = match ($cat) { 'Çimento' => mt_rand(20, 120), 'İnşaat Demiri' => mt_rand(500, 3000), default => mt_rand(2, 40) };
                    if ($cat === 'İnşaat Demiri' && $p->unit !== 'KG') $qty = mt_rand(5, 40);
                    if ($cat === 'İnşaat Demiri' && $p->units()->where('unit', 'TON')->exists() && mt_rand(0, 1)) { $unit = 'TON'; $qty = mt_rand(1, 4); }
                    $lines[] = ['product_id' => $p->id, 'unit' => $unit, 'qty' => $qty, 'discount_pct' => [0, 0, 2, 5][mt_rand(0, 3)]];
                }
                try {
                    $o = $sales->createOrder($c, $lines, $patron, mt_rand(0, 3) ? $merkez : $osb, mt_rand(0, 4) ? null : ['type' => 'pct', 'value' => 3]);
                    if ($o->status !== 'approved') continue;
                    if ($d > 0 && mt_rand(0, 5) === 0) {      // kısmi sevk örnekleri
                        $l = $o->lines->first();
                        $sales->dispatch($o, [$l->id => max(1, intdiv($l->qty, 2000))], $patron);
                        $sales->invoiceOrder($o, $patron, $day->toDateString());
                    } elseif ($d > 0 || mt_rand(0, 1)) {
                        $sales->shipAllAndInvoice($o, $patron);
                    }
                } catch (SalesException|\InvalidArgumentException) {
                    // stok yetmeyen satır vb. — demo verisinde atla
                }
            }
            // Tahsilatlar: nakit, havale, kart ve ileri vadeli çekler
            foreach (range(1, mt_rand(1, 4)) as $_) {
                $c = $customers[mt_rand(0, 24)];
                $method = ['cash', 'transfer', 'transfer', 'card', 'cheque'][mt_rand(0, 4)];
                $sales->receivePayment($c, ['method' => $method, 'amount' => (string) (mt_rand(8, 120) * 500), 'date' => $day->toDateString(),
                    'cheque_due_date' => $method === 'cheque' ? $day->copy()->addDays(mt_rand(10, 55))->toDateString() : null,
                    'cheque_bank' => $method === 'cheque' ? ['Ziraat', 'Halkbank', 'Vakıfbank', 'İş Bankası'][mt_rand(0, 3)] : null,
                    'cheque_number' => $method === 'cheque' ? (string) mt_rand(100000, 999999) : null], $patron);
            }
        }

        // Onay bekleyen siparişler (risk limiti aşımı)
        Carbon::setTestNow($today->copy()->setTime(16, 20));
        Account::customers()->where('risk_unlimited', false)->where('sales_blocked', false)->where('is_active', true)->take(2)->get()
            ->each(fn ($c) => $sales->createOrder($c, [['product_id' => $popular['Çimento']->first()->id, 'qty' => 200]], $patron, $merkez));

        // EUR tedarikçi: fatura + kısmi ödeme (kur farkı)
        $fx = app(FxService::class);
        $eur = Account::where('currency', 'EUR')->first();
        if ($eur) {
            Carbon::setTestNow('2026-11-10 11:00');
            $fx->purchaseInvoice($eur, '4250.00', '2026-11-10', 'EU-2026-118', $patron, '49.8200');
            Carbon::setTestNow('2026-11-27 15:00');
            $fx->payment($eur, '3000.00', '2026-11-27', 'transfer', $patron, '50.6400');
        }
        Carbon::setTestNow();
    }
}
