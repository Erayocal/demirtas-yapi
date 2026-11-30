<?php

namespace App\Core;

/**
 * İşlem kaydı: kim, neyi, ne zaman ekledi/değiştirdi; eski ve yeni değerler, IP.
 * Uygulamada audit_logs için UPDATE/DELETE yapan hiçbir kod yoktur; kayıtlar yalnızca eklenir.
 * (Canlı veritabanında ek olarak tetikleyici (trigger) ile değiştirme/silme engellenir: database/schema.sql)
 */
final class Audit
{
    public static function record(string $event, string $type = 'system', ?int $id = null, ?array $old = null, ?array $new = null): void
    {
        $req = Request::current();
        Db::insert('audit_logs', [
            'user_id' => Auth::id(),
            'event' => $event,
            'auditable_type' => $type,
            'auditable_id' => $id,
            'old_values' => $old === null ? null : json_encode($old, JSON_UNESCAPED_UNICODE),
            'new_values' => $new === null ? null : json_encode($new, JSON_UNESCAPED_UNICODE),
            'ip' => $req?->ip(),
            'user_agent' => $req ? mb_substr($req->userAgent(), 0, 255) : 'console',
            'created_at' => Db::now(),
        ], false);
    }
}
