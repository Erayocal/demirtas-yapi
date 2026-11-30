<?php

namespace App\Services;

use App\Core\Db;
use App\Domain\Import\RowResult;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Aktarım raporunu Excel olarak üretir: Özet + Cariler + Ürünler sayfaları.
 * Her Excel satırı için: durum, yeni kod, yapılan düzeltmeler ve gerekçeleri, kontrol gereken uyarılar.
 */
final class ImportReportExporter
{
    private const COLORS = [
        RowResult::IMPORTED => 'E8F5E9', RowResult::CORRECTED => 'FFF8E1',
        RowResult::MERGED => 'E3F2FD', RowResult::SKIPPED => 'FFEBEE',
    ];

    /** @param RowResult[] $cari @param RowResult[] $products */
    public function export(array $cari, array $products, array $summary, string $outPath, array $assumptions = []): void
    {
        $book = new Spreadsheet();
        $sum = $book->getActiveSheet()->setTitle('Özet');
        $sum->setCellValue('A1', 'Demirtaş Yapı Market — Eski Kayıt Aktarım Raporu')->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $sum->setCellValue('A2', 'Oluşturma: ' . now()->format('d.m.Y H:i') . ' · Kaynak: demirtas_eski_kayitlar.xlsx');
        $row = 4;
        foreach ($summary as $sheet => $counts) {
            $sum->setCellValue("A$row", $sheet)->getStyle("A$row")->getFont()->setBold(true);
            $row++;
            foreach ($counts as $k => $v) {
                $sum->setCellValue("A$row", $k)->setCellValue("B$row", $v);
                if (isset(self::COLORS[$k])) $this->fill($sum, "A$row:B$row", self::COLORS[$k]);
                $row++;
            }
            $row++;
        }
        $sum->setCellValue("A$row", 'Durumlar')->getStyle("A$row")->getFont()->setBold(true);
        foreach ([
            RowResult::IMPORTED => 'Excel\'deki değerler olduğu gibi aktarıldı.',
            RowResult::CORRECTED => 'En az bir değer düzeltildi; neyin neden düzeltildiği "Düzeltmeler" sütununda.',
            RowResult::MERGED => 'Aynı VKN\'li başka bir kartla birleştirildi; bakiyesi ana karta ayrı açılış satırı olarak eklendi.',
            RowResult::SKIPPED => 'Sisteme alınmadı; gerekçe "Düzeltmeler" sütununda.',
            'Uyarılar' => 'Değiştirilmeden aktarıldı ama insan kontrolü gerekiyor (ör. geçersiz VKN, zararına fiyat, sayım gerekli).',
        ] as $k => $v) {
            $row++;
            $sum->setCellValue("A$row", $k)->setCellValue("B$row", $v);
        }
        if ($assumptions) {
            $row += 2;
            $sum->setCellValue("A$row", 'Varsayımlar')->getStyle("A$row")->getFont()->setBold(true);
            foreach ($assumptions as $a) { $row++; $sum->setCellValue("B$row", '• ' . $a); }
        }
        $sum->getColumnDimension('A')->setWidth(28);
        $sum->getColumnDimension('B')->setWidth(120);

        $this->sheet($book, 'Cariler', $cari);
        $this->sheet($book, 'Ürünler', $products);
        $book->setActiveSheetIndex(0);
        (new Xlsx($book))->save($outPath);
    }

    /**
     * Veritabanındaki kayıtlı bir aktarım çalıştırmasından rapor üretir (canlı ortamda dosya sistemi kalıcı değildir).
     */
    public function exportRun(int $runId, string $outPath, array $assumptions = []): void
    {
        $run = Db::find('import_runs', $runId) ?? throw new \RuntimeException('Aktarım kaydı yok');
        $rows = Db::all('SELECT * FROM import_row_results WHERE import_run_id = ? ORDER BY id', [$runId]);
        $toResult = function (array $r) {
            $res = new RowResult($r['sheet'], (int) $r['excel_row'], $r['original_code'], $r['name']);
            $res->corrections = $r['corrections'] ? explode("\n", $r['corrections']) : [];
            $res->warnings = $r['warnings'] ? explode("\n", $r['warnings']) : [];
            if ($r['status'] === RowResult::MERGED) $res->mergedInto = ltrim((string) $r['new_code'], '→ ');
            if ($r['status'] === RowResult::SKIPPED) $res->skipReason = $res->corrections[0] ?? 'aktarılamadı';
            $res->record = ['code' => $r['new_code']];
            return $res;
        };
        $this->export(
            array_map($toResult, array_values(array_filter($rows, fn ($r) => $r['sheet'] === 'Cariler'))),
            array_map($toResult, array_values(array_filter($rows, fn ($r) => $r['sheet'] === 'Ürünler'))),
            json_decode($run['summary'], true), $outPath, $assumptions,
        );
    }

    private function sheet(Spreadsheet $book, string $title, array $rows): void
    {
        $ws = $book->createSheet()->setTitle($title);
        $headers = ['Excel Satırı', 'Eski Kod', 'Ad / Ünvan', 'Durum', 'Sistemdeki Kod', 'Düzeltmeler (gerekçe)', 'Uyarılar (kontrol gerekli)'];
        $ws->fromArray($headers, null, 'A1');
        $ws->getStyle('A1:G1')->getFont()->setBold(true);
        $this->fill($ws, 'A1:G1', 'CFD8DC');
        $i = 2;
        foreach ($rows as $r) {
            $ws->fromArray([
                $r->excelRow, $r->originalCode ?? '(boş)', $r->name, $r->status(),
                $r->mergedInto ? "→ {$r->mergedInto}" : ($r->record['code'] ?? ''),
                implode("\n", array_map(fn ($c) => "• $c", $r->corrections)),
                implode("\n", array_map(fn ($w) => "• $w", $r->warnings)),
            ], null, "A$i");
            $this->fill($ws, "D$i", self::COLORS[$r->status()]);
            $i++;
        }
        foreach (['A' => 10, 'B' => 13, 'C' => 40, 'D' => 26, 'E' => 16, 'F' => 70, 'G' => 70] as $c => $w) $ws->getColumnDimension($c)->setWidth($w);
        $ws->getStyle("F2:G$i")->getAlignment()->setWrapText(true)->setVertical('top');
        $ws->getStyle("A2:E$i")->getAlignment()->setVertical('top');
        $ws->setAutoFilter("A1:G" . ($i - 1));
        $ws->freezePane('A2');
    }

    private function fill($ws, string $range, string $rgb): void
    {
        $ws->getStyle($range)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($rgb);
    }
}
