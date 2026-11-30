<?php

namespace App\Domain\Import;

use App\Domain\Support\Money;
use App\Domain\Support\TrNumber;
use App\Domain\Support\TrText;

/**
 * "Ürünler" sayfasını temizler ve aktarılacak kayıtları planlar (veritabanına dokunmaz).
 */
final class ProductImportPlanner
{
    private const COLS = ['code', 'name', 'category', 'unit', 'conversion', 'cost', 'price', 'vat',
        'stock_merkez', 'stock_osb', 'critical', 'barcode', 'supplier'];

    public const CATEGORIES = [
        'CMN' => 'Çimento', 'HRC' => 'Harç ve Yapıştırıcı', 'DMR' => 'İnşaat Demiri', 'DVR' => 'Duvar Malzemesi',
        'AGR' => 'Agrega', 'YLT' => 'Yalıtım', 'BOY' => 'Boya', 'SRM' => 'Seramik', 'TSS' => 'Tesisat',
        'ELK' => 'Elektrik', 'HRD' => 'Hırdavat', 'KRS' => 'Kereste ve Hurda',
    ];

    public const UNITS = [
        'adet' => 'ADET', 'ad' => 'ADET', 'adt' => 'ADET', 'kova' => 'KOVA', 'kutu' => 'KUTU', 'kt' => 'KUTU',
        'torba' => 'TORBA', 'trb' => 'TORBA', 'kg' => 'KG', 'kilo' => 'KG', 'ton' => 'TON',
        'm' => 'M', 'mt' => 'M', 'metre' => 'M', 'makara' => 'MAKARA', 'boy' => 'BOY',
        'm2' => 'M2', 'm²' => 'M2', 'metrekare' => 'M2', 'paket' => 'PAKET', 'pk' => 'PAKET', 'rulo' => 'RULO',
    ];

    /** Bölünemeyen (sayılan) birimler: küsuratlı stok olamaz */
    private const COUNT_UNITS = ['ADET', 'KOVA', 'KUTU', 'TORBA', 'PAKET', 'RULO', 'BOY', 'MAKARA'];

    /** @var RowResult[] */
    public array $results = [];

    /**
     * @param array<int, array<int, mixed>> $rows
     * @param array<string, string> $suppliers  cari match_key => cari kodu (sadece tedarikçiler)
     * @param array<string, string> $allCari    cari match_key => cari kodu (tüm cariler, ikinci şans)
     */
    public function plan(array $rows, array $suppliers = [], array $allCari = []): array
    {
        $this->results = [];
        array_shift($rows);
        foreach ($rows as $excelRow => $cells) {
            $cells = array_map(fn ($c) => is_string($c) && trim($c) === '' ? null : $c, $cells);
            $r = array_combine(self::COLS, array_slice(array_pad($cells, 13, null), 0, 13));
            if ($r['name'] === null) continue;
            $this->results[] = $this->normalizeRow($excelRow, $r, $suppliers, $allCari);
        }
        $this->resolveCodes();
        $this->resolveDuplicateBarcodes();
        return $this->results;
    }

