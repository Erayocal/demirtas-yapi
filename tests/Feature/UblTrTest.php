<?php

namespace Tests\Feature;

use App\Core\Db;
use App\Services\EInvoice\AmountInWords;
use App\Services\EInvoice\UblTrBuilder;
use App\Services\SalesException;
use App\Services\SalesService;
use DOMDocument;
use DOMXPath;
use Tests\TestCase;

class UblTrTest extends TestCase
{
    private const XSD = __DIR__ . '/../fixtures/ubltr-xsd/maindoc/UBL-Invoice-2.1.xsd';

    private function makeInvoice(string $taxId, string $taxType, string $name): array
    {
        $p = $this->user('patron');
        $acc = $this->customer(['code' => '120.01.999', 'name' => $name, 'tax_id' => $taxId, 'tax_id_type' => $taxType,
            'tax_office' => 'Sivas İhtisas', 'city' => 'Sivas', 'district' => 'Merkez', 'risk_unlimited' => 1]);
        $stock = ['MERKEZ' => 10_000_000];
        $cim = $this->product(['code' => 'CMN-X', 'name' => 'Ürün CMN-X', 'unit' => 'TORBA', 'vat_rate' => 20, 'sale_price' => 300_00, 'cost_price' => 1], [], $stock);
        $dmr = $this->product(['code' => 'DMR-X', 'name' => 'Ürün DMR-X', 'unit' => 'KG', 'vat_rate' => 20, 'sale_price' => 30_00, 'cost_price' => 1], ['TON' => [1000, 1]], $stock);
        $k10 = $this->product(['code' => 'HRD-X', 'name' => 'Ürün HRD-X', 'unit' => 'ADET', 'vat_rate' => 10, 'sale_price' => 1_250_00, 'cost_price' => 1], [], $stock);
        $k1 = $this->product(['code' => 'KRS-X', 'name' => 'Ürün KRS-X', 'unit' => 'ADET', 'vat_rate' => 1, 'sale_price' => 99_99, 'cost_price' => 1], [], $stock);
        $s = new SalesService();
        $o = $s->createOrder($acc, [
            ['product_id' => $cim['id'], 'qty' => 100, 'discount_pct' => 5],
            ['product_id' => $dmr['id'], 'unit' => 'TON', 'qty' => '1.25'],
            ['product_id' => $k10['id'], 'qty' => 3, 'discount_pct' => '12.5'],
            ['product_id' => $k1['id'], 'qty' => 7],
        ], $p, $this->warehouses['MERKEZ'], ['type' => 'pct', 'value' => 3]);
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
        $xml = (new UblTrBuilder())->build($this->makeInvoice('6769870447', 'VKN', 'Doğan Yapı Market Ltd. Şti.'));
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
        $x = $this->xpath((new UblTrBuilder())->build($inv));
        $sum = fn (string $q) => (int) round(array_sum(array_map(fn ($n) => (float) $n->nodeValue * 100, iterator_to_array($x->query($q)))));
        $this->assertMatchesRegularExpression('/^[A-Z0-9]{3}20[0-9]{2}[0-9]{9}$/', $x->evaluate('string(/inv:Invoice/cbc:ID)'));
        $this->assertSame('TR1.2', $x->evaluate('string(/inv:Invoice/cbc:CustomizationID)'));
        $this->assertSame(4, (int) $x->evaluate('string(/inv:Invoice/cbc:LineCountNumeric)'));
        $lines = $sum('/inv:Invoice/cac:InvoiceLine/cbc:LineExtensionAmount');
        $this->assertSame((int) $inv['tax_base_total'], $lines);
        $this->assertSame($lines, $sum('/inv:Invoice/cac:LegalMonetaryTotal/cbc:TaxExclusiveAmount'));
        $this->assertSame($sum('/inv:Invoice/cac:InvoiceLine/cac:TaxTotal/cbc:TaxAmount'), $sum('/inv:Invoice/cac:TaxTotal/cbc:TaxAmount'));
        $this->assertSame($sum('/inv:Invoice/cac:TaxTotal/cac:TaxSubtotal/cbc:TaxAmount'), $sum('/inv:Invoice/cac:TaxTotal/cbc:TaxAmount'));
        $this->assertSame(3, $x->query('/inv:Invoice/cac:TaxTotal/cac:TaxSubtotal')->length);   // %20, %10, %1
        foreach ($x->query('/inv:Invoice/cac:InvoiceLine') as $l) {
            $gross = (int) round((float) $x->evaluate('string(cac:Price/cbc:PriceAmount)', $l) * 100 * (float) $x->evaluate('string(cbc:InvoicedQuantity)', $l));
            $disc = (int) round((float) $x->evaluate('string(cac:AllowanceCharge/cbc:Amount)', $l) * 100);
            $this->assertSame($gross - $disc, (int) round((float) $x->evaluate('string(cbc:LineExtensionAmount)', $l) * 100));
        }
        $this->assertSame((int) $inv['grand_total'], $sum('/inv:Invoice/cac:LegalMonetaryTotal/cbc:PayableAmount'));
        $units = array_map(fn ($n) => $n->getAttribute('unitCode'), iterator_to_array($x->query('//cbc:InvoicedQuantity')));
        $this->assertSame(['BG', 'TNE', 'C62', 'C62'], $units);
    }

    public function test_tckn_alicida_ad_soyad_zorunlu(): void
    {
        $x = $this->xpath((new UblTrBuilder())->build($this->makeInvoice('10000000146', 'TCKN', 'Murat Sevim - Sevim Nalbur')));
        $p = '/inv:Invoice/cac:AccountingCustomerParty/cac:Party';
        $this->assertSame('TCKN', $x->evaluate("string($p/cac:PartyIdentification/cbc:ID/@schemeID)"));
        $this->assertSame('Murat', $x->evaluate("string($p/cac:Person/cbc:FirstName)"));
        $this->assertSame('Sevim', $x->evaluate("string($p/cac:Person/cbc:FamilyName)"));
    }

    public function test_vkn_siz_cariye_xml_uretilmez(): void
    {
        $inv = $this->makeInvoice('6769870447', 'VKN', 'Test');
        Db::update('accounts', (int) $inv['account_id'], ['tax_id' => null, 'tax_id_type' => null]);
        $this->expectException(SalesException::class);
        (new UblTrBuilder())->build($inv);
    }

    public function test_xml_web_uzerinden_indirilir(): void
    {
        $inv = $this->makeInvoice('6769870447', 'VKN', 'Test');
        $this->http('GET', "/faturalar/{$inv['id']}/ubl.xml", [], $this->user('muhasebe'))->assertOk()
            ->assertHeader('Content-Type', 'application/xml')->assertSee('<cbc:CustomizationID>TR1.2</cbc:CustomizationID>');
    }

    public function test_yaziyla_tutar(): void
    {
        $this->assertSame('BinİkiYüzOtuzDörtTürkLirasıElliAltıKuruş', AmountInWords::tl(123456));
        $this->assertSame('YüzBinTürkLirası', AmountInWords::tl(10_000_000));
        $this->assertSame('İkiMilyonOnBirTürkLirası', AmountInWords::tl(200_001_100));
        $this->assertSame('SıfırTürkLirasıBeşKuruş', AmountInWords::tl(5));
    }
}
