<?php

namespace App\Models;

use App\Domain\Stock\UnitConverter;
use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Product extends Model
{
    use Auditable, SoftDeletes;

    protected $guarded = ['id', 'legacy_key'];
    protected $attributes = ['is_active' => true];
    protected $casts = ['cost_price' => 'int', 'sale_price' => 'int', 'critical_stock' => 'int', 'vat_rate' => 'int', 'is_active' => 'bool'];

    public function units(): HasMany { return $this->hasMany(ProductUnit::class); }
    public function movements(): HasMany { return $this->hasMany(StockMovement::class); }
    public function supplier(): BelongsTo { return $this->belongsTo(Account::class, 'supplier_account_id'); }

    public function converter(): UnitConverter
    {
        $alt = [];
        foreach ($this->units as $u) $alt[$u->unit] = [$u->factor_num, $u->factor_den];
        return new UnitConverter($this->unit, $alt);
    }

    /** Stok (milli, temel birim). Depo ve tarih verilirse o depoda o andaki miktar. */
    public function stock(?int $warehouseId = null, ?string $at = null): int
    {
        return (int) $this->movements()
            ->when($warehouseId, fn ($q) => $q->where('warehouse_id', $warehouseId))
            ->when($at, fn ($q) => $q->where('moved_at', '<=', $at))
            ->sum('qty');
    }

    /** @return string[] satılabilir birimler (temel + ek) */
    public function sellableUnits(): array
    {
        return array_merge([$this->unit], $this->units->pluck('unit')->all());
    }
}
