<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Order extends Model
{
    use Auditable;

    public const STATUSES = [
        'pending_approval' => 'Patron onayı bekliyor', 'approved' => 'Onaylı', 'partially_shipped' => 'Kısmi sevk',
        'shipped' => 'Sevk edildi', 'rejected' => 'Reddedildi', 'cancelled' => 'İptal',
    ];

    protected $guarded = ['id'];
    protected $casts = ['order_date' => 'date', 'approved_at' => 'datetime', 'total' => 'int'];

    public function account(): BelongsTo { return $this->belongsTo(Account::class); }
    public function salesperson(): BelongsTo { return $this->belongsTo(User::class, 'salesperson_id'); }
    public function warehouse(): BelongsTo { return $this->belongsTo(Warehouse::class); }
    public function lines(): HasMany { return $this->hasMany(OrderLine::class); }
    public function dispatches(): HasMany { return $this->hasMany(Dispatch::class); }

    public function scopeVisibleTo(Builder $q, User $user): Builder
    {
        return $user->role === 'satisci' ? $q->where('salesperson_id', $user->id) : $q;
    }

    public function isShippable(): bool { return in_array($this->status, ['approved', 'partially_shipped'], true); }
}
