<?php

namespace App\Services;

use App\Core\Db;
use App\Domain\Support\Money;
use App\Models\Account;

/**
 * Dövizli (EUR) tedarikçi işlemleri ve otomatik kur farkı.
 *
 * Her EUR alış faturası bir "lot"tur: EUR tutarı + o günün TCMB kuru.
 * EUR ödeme yapıldığında ödenen EUR, en eski lottan başlanarak kapatılır (FIFO).
 * Kapatılan kısmın defterdeki TL değeri (lot kurlarıyla) ile ödenen TL arasındaki fark
 * KUR FARKI hareketi olarak cariye işlenir. Böylece EUR bakiye sıfırlandığında TL bakiye de sıfırlanır;
 * muhasebecinin elle kur farkı hesaplaması ortadan kalkar.
 *
 * İşaret: fx_amount ve TL tutarları cari açısından "borç − alacak" yönündedir.
 * Tedarikçi faturası cariyi alacaklandırır (fx_amount < 0), ödeme borçlandırır (fx_amount > 0).
 */
final class FxService
{
    public function __construct(private readonly ExchangeRateService $rates = new ExchangeRateService()) {}

    public function rate(string $currency, string $date): string
    {
        return $this->rates->rateOn($currency, $date)
            ?? throw new SalesException("$date için TCMB $currency kuru alınamadı (TCMB servisine erişilemiyor olabilir). Lütfen daha sonra tekrar deneyin.");
    }

    /** EUR tutarı (sent) × kur -> kuruş */
    public static function toTry(int $fxCents, string $rate): int
    {
        return Money::divRound($fxCents * (int) round((float) $rate * 1_000_000), 1_000_000);
    }

    public function purchaseInvoice(array $supplier, string $amount, string $date, string $documentNo, array $by, ?string $rate = null): array
    {
        $this->assertFxSupplier($supplier);
        $fx = Money::toKurus($amount);
        if ($fx <= 0) throw new SalesException('Tutar pozitif olmalı');
        if ($fx > 100_000_000_00) throw new SalesException('Tutar çok büyük, lütfen kontrol edin');
        $documentNo = trim($documentNo);
        if (Db::value("SELECT id FROM account_transactions WHERE account_id = ? AND type = 'purchase_invoice' AND description = ?",
            [(int) $supplier['id'], "Alış faturası $documentNo"])) {
            throw new SalesException("$documentNo numaralı alış faturası bu tedarikçiye zaten işlenmiş");
        }
        $rate ??= $this->rate($supplier['currency'], $date);
        $tl = self::toTry($fx, $rate);
        $id = Db::insert('account_transactions', [
            'account_id' => (int) $supplier['id'], 'date' => $date,
            'due_date' => date('Y-m-d', strtotime("$date +" . (int) $supplier['payment_term_days'] . ' days')),
            'type' => 'purchase_invoice', 'description' => "Alış faturası $documentNo",
            'debit' => 0, 'credit' => $tl, 'currency' => $supplier['currency'], 'fx_amount' => -$fx, 'fx_rate' => $rate,
            'user_id' => (int) $by['id'],
        ]);
        return Db::find('account_transactions', $id);
    }

