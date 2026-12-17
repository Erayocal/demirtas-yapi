<?php

namespace App\Services;

use App\Core\Db;
use App\Domain\Receivables\AgingCalculator;

/**
 * Patron paneli metrikleri.
 */
final class DashboardService
{
    public function __construct(private readonly AgingCalculator $aging = new AgingCalculator()) {}

    public function daily(string $date): array
    {
        $byMethod = [];
        foreach (Db::all("SELECT method, SUM(amount) AS s FROM payments WHERE direction = 'in' AND date = ? GROUP BY method", [$date]) as $r) {
            $byMethod[$r['method']] = (int) $r['s'];
        }
        return [
            // Net satış: aynı gün kaydedilen iadeler düşülür
            'sales' => Db::int("SELECT COALESCE(SUM(CASE WHEN direction = 'return' THEN -grand_total ELSE grand_total END), 0) FROM invoices
                WHERE direction IN ('sales', 'return') AND status = 'issued' AND issue_date = ?", [$date]),
            'sales_count' => Db::int("SELECT COUNT(*) FROM invoices WHERE direction = 'sales' AND status = 'issued' AND issue_date = ?", [$date]),
            'collections' => Db::int("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE direction = 'in' AND date = ?", [$date]),
            'collections_by_method' => $byMethod,
            'orders_pending' => Db::int("SELECT COUNT(*) FROM orders WHERE status = 'pending_approval'"),
            'month_sales' => Db::int("SELECT COALESCE(SUM(CASE WHEN direction = 'return' THEN -grand_total ELSE grand_total END), 0) FROM invoices
                WHERE direction IN ('sales', 'return') AND status = 'issued'
                AND issue_date BETWEEN ? AND ?", [substr($date, 0, 8) . '01', $date]),
        ];
    }

    /**
     * Ürün bazında kârlılık: ciro = KDV hariç net satış (iskontolar düşülmüş matrah),
     * maliyet = fatura anındaki birim maliyet × miktar. Maliyeti bilinmeyen satırlar ayrıca işaretlenir.
     */
    public function profitability(string $from, string $to, int $limit = 15): array
    {
        $rows = array_map(function ($r) {
            $revenue = (int) $r['revenue'];
            $cost = (int) round((float) $r['cost']);
            return ['code' => $r['code'], 'name' => $r['name'], 'revenue' => $revenue, 'cost' => $cost,
                'profit' => $revenue - $cost, 'margin' => $revenue > 0 ? round(($revenue - $cost) / $revenue * 100, 1) : null,
                'missing_cost' => (int) $r['missing_cost'] > 0];
        }, Db::all("SELECT p.id, p.code, p.name, SUM((CASE WHEN i.direction = 'return' THEN -1 ELSE 1 END) * l.tax_base) AS revenue,
                SUM((CASE WHEN i.direction = 'return' THEN -1 ELSE 1 END) * CASE WHEN l.unit_cost IS NULL THEN 0 ELSE l.unit_cost * l.qty / 1000 END) AS cost,
                SUM(CASE WHEN l.unit_cost IS NULL THEN 1 ELSE 0 END) AS missing_cost
            FROM invoice_lines l JOIN invoices i ON i.id = l.invoice_id JOIN products p ON p.id = l.product_id
            WHERE i.direction IN ('sales', 'return') AND i.status = 'issued' AND i.issue_date BETWEEN ? AND ?
            GROUP BY p.id, p.code, p.name", [$from, $to]));
        usort($rows, fn ($a, $b) => $b['profit'] <=> $a['profit']);
        return ['top' => array_slice($rows, 0, $limit), 'losers' => array_values(array_filter($rows, fn ($r) => $r['profit'] < 0)),
            'total_revenue' => array_sum(array_column($rows, 'revenue')), 'total_profit' => array_sum(array_column($rows, 'profit'))];
    }

    /**
     * Önümüzdeki 30 günün nakit girişi tahmini.
     *  - Portföydeki müşteri çekleri: vade gününde.
     *  - Açık faturalar: tahsilatlar FIFO ile düşüldükten sonra kalan tutar, fatura vadesinde.
     *    (Çekle ödenen fatura FIFO'da kapanmış olduğu için para iki kez sayılmaz; çekin kendisi sayılır.)
     *  - Vadesi zaten geçmiş alacaklar tarihe bağlanamaz; ayrı satırda "tahsil belirsiz" gösterilir.
     */
    public function cashForecast(string $today, int $days = 30): array
    {
        $end = date('Y-m-d', strtotime("$today +$days days"));
        $calendar = [];
        for ($d = $today; $d <= $end; $d = date('Y-m-d', strtotime("$d +1 day"))) $calendar[$d] = ['cheques' => 0, 'invoices' => 0];
        foreach (Db::all("SELECT cheque_due_date, amount FROM payments WHERE method = 'cheque' AND direction = 'in'
                AND cheque_status = 'portfolio' AND cheque_due_date BETWEEN ? AND ?", [$today, $end]) as $c) {
            $calendar[substr($c['cheque_due_date'], 0, 10)]['cheques'] += (int) $c['amount'];
        }
        $overdue = 0;
        // Kapsam yaşlandırma raporuyla AYNI olmalı (pasif/kapalı cari dahil): aksi halde panelde
        // "vadesi geçen" kartı ile buradaki tutar farklı çıkar. Pasif carinin borcu da alacaktır.
        $byAccount = [];
        foreach (Db::all("SELECT t.id, t.account_id, t.due_date, t.debit, t.credit FROM account_transactions t
                JOIN accounts a ON a.id = t.account_id WHERE a.type = 'customer' AND a.deleted_at IS NULL") as $t) {
            $byAccount[$t['account_id']][] = $t;
        }
        $rs = new ReceivablesService($this->aging);
        foreach ($byAccount as $items) {
            foreach ($rs->ageItems($items, $today)['open_items'] as $item) {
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
