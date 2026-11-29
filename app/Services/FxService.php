<?php

namespace App\Services;

use App\Domain\Support\Money;
use App\Models\Account;
use App\Models\AccountTransaction;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Facades\DB;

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
    public function __construct(private readonly ExchangeRateService $rates) {}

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

    public function purchaseInvoice(Account $supplier, string $amount, string $date, string $documentNo, User $by, ?string $rate = null): AccountTransaction
    {
        $this->assertFxSupplier($supplier);
        $fx = Money::toKurus($amount);
        if ($fx <= 0) throw new SalesException('Tutar pozitif olmalı');
        $rate ??= $this->rate($supplier->currency, $date);
        $tl = self::toTry($fx, $rate);

        return AccountTransaction::create([
            'account_id' => $supplier->id, 'date' => $date,
            'due_date' => now()->parse($date)->addDays($supplier->payment_term_days)->toDateString(),
            'type' => 'purchase_invoice', 'description' => "Alış faturası $documentNo",
            'debit' => 0, 'credit' => $tl, 'currency' => $supplier->currency, 'fx_amount' => -$fx, 'fx_rate' => $rate,
            'user_id' => $by->id,
        ]);
    }

    /**
     * Tedarikçiye EUR ödeme + otomatik kur farkı.
     * @return array{payment: Payment, fx_difference: int, matched: array}
     */
    public function payment(Account $supplier, string $amount, string $date, string $method, User $by, ?string $rate = null): array
    {
        $this->assertFxSupplier($supplier);
        $fx = Money::toKurus($amount);
        if ($fx <= 0) throw new SalesException('Tutar pozitif olmalı');
        $rate ??= $this->rate($supplier->currency, $date);

        return DB::transaction(function () use ($supplier, $fx, $date, $method, $by, $rate) {
            Account::whereKey($supplier->id)->lockForUpdate()->first();
            $openFx = -$supplier->fxBalance();
            if ($fx > $openFx) {
                throw new SalesException('Ödeme tutarı açık EUR borcunu (' . Money::format($openFx) . " {$supplier->currency}) aşıyor");
            }

            [$bookTl, $matched] = $this->fifoCost($supplier, $fx);
            $paidTl = self::toTry($fx, $rate);

            $payment = Payment::create([
                'number' => DocumentNumber::formatted('payment_out', 'ODM', (int) substr($date, 0, 4)),
                'account_id' => $supplier->id, 'direction' => 'out', 'method' => $method, 'date' => $date,
                'amount' => $paidTl, 'currency' => $supplier->currency, 'fx_amount' => $fx, 'fx_rate' => $rate,
                'description' => 'Tedarikçi ödemesi', 'user_id' => $by->id,
            ]);
            AccountTransaction::create([
                'account_id' => $supplier->id, 'date' => $date, 'due_date' => $date, 'type' => 'payment_out',
                'document_type' => Payment::class, 'document_id' => $payment->id,
                'description' => "Ödeme {$payment->number} (" . Money::format($fx) . " {$supplier->currency} × $rate)",
                'debit' => $paidTl, 'credit' => 0, 'currency' => $supplier->currency, 'fx_amount' => $fx, 'fx_rate' => $rate,
                'user_id' => $by->id,
            ]);

            // Fark: ödenen TL > defter TL ise kur farkı gideri (borç TL'de arttı) -> cariyi alacaklandır
            $diff = $paidTl - $bookTl;
            if ($diff !== 0) {
                AccountTransaction::create([
                    'account_id' => $supplier->id, 'date' => $date, 'due_date' => $date, 'type' => 'fx_difference',
                    'document_type' => Payment::class, 'document_id' => $payment->id,
                    'description' => ($diff > 0 ? 'Kur farkı gideri' : 'Kur farkı geliri') . " ({$payment->number}; defter kuru ort. "
                        . number_format($bookTl / max(1, $fx), 4, ',', '.') . " → $rate)",
                    'debit' => max(-$diff, 0), 'credit' => max($diff, 0), 'currency' => $supplier->currency, 'fx_amount' => 0,
                    'user_id' => $by->id,
                ]);
            }
            return ['payment' => $payment, 'fx_difference' => $diff, 'matched' => $matched];
        });
    }

    /**
     * Ödenecek EUR'nun defterdeki TL maliyeti: daha önceki ödemelerin kapattığı lotlar atlanır,
     * kalan lotlar en eskiden başlanarak tüketilir.
     * @return array{0:int, 1:array}
     */
    public function fifoCost(Account $supplier, int $fx): array
    {
        $tx = $supplier->transactions()->where('currency', $supplier->currency)->orderBy('date')->orderBy('id')->get();
        $alreadyPaid = (int) $tx->where('fx_amount', '>', 0)->sum('fx_amount');
        $remaining = $fx;
        $tl = 0;
        $matched = [];
        foreach ($tx->where('fx_amount', '<', 0) as $lot) {
            $lotFx = -$lot->fx_amount;
            $skip = min($alreadyPaid, $lotFx);
            $alreadyPaid -= $skip;
            $available = $lotFx - $skip;
            if ($available <= 0 || $remaining <= 0) continue;
            $take = min($available, $remaining);
            // Lotun TL değerinin orantılı kısmı. Lotu kapatan son parça kalan kuruşların hepsini alır:
            // böylece bir lot kaç parçada ödenirse ödensin parçaların TL toplamı lotun TL değerine birebir eşittir.
            $lotTl = $lot->credit - $lot->debit;
            $consumedTl = Money::divRound($lotTl * $skip, $lotFx);
            $tlPart = ($skip + $take === $lotFx)
                ? $lotTl - $consumedTl
                : Money::divRound($lotTl * ($skip + $take), $lotFx) - $consumedTl;
            $tl += $tlPart;
            $remaining -= $take;
            $matched[] = ['transaction_id' => $lot->id, 'fx' => $take, 'rate' => $lot->fx_rate, 'tl' => $tlPart];
        }
        return [$tl, $matched];
    }

    /** Açık EUR bakiyenin bugünkü kurla değerlemesi (bilgi amaçlı, kayda geçmez). */
    public function valuation(Account $supplier, string $date): ?array
    {
        if ($supplier->currency === 'TRY') return null;
        $fx = $supplier->fxBalance();
        $book = $supplier->balance();
        $rate = $this->rates->rateOn($supplier->currency, $date);
        if ($rate === null) return ['fx' => $fx, 'book' => $book, 'rate' => null, 'current' => null, 'difference' => null];
        $current = self::toTry($fx, $rate);
        return ['fx' => $fx, 'book' => $book, 'rate' => $rate, 'current' => $current, 'difference' => $current - $book];
    }

    private function assertFxSupplier(Account $a): void
    {
        if ($a->type !== 'supplier' || $a->currency === 'TRY') throw new SalesException('Bu işlem yalnızca dövizli tedarikçi carileri içindir');
    }
}
