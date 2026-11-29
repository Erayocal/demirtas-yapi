<?php

namespace App\Services\EInvoice;

use App\Domain\Support\Money;
use App\Domain\Support\Quantity;
use App\Models\Account;
use App\Models\Invoice;
use App\Services\SalesException;
use DOMDocument;
use DOMElement;

/**
 * GİB UBL-TR 1.2 e-Fatura XML üretimi.
 *
 * Kapsam: Entegratöre gönderim ve mali mühür/imza yok (brif gereği). ext:UBLExtensions içinde
 * işaretli bir imza yer tutucusu bulunur; entegratör onu XAdES imzasıyla değiştirir.
 * cac:Signature referansı UBL-TR'de zorunlu olduğu için eklenir.
 * Doğrulama: GİB UBL-TR 1.2 paketindeki UBL-Invoice-2.1.xsd ile (tests/Feature/UblTrTest).
 *
 * İskonto gösterimi: Satır iskontosu ve genel iskontonun satıra düşen payı, satır seviyesinde
 * cac:AllowanceCharge olarak yazılır. Böylece her satırda
 *   LineExtensionAmount = Miktar × Fiyat − satır AllowanceCharge toplamı = KDV matrahı
 * olur ve satır KDV'si, belge KDV toplamı ve LegalMonetaryTotal birbiriyle kuruşu kuruşuna tutar.
 * Elemanların sırası UBL 2.1 XSD'deki sequence sırasıdır (sıra bozulursa şema reddeder).
 */
final class UblTrBuilder
{
    private const NS = [
        '' => 'urn:oasis:names:specification:ubl:schema:xsd:Invoice-2',
        'cac' => 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2',
        'cbc' => 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2',
        'ext' => 'urn:oasis:names:specification:ubl:schema:xsd:CommonExtensionComponents-2',
    ];

    /** Sistem birimi -> UN/ECE Rec.20 kodu (GİB UnitCodeList'te bulunanlar) */
    public const UNIT_CODES = [
        'ADET' => 'C62', 'KG' => 'KGM', 'TON' => 'TNE', 'M' => 'MTR', 'M2' => 'MTK', 'TORBA' => 'BG',
        'KOVA' => 'BJ', 'KUTU' => 'BX', 'PAKET' => 'PA', 'RULO' => 'RO', 'MAKARA' => 'RL', 'BOY' => 'C62',
    ];

    private DOMDocument $doc;

    public function build(Invoice $invoice): string
    {
        $invoice->loadMissing('account', 'lines.product');
        $acc = $invoice->account;
        if (!$acc->tax_id || !$acc->tax_id_type) {
            throw new SalesException("{$acc->name} carisinin VKN/TCKN bilgisi yok veya geçersiz; e-Fatura XML üretilemez. Önce cari kartı düzeltin.");
        }

        $this->doc = new DOMDocument('1.0', 'UTF-8');
        $this->doc->formatOutput = true;
        $root = $this->doc->createElementNS(self::NS[''], 'Invoice');
        foreach (['cac', 'cbc', 'ext'] as $p) $root->setAttributeNS('http://www.w3.org/2000/xmlns/', "xmlns:$p", self::NS[$p]);
        $root->setAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'xsi:schemaLocation', self::NS[''] . ' UBL-Invoice-2.1.xsd');
        $this->doc->appendChild($root);

        // İmza yeri: GİB şeması UBLExtensions'ı zorunlu tutar ve ExtensionContent içinde başka bir
        // isim alanından tam bir eleman ister (any ##other, lax). Mali mühür/XAdES imzası entegratör
        // tarafından atılacağı için buraya açıkça işaretli bir yer tutucu konur; entegratör onu imzayla değiştirir.
        $content = $this->el($this->el($this->el($root, 'ext:UBLExtensions'), 'ext:UBLExtension'), 'ext:ExtensionContent');
        $content->appendChild($this->doc->createElementNS('urn:demirtas:eimza-yer-tutucu', 'imza:ImzaYeri',
            'Mali mühür / XAdES imzası entegratör tarafından bu elemanın yerine eklenecektir.'));

        $this->el($root, 'cbc:UBLVersionID', '2.1');
        $this->el($root, 'cbc:CustomizationID', 'TR1.2');
        $this->el($root, 'cbc:ProfileID', config('company.einvoice_profile'));
        $this->el($root, 'cbc:ID', $invoice->number);
        $this->el($root, 'cbc:CopyIndicator', 'false');
        $this->el($root, 'cbc:UUID', $invoice->uuid);
        $this->el($root, 'cbc:IssueDate', $invoice->issue_date->format('Y-m-d'));
        $this->el($root, 'cbc:IssueTime', $invoice->created_at->format('H:i:s'));
        $this->el($root, 'cbc:InvoiceTypeCode', 'SATIS');
        $this->el($root, 'cbc:Note', 'Yalnız ' . AmountInWords::tl($invoice->grand_total));
        $this->el($root, 'cbc:Note', 'Vade tarihi: ' . $invoice->due_date->format('d.m.Y'));
        $this->el($root, 'cbc:DocumentCurrencyCode', 'TRY');
        $this->el($root, 'cbc:LineCountNumeric', (string) $invoice->lines->count());

