<?php

return [
    'required' => ':attribute alanı zorunludur.',
    'required_if' => ':other :value olduğunda :attribute zorunludur.',
    'email' => ':attribute geçerli bir e-posta adresi olmalıdır.',
    'numeric' => ':attribute sayı olmalıdır.',
    'integer' => ':attribute tam sayı olmalıdır.',
    'string' => ':attribute metin olmalıdır.',
    'array' => ':attribute liste olmalıdır.',
    'uuid' => ':attribute geçerli bir UUID olmalıdır.',
    'date' => ':attribute geçerli bir tarih olmalıdır.',
    'after_or_equal' => ':attribute, :date tarihinden önce olamaz.',
    'different' => ':attribute ile :other farklı olmalıdır.',
    'exists' => 'Seçilen :attribute geçersiz.',
    'unique' => ':attribute zaten kullanılıyor.',
    'in' => 'Seçilen :attribute geçersiz.',
    'regex' => ':attribute biçimi geçersiz (ör. 12 veya 12,5).',
    'min' => ['numeric' => ':attribute en az :min olmalıdır.', 'array' => ':attribute en az :min öğe içermelidir.', 'string' => ':attribute en az :min karakter olmalıdır.'],
    'max' => ['numeric' => ':attribute en fazla :max olabilir.', 'string' => ':attribute en fazla :max karakter olabilir.'],
    'attributes' => [
        'account_id' => 'Cari', 'warehouse_id' => 'Depo', 'lines' => 'Sipariş satırları', 'lines.*.product_id' => 'Ürün',
        'lines.*.qty' => 'Miktar', 'lines.*.unit_price' => 'Birim fiyat', 'lines.*.discount_pct' => 'İskonto',
        'method' => 'Ödeme türü', 'amount' => 'Tutar', 'date' => 'Tarih', 'cheque_due_date' => 'Çek vadesi', 'cheque_number' => 'Çek no',
        'code' => 'Kod', 'name' => 'Ünvan', 'tax_id' => 'VKN/TCKN', 'email' => 'E-posta', 'password' => 'Parola',
        'qty' => 'Miktar', 'from' => 'Kaynak depo', 'to' => 'Hedef depo', 'risk_limit' => 'Risk limiti', 'payment_term_days' => 'Vade',
    ],
    'values' => ['method' => ['cheque' => 'çek']],
];
