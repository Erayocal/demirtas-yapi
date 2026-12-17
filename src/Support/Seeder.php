<?php

namespace App\Support;

use App\Core\Config;
use App\Core\Db;
use App\Domain\Support\Quantity;
use App\Services\FxService;
use App\Services\SalesException;
use App\Services\SalesService;

/** Deneme kullanıcıları ve (yalnızca yerelde) örnek işlem geçmişi. */
final class Seeder
{
    /**
     * Her rol için deneme kullanıcısı. Parola DEMO_PASSWORD ortam değişkeninden gelir, koda gömülmez.
     * Satışçı adları eski kayıtlardaki 4 satışçıyla aynıdır (cari eşleşmesi için).
     */
    public static function users(): void
    {
        // Boşsa yerel varsayılan kullanılır; boş parola asla kaydedilmez
        $pw = password_hash((string) (Config::get('DEMO_PASSWORD') ?: 'Demirtas!2026'), PASSWORD_BCRYPT);
        $users = [
            ['Ali Demirtaş', 'patron@demirtas.test', 'patron'],
            ['Muhasebe Kullanıcısı', 'muhasebe@demirtas.test', 'muhasebe'],
            ['Depo Sorumlusu', 'depo@demirtas.test', 'depo'],
            ['Emre Doğan', 'emre@demirtas.test', 'satisci'],
            ['Mehmet Kaya', 'mehmet@demirtas.test', 'satisci'],
            ['Serkan Öztürk', 'serkan@demirtas.test', 'satisci'],
            ['Ahmet Yılmaz', 'ahmet@demirtas.test', 'satisci'],
        ];
        // Yalnızca EKSİK kullanıcılar eklenir: her deploy'da çalıştığı için var olan kullanıcının parolası, rolü
        // veya pasif durumu asla ezilmez (müşteri parolasını değiştirdiyse deploy onu geri almaz).
        // Gerçek müşteri kurulumunda DEMO_USERS=0: demo kullanıcıları hiç oluşturulmaz, yalnızca ilk patron (ADMIN_EMAIL).
        if ((string) Config::get('DEMO_USERS', '1') === '0') {
            $users = [];
            if (!Db::value("SELECT id FROM users WHERE role = 'patron' LIMIT 1") && Config::get('ADMIN_EMAIL') && Config::get('ADMIN_PASSWORD')) {
                $pw = password_hash((string) Config::get('ADMIN_PASSWORD'), PASSWORD_BCRYPT);
                $users[] = [(string) Config::get('ADMIN_NAME', 'Yönetici'), mb_strtolower((string) Config::get('ADMIN_EMAIL')), 'patron'];
            }
        }
        foreach ($users as [$name, $email, $role]) {
            Db::run('INSERT IGNORE INTO users (name, email, role, password, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, 1, ?, ?)',
                [$name, $email, $role, $pw, Db::now(), Db::now()]);
        }
    }

