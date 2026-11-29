<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderLine extends Model
{
    public $timestamps = false;
    protected $guarded = ['id'];
    protected $casts = ['qty' => 'int', 'base_qty' => 'int', 'unit_price' => 'int', 'discount_bp' => 'int', 'vat_rate' => 'int', 'shipped_base_qty' => 'int'];

    public function order(): BelongsTo { return $this->belongsTo(Order::class); }
    public function product(): BelongsTo { return $this->belongsTo(Product::class); }

    public function remainingBaseQty(): int { return $this->base_qty - $this->shipped_base_qty; }
}
