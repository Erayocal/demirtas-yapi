<?php

namespace App\Domain\Import;

use App\Domain\Support\Money;
use App\Domain\Support\TaxId;
use App\Domain\Support\TrDate;
use App\Domain\Support\TrNumber;
use App\Domain\Support\TrText;

/**
 * "Cariler" sayfasını temizler ve veritabanına yazılacak kayıtları PLANLAR.
 * Veritabanına dokunmaz; bu sayede tamamı birim testiyle doğrulanabilir.
 * Yazma işi ImportCommand'da, legacy_key üzerinden upsert ile yapılır (tekrar çalıştırılabilir).
 */
final class CariImportPlanner
{
    public const CUTOFF = '2025-12-31';     // Açıklama sayfası: bakiyeler 31.12.2025 itibarıyla

    private const COLS = ['code', 'name', 'type', 'tax_id', 'tax_office', 'phone', 'email', 'city', 'district',
        'risk_limit', 'balance', 'ba', 'currency', 'last_activity', 'salesperson', 'note'];

    public const SALESPEOPLE = [
        'emre dogan' => 'Emre Doğan', 'e dogan' => 'Emre Doğan', 'emre' => 'Emre Doğan',
        'mehmet kaya' => 'Mehmet Kaya', 'mehmet k' => 'Mehmet Kaya', 'mehmet' => 'Mehmet Kaya',
        'serkan ozturk' => 'Serkan Öztürk', 'serkan o' => 'Serkan Öztürk', 'serkan' => 'Serkan Öztürk',
        'ahmet yilmaz' => 'Ahmet Yılmaz', 'ahmet y' => 'Ahmet Yılmaz', 'ahmet' => 'Ahmet Yılmaz',
    ];

    private const CITIES = ['Sivas', 'Tokat', 'Yozgat', 'Malatya', 'Erzincan', 'Kayseri'];

    /** @var RowResult[] */
    public array $results = [];

    /**
     * @param array<int, array<int, mixed>> $rows  Excel satır no => hücreler (başlık satırı dahil)
     * @return RowResult[]
     */
    public function plan(array $rows): array
    {
        $this->results = [];
        $header = array_shift($rows);
        foreach ($rows as $excelRow => $cells) {
            $cells = array_map(fn ($c) => is_string($c) && trim($c) === '' ? null : $c, $cells);
            $r = array_combine(self::COLS, array_slice(array_pad($cells, 16, null), 0, 16));
            if (trim((string) $r['name']) === '' && $r['code'] === null) continue;
            $this->results[] = $this->normalizeRow($excelRow, $r);
        }
        $this->resolveDuplicateCodes();
        $this->mergeSameTaxId();
        $this->flagPossibleDuplicatesByName();
        return $this->results;
    }

    private function normalizeRow(int $excelRow, array $r): RowResult
    {
        $name = TrText::squish((string) $r['name']);
        $code = $r['code'] !== null ? trim((string) $r['code']) : null;
        $res = new RowResult('Cariler', $excelRow, $code, $name);
        if ($name !== (string) $r['name']) $res->fix('ünvandaki fazla boşluklar temizlendi');

        // --- Tip
        $t = TrText::matchKey((string) $r['type']);
        $type = match (true) {
            in_array($t, ['m', 'musteri'], true) => 'customer',
            in_array($t, ['t', 'tedarikci'], true) => 'supplier',
            default => null,
        };
        if ($type === null) {
            $type = str_starts_with((string) $code, '320') ? 'supplier' : 'customer';
            $res->fix("tip anlaşılamadı (\"{$r['type']}\"), koddan $type kabul edildi");
        }
        if ($code && (($type === 'supplier' && str_starts_with($code, '120')) || ($type === 'customer' && str_starts_with($code, '320')))) {
            $res->warn("tip ($type) ile hesap kodu ön eki ($code) çelişiyor");
        }

        // --- VKN / TCKN
        [$taxId, $taxType, $notes] = TaxId::normalize($r['tax_id']);
        foreach ($notes as $n) str_contains($n, 'geri eklendi') ? $res->fix($n) : $res->warn($n);

        // --- İletişim
        $phone = self::normalizePhone((string) $r['phone']);
        if ($phone === null && trim((string) $r['phone']) !== '') $res->warn("eksik/geçersiz telefon \"{$r['phone']}\" boş bırakıldı");
        $email = $r['email'] !== null ? TrText::lower(trim((string) $r['email'])) : null;
        if ($email === '-' || $email === '') $email = null;
        if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $res->warn("geçersiz e-posta \"$email\" boş bırakıldı");
            $email = null;
        }