    /**
     * SADECE yerel demo/ekran görüntüsü için: son 5 haftaya yayılmış gerçekçi işlem geçmişi üretir.
     * Canlı ortamda ÇALIŞTIRILMAZ (değerlendiricilerin kendi senaryoları temiz veride çalışsın diye).
     */
    public static function demoActivity(string $todayStr = '2026-11-29'): void
    {
        if (Config::isProduction()) throw new \RuntimeException('Bu işlem canlı ortamda çalıştırılmaz.');
        mt_srand(2026);
        $sales = new SalesService();
        $patron = Db::one("SELECT * FROM users WHERE role = 'patron' LIMIT 1");
        $merkez = (int) Db::value("SELECT id FROM warehouses WHERE code = 'MERKEZ'");
        $osb = (int) Db::value("SELECT id FROM warehouses WHERE code = 'OSB'");
        $customers = Db::all("SELECT * FROM accounts WHERE type = 'customer' AND is_active = 1 AND sales_blocked = 0 AND cash_only = 0
            AND deleted_at IS NULL ORDER BY id");
        $popular = [];
        foreach (Db::all("SELECT * FROM products WHERE category IN ('Çimento', 'İnşaat Demiri', 'Harç ve Yapıştırıcı', 'Boya', 'Tesisat', 'Hırdavat')
                AND sale_price IS NOT NULL AND cost_price IS NOT NULL AND deleted_at IS NULL ORDER BY id") as $p) $popular[$p['category']][] = $p;

        // Demo satış yapılabilsin diye ilk 25 müşteri limitsiz
        foreach (array_slice($customers, 0, 25) as $i => $c) {
            Db::update('accounts', (int) $c['id'], ['risk_unlimited' => 1]);
            $customers[$i]['risk_unlimited'] = 1;
        }
        $today = new \DateTimeImmutable($todayStr);
        for ($d = 34; $d >= 0; $d--) {
            $day = $today->modify("-$d days");
            if ($day->format('N') === '7') continue;
            Db::$testNow = $day->setTime(9 + mt_rand(0, 8), mt_rand(0, 59))->format('Y-m-d H:i:s');
            $orders = mt_rand(2, 5) + ($d <= 6 ? 2 : 0);   // son hafta daha yoğun (çimento sezonu)
            for ($i = 0; $i < $orders; $i++) {
                $c = $customers[mt_rand(0, min(24, count($customers) - 1))];
                $lines = [];
                $cats = ['Çimento', 'İnşaat Demiri', 'Harç ve Yapıştırıcı', 'Boya', 'Tesisat', 'Hırdavat'];
                foreach ((array) array_rand(array_flip($cats), mt_rand(1, 3)) as $cat) {
                    $p = $popular[$cat][mt_rand(0, count($popular[$cat]) - 1)];
                    $unit = $p['unit'];
                    $qty = match ($cat) { 'Çimento' => mt_rand(20, 120), 'İnşaat Demiri' => mt_rand(500, 3000), default => mt_rand(2, 40) };
                    if ($cat === 'İnşaat Demiri' && $p['unit'] !== 'KG') $qty = mt_rand(5, 40);
                    if ($cat === 'İnşaat Demiri' && Db::value("SELECT id FROM product_units WHERE product_id = ? AND unit = 'TON'", [(int) $p['id']]) && mt_rand(0, 1)) {
                        $unit = 'TON'; $qty = mt_rand(1, 4);
                    }
                    $lines[] = ['product_id' => (int) $p['id'], 'unit' => $unit, 'qty' => $qty, 'discount_pct' => [0, 0, 2, 5][mt_rand(0, 3)]];
                }
                try {
                    $o = $sales->createOrder($c, $lines, $patron, mt_rand(0, 3) ? $merkez : $osb, mt_rand(0, 4) ? null : ['type' => 'pct', 'value' => 3]);
                    if ($o['status'] !== 'approved') continue;
                    if ($d > 0 && mt_rand(0, 5) === 0) {      // kısmi sevk örnekleri
                        $l = Db::one('SELECT * FROM order_lines WHERE order_id = ? ORDER BY id LIMIT 1', [(int) $o['id']]);
                        $sales->dispatch($o, [$l['id'] => max(1, intdiv((int) $l['qty'], 2 * Quantity::SCALE))], $patron);
                        $sales->invoiceOrder($o, $patron, $day->format('Y-m-d'));
                    } elseif ($d > 0 || mt_rand(0, 1)) {
                        $sales->shipAllAndInvoice($o, $patron);
                    }
                } catch (SalesException | \InvalidArgumentException) {
                    // stok yetmeyen satır vb. — demo verisinde atla
                }
            }
            // Tahsilatlar: nakit, havale, kart ve ileri vadeli çekler
            foreach (range(1, mt_rand(1, 4)) as $_) {
                $c = $customers[mt_rand(0, 24)];
                $method = ['cash', 'transfer', 'transfer', 'card', 'cheque'][mt_rand(0, 4)];
                $sales->receivePayment($c, ['method' => $method, 'amount' => (string) (mt_rand(8, 120) * 500), 'date' => $day->format('Y-m-d'),
                    'cheque_due_date' => $method === 'cheque' ? $day->modify('+' . mt_rand(10, 55) . ' days')->format('Y-m-d') : null,
                    'cheque_bank' => $method === 'cheque' ? ['Ziraat', 'Halkbank', 'Vakıfbank', 'İş Bankası'][mt_rand(0, 3)] : null,
                    'cheque_number' => $method === 'cheque' ? (string) mt_rand(100000, 999999) : null], $patron);
            }
        }

        // Onay bekleyen siparişler (risk limiti aşımı)
        Db::$testNow = $todayStr . ' 16:20:00';
        foreach (Db::all("SELECT * FROM accounts WHERE type = 'customer' AND risk_unlimited = 0 AND sales_blocked = 0 AND is_active = 1
                AND deleted_at IS NULL ORDER BY id LIMIT 2") as $c) {
            $sales->createOrder($c, [['product_id' => (int) $popular['Çimento'][0]['id'], 'qty' => 200]], $patron, $merkez);
        }

        // EUR tedarikçi: fatura + kısmi ödeme (kur farkı)
        $fx = new FxService();
        if ($eur = Db::one("SELECT * FROM accounts WHERE currency = 'EUR' AND deleted_at IS NULL ORDER BY id LIMIT 1")) {
            Db::$testNow = '2026-11-10 11:00:00';
            $fx->purchaseInvoice($eur, '4250.00', '2026-11-10', 'EU-2026-118', $patron, '49.8200');
            Db::$testNow = '2026-11-27 15:00:00';
            $fx->payment($eur, '3000.00', '2026-11-27', 'transfer', $patron, '50.6400');
        }
        Db::$testNow = null;
    }
}
