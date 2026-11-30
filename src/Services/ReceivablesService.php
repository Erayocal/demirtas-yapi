<?php

namespace App\Services;

use App\Core\Db;
use App\Domain\Receivables\AgingCalculator;

/**
 * Yaşlandırma ve cari ekstre.
 */
final class ReceivablesService
{
    public function __construct(private readonly AgingCalculator $aging = new AgingCalculator()) {}

    /**
     * Tüm müşteriler için yaşlandırma. Her müşterinin borç hareketleri (fatura, açılış, karşılıksız çek)
     * vade tarihine göre sıralanır, alacak hareketleri (tahsilat) FIFO ile en eskiden düşülür.
     * @return array{rows: array, totals: array<string,int>}
     */
    public function agingReport(string $asOf, ?int $salespersonId = null): array
    {
        $sql = "SELECT t.id, t.account_id, t.due_date, t.debit, t.credit FROM account_transactions t
            JOIN accounts a ON a.id = t.account_id
            WHERE a.type = 'customer' AND a.deleted_at IS NULL AND t.date <= ?";
        $p = [$asOf];
        if ($salespersonId) { $sql .= ' AND a.salesperson_id = ?'; $p[] = $salespersonId; }
        $byAccount = [];
        foreach (Db::all($sql . ' ORDER BY t.account_id', $p) as $t) $byAccount[$t['account_id']][] = $t;

        $accounts = [];
        if ($byAccount) {
            $ids = array_keys($byAccount);
            foreach (Db::all('SELECT a.*, u.name AS salesperson_name FROM accounts a LEFT JOIN users u ON u.id = a.salesperson_id
                WHERE a.id IN (' . Db::marks($ids) . ')', $ids) as $a) $accounts[$a['id']] = $a;
        }
        $rows = [];
        $totals = array_fill_keys(AgingCalculator::BUCKETS, 0) + ['total' => 0, 'advance' => 0];
        foreach ($byAccount as $accountId => $items) {
            $r = $this->ageItems($items, $asOf);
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

    /** Bir carinin hareketlerini yaşlandırır (FIFO). */
    public function ageItems(array $items, string $asOf): array
    {
        $debits = [];
        $credits = 0;
        foreach ($items as $t) {
            if ((int) $t['debit'] > 0) $debits[] = ['id' => (int) $t['id'], 'due_date' => substr((string) $t['due_date'], 0, 10), 'amount' => (int) $t['debit']];
            $credits += (int) $t['credit'];
        }
        return $this->aging->age($debits, $credits, $asOf);
    }

    /** Tek cari için yaşlandırma (cari kartı, risk kuralları) */
    public function forAccount(int $accountId, string $asOf): array
    {
        return $this->ageItems(Db::all('SELECT id, due_date, debit, credit FROM account_transactions WHERE account_id = ? AND date <= ?',
            [$accountId, $asOf]), $asOf);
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
    public function statement(array $account, string $from, string $to): array
    {
        $id = (int) $account['id'];
        $opening = Db::int('SELECT COALESCE(SUM(debit - credit), 0) FROM account_transactions WHERE account_id = ? AND date < ?', [$id, $from]);
        $running = $opening;
        $lines = [];
        foreach (Db::all('SELECT * FROM account_transactions WHERE account_id = ? AND date BETWEEN ? AND ? ORDER BY date, id', [$id, $from, $to]) as $t) {
            $running += (int) $t['debit'] - (int) $t['credit'];
            $lines[] = ['tx' => $t, 'balance' => $running];
        }
        return ['opening' => $opening, 'lines' => $lines, 'closing' => $running];
    }
}