        // --- İl / ilçe
        $city = null;
        foreach (self::CITIES as $c) {
            if (TrText::matchKey($c) === TrText::matchKey((string) $r['city'])) $city = $c;
        }
        if ($city === null && $r['city']) { $city = TrText::title((string) $r['city']); $res->warn("bilinmeyen il \"{$r['city']}\""); }

        // --- Risk limiti
        $riskLimit = null; $riskUnlimited = false;
        $rawLimit = $r['risk_limit'];
        if ($type === 'customer') {
            if (is_string($rawLimit) && TrText::lower(trim($rawLimit)) === 'limitsiz') {
                $riskUnlimited = true;
            } elseif ($rawLimit === null) {
                $riskLimit = 0;
                $res->warn('risk limiti boş: 0 kabul edildi (her sipariş patron onayına düşer) — patron limit belirlemeli');
            } else {
                [$v, $n] = TrNumber::parse($rawLimit);
                if ($v === null) { $riskLimit = 0; $res->warn("risk limiti okunamadı (\"$rawLimit\"), 0 kabul edildi"); }
                else {
                    $riskLimit = Money::toKurus($v);
                    if ($n || (is_string($rawLimit) && !preg_match('/^\d+$/', $rawLimit))) $res->fix("risk limiti \"$rawLimit\" -> " . Money::format($riskLimit) . ' TL');
                }
            }
        }

        // --- Döviz
        $cur = TrText::lower(trim((string) $r['currency']));
        $currency = in_array($cur, ['€', 'eur', 'euro'], true) ? 'EUR' : 'TRY';
        if ($r['currency'] === null) $res->fix('döviz boş: TL kabul edildi');

        // --- Açılış bakiyesi (+ = bize borçlu / B, − = bizim borçlu olduğumuz / A)
        $balance = 0;
        [$v, $n] = TrNumber::parse($r['balance']);
        foreach ($n as $msg) {
            str_contains($msg, 'kabul edilmedi') || str_contains($msg, 'belirsiz') || str_contains($msg, 'çevrilemedi')
                ? $res->warn("açılış bakiyesi AKTARILMADI: $msg — muhasebe girmeli") : $res->fix("bakiye: $msg");
        }
        if ($v !== null) {
            $amount = Money::toKurus($v);
            $ba = self::parseBa($r['ba']);
            if ($amount < 0) {
                $amount = -$amount;
                $ba = $ba === 'A' ? 'B' : 'A';
                $res->fix("negatif bakiye ({$r['balance']}) ters yönde (" . ($ba === 'A' ? 'alacaklı' : 'borçlu') . ') kaydedildi');
            }
            if ($amount > 0 && $ba === null) {
                $ba = $type === 'supplier' ? 'A' : 'B';
                $res->fix('B/A boş: ' . ($ba === 'B' ? 'müşteri -> Borçlu (B)' : 'tedarikçi -> Alacaklı (A)') . ' kabul edildi');
            }
            if ($amount > 0 && $type === 'supplier' && $ba === 'B') $res->warn('tedarikçi bize borçlu görünüyor, kontrol edin');
            if ($amount > 0 && $type === 'customer' && $ba === 'A') $res->warn('müşteri alacaklı görünüyor (avans?), kontrol edin');
            $balance = $ba === 'A' ? -$amount : $amount;
            if (is_string($r['balance']) && !preg_match('/^\d+(\.\d{1,2})?$/', trim($r['balance'])) && $n === [] && trim($r['balance']) !== '-') {
                $res->fix("bakiye biçimi \"{$r['balance']}\" -> " . Money::format($amount) . " $currency");
            }
        }

