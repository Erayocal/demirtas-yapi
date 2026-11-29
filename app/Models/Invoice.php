<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Invoice extends Model
{
    use Auditable;

    protected $guarded = ['id'];
    protected $casts = [
        'issue_date' => 'date', 'due_date' => 'date', 'vat_breakdown' => 'array',
        'gross_total' => 'int', 'line_discount_total' => 'int', 'general_discount_total' => 'int',
        'tax_base_total' => 'int', 'vat_total' => 'int', 'grand_total' => 'int',
    ];

    public function account(): BelongsTo { return $this->belongsTo(Account::class); }
    public function lines(): HasMany { return $this->hasMany(InvoiceLine::class); }
    public function dispatches(): HasMany { return $this->hasMany(Dispatch::class); }
}
