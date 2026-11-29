<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * TCMB günlük kurları. Kaynak: https://www.tcmb.gov.tr/kurlar/today.xml
 * Geçmiş tarih: https://www.tcmb.gov.tr/kurlar/YYYYMM/DDMMYYYY.xml
 *
 * TCMB hafta sonu ve resmi tatillerde kur yayımlamaz; o günler için bir önceki iş gününün
 * kuru geçerlidir (en fazla 7 gün geriye bakılır).
 * Çekilen kur exchange_rates tablosuna yazılır; ikinci istekte TCMB'ye tekrar gidilmez.
 * Zamanlanmış görev gerektirmez: kur ilk ihtiyaç anında çekilir (sunucu uyku moduna girse bile çalışır).
 */
class ExchangeRateService
{
    /**
     * @param string|null $type buying (döviz alış) | selling (döviz satış); null = config('company.fx_rate_type')
     * @return string|null örn "36.742000"
     */
    public function rateOn(string $currency, string $date, ?string $type = null): ?string
    {
        $col = ($type ?? config('company.fx_rate_type', 'selling')) === 'selling' ? 'selling' : 'buying';
        $day = new \DateTimeImmutable($date);
        for ($i = 0; $i < 7; $i++) {
            $d = $day->modify("-$i days")->format('Y-m-d');
            $cached = DB::table('exchange_rates')->where(['date' => $d, 'currency' => $currency])->value($col);
            if ($cached !== null) return (string) $cached;
            $rates = $this->fetch($d);
            if ($rates === false) return null;          // ağ hatası: 7 kez beklemeden hemen vazgeç
            if ($rates !== null) {
                foreach ($rates as $cur => [$buy, $sell]) {
                    DB::table('exchange_rates')->updateOrInsert(['date' => $d, 'currency' => $cur],
                        ['buying' => $buy, 'selling' => $sell, 'source' => 'TCMB', 'updated_at' => now(), 'created_at' => now()]);
                }
                if (isset($rates[$currency])) return $rates[$currency][$col === 'selling' ? 1 : 0];
            }
        }
        return null;
    }

    /**
     * @return array<string, array{0:string,1:string}>|null|false
     *   dizi = kurlar, null = o gün kur yayımlanmamış (hafta sonu/tatil, 404), false = TCMB'ye ulaşılamadı
     */
    protected function fetch(string $date): array|null|false
    {
        $d = new \DateTimeImmutable($date);
        $url = $d->format('Y-m-d') === now()->format('Y-m-d')
            ? 'https://www.tcmb.gov.tr/kurlar/today.xml'
            : sprintf('https://www.tcmb.gov.tr/kurlar/%s/%s.xml', $d->format('Ym'), $d->format('dmY'));
        try {
            $res = Http::connectTimeout(3)->timeout(5)->get($url);
        } catch (\Throwable) {
            return false;
        }
        if ($res->status() === 404) return null;
        if (!$res->ok()) return false;
        return self::parse($res->body());
    }

    /** TCMB XML -> [kod => [döviz alış, döviz satış]] */
    public static function parse(string $xml): ?array
    {
        $prev = libxml_use_internal_errors(true);
        $sx = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET);
        libxml_use_internal_errors($prev);
        if ($sx === false) return null;
        $out = [];
        foreach ($sx->Currency as $c) {
            $code = (string) $c['CurrencyCode'];
            $unit = max(1, (int) $c->Unit);
            $buy = (string) $c->ForexBuying;
            $sell = (string) $c->ForexSelling;
            if ($sell === '') continue;
            $out[$code] = [number_format((float) $buy / $unit, 6, '.', ''), number_format((float) $sell / $unit, 6, '.', '')];
        }
        return $out ?: null;
    }
}