    private function normalizeRow(int $excelRow, array $r, array $suppliers, array $allCari): RowResult
    {
        $name = TrText::squish((string) $r['name']);
        $code = $r['code'] !== null ? TrText::upper(trim((string) $r['code'])) : null;
        $res = new RowResult('Ürünler', $excelRow, $code, $name);

        // --- Kategori
        $catKey = TrText::matchKey((string) $r['category']);
        $prefix = null;
        foreach (self::CATEGORIES as $p => $label) if (TrText::matchKey($label) === $catKey) $prefix = $p;
        if ($prefix === null) { $res->warn("bilinmeyen kategori \"{$r['category']}\""); }
        $category = $prefix ? self::CATEGORIES[$prefix] : TrText::title((string) $r['category']);

        // --- Birim
        $unitRaw = TrText::lower(trim((string) $r['unit'], " ."));
        $unit = self::UNITS[$unitRaw] ?? null;
        if ($unit === null) { $unit = 'ADET'; $res->warn("bilinmeyen birim \"{$r['unit']}\", ADET kabul edildi"); }

        // --- Birim çevrimi -> ek birimler (1 ek birim = pay/payda temel birim)
        $alt = [];
        $conv = (string) $r['conversion'];
        if (preg_match('/1\s*(\S+)\s*=\s*([\d.,]+)\s*(\S+)/u', $conv, $m)) {
            $a = self::UNITS[TrText::lower($m[1])] ?? TrText::upper($m[1]);
            $b = self::UNITS[TrText::lower($m[3])] ?? TrText::upper($m[3]);
            [$n, $d] = self::rational($m[2]);
            if ($a === $unit) $alt[$b] = [$d, $n];          // temel torba, 1 kg = 1/50 torba
            elseif ($b === $unit) $alt[$a] = [$n, $d];      // temel kg, 1 ton = 1000 kg
            else $res->warn("birim çevrimi \"$conv\" ürün birimiyle ($unit) uyuşmuyor");
        }
        if ($alt === [] && $unit === 'TORBA') {
            if (preg_match('/(\d+(?:[.,]\d+)?)\s*kg/iu', $name, $m)) {
                [$n, $d] = self::rational($m[1]);
                $alt['KG'] = [$d, $n];
                $res->fix("torba çevrimi eksikti, ürün adından \"1 torba = {$m[1]} kg\" türetildi");
            } else {
                $res->warn('torba ürününde kg çevrimi yok');
            }
        }

        // --- KDV
        [$v] = TrNumber::parse(str_replace('%', '', (string) $r['vat']));
        $vat = $v === null ? null : (float) $v;
        if ($vat !== null && $vat > 0 && $vat < 1) $vat *= 100;   // 0,20 -> 20
        $vat = $vat === null ? null : (int) round($vat);
        if ($vat === 18) { $vat = 20; $res->fix('KDV %18 -> %20 (10.07.2023 itibarıyla genel oran %20)'); }
        elseif ($vat === 8) { $vat = 10; $res->fix('KDV %8 -> %10 (10.07.2023 itibarıyla indirimli oran %10)'); }
        if (!in_array($vat, [0, 1, 10, 20], true)) { $res->warn("geçersiz KDV \"{$r['vat']}\", %20 kabul edildi"); $vat = 20; }
        if ((string) $r['vat'] !== (string) $vat && !in_array((string) $r['vat'], ["%$vat", (string) $vat], true) && !str_contains(implode($res->corrections), 'KDV')) {
            $res->fix("KDV biçimi \"{$r['vat']}\" -> %$vat");
        }

        // --- Fiyatlar (KDV hariç kuruş)
        $cost = $this->price($r['cost'], 'alış fiyatı', $vat, $res);
        $price = $this->price($r['price'], 'satış fiyatı', $vat, $res);
        if ($cost !== null && $price !== null && $price < $cost) {
            $res->warn('satış fiyatı (' . Money::format($price) . ') alış fiyatının (' . Money::format($cost) . ') ALTINDA — zararına satış, fiyat kontrol edilmeli');
        }

        // --- Stoklar
        $stock = [];
        foreach (['merkez' => 'stock_merkez', 'osb' => 'stock_osb'] as $wh => $col) {
            $stock[$wh] = $this->stock($r[$col], $wh === 'merkez' ? 'Merkez' : 'OSB', $unit, $res);
        }

        // --- Kritik stok
        $critical = $r['critical'] === null ? null : (int) $r['critical'];
        if ($critical === null) $res->warn('kritik stok seviyesi tanımsız: bu ürün için uyarı üretilmez');

        // --- Barkod
        $barcode = $r['barcode'] !== null ? trim((string) $r['barcode']) : null;
        if ($barcode !== null && preg_match('/e\+/i', $barcode)) {
            $res->fix("barkod Excel'de bilimsel gösterime dönüşüp bozulmuş (\"$barcode\"), boşaltıldı — ürün üzerinden tekrar okutulmalı");
            $barcode = null;
        } elseif ($barcode !== null && !self::validEan($barcode)) {
            $res->warn("barkod $barcode kontrol hanesi geçersiz");
        }

        // --- Tedarikçi eşleştirme
        $supplierCode = null;
        $sk = TrText::matchKey((string) $r['supplier']);
        if ($sk !== '') {
            $supplierCode = $suppliers[$sk] ?? null;
            if ($supplierCode === null) {
                $cands = array_filter($suppliers, fn ($code, $key) => str_word_count($sk) >= 2 && (str_starts_with($key, $sk) || str_starts_with($sk, $key)), ARRAY_FILTER_USE_BOTH);
                if (count(array_unique($cands)) === 1) {
                    $supplierCode = reset($cands);
                    $res->fix("tedarikçi \"{$r['supplier']}\" benzer isimle $supplierCode cariye eşlendi");
                } elseif (isset($allCari[$sk])) {
                    $supplierCode = $allCari[$sk];
                    $res->warn("tedarikçi \"{$r['supplier']}\" müşteri olarak kayıtlı cariyle ($supplierCode) eşlendi");
                } else {
                    $res->warn("tedarikçi \"{$r['supplier']}\" cari listesinde tek bir kayıtla eşleşmedi" . (count($cands) > 1 ? ' (birden çok aday)' : '') . ', boş bırakıldı');
                }
            }
        }

        $res->record = [
            'code' => $code, 'prefix' => $prefix, 'name' => $name, 'category' => $category,
            'unit' => $unit, 'alt_units' => $alt, 'vat_rate' => $vat,
            'cost_price' => $cost, 'sale_price' => $price,
            'opening_stock' => $stock, 'critical_stock' => $critical,
            'barcode' => $barcode, 'supplier_code' => $supplierCode,
            'legacy_key' => sha1('urun|' . ($code ?? '') . '|' . TrText::matchKey($name)),
        ];
        return $res;
    }

