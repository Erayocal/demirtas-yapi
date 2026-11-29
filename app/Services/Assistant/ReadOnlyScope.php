<?php

namespace App\Services\Assistant;

use Illuminate\Database\Connection;

/**
 * Veritabanı seviyesinde salt okunur çalışma.
 *  - MySQL/MariaDB: START TRANSACTION READ ONLY ... ROLLBACK
 *      -> bu blok içinde INSERT/UPDATE/DELETE veritabanı tarafından reddedilir (hata 1792).
 *  - SQLite: PRAGMA query_only = ON
 * Uygulama kodunda bir hata olsa veya model bir şekilde yazma işlemi tetiklese bile veri değişemez.
 */
final class ReadOnlyScope
{
    public static function run(Connection $db, callable $fn): mixed
    {
        $driver = $db->getDriverName();
        if ($driver === 'sqlite') {
            $db->statement('PRAGMA query_only = ON');
            try {
                return $fn($db);
            } finally {
                $db->statement('PRAGMA query_only = OFF');
            }
        }
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            if ($db->transactionLevel() > 0) {
                // Açık bir transaction içinde READ ONLY başlatılamaz (örtük commit olurdu). Asistan ayrı
                // bağlantı kullandığı için canlıda bu durum oluşmaz; oluşursa güvenli tarafta kal: çalıştırma.
                throw new \LogicException('Asistan sorguları açık bir transaction içinde çalıştırılamaz');
            }
            $db->unprepared('START TRANSACTION READ ONLY');
            try {
                return $fn($db);
            } finally {
                $db->unprepared('ROLLBACK');
            }
        }
        throw new \LogicException("Desteklenmeyen veritabanı: $driver");
    }
}
