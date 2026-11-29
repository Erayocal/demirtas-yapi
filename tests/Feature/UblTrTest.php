<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\EInvoice\AmountInWords;
use App\Services\EInvoice\UblTrBuilder;
use App\Services\SalesException;
use App\Services\SalesService;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class UblTrTest extends TestCase
{
    use RefreshDatabase;

    private const XSD = __DIR__ . '/../fixtures/ubltr-xsd/maindoc/UBL-Invoice-2.1.xsd';

    private function makeInvoice(string $taxId, string $taxType, string $name)
    {
        $this->seed();
        $p = User::where('role', 'patron')->first();
        $w = Warehouse::create(['code' => 'MERKEZ', 'name' => 'Merkez']);
        $acc = Account::create(['code' => '120.01.999', 'type' => 'customer', 'name' => $name, 'tax_id' => $taxId, 'tax_id_type' => $taxType,
            'tax_office' => 'Sivas İhtisas', 'city' => 'Sivas', 'district' => 'Merkez', 'risk_unlimited' => true]);
        $mk = function ($code, $unit, $price, $vat) use ($w) {
            $prod = Product::create(['code' => $code, 'name' => "Ürün $code", 'category' => 'Test', 'unit' => $unit, 'vat_rate' => $vat, 'sale_price' => $price, 'cost_price' => 1]);
            DB::table('stock_movements')->insert(['product_id' => $prod->id, 'warehouse_id' => $w->id, 'qty' => 10_000_000, 'type' => 'opening',
                'moved_at' => '2025-12-31', 'created_at' => now(), 'updated_at' => now()]);
            return $prod;
        };
        $cim = $mk('CMN-X', 'TORBA', 300_00, 20);
        $dmr = $mk('DMR-X', 'KG', 30_00, 20);
        $dmr->units()->create(['unit' => 'TON', 'factor_num' => 1000, 'factor_den' => 1]);
        $k10 = $mk('HRD-X', 'ADET', 1_250_00, 10);
        $k1 = $mk('KRS-X', 'ADET', 99_99, 1);
        $s = app(SalesService::class);
        $o = $s->createOrder($acc, [
            ['product_id' => $cim->id, 'qty' => 100, 'discount_pct' => 5],
            ['product_id' => $dmr->id, 'unit' => 'TON', 'qty' => '1.25'],
            ['product_id' => $k10->id, 'qty' => 3, 'discount_pct' => '12.5'],
            ['product_id' => $k1->id, 'qty' => 7],
        ], $p, $w->id, ['type' => 'pct', 'value' => 3]);
        return $s->shipAllAndInvoice($o, $p);
    }

    private function xpath(string $xml): DOMXPath
    {
        $d = new DOMDocument();
        $d->loadXML($xml);
        $x = new DOMXPath($d);
        $x->registerNamespace('inv', 'urn:oasis:names:specification:ubl:schema:xsd:Invoice-2');
        $x->registerNamespace('cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
        $x->registerNamespace('cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
        return $x;
    }

    public function test_gib_xsd_semasina_uygun(): void
    {
        $xml = app(UblTrBuilder::class)->build($this->makeInvoice('6769870447', 'VKN', 'Doğan Yapı Market Ltd. Şti.'));
        $d = new DOMDocument();
        $d->loadXML($xml);
        libxml_use_internal_errors(true);
        $ok = $d->schemaValidate(self::XSD);
        $errors = array_map(fn ($e) => trim($e->message), libxml_get_errors());
        libxml_clear_errors();
        $this->assertTrue($ok, implode("\n", $errors));
    }

    public function test_tutarlar_kurusu_kurusuna_tutarli_ve_gib_kurallari(): void
    {
        $inv = $this->makeInvoice('6769870447', 'VKN', 'Doğan Yapı Market Ltd. Şti.');
        $x = $this->xpath(app(UblTrBuilder::class)->build($inv));
        $sum = fn (string $q) => (int) round(array_sum(array_map(fn ($n) => (float) $n->nodeValue * 100, iterator_to_array($x->query($q)))));

        // GİB InvoiceIDCheck: ABC2026123456789
        $this->assertMatchesRegularExpression('/^[A-Z0-9]{3}20[0-9]{2}[0-9]{9}$/', $x->evaluate('string(/inv:Invoice/cbc:ID)'));
        $this->assertSame('TR1.2', $x->evaluate('string(/inv:Invoice/cbc:CustomizationID)'));
        $this->assertSame(4, (int) $x->evaluate('string(/inv:Invoice/cbc:LineCountNumeric)'));
        // Satır matrahları = belge LineExtension = TaxExclusive
        $lines = $sum('/inv:Invoice/cac:InvoiceLine/cbc:LineExtensionAmount');
        $this->assertSame($inv->tax_base_total, $lines);
        $this->assertSame($lines, $sum('/inv:Invoice/cac:LegalMonetaryTotal/cbc:TaxExclusiveAmount'));
        // Satır KDV'leri = oran alt toplamları = belge KDV
        $this->assertSame($sum('/inv:Invoice/cac:InvoiceLine/cac:TaxTotal/cbc:TaxAmount'), $sum('/inv:Invoice/cac:TaxTotal/cbc:TaxAmount'));
        $this->assertSame($sum('/inv:Invoice/cac:TaxTotal/cac:TaxSubtotal/cbc:TaxAmount'), $sum('/inv:Invoice/cac:TaxTotal/cbc:TaxAmount'));
        $this->assertSame(3, $x->query('/inv:Invoice/cac:TaxTotal/cac:TaxSubtotal')->length);   // %20, %10, %1
        // Her satırda: Miktar×Fiyat − iskonto = LineExtension
        foreach ($x->query('/inv:Invoice/cac:InvoiceLine') as $l) {
            $gross = (int) round((float) $x->evaluate('string(cac:Price/cbc:PriceAmount)', $l) * 100 * (float) $x->evaluate('string(cbc:InvoicedQuantity)', $l));
            $disc = (int) round((float) $x->evaluate('string(cac:AllowanceCharge/cbc:Amount)', $l) * 100);
            $this->assertSame($gross - $disc, (int) round((float) $x->evaluate('string(cbc:LineExtensionAmount)', $l) * 100));
        }
        $this->assertSame($inv->grand_total, $sum('/inv:Invoice/cac:LegalMonetaryTotal/cbc:PayableAmount'));
        // Birim kodları GİB listesinden: torba BG, ton TNE, adet C62
        $units = array_map(fn ($n) => $n->getAttribute('unitCode'), iterator_to_array($x->query('//cbc:InvoicedQuantity')));
        $this->assertSame(['BG', 'TNE', 'C62', 'C62'], $units);
    }

    public function test_tckn_alicida_ad_soyad_zorunlu(): void
    {
        $xml = app(UblTrBuilder::class)->build($this->makeInvoice('10000000146', 'TCKN', 'Murat Sevim - Sevim Nalbur'));
        $x = $this->xpath($xml);
        $p = '/inv:Invoice/cac:AccountingCustomerParty/cac:Party';
        $this->assertSame('TCKN', $x->evaluate("string($p/cac:PartyIdentification/cbc:ID/@schemeID)"));
        $this->assertSame('Murat', $x->evaluate("string($p/cac:Person/cbc:FirstName)"));
        $this->assertSame('Sevim', $x->evaluate("string($p/cac:Person/cbc:FamilyName)"));
    }

    public function test_vkn_siz_cariye_xml_uretilmez(): void
    {
        $inv = $this->makeInvoice('6769870447', 'VKN', 'Test');
        $inv->account->update(['tax_id' => null, 'tax_id_type' => null]);
        $this->expectException(SalesException::class);
        app(UblTrBuilder::class)->build($inv->fresh());
    }

    public function test_yaziyla_tutar(): void
    {
        $this->assertSame('BinİkiYüzOtuzDörtTürkLirasıElliAltıKuruş', AmountInWords::tl(123456));
        $this->assertSame('YüzBinTürkLirası', AmountInWords::tl(10_000_000));
        $this->assertSame('İkiMilyonOnBirTürkLirası', AmountInWords::tl(200_001_100));
        $this->assertSame('SıfırTürkLirasıBeşKuruş', AmountInWords::tl(5));
    }
}