        $this->signature($root);
        $this->party($this->el($root, 'cac:AccountingSupplierParty'), [
            'id' => config('company.vkn'), 'scheme' => 'VKN', 'name' => config('company.name'),
            'street' => config('company.street'), 'district' => config('company.district'), 'city' => config('company.city'),
            'postal' => config('company.postal_code'), 'tax_office' => config('company.tax_office'),
            'phone' => config('company.phone'), 'email' => config('company.email'),
        ]);
        $this->party($this->el($root, 'cac:AccountingCustomerParty'), $this->customer($acc));

        $pm = $this->el($root, 'cac:PaymentMeans');
        $this->el($pm, 'cbc:PaymentMeansCode', 'ZZZ');                      // karşılıklı mutabakat
        $this->el($pm, 'cbc:PaymentDueDate', $invoice->due_date->format('Y-m-d'));

        // Belge KDV toplamı (oran bazında)
        $tt = $this->el($root, 'cac:TaxTotal');
        $this->amount($tt, 'cbc:TaxAmount', $invoice->vat_total);
        foreach ($invoice->vat_breakdown as $rate => $v) $this->taxSubtotal($tt, $v['base'], $v['vat'], (int) $rate);

        $lmt = $this->el($root, 'cac:LegalMonetaryTotal');
        $this->amount($lmt, 'cbc:LineExtensionAmount', $invoice->tax_base_total);
        $this->amount($lmt, 'cbc:TaxExclusiveAmount', $invoice->tax_base_total);
        $this->amount($lmt, 'cbc:TaxInclusiveAmount', $invoice->grand_total);
        $this->amount($lmt, 'cbc:AllowanceTotalAmount', 0);              // iskontolar satırlarda
        $this->amount($lmt, 'cbc:PayableAmount', $invoice->grand_total);

        foreach ($invoice->lines->values() as $i => $l) $this->line($root, $i + 1, $l);

