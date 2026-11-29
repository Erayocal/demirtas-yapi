<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Tahsilat (direction=in) veya tedarikçiye ödeme (out). Çek ise vade alanları dolar. */
class Payment extends Model
{
    use Auditable;

    public const METHODS = ['cash' => 'Nakit', 'transfer' => 'Havale/EFT', 'card' => 'Kredi Kartı', 'cheque' => 'Çek'];

    protected $guarded = ['id'];
    protected $casts = ['date' => 'date', 'cheque_due_date' => 'date', 'amount' => 'int', 'fx_amount' => 'int'];

    public function account(): BelongsTo { return $this->belongsTo(Account::class); }
}
