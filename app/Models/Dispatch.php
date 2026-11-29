<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** İrsaliye (sevk). Bir sipariş birden çok irsaliyeyle kısmi sevk edilebilir. */
class Dispatch extends Model
{
    use Auditable;

    protected $guarded = ['id'];
    protected $casts = ['dispatched_at' => 'datetime'];

    public function order(): BelongsTo { return $this->belongsTo(Order::class); }
    public function warehouse(): BelongsTo { return $this->belongsTo(Warehouse::class); }
    public function lines(): HasMany { return $this->hasMany(DispatchLine::class); }
    public function invoice(): BelongsTo { return $this->belongsTo(Invoice::class); }
}
