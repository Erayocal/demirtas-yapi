<?php

namespace App\Services;

use App\Core\Db;
use App\Support\Company;

/**
 * TCMB günlük kurları. Kaynak: https://www.tcmb.gov.tr/kurlar/YYYYMM/DDMMYYYY.xml
 *
 * TCMB hafta sonu ve resmi tatillerde kur yayımlamaz; o günler için bir önceki iş gününün
 * kuru geçerlidir (en fazla 7 gün geriye bakılır).
 * Çekilen kur exchange_rates tablosuna yazılır; ikinci istekte TCMB'ye tekrar gidilmez.
 * Zamanlanmış görev gerektirmez: kur ilk ihtiyaç anında çekilir.
 */
class ExchangeRateService
{
    /**
     * @param string|null $type buying (döviz alış) | selling (döviz satış); null = FX_RATE_TYPE ayarı
     * @return string|null örn "36.742000"
     */
    public function rateOn(string $currency, string $date, ?string $type = null): ?string
    {
        $col = ($type ?? Company::get('fx_rate_type')) === 'selling' ? 'selling' : 'buying';
        $day = new \DateTimeImmutable($date);
        for ($i = 0; $i < 7; $i++) {
            $d = $day->modify("-$i days")->format('Y-m-d');
            $cached = Db::value("SELECT $col FROM exchange_rates WHERE date = ? AND currency = ?", [$d, $currency]);
            if ($cached !== null) return number_format((float) $cached, 6, '.', '');
            $rates = $this->fetch($d);
            if ($rates === false) return null;
            if ($rates !== null) {
                foreach ($rates as $cur => [$buy, $sell]) {
                    Db::run('INSERT INTO exchange_rates (date, currency, buying, selling, source, created_at, updated_at)
                        VALUES (?, ?, ?, ?, \'TCMB\', ?, ?) ON DUPLICATE KEY UPDATE buying = VALUES(buying), selling = VALUES(selling), updated_at = VALUES(updated_at)',
                        [$d, $cur, $buy, $sell, Db::now(), Db::now()]);
                }
                if (isset($rates[$currency])) return $rates[$currency][$col === 'selling' ? 1 : 0];
            }
        }
        return null;
    }

    /**
     * Her zaman tarihli arşiv adresi kullanılır (today.xml değil): böylece her kur kendi yayım
     * tarihiyle saklanır. Kur yayımlanmamış günlerde (hafta sonu, tatil, 15:30 öncesi) TCMB 404 döner
     * ve bir önceki güne bakılır.
     * @return array<string, array{0:string,1:string}>|null|false
     *   dizi = kurlar, null = o gün için kur yok (önceki güne bak), false = TCMB'ye bağlanılamadı (vazgeç)
     */
    protected function fetch(string $date): array|null|false
    {
        $d = new \DateTimeImmutable($date);
        $url = sprintf('https://www.tcmb.gov.tr/kurlar/%s/%s.xml', $d->format('Ym'), $d->format('dmY'));
        [$status, $body] = $this->httpGet($url);
        if ($status === 0) return false;        // bağlantı/zaman aşımı: 7 kez beklemeden vazgeç
        if ($status !== 200) return null;       // 404 vb.: o gün yayım yok
        return self::parse($body);              // bozuk içerik de null -> önceki gün
    }

    /** @return array{0:int,1:string} [HTTP durum kodu (0 = bağlanılamadı), gövde] */
    protected function httpGet(string $url): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 15, CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_USERAGENT => 'DemirtasYapi/1.0']);
        $body = curl_exec($ch);
        if ($body === false) error_log("TCMB bağlantı hatası ($url): " . curl_error($ch));
        $status = $body === false ? 0 : (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        return [$status, (string) $body];
    }

    /** Son yayımlanmış kur ve yayım tarihi (ekranda "hangi günün kuru" göstermek için). */
    public function latest(string $currency, ?string $type = null): ?array
    {
        $rate = $this->rateOn($currency, Db::today(), $type);
        if ($rate === null) return null;
        $date = Db::value('SELECT date FROM exchange_rates WHERE currency = ? AND date <= ? ORDER BY date DESC LIMIT 1', [$currency, Db::today()]);
        return ['rate' => $rate, 'date' => $date];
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