        return $this->doc->saveXML();
    }

    private function line(DOMElement $root, int $no, $l): void
    {
        $line = $this->el($root, 'cac:InvoiceLine');
        $this->el($line, 'cbc:ID', (string) $no);
        $q = $this->el($line, 'cbc:InvoicedQuantity', Quantity::fromMilli($l->qty));
        $q->setAttribute('unitCode', self::UNIT_CODES[$l->unit] ?? 'C62');
        $this->amount($line, 'cbc:LineExtensionAmount', $l->tax_base);

        $discount = $l->line_discount + $l->general_discount_share;
        if ($discount > 0) {
            $ac = $this->el($line, 'cac:AllowanceCharge');
            $this->el($ac, 'cbc:ChargeIndicator', 'false');
            $this->el($ac, 'cbc:AllowanceChargeReason', $l->general_discount_share > 0 ? 'Satır iskontosu + genel iskonto payı' : 'Satır iskontosu');
            $this->el($ac, 'cbc:MultiplierFactorNumeric', number_format($discount / max(1, $l->gross), 4, '.', ''));
            $this->amount($ac, 'cbc:Amount', $discount);
            $this->amount($ac, 'cbc:BaseAmount', $l->gross);
        }

        $tt = $this->el($line, 'cac:TaxTotal');
        $this->amount($tt, 'cbc:TaxAmount', $l->vat);
        $this->taxSubtotal($tt, $l->tax_base, $l->vat, $l->vat_rate);

        $item = $this->el($line, 'cac:Item');
        $this->el($item, 'cbc:Name', $l->product->name);
        $this->el($this->el($item, 'cac:SellersItemIdentification'), 'cbc:ID', $l->product->code);

        $price = $this->el($line, 'cac:Price');
        $this->amount($price, 'cbc:PriceAmount', $l->unit_price);
    }

    private function taxSubtotal(DOMElement $parent, int $base, int $vat, int $rate): void
    {
        $st = $this->el($parent, 'cac:TaxSubtotal');
        $this->amount($st, 'cbc:TaxableAmount', $base);
        $this->amount($st, 'cbc:TaxAmount', $vat);
        $this->el($st, 'cbc:Percent', (string) $rate);
        $cat = $this->el($st, 'cac:TaxCategory');
        // GİB kuralı: KDV tutarı 0 ise (oran 0 veya küçük matrahta yuvarlama) muafiyet açıklaması zorunlu
        if ($vat === 0) $this->el($cat, 'cbc:TaxExemptionReason', $rate === 0 ? 'KDV istisnası' : 'Matrah küçüklüğü nedeniyle yuvarlamada KDV oluşmadı');
        $scheme = $this->el($cat, 'cac:TaxScheme');
        $this->el($scheme, 'cbc:Name', 'KDV');
        $this->el($scheme, 'cbc:TaxTypeCode', '0015');                   // GİB vergi kodu: KDV
    }

    private function signature(DOMElement $root): void
    {
        $sig = $this->el($root, 'cac:Signature');
        $this->el($sig, 'cbc:ID', config('company.vkn'))->setAttribute('schemeID', 'VKN_TCKN');
        $sp = $this->el($sig, 'cac:SignatoryParty');
        $this->el($this->el($sp, 'cac:PartyIdentification'), 'cbc:ID', config('company.vkn'))->setAttribute('schemeID', 'VKN');
        $addr = $this->el($sp, 'cac:PostalAddress');
        $this->el($addr, 'cbc:CitySubdivisionName', config('company.district'));
        $this->el($addr, 'cbc:CityName', config('company.city'));
        $this->el($this->el($addr, 'cac:Country'), 'cbc:Name', 'Türkiye');
        $this->el($this->el($this->el($sig, 'cac:DigitalSignatureAttachment'), 'cac:ExternalReference'), 'cbc:URI', '#Signature');
    }

    private function customer(Account $a): array
    {
        $d = ['id' => $a->tax_id, 'scheme' => $a->tax_id_type, 'name' => $a->name, 'street' => null,
            'district' => $a->district ?: 'Merkez', 'city' => $a->city ?: 'Sivas', 'postal' => null,
            'tax_office' => $a->tax_office, 'phone' => $a->phone, 'email' => $a->email];
        if ($a->tax_id_type === 'TCKN') {
            // Şahıs firması: "Murat Sevim - Sevim Nalbur" -> Ad: Murat, Soyad: Sevim
            $person = trim(explode(' - ', $a->name)[0]);
            $parts = preg_split('/\s+/u', $person);
            $d['family'] = count($parts) > 1 ? array_pop($parts) : $person;
            $d['first'] = $parts ? implode(' ', $parts) : $person;
        }
        return $d;
    }

    private function party(DOMElement $wrapper, array $p): void
    {
        $party = $this->el($wrapper, 'cac:Party');
        $this->el($this->el($party, 'cac:PartyIdentification'), 'cbc:ID', $p['id'])->setAttribute('schemeID', $p['scheme']);
        $this->el($this->el($party, 'cac:PartyName'), 'cbc:Name', $p['name']);
        $addr = $this->el($party, 'cac:PostalAddress');
        if ($p['street']) $this->el($addr, 'cbc:StreetName', $p['street']);
        $this->el($addr, 'cbc:CitySubdivisionName', $p['district']);
        $this->el($addr, 'cbc:CityName', $p['city']);
        if ($p['postal']) $this->el($addr, 'cbc:PostalZone', $p['postal']);
        $this->el($this->el($addr, 'cac:Country'), 'cbc:Name', 'Türkiye');
        if ($p['tax_office']) $this->el($this->el($this->el($party, 'cac:PartyTaxScheme'), 'cac:TaxScheme'), 'cbc:Name', $p['tax_office']);
        if ($p['phone'] || $p['email']) {
            $c = $this->el($party, 'cac:Contact');
            if ($p['phone']) $this->el($c, 'cbc:Telephone', $p['phone']);
            if ($p['email']) $this->el($c, 'cbc:ElectronicMail', $p['email']);
        }
        if (isset($p['first'])) {
            $per = $this->el($party, 'cac:Person');
            $this->el($per, 'cbc:FirstName', $p['first']);
            $this->el($per, 'cbc:FamilyName', $p['family']);
        }
    }

    private function amount(DOMElement $parent, string $name, int $kurus): DOMElement
    {
        $e = $this->el($parent, $name, Money::toTl($kurus));
        $e->setAttribute('currencyID', 'TRY');
        return $e;
    }

    private function el(DOMElement $parent, string $qname, ?string $text = null): DOMElement
    {
        [$prefix] = explode(':', $qname);
        $e = $this->doc->createElementNS(self::NS[$prefix], $qname);
        if ($text !== null) $e->appendChild($this->doc->createTextNode($text));
        $parent->appendChild($e);
        return $e;
    }
}
