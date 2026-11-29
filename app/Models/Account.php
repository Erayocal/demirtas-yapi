<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

/** Cari kart. Bakiye saklanmaz; hareketlerden hesaplanır. */
class Account extends Model
{
    use Auditable, SoftDeletes;

    protected $guarded = ['id', 'legacy_key'];
    protected $attributes = ['is_active' => true, 'sales_blocked' => false, 'cash_only' => false,
        'risk_unlimited' => false, 'currency' => 'TRY', 'payment_term_days' => 30];
    protected $casts = [
        'risk_unlimited' => 'bool', 'cash_only' => 'bool', 'sales_blocked' => 'bool', 'is_active' => 'bool',
        'last_activity_date' => 'date', 'risk_limit' => 'int',
    ];

    public function transactions(): HasMany { return $this->hasMany(AccountTransaction::class); }
    public function orders(): HasMany { return $this->hasMany(Order::class); }
    public function salesperson(): BelongsTo { return $this->belongsTo(User::class, 'salesperson_id'); }

    /** TL bakiye, kuruş. + = cari bize borçlu */
    public function balance(?string $asOf = null): int
    {
        return (int) $this->transactions()
            ->when($asOf, fn ($q) => $q->where('date', '<=', $asOf))
            ->sum(DB::raw('debit - credit'));
    }

    /** Döviz bakiyesi (EUR cari için), sent */
    public function fxBalance(): int
    {
        return (int) $this->transactions()->where('currency', $this->currency)->sum('fx_amount');
    }

    /** Satışçı yalnızca kendisine atanmış carileri görür. */
    public function scopeVisibleTo(Builder $q, User $user): Builder
    {
        return $user->role === 'satisci' ? $q->where('salesperson_id', $user->id) : $q;
    }

    public function scopeCustomers(Builder $q): Builder { return $q->where('type', 'customer'); }
}
