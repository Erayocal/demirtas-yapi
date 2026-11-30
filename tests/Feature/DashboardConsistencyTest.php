<?php

namespace Tests\Feature;

use App\Services\DashboardService;
use App\Services\LegacyImportService;
use App\Services\ReceivablesService;
use Tests\TestCase;

class DashboardConsistencyTest extends TestCase
{
    public function test_panel_vadesi_gecen_ile_nakit_tahmini_ayni_kapsamda(): void
    {
        (new LegacyImportService())->run(dirname(__DIR__, 2) . '/database/data/demirtas_eski_kayitlar.xlsx', '1.000000');
        $today = '2026-11-29';
        $aging = (new ReceivablesService())->agingReport($today)['totals'];
        $forecast = (new DashboardService())->cashForecast($today);
        // Yaşlandırmadaki vadesi geçmiş tutar = tahmindeki "tarihe bağlanamayan" vadesi geçmiş tutar
        $this->assertSame($aging['total'] - $aging['not_due'], $forecast['overdue']);
        $this->http('GET', '/panel?tarih=' . $today, [], $this->user('patron'))->assertOk()->assertSee('Vadesi geçen alacak');
    }
}
