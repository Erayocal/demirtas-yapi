<?php

namespace App\Services\Assistant;

use App\Domain\Receivables\AgingCalculator;
use App\Domain\Support\TrText;
use PDO;

/**
 * Asistanın çağırabileceği fonksiyonların TAM listesi. Hepsi yalnızca okur.
 * Model SQL yazamaz; sadece buradaki fonksiyonları, buradaki parametrelerle çağırabilir.
 * Listede olmayan bir fonksiyon adı (ör. "delete_account") reddedilir.
 * Sonuçlar modele gönderilmeden önce özetlenir (en fazla ~20 satır) — gereksiz veri dışarı çıkmaz.
 */
final class AssistantTools
{
    private PDO $db;
    private string $today;

    /** @param PDO $db asistanın ayrı (salt okunur) veritabanı bağlantısı */
    public function __construct(PDO $db, ?string $today = null)
    {
        $this->db = $db;
        $this->today = $today ?? date('Y-m-d');
    }

    public static function declarations(): array
    {
        $limit = ['type' => 'integer', 'description' => 'Kaç kayıt (1-20, varsayılan 5)'];
        $date = fn ($d) => ['type' => 'string', 'description' => "$d (YYYY-AA-GG)"];
        return [
            ['name' => 'top_debtors', 'description' => 'Bize en çok borcu olan müşteriler (güncel bakiye, vadesi geçen kısım, satışçı).',
                'parameters' => ['type' => 'object', 'properties' => ['limit' => $limit]]],
            ['name' => 'receivables_aging', 'description' => 'Toplam alacak yaşlandırması: vadesi gelmemiş, 0-30, 31-60, 61-90, 90+ gün.',
                'parameters' => ['type' => 'object', 'properties' => (object) []]],
            ['name' => 'sales_comparison', 'description' => 'Bir ürün veya kategorinin (ör. "çimento", "demir") son dönem satışını önceki dönemle karşılaştırır. period=week: son 7 gün vs önceki 7 gün; month: son 30 gün vs önceki 30 gün.',
                'parameters' => ['type' => 'object', 'properties' => [
                    'query' => ['type' => 'string', 'description' => 'Ürün adı, kodu veya kategori'],
                    'period' => ['type' => 'string', 'enum' => ['week', 'month']]], 'required' => ['query', 'period']]],
            ['name' => 'sales_summary', 'description' => 'İki tarih arası toplam satış (fatura), tahsilat ve fatura sayısı.',
                'parameters' => ['type' => 'object', 'properties' => ['from' => $date('Başlangıç'), 'to' => $date('Bitiş')], 'required' => ['from', 'to']]],
            ['name' => 'top_products', 'description' => 'İki tarih arası en çok satan veya en kârlı ürünler.',
                'parameters' => ['type' => 'object', 'properties' => ['from' => $date('Başlangıç'), 'to' => $date('Bitiş'),
                    'order_by' => ['type' => 'string', 'enum' => ['revenue', 'profit']], 'limit' => $limit], 'required' => ['from', 'to']]],
            ['name' => 'stock_status', 'description' => 'Ürün(ler)in depo bazında güncel stoğu ve kritik seviye durumu.',
                'parameters' => ['type' => 'object', 'properties' => ['query' => ['type' => 'string', 'description' => 'Ürün adı, kodu veya kategori']], 'required' => ['query']]],
            ['name' => 'critical_stock', 'description' => 'Kritik seviyenin altına düşmüş ürünler.',
                'parameters' => ['type' => 'object', 'properties' => ['limit' => $limit]]],
            ['name' => 'customer_summary', 'description' => 'Bir carinin bakiyesi, risk limiti, vadesi geçen borcu, durumu ve son hareketleri.',
                'parameters' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string', 'description' => 'Ünvanın bir kısmı veya cari kodu']], 'required' => ['name']]],
            ['name' => 'cash_forecast', 'description' => 'Önümüzdeki 30 günün beklenen nakit girişi (çek vadeleri + vadesi gelen açık faturalar).',
                'parameters' => ['type' => 'object', 'properties' => (object) []]],
        ];
    }

    public static function names(): array
    {
        return array_column(self::declarations(), 'name');
    }

    public function call(string $name, array $args): array
    {
        if (!in_array($name, self::names(), true)) {
            return ['error' => "Bilinmeyen veya izin verilmeyen işlem: $name. Asistan yalnızca veri okuyabilir."];
        }
        $limit = max(1, min(20, (int) ($args['limit'] ?? 5)));
        return match ($name) {
            'top_debtors' => $this->topDebtors($limit),
            'receivables_aging' => $this->aging()['totals'],
            'sales_comparison' => $this->salesComparison((string) ($args['query'] ?? ''), ($args['period'] ?? 'week') === 'month' ? 30 : 7),
            'sales_summary' => $this->salesSummary($this->date($args['from'] ?? null, -30), $this->date($args['to'] ?? null, 0)),
            'top_products' => $this->topProducts($this->date($args['from'] ?? null, -30), $this->date($args['to'] ?? null, 0), ($args['order_by'] ?? 'revenue') === 'profit' ? 'profit' : 'revenue', $limit),
            'stock_status' => $this->stockStatus((string) ($args['query'] ?? '')),
            'critical_stock' => $this->criticalStock($limit),
            'customer_summary' => $this->customerSummary((string) ($args['name'] ?? '')),
            'cash_forecast' => $this->cashForecast(),
        };
    }

    // --------------------------------------------------------------------------------

    private function q(string $sql, array $p = []): array
    {
        $st = $this->db->prepare($sql);
        $st->execute($p);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    private function v(string $sql, array $p = []): int
    {
        $st = $this->db->prepare($sql);
        $st->execute($p);
        return (int) ($st->fetchColumn() ?: 0);
    }

    private function tl(int $kurus): float { return round($kurus / 100, 2); }
    private function qty(int $milli): float { return round($milli / 1000, 3); }

    private function date(?string $d, int $defaultOffsetDays): string
    {
        if ($d && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4))) return $d;
        return date('Y-m-d', strtotime("{$this->today} {$defaultOffsetDays} days"));
    }

