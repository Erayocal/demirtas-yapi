<?php

namespace App\Services;

use App\Domain\Receivables\AgingCalculator;
use Illuminate\Support\Facades\DB;

/**
 * Patron paneli metrikleri.
 */
final class DashboardService
{
    public function __construct(private readonly AgingCalculator $aging) {}

    public function daily(string $date): array
    {
        return [
            'sales' => (int) DB::table('invoices')->where('direction', 'sales')->where('status', 'issued')->where('issue_date', $date)->sum('grand_total'),
            'sales_count' => DB::table('invoices')->where('direction', 'sales')->where('status', 'issued')->where('issue_date', $date)->count(),
            'collections' => (int) DB::table('payments')->where('direction', 'in')->where('date', $date)->sum('amount'),
            'collections_by_method' => DB::table('payments')->where('direction', 'in')->where('date', $date)
                ->groupBy('method')->pluck(DB::raw('SUM(amount)'), 'method')->map(fn ($v) => (int) $v)->all(),
            'orders_pending' => DB::table('orders')->where('status', 'pending_approval')->count(),
            'month_sales' => (int) DB::table('invoices')->where('direction', 'sales')->where('status', 'issued')
                ->whereBetween('issue_date', [substr($date, 0, 8) . '01', $date])->sum('grand_total'),
        ];
    }

    /**
     * Ürün bazında kârlılık: ciro = KDV hariç net satış (iskontolar düşülmüş matrah),
     * maliyet = fatura anındaki birim maliyet × miktar. Maliyeti bilinmeyen satırlar ayrıca sayılır.
     */
    public function profitability(string $from, string $to, int $limit = 15): array
    {
        $rows = DB::table('invoice_lines as l')
            ->join('invoices as i', 'i.id', '=', 'l.invoice_id')
            ->join('products as p', 'p.id', '=', 'l.product_id')
            ->where('i.direction', 'sales')->where('i.status', 'issued')
            ->whereBetween('i.issue_date', [$from, $to])
            ->groupBy('p.id', 'p.code', 'p.name')
            ->select('p.id', 'p.code', 'p.name',
                DB::raw('SUM(l.tax_base) as revenue'),
                DB::raw('SUM(CASE WHEN l.unit_cost IS NULL THEN 0 ELSE l.unit_cost * l.qty / 1000 END) as cost'),
                DB::raw('SUM(CASE WHEN l.unit_cost IS NULL THEN 1 ELSE 0 END) as missing_cost'))
            ->get()
            ->map(fn ($r) => [
                'code' => $r->code, 'name' => $r->name, 'revenue' => (int) $r->revenue, 'cost' => (int) round($r->cost),
                'profit' => (int) $r->revenue - (int) round($r->cost),
                'margin' => $r->revenue > 0 ? round(((int) $r->revenue - $r->cost) / $r->revenue * 100, 1) : null,
                'missing_cost' => (int) $r->missing_cost > 0,
            ])->sortByDesc('profit')->values();
        return ['top' => $rows->take($limit)->all(), 'losers' => $rows->where('profit', '<', 0)->values()->all(),
            'total_revenue' => $rows->sum('revenue'), 'total_profit' => $rows->sum('profit')];
    }

    /**
     * Önümüzdeki 30 günün nakit girişi tahmini.
     *  - Portföydeki müşteri çekleri: vade gününde.
     *  - Açık faturalar: tahsilatlar FIFO ile düşüldükten sonra kalan tutar, fatura vadesinde.
     *    (Çekle ödenen fatura FIFO'da kapanmış olduğu için para iki kez sayılmaz; çekin kendisi sayılır.)
     *  - Vadesi zaten geçmiş alacaklar tarihe bağlanamaz; ayrı satırda "tahsil belirsiz" gösterilir.
     * @return array{days: array<string, array{cheques:int, invoices:int}>, overdue:int, total:int, weeks: array}
     */
    public function cashForecast(string $today, int $days = 30): array
    {
        $end = date('Y-m-d', strtotime("$today +$days days"));
        $calendar = [];
        for ($d = $today; $d <= $end; $d = date('Y-m-d', strtotime("$d +1 day"))) $calendar[$d] = ['cheques' => 0, 'invoices' => 0];

        foreach (DB::table('payments')->where('method', 'cheque')->where('direction', 'in')->where('cheque_status', 'portfolio')
                     ->whereBetween('cheque_due_date', [$today, $end])->get(['cheque_due_date', 'amount']) as $c) {
            $calendar[substr($c->cheque_due_date, 0, 10)]['cheques'] += (int) $c->amount;
        }

        $overdue = 0;
        // Kapsam yaşlandırma raporuyla AYNI olmalı (pasif/kapalı cari dahil): aksi halde panelde
        // "vadesi geçen" kartı ile buradaki tutar farklı çıkar. Pasif carinin borcu da alacaktır.
        $tx = DB::table('account_transactions as t')->join('accounts as a', 'a.id', '=', 't.account_id')
            ->where('a.type', 'customer')->whereNull('a.deleted_at')
            ->select('t.id', 't.account_id', 't.due_date', 't.debit', 't.credit')->get()->groupBy('account_id');
        foreach ($tx as $items) {
            $debits = $items->where('debit', '>', 0)->map(fn ($t) => ['id' => $t->id, 'due_date' => substr($t->due_date, 0, 10), 'amount' => (int) $t->debit])->values()->all();
            $r = $this->aging->age($debits, (int) $items->sum('credit'), $today);
            foreach ($r['open_items'] as $item) {
                if ($item['due_date'] < $today) $overdue += $item['remaining'];
                elseif ($item['due_date'] <= $end) $calendar[$item['due_date']]['invoices'] += $item['remaining'];
            }
        }

        $weeks = [];
        $i = 0;
        foreach ($calendar as $d => $v) {
            $w = intdiv($i++, 7);
            $weeks[$w] ??= ['from' => $d, 'to' => $d, 'cheques' => 0, 'invoices' => 0];
            $weeks[$w]['to'] = $d;
            $weeks[$w]['cheques'] += $v['cheques'];
            $weeks[$w]['invoices'] += $v['invoices'];
        }
        $total = array_sum(array_map(fn ($v) => $v['cheques'] + $v['invoices'], $calendar));
        return ['days' => $calendar, 'weeks' => array_values($weeks), 'overdue' => $overdue, 'total' => $total];
    }
}
