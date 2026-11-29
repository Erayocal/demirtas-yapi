<?php

namespace Tests\Unit;

use App\Domain\Import\CariImportPlanner;
use App\Domain\Support\TaxId;
use App\Domain\Support\TrDate;
use App\Domain\Support\TrNumber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ImportParsingTest extends TestCase
{
    public static function numbers(): array
    {
        return [
            ['16.650,41', '16650.4100'], ['115101.47', '115101.4700'], ['₺49.745,87', '49745.8700'],
            ['224.164,61 TL', '224164.6100'], ['50.000', '50000.0000'], ['75.000 TL', '75000.0000'],
            ['25 bin', '25000.0000'], ['150.000,00', '150000.0000'], ['12,500,00', '12500.0000'],
            ['-18.390,45', '-18390.4500'], ['4.500 (ödeme sözü var)', '4500.0000'], [125081.7, '125081.7000'],
            ['?', null], ['yaklaşık 15 bin', null], ['-', null],
        ];
    }

    #[DataProvider('numbers')]
    public function test_kirli_sayilar(mixed $raw, ?string $expected): void
    {
        $this->assertSame($expected, TrNumber::parse($raw)[0]);
    }

    public function test_tarih_bicimleri(): void
    {
        $this->assertSame('2025-10-05', TrDate::parse('05.10.2025')[0]);
        $this->assertSame('2025-10-17', TrDate::parse('17/10/25')[0]);
        $this->assertSame('2025-10-25', TrDate::parse('25-10-2025')[0]);
        $this->assertSame('2025-12-14', TrDate::parse('2025-12-14')[0]);
        $this->assertSame('2024-09-05', TrDate::parse('5/9/24')[0]);
        $this->assertNotEmpty(TrDate::parse('5/9/24')[1]);            // belirsizlik uyarısı
        $this->assertNull(TrDate::parse('geçen yıl')[0]);
    }

    public function test_vkn_bastaki_sifir_geri_eklenir(): void
    {
        [$v, $type, $notes] = TaxId::normalize(45614943);                // Excel sayı hücresi
        $this->assertSame('0045614943', $v);
        $this->assertSame('VKN', $type);
        $this->assertNotEmpty($notes);
    }

    public function test_metin_vkn_dolgu_yapilmaz(): void
    {
        [$v, , $notes] = TaxId::normalize('570098620');                // metin hücresi: dokunulmaz, uyarı
        $this->assertSame('570098620', $v);
        $this->assertStringContainsString('geçersiz', $notes[0]);
    }

    public function test_ba_yazimlari(): void
    {
        foreach (['B', 'b', 'Borç', 'borçlu'] as $s) $this->assertSame('B', CariImportPlanner::parseBa($s));
        foreach (['A', 'Alacak', 'alacaklı'] as $s) $this->assertSame('A', CariImportPlanner::parseBa($s));
        foreach (['-', null, ''] as $s) $this->assertNull(CariImportPlanner::parseBa($s));
    }

    public function test_mukerrer_vkn_birlestirilir_bakiye_kaybolmaz(): void
    {
        $header = ['Cari Kodu', 'Ünvan', 'Tipi', 'VKN', 'VD', 'Tel', 'Mail', 'İl', 'İlçe', 'Risk', 'Bakiye', 'B/A', 'Döviz', 'Tarih', 'Satışçı', 'Not'];
        $rows = [
            1 => $header,
            2 => ['120.01.100', 'Doğan Yapı Market Ltd. Şti.', 'Müşteri', '6769870447', 'Yozgat', '05435435479', null, 'Sivas', 'Merkez', 100000, '98.223,80', 'b', 'TL', '10.12.2025', 'Emre', null],
            3 => [null, 'DOGAN YAPI MARKET LTD STI', 'Müşteri', '6769870447', 'Yozgat', '05435435479', null, 'Tokat', 'Merkez', 100000, '14259.33', 'b', 'TL', '13.07.2024', 'Emre', 'mükerrer?'],
        ];
        $res = (new CariImportPlanner())->plan($rows);
        $this->assertSame('120.01.100', $res[1]->mergedInto);
        $this->assertSame(9822380 + 1425933, $res[0]->record['opening_balance']);
        $this->assertCount(2, $res[0]->record['opening_entries']);
    }
}