    private function price(mixed $raw, string $label, int $vat, RowResult $res): ?int
    {
        if ($raw === null) { $res->warn("$label boş" . ($label === 'alış fiyatı' ? ': kârlılık hesaplanamaz' : ': fiyat girilene kadar satılamaz')); return null; }
        $s = (string) $raw;
        $lower = TrText::lower($s);
        $inclusive = str_contains($lower, 'dahil');
        $clean = trim(preg_replace('/(kdv\s*dahil|\+\s*kdv|kdv\s*hariç|\(|\))/iu', '', $s));
        [$v, $notes] = TrNumber::parse($clean);
        if ($v === null) { $res->warn("$label okunamadı (\"$s\"): boş bırakıldı"); return null; }
        $k = Money::toKurus($v);
        if ($inclusive) {
            $net = Money::divRound($k * 100, 100 + $vat);
            $res->fix("$label \"$s\" KDV dahil idi -> KDV hariç " . Money::format($net));
            return $net;
        }
        return $k;
    }

    private function stock(mixed $raw, string $wh, string $unit, RowResult $res): int
    {
        if ($raw === null) return 0;
        if (is_string($raw) && !preg_match('/^-?[\d.,]+$/', trim($raw))) {
            $l = TrText::lower(trim($raw));
            if (in_array($l, ['yok', 'bitti'], true)) { $res->fix("$wh stok \"$raw\" -> 0"); return 0; }
            $res->warn("$wh stok \"$raw\": 0 ile açıldı, SAYIM GEREKLİ");
            return 0;
        }
        [$v] = TrNumber::parse(is_string($raw) ? $raw : $raw);
        $q = (float) $v;
        if ($q < 0) { $res->warn("$wh stok negatif ($q): fiziksel olarak imkansız, 0 ile açıldı, SAYIM GEREKLİ"); return 0; }
        if (in_array($unit, self::COUNT_UNITS, true) && floor($q) != $q) {
            $res->warn("$wh stok küsuratlı ($q $unit): aşağı yuvarlandı (" . floor($q) . '), sayımla teyit edilmeli');
            $q = floor($q);
        }
        return (int) round($q * 1000);  // milli-birim
    }

    /** Boş veya çakışan stok kodlarına yeni kod verir. Çakışmada kod, kategorisi kod önekiyle uyan üründe kalır. */
    private function resolveCodes(): void
    {
        $max = [];
        $byCode = [];
        foreach ($this->results as $res) {
            $c = $res->record['code'];
            if ($c && preg_match('/^([A-Z]{3})-(\d{4})$/', $c, $m)) {
                $max[$m[1]] = max($max[$m[1]] ?? 0, (int) $m[2]);
                $byCode[$c][] = $res;
            }
        }
        $needs = [];
        foreach ($byCode as $code => $list) {
            if (count($list) < 2) continue;
            $p = substr($code, 0, 3);
            usort($list, fn ($a, $b) => [(int) ($b->record['prefix'] === $p), -$b->excelRow] <=> [(int) ($a->record['prefix'] === $p), -$a->excelRow]);
            $owner = array_shift($list);
            foreach ($list as $dup) $needs[spl_object_id($dup)] = "stok kodu $code başka ürüne ({$owner->name}) ait";
        }
        foreach ($this->results as $res) {
            $c = $res->record['code'];
            if ($c === null) $needs[spl_object_id($res)] = 'stok kodu boştu';
            elseif (!isset($needs[spl_object_id($res)]) && $res->record['prefix'] && !str_starts_with($c, $res->record['prefix'])) {
                $res->warn("stok kodu öneki ($c) kategoriyle ({$res->record['category']}) uyuşmuyor");
            }
        }
        foreach ($this->results as $res) {
            if (!isset($needs[spl_object_id($res)])) continue;
            $p = $res->record['prefix'] ?? 'GEN';
            $new = sprintf('%s-%04d', $p, ($max[$p] = ($max[$p] ?? 0) + 1));
            $res->fix($needs[spl_object_id($res)] . " -> $new verildi");
            $res->record['code'] = $new;
        }
    }

    private function resolveDuplicateBarcodes(): void
    {
        $seen = [];
        foreach ($this->results as $res) {
            $b = $res->record['barcode'];
            if ($b === null) continue;
            if (isset($seen[$b])) {
                $res->fix("barkod $b zaten {$seen[$b]->record['code']} ürününde, bu üründen kaldırıldı");
                $res->record['barcode'] = null;
            } else {
                $seen[$b] = $res;
            }
        }
    }

    public static function validEan(string $b): bool
    {
        if (!preg_match('/^(\d{8}|\d{13})$/', $b)) return false;
        $digits = array_map('intval', str_split($b));
        $check = array_pop($digits);
        $sum = 0;
        $n = count($digits);
        foreach ($digits as $i => $d) $sum += $d * ((($n - $i) % 2 === 1) ? 3 : 1);
        return (10 - $sum % 10) % 10 === $check;
    }

    /** "1,44" -> [144, 100] */
    private static function rational(string $s): array
    {
        $s = str_replace(',', '.', $s);
        if (!str_contains($s, '.')) return [(int) $s, 1];
        $dec = strlen(explode('.', $s)[1]);
        return [(int) str_replace('.', '', $s), 10 ** $dec];
    }
}
