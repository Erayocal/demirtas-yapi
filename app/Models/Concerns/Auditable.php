<?php

namespace App\Models\Concerns;

use App\Models\AuditLog;

/**
 * Modele eklendiğinde her ekleme / değişiklik / silme işlemini audit_logs tablosuna yazar:
 * kim (user_id), neyi (model + id), ne zaman, eski ve yeni değerler, IP.
 * Değişiklikte yalnızca değişen alanlar saklanır. Parola gibi gizli alanlar maskelenir.
 */
trait Auditable
{
    public static function bootAuditable(): void
    {
        static::created(fn ($m) => $m->writeAudit('created', null, $m->auditFilter($m->getAttributes())));
        static::updated(function ($m) {
            $changed = $m->getChanges();
            unset($changed['updated_at']);
            if (!$changed) return;
            $old = array_intersect_key($m->getOriginal(), $changed);
            $m->writeAudit('updated', $m->auditFilter($old), $m->auditFilter($changed));
        });
        static::deleted(fn ($m) => $m->writeAudit('deleted', $m->auditFilter($m->getOriginal()), null));
    }

    protected function auditFilter(array $values): array
    {
        foreach (['password', 'remember_token'] as $secret) {
            if (array_key_exists($secret, $values)) $values[$secret] = '***';
        }
        return $values;
    }

    protected function writeAudit(string $event, ?array $old, ?array $new): void
    {
        AuditLog::record($event, $this, $old, $new);
    }
}