        // --- Tarih
        [$lastActivity, $n] = TrDate::parse($r['last_activity']);
        foreach ($n as $msg) $res->warn("son işlem tarihi: $msg");
        if ($lastActivity && $lastActivity > self::CUTOFF) $res->warn("son işlem tarihi ($lastActivity) devir tarihinden sonra");

        // --- Satışçı
        $salesperson = null;
        if ($r['salesperson'] !== null) {
            $key = TrText::matchKey((string) $r['salesperson']);
            $salesperson = self::SALESPEOPLE[$key] ?? null;
            if ($salesperson === null) $res->warn("satışçı \"{$r['salesperson']}\" aktif 4 satışçıdan biri değil, atanmadı");
            elseif ($salesperson !== $r['salesperson']) $res->fix("satışçı \"{$r['salesperson']}\" -> $salesperson");
        }

        // --- Notlar -> sistem bayrakları
        $note = $r['note'] !== null ? trim((string) $r['note']) : null;
        $nk = TrText::lower((string) $note);
        $salesBlocked = false; $active = true; $cashOnly = false;
        if (str_contains($nk, 'konkordato')) { $salesBlocked = true; $res->fix('not "Konkordato" -> satışa BLOKE'); }
        if (str_contains($nk, 'kapandı') || str_contains($nk, 'kapalı hesap')) {
            $active = false; $res->fix('not "kapalı" -> pasif cari');
            if ($balance !== 0) $res->warn('kapalı olarak işaretli ama bakiyesi var: ' . Money::format(abs($balance)));
        }
        if (str_contains($nk, 'peşin')) { $cashOnly = true; $res->fix('not "Peşin çalış" -> vadeli satış kapalı (peşin)'); }
        if (str_contains($nk, 'mükerrer')) $res->warn('muhasebe notu: "mükerrer?"');

