<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class AccountTransaction extends Model
{
    use Auditable;

    protected $guarded = ['id'];
    protected $casts = ['date' => 'date', 'due_date' => 'date', 'debit' => 'int', 'credit' => 'int', 'fx_amount' => 'int'];

    public function account(): BelongsTo { return $this->belongsTo(Account::class); }
    public function document(): MorphTo { return $this->morphTo(); }
}
