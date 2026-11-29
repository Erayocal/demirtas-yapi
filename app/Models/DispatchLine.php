<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DispatchLine extends Model
{
    public $timestamps = false;
    protected $guarded = ['id'];
    protected $casts = ['base_qty' => 'int'];

    public function dispatch(): BelongsTo { return $this->belongsTo(Dispatch::class); }
    public function orderLine(): BelongsTo { return $this->belongsTo(OrderLine::class); }
}
