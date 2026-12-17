<?php

namespace App\Services;

use App\Core\Db;

/**
 * Tam veri yedeği (SQL). Tablo yapıları + tüm satırlar; geçici/gizli tablolar (oturum anahtarları, parola sıfırlama,
 * istek sınırı) yedeğe alınmaz. Çıktı mysql istemcisiyle veya restore() ile boş bir veritabanına geri yüklenir.
 * İşlem kaydı tetikleyicileri yedekte yoktur; geri yüklemeden sonra `php bin/console setup` onları yeniden kurar.
 */
final class BackupService
{
    private const SKIP = ['api_tokens', 'password_resets', 'rate_limits'];

    /** @return \Generator<string> SQL parçaları (bellek dostu) */
    public function dump(): \Generator
    {
        $pdo = Db::pdo();
        yield "-- Demirtaş Yapı Market veri yedeği · " . date('Y-m-d H:i:s') . "\n-- Geri yükleme: boş veritabanına bu dosyayı çalıştırın, ardından `php bin/console setup`.\n";
        yield "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\n\n";
        foreach (Db::all('SHOW FULL TABLES WHERE Table_type = \'BASE TABLE\'') as $row) {
            $table = (string) reset($row);
            if (in_array($table, self::SKIP, true) || !preg_match('/^[a-z_]+$/', $table)) continue;
            $create = Db::one("SHOW CREATE TABLE `$table`")['Create Table'];
            yield "DROP TABLE IF EXISTS `$table`;\n$create;\n";
            $hasId = (bool) Db::value("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'id'", [$table]);
            $last = 0;
            while (true) {
                // id'si olmayan küçük tablolar (sayaçlar) tek seferde; diğerleri 500'er satır (bellek dostu)
                if (!$hasId) {
                    $rows = $last === 0 ? Db::all("SELECT * FROM `$table`") : [];
                    $last = 1;
                    if (!$rows) break;
                    $cols = '`' . implode('`,`', array_keys($rows[0])) . '`';
                    yield "INSERT INTO `$table` ($cols) VALUES\n" . implode(",\n", array_map(fn ($r) => '(' . implode(',', array_map(fn ($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), $r)) . ')', $rows)) . ";\n";
                    continue;
                }
                $rows = Db::all("SELECT * FROM `$table` WHERE id > ? ORDER BY id LIMIT 500", [$last]);
                if (!$rows) break;
                $cols = '`' . implode('`,`', array_keys($rows[0])) . '`';
                $values = array_map(fn ($r) => '(' . implode(',', array_map(fn ($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), $r)) . ')', $rows);
                yield "INSERT INTO `$table` ($cols) VALUES\n" . implode(",\n", $values) . ";\n";
                $last = (int) end($rows)['id'];
            }
            yield "\n";
        }
        yield "SET FOREIGN_KEY_CHECKS = 1;\n";
    }

    public function toString(): string
    {
        return implode('', iterator_to_array($this->dump(), false));
    }

    /** Yedeği verilen bağlantıya geri yükler (testler ve kurtarma için). */
    public static function restore(\PDO $pdo, string $sql): void
    {
        // PDO::quote (mysql_real_escape_string) satır sonlarını \n olarak kaçışlar: değerlerin içinde ";\n" geçemez, bölme güvenli
        foreach (preg_split('/;\n(?=(?:DROP|CREATE|INSERT|SET) )/', $sql) as $stmt) {
            $stmt = trim(preg_replace('/^--.*$/m', '', $stmt));
            if ($stmt !== '') $pdo->exec(rtrim($stmt, ';'));
        }
    }
}
