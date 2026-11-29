<?php

namespace App\Services\Assistant;

use App\Domain\Receivables\AgingCalculator;
use App\Domain\Support\TrText;
use Illuminate\Database\Connection;

/**
 * Asistanın çağırabileceği fonksiyonların TAM listesi. Hepsi yalnızca okur.
 * Model SQL yazamaz; sadece buradaki fonksiyonları, buradaki parametrelerle çağırabilir.
 * Listede olmayan bir fonksiyon adı (ör. "delete_account") reddedilir.
 * Sonuçlar modele gönderilmeden önce özetlenir (en fazla ~20 satır) — gereksiz veri dışarı çıkmaz.
 */
final class AssistantTools
{
    private Connection $db;
    private string $today;

    public function __construct(Connection $db, ?string $today = null)
    {
        $this->db = $db;
        $this->today = $today ?? now()->toDateString();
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

    private function tl(int $kurus): float { return round($kurus / 100, 2); }
    private function qty(int $milli): float { return round($milli / 1000, 3); }

    private function date(?string $d, int $defaultOffsetDays): string
    {
        if ($d && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4))) return $d;
        return date('Y-m-d', strtotime("{$this->today} {$defaultOffsetDays} days"));
    }

    /** Türkçe büyük/küçük harf ve aksan duyarsız ürün eşleştirme (SQL LIKE "Ç"yi küçültemez). */
    private function matchProducts(string $q): array
    {
        $key = TrText::matchKey($q);
        if ($key === '') return [];
        return $this->db->table('products')->whereNull('deleted_at')->get(['id', 'code', 'name', 'category', 'unit', 'critical_stock'])
            ->filter(fn ($p) => str_contains(TrText::matchKey("{$p->code} {$p->name} {$p->category}"), $key))
            ->keyBy('id')->all();
    }

    private function aging(): array
    {
        $calc = new AgingCalculator();
        $tx = $this->db->table('account_transactions as t')->join('accounts as a', 'a.id', '=', 't.account_id')
            ->where('a.type', 'customer')->whereNull('a.deleted_at')->where('t.date', '<=', $this->today)
            ->select('t.id', 't.account_id', 't.due_date', 't.debit', 't.credit')->get()->groupBy('account_id');
        $totals = array_fill_keys(AgingCalculator::BUCKETS, 0);
        $per = [];
        foreach ($tx as $id => $items) {
            $debits = $items->where('debit', '>', 0)->map(fn ($t) => ['id' => $t->id, 'due_date' => substr($t->due_date, 0, 10), 'amount' => (int) $t->debit])->values()->all();
            $r = $calc->age($debits, (int) $items->sum('credit'), $this->today);
            foreach ($r['buckets'] as $k => $v) $totals[$k] += $v;
            $per[$id] = $r['buckets'];
        }
        return ['totals' => array_map(fn ($v) => $this->tl($v), $totals) + ['toplam_acik_alacak' => $this->tl(array_sum($totals)), 'para_birimi' => 'TL', 'tarih' => $this->today], 'per' => $per];
    }

    private function topDebtors(int $limit): array
    {
        $rows = $this->db->table('accounts as a')->join('account_transactions as t', 't.account_id', '=', 'a.id')
            ->leftJoin('users as u', 'u.id', '=', 'a.salesperson_id')
            ->where('a.type', 'customer')->whereNull('a.deleted_at')
            ->groupBy('a.id', 'a.code', 'a.name', 'a.sales_blocked', 'u.name')
            ->havingRaw('SUM(t.debit - t.credit) > 0')
            ->orderByRaw('SUM(t.debit - t.credit) DESC')->limit($limit)
            ->get(['a.id', 'a.code', 'a.name', 'a.sales_blocked', 'u.name as salesperson', $this->db->raw('SUM(t.debit - t.credit) as balance')]);
        $per = $this->aging()['per'];
        return ['tarih' => $this->today, 'para_birimi' => 'TL', 'musteriler' => $rows->map(fn ($r) => [
            'kod' => $r->code, 'unvan' => $r->name, 'bakiye' => $this->tl((int) $r->balance),
            'vadesi_gecen' => $this->tl(array_sum($per[$r->id] ?? []) - ($per[$r->id]['not_due'] ?? 0)),
            'satisci' => $r->salesperson, 'satisa_bloke' => (bool) $r->sales_blocked,
        ])->all()];
    }

    private function periodSales(array $productIds, string $from, string $to): array
    {
        $r = $this->db->table('invoice_lines as l')->join('invoices as i', 'i.id', '=', 'l.invoice_id')
            ->where('i.direction', 'sales')->where('i.status', 'issued')->whereBetween('i.issue_date', [$from, $to])
            ->whereIn('l.product_id', $productIds ?: [0])
            ->groupBy('l.product_id', 'l.unit')->get(['l.product_id', 'l.unit', $this->db->raw('SUM(l.qty) as qty'), $this->db->raw('SUM(l.tax_base) as revenue')]);
        return ['revenue' => (int) $r->sum('revenue'), 'lines' => $r];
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
            foreach ($lines as $l) $o[$l->unit] = ($o[$l->unit] ?? 0) + $this->qty((int) $l->qty);
            return $o;
        };
        $change = $prev['revenue'] > 0 ? round(($cur['revenue'] - $prev['revenue']) / $prev['revenue'] * 100, 1) : null;
        return [
            'eslesen_urun_sayisi' => count($ids), 'ornek_urunler' => array_slice(array_map(fn ($p) => $p->name, $products), 0, 5),
            'son_donem' => ['tarih' => "$curFrom / {$this->today}", 'net_satis_tl' => $this->tl($cur['revenue']), 'miktar' => $qtyByUnit($cur['lines'])],
            'onceki_donem' => ['tarih' => "$prevFrom / $prevTo", 'net_satis_tl' => $this->tl($prev['revenue']), 'miktar' => $qtyByUnit($prev['lines'])],
            'degisim_yuzde' => $change, 'not' => 'Net satış = KDV hariç, iskontolar düşülmüş tutar',
        ];
    }

    private function salesSummary(string $from, string $to): array
    {
        $inv = $this->db->table('invoices')->where('direction', 'sales')->where('status', 'issued')->whereBetween('issue_date', [$from, $to]);
        return [
            'donem' => "$from / $to", 'fatura_sayisi' => (clone $inv)->count(),
            'satis_kdv_dahil_tl' => $this->tl((int) (clone $inv)->sum('grand_total')), 'satis_kdv_haric_tl' => $this->tl((int) (clone $inv)->sum('tax_base_total')),
            'tahsilat_tl' => $this->tl((int) $this->db->table('payments')->where('direction', 'in')->whereBetween('date', [$from, $to])->sum('amount')),
        ];
    }

    private function topProducts(string $from, string $to, string $by, int $limit): array
    {
        $rows = $this->db->table('invoice_lines as l')->join('invoices as i', 'i.id', '=', 'l.invoice_id')->join('products as p', 'p.id', '=', 'l.product_id')
            ->where('i.direction', 'sales')->where('i.status', 'issued')->whereBetween('i.issue_date', [$from, $to])
            ->groupBy('p.id', 'p.code', 'p.name')
            ->get(['p.code', 'p.name', $this->db->raw('SUM(l.tax_base) as revenue'),
                $this->db->raw('SUM(CASE WHEN l.unit_cost IS NULL THEN 0 ELSE l.tax_base - l.unit_cost * l.qty / 1000 END) as profit')])
            ->sortByDesc($by)->take($limit)->values();
        return ['donem' => "$from / $to", 'siralama' => $by, 'urunler' => $rows->map(fn ($r) => [
            'kod' => $r->code, 'ad' => $r->name, 'net_satis_tl' => $this->tl((int) $r->revenue), 'kar_tl' => $this->tl((int) round($r->profit)),
        ])->all()];
    }

    private function stockStatus(string $q): array
    {
        $products = array_slice($this->matchProducts($q), 0, 20, true);
        if (!$products) return ['error' => "\"$q\" ile eşleşen ürün bulunamadı"];
        $wh = $this->db->table('warehouses')->pluck('code', 'id');
        $lv = $this->db->table('stock_movements')->whereIn('product_id', array_keys($products))->groupBy('product_id', 'warehouse_id')
            ->get(['product_id', 'warehouse_id', $this->db->raw('SUM(qty) as qty')])->groupBy('product_id');
        return ['urunler' => array_values(array_map(function ($p) use ($lv, $wh) {
            $depolar = [];
            foreach ($lv[$p->id] ?? [] as $r) $depolar[$wh[$r->warehouse_id]] = $this->qty((int) $r->qty);
            $tot = (int) collect($lv[$p->id] ?? [])->sum('qty');
            return ['kod' => $p->code, 'ad' => $p->name, 'birim' => $p->unit, 'depolar' => $depolar, 'toplam' => $this->qty($tot),
                'kritik_seviye' => $p->critical_stock !== null ? $this->qty((int) $p->critical_stock) : null,
                'kritik_mi' => $p->critical_stock !== null && $tot <= $p->critical_stock];
        }, $products))];
    }

    private function criticalStock(int $limit): array
    {
        $tot = $this->db->table('stock_movements')->select('product_id', $this->db->raw('SUM(qty) as total'))->groupBy('product_id');
        $rows = $this->db->table('products as p')->leftJoinSub($tot, 's', 's.product_id', '=', 'p.id')->whereNull('p.deleted_at')
            ->whereNotNull('p.critical_stock')->whereRaw('COALESCE(s.total, 0) <= p.critical_stock')
            ->orderByRaw('COALESCE(s.total, 0) - p.critical_stock')->limit($limit)
            ->get(['p.code', 'p.name', 'p.unit', 'p.critical_stock', $this->db->raw('COALESCE(s.total, 0) as total')]);
        return ['urunler' => $rows->map(fn ($r) => ['kod' => $r->code, 'ad' => $r->name, 'stok' => $this->qty((int) $r->total), 'kritik' => $this->qty((int) $r->critical_stock), 'birim' => $r->unit])->all()];
    }

    private function customerSummary(string $name): array
    {
        $key = TrText::matchKey($name);
        if ($key === '') return ['error' => 'Cari adı boş'];
        $acc = $this->db->table('accounts')->whereNull('deleted_at')->get()
            ->filter(fn ($a) => $a->code === trim($name) || str_contains(TrText::matchKey($a->name), $key))->take(3);
        if ($acc->isEmpty()) return ['error' => "\"$name\" ile eşleşen cari bulunamadı"];
        $per = $this->aging()['per'];
        return ['cariler' => $acc->map(function ($a) use ($per) {
            $bal = (int) $this->db->table('account_transactions')->where('account_id', $a->id)->sum($this->db->raw('debit - credit'));
            $last = $this->db->table('account_transactions')->where('account_id', $a->id)->orderByDesc('date')->orderByDesc('id')->limit(5)
                ->get(['date', 'description', 'debit', 'credit'])->map(fn ($t) => ['tarih' => substr($t->date, 0, 10), 'aciklama' => $t->description,
                    'borc' => $this->tl((int) $t->debit), 'alacak' => $this->tl((int) $t->credit)])->all();
            return ['kod' => $a->code, 'unvan' => $a->name, 'tip' => $a->type === 'customer' ? 'müşteri' : 'tedarikçi',
                'bakiye_tl' => $this->tl($bal), 'bakiye_yonu' => $bal > 0 ? 'bize borçlu' : ($bal < 0 ? 'biz borçluyuz' : 'kapalı'),
                'risk_limiti_tl' => $a->risk_unlimited ? 'limitsiz' : ($a->risk_limit !== null ? $this->tl((int) $a->risk_limit) : null),
                'vadesi_gecen_tl' => isset($per[$a->id]) ? $this->tl(array_sum($per[$a->id]) - $per[$a->id]['not_due']) : 0,
                'satisa_bloke' => (bool) $a->sales_blocked, 'aktif' => (bool) $a->is_active, 'son_hareketler' => $last];
        })->values()->all()];
    }

    private function cashForecast(): array
    {
        $end = date('Y-m-d', strtotime("{$this->today} +30 days"));
        $cheques = (int) $this->db->table('payments')->where('method', 'cheque')->where('direction', 'in')->where('cheque_status', 'portfolio')
            ->whereBetween('cheque_due_date', [$this->today, $end])->sum('amount');
        $calc = new AgingCalculator();
        $invoices = 0;
        $overdue = 0;
        $tx = $this->db->table('account_transactions as t')->join('accounts as a', 'a.id', '=', 't.account_id')
            ->where('a.type', 'customer')->whereNull('a.deleted_at')->select('t.id', 't.account_id', 't.due_date', 't.debit', 't.credit')->get()->groupBy('account_id');
        foreach ($tx as $items) {
            $debits = $items->where('debit', '>', 0)->map(fn ($t) => ['id' => $t->id, 'due_date' => substr($t->due_date, 0, 10), 'amount' => (int) $t->debit])->values()->all();
            foreach ($calc->age($debits, (int) $items->sum('credit'), $this->today)['open_items'] as $i) {
                if ($i['due_date'] < $this->today) $overdue += $i['remaining'];
                elseif ($i['due_date'] <= $end) $invoices += $i['remaining'];
            }
        }
        return ['donem' => "{$this->today} / $end", 'cek_vadeleri_tl' => $this->tl($cheques), 'vadesi_gelen_faturalar_tl' => $this->tl($invoices),
            'toplam_beklenen_tl' => $this->tl($cheques + $invoices), 'tahmine_dahil_edilmeyen_vadesi_gecmis_tl' => $this->tl($overdue)];
    }
}
