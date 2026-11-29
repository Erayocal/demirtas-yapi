<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/** Stokta her değişiklik bir hareket satırıdır. Hareketler düzeltilmez; ters hareketle iptal edilir. */
class StockMovement extends Model
{
    use Auditable;

    protected $guarded = ['id'];
    protected $casts = ['qty' => 'int', 'moved_at' => 'datetime'];

    public function product(): BelongsTo { return $this->belongsTo(Product::class); }
    public function warehouse(): BelongsTo { return $this->belongsTo(Warehouse::class); }
    public function document(): MorphTo { return $this->morphTo(); }
}