        $res->record = [
            'code' => $code, 'type' => $type, 'name' => $name, 'tax_id' => $taxId, 'tax_id_type' => $taxType,
            'tax_office' => $r['tax_office'] ? TrText::squish((string) $r['tax_office']) : null,
            'phone' => $phone, 'email' => $email, 'city' => $city,
            'district' => $r['district'] ? TrText::title((string) $r['district']) : null,
            'risk_limit' => $riskLimit, 'risk_unlimited' => $riskUnlimited,
            'currency' => $currency, 'opening_balance' => $balance,   // kuruş/cent, işaretli, kendi dövizinde
            'opening_entries' => $balance !== 0 ? [['amount' => $balance, 'currency' => $currency, 'label' => 'Açılış bakiyesi 31.12.2025']] : [],
            'last_activity_date' => $lastActivity, 'salesperson' => $salesperson,
            'sales_blocked' => $salesBlocked, 'is_active' => $active, 'cash_only' => $cashOnly,
            'note' => $note, 'match_key' => TrText::matchKey($name),
            'legacy_key' => sha1('cari|' . ($code ?? '') . '|' . TrText::matchKey($name)),
        ];
        if ($taxId === null) $res->warn('VKN/TCKN yok: e-Fatura kesilemez');
        return $res;
    }

    /** Kodu boş veya başka bir cariyle çakışan satırlara yeni kod verir. */
    private function resolveDuplicateCodes(): void
    {
        $seen = [];
        $max = ['120.01' => 0, '320.01' => 0];
        foreach ($this->results as $res) {
            $c = $res->record['code'];
            if ($c && preg_match('/^(\d{3}\.\d{2})\.(\d{3})$/', $c, $m) && isset($max[$m[1]])) $max[$m[1]] = max($max[$m[1]], (int) $m[2]);
        }
        foreach ($this->results as $res) {
            $c = $res->record['code'];
            $needsNew = $c === null || isset($seen[$c]);
            if (!$needsNew) { $seen[$c] = $res; continue; }
            $prefix = $res->record['type'] === 'supplier' ? '320.01' : '120.01';
            $new = sprintf('%s.%03d', $prefix, ++$max[$prefix]);
            $res->fix($c === null ? "cari kodu boştu -> $new verildi" : "cari kodu $c başka cariye (" . $seen[$c]->name . ") ait -> $new verildi");
            $res->record['code'] = $new;
            $seen[$new] = $res;
        }
    }

    /**
     * Aynı VKN/TCKN = aynı tüzel/gerçek kişi. Tek kartta birleştirilir.
     * Ana kart: "eski kayıt/mükerrer/eski sistemden" olmayan, 120.01/320.01 kodlu, son işlemi en yeni olan.
     * Diğer kartın bakiyesi SİLİNMEZ; ana karta ayrı bir açılış satırı olarak eklenir (izlenebilir, geri alınabilir).
     */
    private function mergeSameTaxId(): void
    {
        $groups = [];
        foreach ($this->results as $res) {
            if ($res->record['tax_id']) $groups[$res->record['tax_id']][] = $res;
        }
        foreach ($groups as $taxId => $members) {
            if (count($members) < 2) continue;
            usort($members, fn ($a, $b) => self::primaryScore($b) <=> self::primaryScore($a));
            $primary = array_shift($members);
            foreach ($members as $dup) {
                $dup->mergedInto = $primary->record['code'];
                foreach ($dup->record['opening_entries'] as $e) {
                    $primary->record['opening_entries'][] = [
                        'amount' => $e['amount'], 'currency' => $e['currency'],
                        'label' => "Mükerrer karttan devir: {$dup->name} (Excel satır {$dup->excelRow})",
                    ];
                    $primary->record['opening_balance'] += $e['amount'];
                    if ($e['currency'] !== $primary->record['currency']) $primary->warn('birleşen kartların döviz cinsi farklı');
                }
                $amount = Money::format(abs($dup->record['opening_balance']));
                $dup->fix("aynı VKN ($taxId) -> {$primary->record['code']} {$primary->name} kartına birleştirildi, bakiye ($amount) ayrı açılış satırı olarak eklendi");
                $primary->warn("mükerrer kart birleştirildi: {$dup->name} (satır {$dup->excelRow}); bakiyeler toplandı — muhasebe çift kayıt olup olmadığını teyit etmeli");
                if ($dup->record['sales_blocked']) $primary->record['sales_blocked'] = true;
            }
        }
    }

    private static function primaryScore(RowResult $r): array
    {
        $legacyMark = preg_match('/eski kayıt|eski sistem|mükerrer/iu', $r->name . ' ' . $r->record['note']) ? 0 : 1;
        $properCode = $r->originalCode && preg_match('/^(120|320)\.01\./', $r->originalCode) ? 1 : 0;
        return [$legacyMark, $properCode, $r->record['last_activity_date'] ?? '', -$r->excelRow];
    }

    /** VKN'siz kartlar için isim benzerliği: birleştirmez, sadece uyarır. */
    private function flagPossibleDuplicatesByName(): void
    {
        $byKey = [];
        foreach ($this->results as $res) {
            if ($res->mergedInto) continue;
            $words = explode(' ', $res->record['match_key']);
            $byKey[implode(' ', array_slice($words, 0, 2))][] = $res;
        }
        foreach ($byKey as $k => $list) {
            if (count($list) < 2 || substr_count($k, ' ') < 1) continue;
            $withoutTax = array_filter($list, fn ($r) => $r->record['tax_id'] === null);
            if (!$withoutTax) continue;
            $codes = implode(', ', array_map(fn ($r) => $r->record['code'] . ' ' . $r->name, $list));
            foreach ($withoutTax as $r) $r->warn("olası mükerrer (VKN yok, isim benzer): $codes — otomatik birleştirilmedi");
        }
    }

    public static function parseBa(mixed $raw): ?string
    {
        $k = TrText::matchKey((string) $raw);
        return match (true) {
            in_array($k, ['b', 'borc', 'borclu'], true) => 'B',
            in_array($k, ['alacak', 'alacakli'], true) || $k === '' && TrText::lower(trim((string) $raw)) === 'a' => 'A',
            default => null,
        };
    }

    public static function normalizePhone(string $raw): ?string
    {
        $d = preg_replace('/\D/', '', $raw);
        if (str_starts_with($d, '90') && strlen($d) === 12) $d = substr($d, 2);
        if (str_starts_with($d, '0') && strlen($d) === 11) $d = substr($d, 1);
        return strlen($d) === 10 && in_array($d[0], ['2', '3', '4', '5'], true) ? '+90' . $d : null;
    }
}
