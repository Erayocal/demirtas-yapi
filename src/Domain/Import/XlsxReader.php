<?php

namespace App\Domain\Import;

/**
 * Bağımlılıksız, küçük .xlsx okuyucu (xlsx = zip içinde XML).
 * Hücre tiplerini korur: Excel'de SAYI olarak saklanan bir VKN int döner, METİN olan string döner.
 * Bu ayrım önemli: baştaki sıfırların Excel tarafından silindiğini ancak böyle anlayabiliyoruz.
 */
final class XlsxReader
{
    /** @return array<string, array<int, array<int, mixed>>> sayfa adı => satır no (1'den) => sütun dizisi */
    public static function read(string $path): array
    {
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) throw new \RuntimeException("Dosya açılamadı: $path");

        $shared = [];
        if (($xml = $zip->getFromName('xl/sharedStrings.xml')) !== false) {
            $sx = simplexml_load_string($xml);
            foreach ($sx->si as $si) {
                $shared[] = isset($si->t) ? (string) $si->t : implode('', array_map('strval', iterator_to_array($si->xpath('.//*[local-name()="t"]'), false)));
            }
        }

        $wb = simplexml_load_string($zip->getFromName('xl/workbook.xml'));
        $rels = simplexml_load_string($zip->getFromName('xl/_rels/workbook.xml.rels'));
        $targets = [];
        foreach ($rels->Relationship as $r) $targets[(string) $r['Id']] = (string) $r['Target'];

        $out = [];
        foreach ($wb->sheets->sheet as $sheet) {
            $rid = (string) $sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
            $target = ltrim($targets[$rid], '/');
            $file = str_starts_with($target, 'xl/') ? $target : 'xl/' . $target;
            $sx = simplexml_load_string($zip->getFromName($file));
            $rows = [];
            foreach ($sx->sheetData->row as $row) {
                $cells = [];
                foreach ($row->c as $c) {
                    $col = self::colIndex(preg_replace('/\d/', '', (string) $c['r']));
                    $t = (string) $c['t'];
                    $v = isset($c->v) ? (string) $c->v : null;
                    $cells[$col] = match ($t) {
                        's' => $shared[(int) $v],
                        'inlineStr' => (string) $c->is->t,
                        'str', 'e' => $v,
                        'b' => $v === '1',
                        default => $v === null ? null : (preg_match('/^-?\d+$/', $v) ? (int) $v : (float) $v),
                    };
                }
                if ($cells) {
                    $max = max(array_keys($cells));
                    $rows[(int) $row['r']] = array_replace(array_fill(0, $max + 1, null), $cells);
                }
            }
            $out[(string) $sheet['name']] = $rows;
        }
        $zip->close();
        return $out;
    }

    private static function colIndex(string $letters): int
    {
        $n = 0;
        foreach (str_split($letters) as $ch) $n = $n * 26 + (ord($ch) - 64);
        return $n - 1;
    }
}
