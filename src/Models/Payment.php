<?php

namespace App\Models;

final class Payment
{
    public const METHODS = ['cash' => 'Nakit', 'transfer' => 'Havale/EFT', 'card' => 'Kredi Kartı', 'cheque' => 'Çek'];
    public const CHEQUE_STATUSES = ['portfolio' => 'Portföyde', 'collected' => 'Tahsil edildi', 'bounced' => 'Karşılıksız'];
    /** Tedarikçiye verdiğimiz kendi çeklerimiz */
    public const GIVEN_CHEQUE_STATUSES = ['given' => 'Ödenecek', 'paid' => 'Ödendi', 'bounced' => 'Karşılıksız kaldı'];
}
