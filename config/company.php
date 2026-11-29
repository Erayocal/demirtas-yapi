<?php

// Faturayı düzenleyen firma (hayali). Gerçek kurulumda .env'den verilir.
return [
    'name' => env('COMPANY_NAME', 'Demirtaş Yapı Market Ltd. Şti.'),
    'vkn' => env('COMPANY_VKN', '1234567808'),          // kontrol hanesi geçerli, hayali
    'tax_office' => env('COMPANY_TAX_OFFICE', 'Sivas İhtisas'),
    'street' => env('COMPANY_STREET', 'Organize Sanayi Bölgesi 3. Cadde No: 12'),
    'district' => env('COMPANY_DISTRICT', 'Merkez'),
    'city' => env('COMPANY_CITY', 'Sivas'),
    'postal_code' => env('COMPANY_POSTAL', '58000'),
    'phone' => env('COMPANY_PHONE', '+903462230000'),
    'email' => env('COMPANY_EMAIL', 'muhasebe@demirtasyapi.test'),
    // Dövizli işlemlerde kullanılan TCMB kuru: buying = döviz alış, selling = döviz satış
    'fx_rate_type' => env('FX_RATE_TYPE', 'selling'),   // tedarikçi borcu: EUR'yu bankadan satış kuruyla alırız
    'einvoice_profile' => env('EINVOICE_PROFILE', 'TEMELFATURA'),
];
