<?php

namespace Tests\Unit;

use App\Services\ExchangeRateService;
use PHPUnit\Framework\TestCase;

class ExchangeRateParseTest extends TestCase
{
    public function test_tcmb_xml_cozumlenir_ve_birim_bolunur(): void
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?><Tarih_Date Tarih="31.12.2025" Date="12/31/2025">'
            . '<Currency CrossOrder="0" Kod="USD" CurrencyCode="USD"><Unit>1</Unit><ForexBuying>42.8457</ForexBuying><ForexSelling>42.9229</ForexSelling></Currency>'
            . '<Currency CrossOrder="9" Kod="EUR" CurrencyCode="EUR"><Unit>1</Unit><ForexBuying>50.2859</ForexBuying><ForexSelling>50.3765</ForexSelling></Currency>'
            . '<Currency CrossOrder="5" Kod="JPY" CurrencyCode="JPY"><Unit>100</Unit><ForexBuying>22.4810</ForexBuying><ForexSelling>22.6298</ForexSelling></Currency>'
            . '<Currency Kod="XDR" CurrencyCode="XDR"><Unit>1</Unit><ForexBuying>46.1</ForexBuying><ForexSelling></ForexSelling></Currency>'
            . '</Tarih_Date>';
        $r = ExchangeRateService::parse($xml);
        $this->assertSame(['50.285900', '50.376500'], $r['EUR']);   // canlıda TCMB'den gelen 31.12.2025 değerleri
        $this->assertSame(['0.224810', '0.226298'], $r['JPY']);      // 100 birim -> 1 birim
        $this->assertArrayNotHasKey('XDR', $r);                         // satış kuru yoksa alınmaz
        $this->assertNull(ExchangeRateService::parse('bozuk'));
    }
}