    private static function marks(array $ids): string { return implode(',', array_fill(0, max(1, count($ids)), '?')); }

    /** Türkçe büyük/küçük harf ve aksan duyarsız ürün eşleştirme (SQL LIKE "Ç"yi küçültemez). */
    private function matchProducts(string $q): array
    {
        $key = TrText::matchKey($q);
        if ($key === '') return [];
        $out = [];
        foreach ($this->q('SELECT id, code, name, category, unit, critical_stock FROM products WHERE deleted_at IS NULL') as $p) {
            if (str_contains(TrText::matchKey("{$p['code']} {$p['name']} {$p['category']}"), $key)) $out[(int) $p['id']] = $p;
        }
        return $out;
    }

    /** Müşteri hareketleri (cari bazında gruplu) */
    private function customerItems(bool $untilToday): array
    {
        $by = [];
        foreach ($this->q("SELECT t.id, t.account_id, t.due_date, t.debit, t.credit FROM account_transactions t
                JOIN accounts a ON a.id = t.account_id WHERE a.type = 'customer' AND a.deleted_at IS NULL"
                . ($untilToday ? ' AND t.date <= ?' : ''), $untilToday ? [$this->today] : []) as $t) {
            $by[(int) $t['account_id']][] = $t;
        }
        return $by;
    }

    private function ageItems(array $items): array
    {
        $debits = [];
        $credits = 0;
        foreach ($items as $t) {
            if ((int) $t['debit'] > 0) $debits[] = ['id' => (int) $t['id'], 'due_date' => substr((string) $t['due_date'], 0, 10), 'amount' => (int) $t['debit']];
            $credits += (int) $t['credit'];
        }
        return (new AgingCalculator())->age($debits, $credits, $this->today);
    }

