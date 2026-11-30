<?php

namespace App\Support;

use App\Core\Config;

/** Faturayı düzenleyen firma bilgileri (hayali). Gerçek kurulumda ortam değişkenleriyle verilir. */
final class Company
{
    public static function get(string $key): string
    {
        $defaults = [
            'name' => ['COMPANY_NAME', 'Demirtaş Yapı Market Ltd. Şti.'],
            'vkn' => ['COMPANY_VKN', '1234567808'],              // kontrol hanesi geçerli, hayali
            'tax_office' => ['COMPANY_TAX_OFFICE', 'Sivas İhtisas'],
            'street' => ['COMPANY_STREET', 'Organize Sanayi Bölgesi 3. Cadde No: 12'],
            'district' => ['COMPANY_DISTRICT', 'Merkez'],
            'city' => ['COMPANY_CITY', 'Sivas'],
            'postal_code' => ['COMPANY_POSTAL', '58000'],
            'phone' => ['COMPANY_PHONE', '+903462230000'],
            'email' => ['COMPANY_EMAIL', 'muhasebe@demirtasyapi.test'],
            // Dövizli işlemlerde kullanılan TCMB kuru: buying = döviz alış, selling = döviz satış
            'fx_rate_type' => ['FX_RATE_TYPE', 'selling'],   // tedarikçi borcu: EUR'yu bankadan satış kuruyla alırız
            'einvoice_profile' => ['EINVOICE_PROFILE', 'TEMELFATURA'],
        ];
        [$env, $default] = $defaults[$key];
        return (string) Config::get($env, $default);
    }
}
