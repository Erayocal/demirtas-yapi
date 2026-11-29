<?php

namespace App\Services;

use App\Domain\Receivables\AgingCalculator;
use App\Models\Account;
use Illuminate\Support\Facades\DB;

/**
 * Yaşlandırma ve cari ekstre.
 */
final class ReceivablesService
{
    public function __construct(private readonly AgingCalculator $aging) {}

    /**
     * Tüm müşteriler için yaşlandırma. Her müşterinin borç hareketleri (fatura, açılış, karşılıksız çek)
     * vade tarihine göre sıralanır, alacak hareketleri (tahsilat) FIFO ile en eskiden düşülür.
     * @return array{rows: array, totals: array<string,int>}
     */
    public function agingReport(string $asOf, ?int $salespersonId = null): array
    {
        $tx = DB::table('account_transactions as t')
            ->join('accounts as a', 'a.id', '=', 't.account_id')
            ->where('a.type', 'customer')->whereNull('a.deleted_at')
            ->where('t.date', '<=', $asOf)
            ->when($salespersonId, fn ($q) => $q->where('a.salesperson_id', $salespersonId))
            ->select('t.id', 't.account_id', 't.due_date', 't.debit', 't.credit')
            ->orderBy('t.account_id')->get()->groupBy('account_id');

        $accounts = Account::whereIn('id', $tx->keys())->get()->keyBy('id');
        $rows = [];
        $totals = array_fill_keys(AgingCalculator::BUCKETS, 0) + ['total' => 0, 'advance' => 0];

        foreach ($tx as $accountId => $items) {
            $debits = $items->where('debit', '>', 0)->map(fn ($t) => ['id' => $t->id, 'due_date' => $t->due_date, 'amount' => (int) $t->debit])->values()->all();
            $credits = (int) $items->sum('credit');
            $r = $this->aging->age($debits, $credits, $asOf);
            $open = array_sum($r['buckets']);
            if ($open === 0 && $r['unapplied_credit'] === 0) continue;
            $rows[] = ['account' => $accounts[$accountId], 'buckets' => $r['buckets'], 'total' => $open, 'advance' => $r['unapplied_credit']];
            foreach ($r['buckets'] as $k => $v) $totals[$k] += $v;
            $totals['total'] += $open;
            $totals['advance'] += $r['unapplied_credit'];
        }
        usort($rows, fn ($a, $b) => $b['buckets']['90_plus'] <=> $a['buckets']['90_plus'] ?: $b['total'] <=> $a['total']);
        return ['rows' => $rows, 'totals' => $totals];
    }

    /** Vadesi geçmiş toplam alacak (patron paneli, tek tık). */
    public function overdueTotal(string $asOf): int
    {
        $t = $this->agingReport($asOf)['totals'];
        return $t['total'] - $t['not_due'];
    }

    /**
     * Ekstre: dönem başı devir + dönem hareketleri + yürüyen bakiye.
     * @return array{opening:int, lines: array, closing:int}
     */
    public function statement(Account $account, string $from, string $to): array
    {
        $opening = (int) $account->transactions()->where('date', '<', $from)->sum(DB::raw('debit - credit'));
        $running = $opening;
        $lines = [];
        foreach ($account->transactions()->whereBetween('date', [$from, $to])->orderBy('date')->orderBy('id')->get() as $t) {
            $running += $t->debit - $t->credit;
            $lines[] = ['tx' => $t, 'balance' => $running];
        }
        return ['opening' => $opening, 'lines' => $lines, 'closing' => $running];
    }
}
