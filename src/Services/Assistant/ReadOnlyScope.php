<?php

namespace App\Services\Assistant;

use PDO;

/**
 * Veritabanı seviyesinde salt okunur çalışma (MySQL/MariaDB):
 *   START TRANSACTION READ ONLY ... ROLLBACK
 * Bu blok içinde INSERT/UPDATE/DELETE veritabanı tarafından reddedilir (hata 1792).
 * Uygulama kodunda bir hata olsa veya model bir şekilde yazma işlemi tetiklese bile veri değişemez.
 * Asistan ayrı bir bağlantı kullandığı için uygulamanın açık transaction'larından etkilenmez.
 */
final class ReadOnlyScope
{
    public static function run(PDO $db, callable $fn): mixed
    {
        if ($db->inTransaction()) {
            // Açık bir transaction içinde READ ONLY başlatılamaz; güvenli tarafta kal: çalıştırma.
            throw new \LogicException('Asistan sorguları açık bir transaction içinde çalıştırılamaz');
        }
        $db->exec('START TRANSACTION READ ONLY');
        try {
            return $fn($db);
        } finally {
            $db->exec('ROLLBACK');
        }
    }
}
