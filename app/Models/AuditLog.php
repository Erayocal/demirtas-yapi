<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** İşlem kaydı. Yalnızca eklenir; uygulama içinden değiştirilemez veya silinemez. */
class AuditLog extends Model
{
    public $timestamps = false;
    protected $guarded = [];
    protected $casts = ['old_values' => 'array', 'new_values' => 'array', 'created_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('İşlem kaydı değiştirilemez'));
        static::deleting(fn () => throw new \LogicException('İşlem kaydı silinemez'));
    }

    public static function record(string $event, ?Model $subject, ?array $old = null, ?array $new = null): void
    {
        $req = app()->runningInConsole() ? null : request();
        static::create([
            'user_id' => auth()->id(),
            'event' => $event,
            'auditable_type' => $subject ? $subject::class : 'system',
            'auditable_id' => $subject?->getKey(),
            'old_values' => $old,
            'new_values' => $new,
            'ip' => $req?->ip(),
            'user_agent' => $req ? substr((string) $req->userAgent(), 0, 255) : 'console',
            'created_at' => now(),
        ]);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
