<?php

namespace App\Console\Commands;

use App\Services\ImportReportExporter;
use App\Services\LegacyImportService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Canlı ortam kurulumu (her deploy'da güvenle çalıştırılabilir):
 *  - rol kullanıcılarını oluşturur/günceller
 *  - eski Excel kayıtlarını YALNIZCA ilk kez aktarır (sonraki deploy'larda kullanıcıların
 *    girdiği verinin üzerine yazmamak için)
 */
class SetupDemo extends Command
{
    protected $signature = 'demirtas:setup {--force-import : Aktarımı daha önce yapılmış olsa da tekrar çalıştır}';
    protected $description = 'Deneme kullanıcılarını oluşturur ve ilk veri aktarımını yapar';

    public function handle(LegacyImportService $import, ImportReportExporter $exporter): int
    {
        $this->call('db:seed', ['--class' => DatabaseSeeder::class, '--force' => true]);
        if (DB::table('import_runs')->exists() && !$this->option('force-import')) {
            $this->info('Aktarım daha önce yapılmış, atlandı.');
            return self::SUCCESS;
        }
        $file = database_path('data/demirtas_eski_kayitlar.xlsx');
        $result = $import->run($file);
        $exporter->export($result['cari'], $result['products'], $result['summary'], storage_path('app/aktarim_raporu.xlsx'), ImportLegacyData::ASSUMPTIONS);
        $this->info('Aktarım tamamlandı: ' . json_encode($result['summary'], JSON_UNESCAPED_UNICODE));
        return self::SUCCESS;
    }
}