    private function aging(): array
    {
        $totals = array_fill_keys(AgingCalculator::BUCKETS, 0);
        $per = [];
        foreach ($this->customerItems(true) as $id => $items) {
            $r = $this->ageItems($items);
            foreach ($r['buckets'] as $k => $v) $totals[$k] += $v;
            $per[$id] = $r['buckets'];
        }
        return ['totals' => array_map(fn ($v) => $this->tl($v), $totals) + ['toplam_acik_alacak' => $this->tl(array_sum($totals)), 'para_birimi' => 'TL', 'tarih' => $this->today], 'per' => $per];
    }

    private function topDebtors(int $limit): array
    {
        $rows = $this->q("SELECT a.id, a.code, a.name, a.sales_blocked, u.name AS salesperson, SUM(t.debit - t.credit) AS balance
            FROM accounts a JOIN account_transactions t ON t.account_id = a.id LEFT JOIN users u ON u.id = a.salesperson_id
            WHERE a.type = 'customer' AND a.deleted_at IS NULL
            GROUP BY a.id, a.code, a.name, a.sales_blocked, u.name HAVING SUM(t.debit - t.credit) > 0
            ORDER BY SUM(t.debit - t.credit) DESC LIMIT $limit");
        $per = $this->aging()['per'];
        return ['tarih' => $this->today, 'para_birimi' => 'TL', 'musteriler' => array_map(fn ($r) => [
            'kod' => $r['code'], 'unvan' => $r['name'], 'bakiye' => $this->tl((int) $r['balance']),
            'vadesi_gecen' => $this->tl(array_sum($per[$r['id']] ?? []) - ($per[$r['id']]['not_due'] ?? 0)),
            'satisci' => $r['salesperson'], 'satisa_bloke' => (bool) $r['sales_blocked'],
        ], $rows)];
    }

    private function periodSales(array $productIds, string $from, string $to): array
    {
        $ids = $productIds ?: [0];
        // İadeler eksi sayılır (net satış)
        $r = $this->q("SELECT l.product_id, l.unit, SUM((CASE WHEN i.direction = 'return' THEN -1 ELSE 1 END) * l.qty) AS qty, SUM((CASE WHEN i.direction = 'return' THEN -1 ELSE 1 END) * l.tax_base) AS revenue
            FROM invoice_lines l JOIN invoices i ON i.id = l.invoice_id
            WHERE i.direction IN ('sales', 'return') AND i.status = 'issued' AND i.issue_date BETWEEN ? AND ? AND l.product_id IN (" . self::marks($ids) . ')
            GROUP BY l.product_id, l.unit', [$from, $to, ...$ids]);
        return ['revenue' => array_sum(array_map(fn ($x) => (int) $x['revenue'], $r)), 'lines' => $r];
    }

    private function salesComparison(string $q, int $days): array
    {
        $products = $this->matchProducts($q);
        if (!$products) return ['error' => "\"$q\" ile eşleşen ürün bulunamadı"];
        $ids = array_keys($products);
        $curFrom = date('Y-m-d', strtotime("{$this->today} -" . ($days - 1) . ' days'));
        $prevTo = date('Y-m-d', strtotime("$curFrom -1 day"));
        $prevFrom = date('Y-m-d', strtotime("$prevTo -" . ($days - 1) . ' days'));
        $cur = $this->periodSales($ids, $curFrom, $this->today);
        $prev = $this->periodSales($ids, $prevFrom, $prevTo);
        $qtyByUnit = function ($lines) {
            $o = [];
            foreach ($lines as $l) $o[$l['unit']] = ($o[$l['unit']] ?? 0) + $this->qty((int) $l['qty']);
            return $o;
        };
        $change = $prev['revenue'] > 0 ? round(($cur['revenue'] - $prev['revenue']) / $prev['revenue'] * 100, 1) : null;
        return [
            'eslesen_urun_sayisi' => count($ids), 'ornek_urunler' => array_slice(array_column($products, 'name'), 0, 5),
            'son_donem' => ['tarih' => "$curFrom / {$this->today}", 'net_satis_tl' => $this->tl($cur['revenue']), 'miktar' => $qtyByUnit($cur['lines'])],
            'onceki_donem' => ['tarih' => "$prevFrom / $prevTo", 'net_satis_tl' => $this->tl($prev['revenue']), 'miktar' => $qtyByUnit($prev['lines'])],
            'degisim_yuzde' => $change, 'not' => 'Net satış = KDV hariç, iskontolar düşülmüş tutar',
        ];
    }

    private function salesSummary(string $from, string $to): array
    {
        $w = "FROM invoices WHERE direction = 'sales' AND status = 'issued' AND issue_date BETWEEN ? AND ?";
        $n = "FROM invoices WHERE direction IN ('sales', 'return') AND status = 'issued' AND issue_date BETWEEN ? AND ?";
        $sg = "CASE WHEN direction = 'return' THEN -1 ELSE 1 END";
        return [
            'donem' => "$from / $to", 'fatura_sayisi' => $this->v("SELECT COUNT(*) $w", [$from, $to]),
            'satis_kdv_dahil_tl' => $this->tl($this->v("SELECT COALESCE(SUM($sg * grand_total), 0) $n", [$from, $to])),
            'satis_kdv_haric_tl' => $this->tl($this->v("SELECT COALESCE(SUM($sg * tax_base_total), 0) $n", [$from, $to])),
            'iade_kdv_dahil_tl' => $this->tl($this->v("SELECT COALESCE(SUM(grand_total), 0) FROM invoices WHERE direction = 'return' AND issue_date BETWEEN ? AND ?", [$from, $to])),
            'tahsilat_tl' => $this->tl($this->v("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE direction = 'in' AND date BETWEEN ? AND ?", [$from, $to])),
        ];
    }

    private function topProducts(string $from, string $to, string $by, int $limit): array
    {
        $rows = $this->q("SELECT p.code, p.name, SUM((CASE WHEN i.direction = 'return' THEN -1 ELSE 1 END) * l.tax_base) AS revenue,
                SUM((CASE WHEN i.direction = 'return' THEN -1 ELSE 1 END) * CASE WHEN l.unit_cost IS NULL THEN 0 ELSE l.tax_base - l.unit_cost * l.qty / 1000 END) AS profit
            FROM invoice_lines l JOIN invoices i ON i.id = l.invoice_id JOIN products p ON p.id = l.product_id
            WHERE i.direction IN ('sales', 'return') AND i.status = 'issued' AND i.issue_date BETWEEN ? AND ?
            GROUP BY p.id, p.code, p.name", [$from, $to]);
        usort($rows, fn ($a, $b) => (float) $b[$by] <=> (float) $a[$by]);
        return ['donem' => "$from / $to", 'siralama' => $by, 'urunler' => array_map(fn ($r) => [
            'kod' => $r['code'], 'ad' => $r['name'], 'net_satis_tl' => $this->tl((int) $r['revenue']), 'kar_tl' => $this->tl((int) round((float) $r['profit'])),
        ], array_slice($rows, 0, $limit))];
    }

    private function stockStatus(string $q): array
    {
        $products = array_slice($this->matchProducts($q), 0, 20, true);
        if (!$products) return ['error' => "\"$q\" ile eşleşen ürün bulunamadı"];
        $wh = array_column($this->q('SELECT id, code FROM warehouses'), 'code', 'id');
        $ids = array_keys($products);
        $lv = [];
        foreach ($this->q('SELECT product_id, warehouse_id, SUM(qty) AS qty FROM stock_movements WHERE product_id IN (' . self::marks($ids) . ')
                GROUP BY product_id, warehouse_id', $ids) as $r) $lv[(int) $r['product_id']][] = $r;
        return ['urunler' => array_values(array_map(function ($p) use ($lv, $wh) {
            $depolar = [];
            $tot = 0;
            foreach ($lv[(int) $p['id']] ?? [] as $r) {
                $depolar[$wh[$r['warehouse_id']]] = $this->qty((int) $r['qty']);
                $tot += (int) $r['qty'];
            }
            return ['kod' => $p['code'], 'ad' => $p['name'], 'birim' => $p['unit'], 'depolar' => $depolar, 'toplam' => $this->qty($tot),
                'kritik_seviye' => $p['critical_stock'] !== null ? $this->qty((int) $p['critical_stock']) : null,
                'kritik_mi' => $p['critical_stock'] !== null && $tot <= (int) $p['critical_stock']];
        }, $products))];
    }

    private function criticalStock(int $limit): array
    {
        $rows = $this->q("SELECT p.code, p.name, p.unit, p.critical_stock, COALESCE(s.total, 0) AS total FROM products p
            LEFT JOIN (SELECT product_id, SUM(qty) AS total FROM stock_movements GROUP BY product_id) s ON s.product_id = p.id
            WHERE p.deleted_at IS NULL AND p.critical_stock IS NOT NULL AND COALESCE(s.total, 0) <= p.critical_stock
            ORDER BY COALESCE(s.total, 0) - p.critical_stock LIMIT $limit");
        return ['urunler' => array_map(fn ($r) => ['kod' => $r['code'], 'ad' => $r['name'], 'stok' => $this->qty((int) $r['total']),
            'kritik' => $this->qty((int) $r['critical_stock']), 'birim' => $r['unit']], $rows)];
    }

    private function customerSummary(string $name): array
    {
        $key = TrText::matchKey($name);
        if ($key === '') return ['error' => 'Cari adı boş'];
        $acc = array_slice(array_values(array_filter($this->q('SELECT * FROM accounts WHERE deleted_at IS NULL'),
            fn ($a) => $a['code'] === trim($name) || str_contains(TrText::matchKey($a['name']), $key))), 0, 3);
        if (!$acc) return ['error' => "\"$name\" ile eşleşen cari bulunamadı"];
        $per = $this->aging()['per'];
        return ['cariler' => array_map(function ($a) use ($per) {
            $id = (int) $a['id'];
            $bal = $this->v('SELECT COALESCE(SUM(debit - credit), 0) FROM account_transactions WHERE account_id = ?', [$id]);
            $last = array_map(fn ($t) => ['tarih' => substr((string) $t['date'], 0, 10), 'aciklama' => $t['description'],
                'borc' => $this->tl((int) $t['debit']), 'alacak' => $this->tl((int) $t['credit'])],
                $this->q('SELECT date, description, debit, credit FROM account_transactions WHERE account_id = ? ORDER BY date DESC, id DESC LIMIT 5', [$id]));
            return ['kod' => $a['code'], 'unvan' => $a['name'], 'tip' => $a['type'] === 'customer' ? 'müşteri' : 'tedarikçi',
                'bakiye_tl' => $this->tl($bal), 'bakiye_yonu' => $bal > 0 ? 'bize borçlu' : ($bal < 0 ? 'biz borçluyuz' : 'kapalı'),
                'risk_limiti_tl' => $a['risk_unlimited'] ? 'limitsiz' : ($a['risk_limit'] !== null ? $this->tl((int) $a['risk_limit']) : null),
                'vadesi_gecen_tl' => isset($per[$id]) ? $this->tl(array_sum($per[$id]) - $per[$id]['not_due']) : 0,
                'satisa_bloke' => (bool) $a['sales_blocked'], 'aktif' => (bool) $a['is_active'], 'son_hareketler' => $last];
        }, $acc)];
    }

    private function cashForecast(): array
    {
        $end = date('Y-m-d', strtotime("{$this->today} +30 days"));
        $cheques = $this->v("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE method = 'cheque' AND direction = 'in'
            AND cheque_status = 'portfolio' AND cheque_due_date BETWEEN ? AND ?", [$this->today, $end]);
        $invoices = 0;
        $overdue = 0;
        foreach ($this->customerItems(false) as $items) {
            foreach ($this->ageItems($items)['open_items'] as $i) {
                if ($i['due_date'] < $this->today) $overdue += $i['remaining'];
                elseif ($i['due_date'] <= $end) $invoices += $i['remaining'];
            }
        }
        return ['donem' => "{$this->today} / $end", 'cek_vadeleri_tl' => $this->tl($cheques), 'vadesi_gelen_faturalar_tl' => $this->tl($invoices),
            'toplam_beklenen_tl' => $this->tl($cheques + $invoices), 'tahmine_dahil_edilmeyen_vadesi_gecmis_tl' => $this->tl($overdue)];
    }
}