    /**
     * Tedarikçiye EUR ödeme + otomatik kur farkı.
     * @return array{payment: array, fx_difference: int, matched: array}
     */
    public function payment(array $supplier, string $amount, string $date, string $method, array $by, ?string $rate = null): array
    {
        $this->assertFxSupplier($supplier);
        $fx = Money::toKurus($amount);
        if ($fx <= 0) throw new SalesException('Tutar pozitif olmalı');
        if (!in_array($method, ['cash', 'transfer'], true)) throw new SalesException('Geçersiz ödeme şekli');
        $rate ??= $this->rate($supplier['currency'], $date);

        return Db::transaction(function () use ($supplier, $fx, $date, $method, $by, $rate) {
            Db::find('accounts', (int) $supplier['id'], true);
            $openFx = -Account::fxBalance($supplier);
            if ($fx > $openFx) {
                throw new SalesException('Ödeme tutarı açık EUR borcunu (' . Money::format($openFx) . " {$supplier['currency']}) aşıyor");
            }
            [$bookTl, $matched] = $this->fifoCost($supplier, $fx);
            $paidTl = self::toTry($fx, $rate);
            $number = DocumentNumber::formatted('payment_out', 'ODM', (int) substr($date, 0, 4));
            $paymentId = Db::insert('payments', [
                'number' => $number, 'account_id' => (int) $supplier['id'], 'direction' => 'out', 'method' => $method, 'date' => $date,
                'amount' => $paidTl, 'currency' => $supplier['currency'], 'fx_amount' => $fx, 'fx_rate' => $rate,
                'description' => 'Tedarikçi ödemesi', 'user_id' => (int) $by['id'],
            ]);
            Db::insert('account_transactions', [
                'account_id' => (int) $supplier['id'], 'date' => $date, 'due_date' => $date, 'type' => 'payment_out',
                'document_type' => 'payment', 'document_id' => $paymentId,
                'description' => "Ödeme $number (" . Money::format($fx) . " {$supplier['currency']} × $rate)",
                'debit' => $paidTl, 'credit' => 0, 'currency' => $supplier['currency'], 'fx_amount' => $fx, 'fx_rate' => $rate,
                'user_id' => (int) $by['id'],
            ]);
            // Fark: ödenen TL > defter TL ise kur farkı gideri (borç TL'de arttı) -> cariyi alacaklandır
            $diff = $paidTl - $bookTl;
            if ($diff !== 0) {
                Db::insert('account_transactions', [
                    'account_id' => (int) $supplier['id'], 'date' => $date, 'due_date' => $date, 'type' => 'fx_difference',
                    'document_type' => 'payment', 'document_id' => $paymentId,
                    'description' => ($diff > 0 ? 'Kur farkı gideri' : 'Kur farkı geliri') . " ($number; defter kuru ort. "
                        . number_format($bookTl / max(1, $fx), 4, ',', '.') . " → $rate)",
                    'debit' => max(-$diff, 0), 'credit' => max($diff, 0), 'currency' => $supplier['currency'], 'fx_amount' => 0,
                    'user_id' => (int) $by['id'],
                ]);
            }
            return ['payment' => Db::find('payments', $paymentId), 'fx_difference' => $diff, 'matched' => $matched];
        });
    }

    /**
     * Ödenecek EUR'nun defterdeki TL maliyeti: daha önceki ödemelerin kapattığı lotlar atlanır,
     * kalan lotlar en eskiden başlanarak tüketilir.
     * @return array{0:int, 1:array}
     */
    public function fifoCost(array $supplier, int $fx): array
    {
        $tx = Db::all('SELECT * FROM account_transactions WHERE account_id = ? AND currency = ? ORDER BY date, id',
            [(int) $supplier['id'], $supplier['currency']]);
        $alreadyPaid = array_sum(array_map(fn ($t) => max(0, (int) $t['fx_amount']), $tx));
        $remaining = $fx;
        $tl = 0;
        $matched = [];
        foreach ($tx as $lot) {
            if ((int) $lot['fx_amount'] >= 0) continue;
            $lotFx = -(int) $lot['fx_amount'];
            $skip = min($alreadyPaid, $lotFx);
            $alreadyPaid -= $skip;
            $available = $lotFx - $skip;
            if ($available <= 0 || $remaining <= 0) continue;
            $take = min($available, $remaining);
            // Lotun TL değerinin orantılı kısmı. Lotu kapatan son parça kalan kuruşların hepsini alır:
            // böylece bir lot kaç parçada ödenirse ödensin parçaların TL toplamı lotun TL değerine birebir eşittir.
            $lotTl = (int) $lot['credit'] - (int) $lot['debit'];
            $consumedTl = Money::divRound($lotTl * $skip, $lotFx);
            $tlPart = ($skip + $take === $lotFx)
                ? $lotTl - $consumedTl
                : Money::divRound($lotTl * ($skip + $take), $lotFx) - $consumedTl;
            $tl += $tlPart;
            $remaining -= $take;
            $matched[] = ['transaction_id' => (int) $lot['id'], 'fx' => $take, 'rate' => $lot['fx_rate'], 'tl' => $tlPart];
        }
        return [$tl, $matched];
    }

    /** Açık EUR bakiyenin bugünkü kurla değerlemesi (bilgi amaçlı, kayda geçmez). */
    public function valuation(array $supplier, string $date): ?array
    {
        if ($supplier['currency'] === 'TRY') return null;
        $fx = Account::fxBalance($supplier);
        $book = Account::balance((int) $supplier['id']);
        $rate = $this->rates->rateOn($supplier['currency'], $date);
        if ($rate === null) return ['fx' => $fx, 'book' => $book, 'rate' => null, 'current' => null, 'difference' => null];
        $current = self::toTry($fx, $rate);
        return ['fx' => $fx, 'book' => $book, 'rate' => $rate, 'current' => $current, 'difference' => $current - $book];
    }

    private function assertFxSupplier(array $a): void
    {
        if ($a['type'] !== 'supplier' || $a['currency'] === 'TRY') throw new SalesException('Bu işlem yalnızca dövizli tedarikçi carileri içindir');
    }
}
