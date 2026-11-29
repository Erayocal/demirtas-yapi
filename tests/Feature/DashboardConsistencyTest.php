<?php

namespace Tests\Feature;

use App\Services\DashboardService;
use App\Services\LegacyImportService;
use App\Services\ReceivablesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardConsistencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_panel_vadesi_gecen_ile_nakit_tahmini_ayni_kapsamda(): void
    {
        $this->seed();
        app(LegacyImportService::class)->run(base_path('database/data/demirtas_eski_kayitlar.xlsx'), '1.000000');
        $today = '2026-11-29';
        $aging = app(ReceivablesService::class)->agingReport($today)['totals'];
        $forecast = app(DashboardService::class)->cashForecast($today);
        // Yaşlandırmadaki vadesi geçmiş tutar = tahmindeki "tarihe bağlanamayan" vadesi geçmiş tutar
        $this->assertSame($aging['total'] - $aging['not_due'], $forecast['overdue']);
    }
}
