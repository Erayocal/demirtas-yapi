<?php

namespace App\Console\Commands;

use App\Services\ImportReportExporter;
use App\Services\LegacyImportService;
use Illuminate\Console\Command;

/**
 * Kullanım:
 *   php artisan demirtas:import database/data/demirtas_eski_kayitlar.xlsx
 *   php artisan demirtas:import dosya.xlsx --eur-rate=36.7420   (TCMB'ye erişilemezse)
 * Tekrar çalıştırılabilir: ikinci çalıştırmada kayıtlar çoğalmaz.
 */
class ImportLegacyData extends Command
{
    protected $signature = 'demirtas:import {file} {--eur-rate= : 31.12.2025 EUR kuru (TCMB)} {--report=storage/app/aktarim_raporu.xlsx}';
    protected $description = 'Eski Excel kayıtlarını (cariler + ürünler) aktarır ve aktarım raporu üretir';

    public const ASSUMPTIONS = [
        'Açılış bakiyeleri ve stoklar 31.12.2025 tarihli tek bir açılış hareketi olarak yazıldı; yaşlandırmada bu tarih vade kabul edildi.',
        'Aynı VKN/TCKN = aynı firma. Mükerrer kartlar birleştirildi, bakiyeleri silinmeden ana karta ayrı satır olarak eklendi (muhasebe çift kayıt olup olmadığını teyit etmeli).',
        'VKN\'si olmayan ama ismi benzeyen kartlar otomatik birleştirilmedi, sadece uyarı verildi.',
        'Risk limiti boş olan müşteriye limit 0 verildi (siparişleri patron onayına düşer). "limitsiz" yazanlar limitsiz.',
        'B/A boşsa müşteri borçlu, tedarikçi alacaklı kabul edildi. Negatif tutarlar ters yönde kaydedildi.',
        '"?" ve "yaklaşık 15 bin" gibi kesin olmayan bakiyeler aktarılmadı; kart açıldı, bakiye muhasebe tarafından girilmeli.',
        'KDV %18 -> %20, %8 -> %10 (10.07.2023 oran değişikliği).',
        '"KDV dahil" yazan fiyatlar KDV hariçe çevrildi; diğer fiyatlar KDV hariç kabul edildi (Açıklama sayfası).',
        'Negatif, "sayılacak" veya okunamayan stoklar 0 ile açıldı ve sayım listesine alındı. Stoklar Ekim 2025 sayımından sonra elle güncellendiği için tüm ürünlerde ilk ay sayım önerilir.',
        'Çakışan stok kodlarında kod, kategorisi kod önekiyle uyan üründe kaldı; diğerine yeni kod verildi. Yeni kodlar mevcut en büyük numaradan devam eder (boşluklar doldurulmaz; silinmiş bir kod yeniden kullanılmasın diye).',
        'EUR bakiyeler TCMB 31.12.2025 döviz satış kuruyla TL\'ye çevrildi (ayarla değiştirilebilir); döviz tutarı ayrıca saklanır.',
        'Ayrılan satışçı ("Hakan Bey") cariye atanmadı.',
    ];

    public function handle(LegacyImportService $service, ImportReportExporter $exporter): int
    {
        $file = $this->argument('file');
        if (!is_file($file)) { $this->error("Dosya bulunamadı: $file"); return self::FAILURE; }

        $result = $service->run($file, $this->option('eur-rate'));
        foreach ($result['summary'] as $sheet => $counts) {
            $this->info($sheet);
            $this->table(['Durum', 'Satır'], collect($counts)->map(fn ($v, $k) => [$k, $v])->values());
        }
        $out = base_path($this->option('report'));
        @mkdir(dirname($out), 0775, true);
        $exporter->export($result['cari'], $result['products'], $result['summary'], $out, self::ASSUMPTIONS);
        $this->info("Aktarım raporu: $out (import_runs #{$result['run_id']})");
        return self::SUCCESS;
    }
}
