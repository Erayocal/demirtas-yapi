<?php

namespace App\Core;

use PDO;
use PDOStatement;

/**
 * PDO üzerine ince katman. Tüm sorgular hazırlanmış ifade (prepared statement) ile çalışır;
 * kullanıcı girdisi hiçbir zaman SQL metnine eklenmez (SQL injection koruması).
 *
 * insert/update işlem kaydı (audit_logs) tutulan tablolarda eski/yeni değerleri otomatik yazar.
 * Para kuruş, miktar milli-birim olarak BIGINT tutulur; SUM sonuçları int'e çevrilerek döner.
 */
final class Db
{
    private static ?PDO $pdo = null;
    private static int $depth = 0;

    /** İşlem kaydı tutulan tablolar => kayıtta görünen ad */
    public const AUDITED = [
        'accounts' => 'Cari', 'account_transactions' => 'Cari hareket', 'products' => 'Ürün',
        'stock_movements' => 'Stok hareketi', 'orders' => 'Sipariş', 'dispatches' => 'İrsaliye',
        'invoices' => 'Fatura', 'payments' => 'Tahsilat/Ödeme', 'users' => 'Kullanıcı',
    ];

    /** created_at / updated_at sütunu olmayan tablolar */
    private const NO_TIMESTAMPS = ['order_lines', 'dispatch_lines', 'invoice_lines', 'product_units',
        'sequences', 'import_row_results', 'audit_logs', 'rate_limits', 'api_tokens', 'password_resets'];

    public static function connect(?string $user = null, ?string $pass = null): PDO
    {
        // Railway gibi platformlar tek bir bağlantı adresi verir: mysql://kullanıcı:parola@sunucu:port/veritabanı
        if ($url = Config::get('DATABASE_URL', Config::get('MYSQL_URL'))) {
            $u = parse_url((string) $url);
            foreach (['DB_HOST' => $u['host'] ?? null, 'DB_PORT' => $u['port'] ?? 3306, 'DB_DATABASE' => ltrim($u['path'] ?? '', '/'),
                         'DB_USERNAME' => isset($u['user']) ? urldecode($u['user']) : null, 'DB_PASSWORD' => isset($u['pass']) ? urldecode($u['pass']) : null] as $k => $v) {
                if ($v !== null && $v !== '' && Config::get($k) === null) Config::set($k, (string) $v);
            }
        }
        $host = Config::get('DB_HOST', Config::get('MYSQLHOST', '127.0.0.1'));
        $port = Config::get('DB_PORT', Config::get('MYSQLPORT', '3306'));
        $name = Config::get('DB_DATABASE', Config::get('MYSQLDATABASE', 'demirtas'));
        $user ??= Config::get('DB_USERNAME', Config::get('MYSQLUSER', 'root'));
        $pass ??= Config::get('DB_PASSWORD', Config::get('MYSQLPASSWORD', ''));
        $pdo = new PDO("mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4", $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);
        $pdo->exec("SET time_zone = '+03:00', sql_mode = 'STRICT_TRANS_TABLES,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO'");
        return $pdo;
    }

    public static function pdo(): PDO
    {
        return self::$pdo ??= self::connect();
    }

    public static function setPdo(?PDO $pdo): void
    {
        self::$pdo = $pdo;
        self::$depth = 0;
    }

    public static function run(string $sql, array $params = []): PDOStatement
    {
        $st = self::pdo()->prepare($sql);
        foreach (array_values(array_is_list($params) ? $params : []) as $i => $v) $st->bindValue($i + 1, $v, self::type($v));
        if (!array_is_list($params)) foreach ($params as $k => $v) $st->bindValue(':' . ltrim($k, ':'), $v, self::type($v));
        $st->execute();
        return $st;
    }

    private static function type(mixed $v): int
    {
        return match (true) { is_int($v) => PDO::PARAM_INT, is_bool($v) => PDO::PARAM_BOOL, $v === null => PDO::PARAM_NULL, default => PDO::PARAM_STR };
    }

    public static function all(string $sql, array $params = []): array { return self::run($sql, $params)->fetchAll(); }

    public static function one(string $sql, array $params = []): ?array
    {
        $r = self::run($sql, $params)->fetch();
        return $r === false ? null : $r;
    }

    public static function value(string $sql, array $params = []): mixed
    {
        $r = self::run($sql, $params)->fetchColumn();
        return $r === false ? null : $r;
    }

    /** SUM/COUNT gibi tamsayı sonuçlar (MySQL DECIMAL döndürür) */
    public static function int(string $sql, array $params = []): int
    {
        return (int) (self::value($sql, $params) ?? 0);
    }

    /** Sabitlenmiş saat (testler ve geçmiş tarihli demo verisi için); null = gerçek saat */
    public static ?string $testNow = null;

    public static function now(): string { return self::$testNow ?? date('Y-m-d H:i:s'); }
    public static function today(): string { return substr(self::now(), 0, 10); }

    public static function find(string $table, int $id, bool $lock = false): ?array
    {
        self::assertIdent($table);
        return self::one("SELECT * FROM `$table` WHERE id = ?" . ($lock ? ' FOR UPDATE' : ''), [$id]);
    }

    public static function insert(string $table, array $data, bool $audit = true): int
    {
        self::assertIdent($table);
        if (!in_array($table, self::NO_TIMESTAMPS, true)) {
            $data += ['created_at' => self::now(), 'updated_at' => self::now()];
        }
        $cols = array_keys($data);
        array_map([self::class, 'assertIdent'], $cols);
        self::run(sprintf('INSERT INTO `%s` (`%s`) VALUES (%s)', $table, implode('`,`', $cols), implode(',', array_fill(0, count($cols), '?'))),
            array_values(array_map([self::class, 'scalar'], $data)));
        $id = (int) self::pdo()->lastInsertId();
        if ($audit && isset(self::AUDITED[$table])) Audit::record('created', $table, $id, null, self::mask($data));
        return $id;
    }

    /** Yalnızca değişen alanları yazar; işlem kaydına eski ve yeni değerleri ekler. */
    public static function update(string $table, int $id, array $data): array
    {
        self::assertIdent($table);
        $old = self::find($table, $id) ?? throw new HttpException(404);
        $changes = [];
        foreach ($data as $k => $v) {
            $v = self::scalar($v);
            if (!array_key_exists($k, $old) || (string) $old[$k] !== (string) $v || ($old[$k] === null) !== ($v === null)) $changes[$k] = $v;
        }
        if (!$changes) return $old;
        if (!in_array($table, self::NO_TIMESTAMPS, true)) $changes['updated_at'] = self::now();
        $set = implode(', ', array_map(fn ($c) => '`' . self::assertIdent($c) . '` = ?', array_keys($changes)));
        self::run("UPDATE `$table` SET $set WHERE id = ?", [...array_values($changes), $id]);
        unset($changes['updated_at']);
        if (isset(self::AUDITED[$table])) {
            Audit::record('updated', $table, $id, self::mask(array_intersect_key($old, $changes)), self::mask($changes));
        }
        return array_merge($old, $changes);
    }

    /** INSERT ... ON DUPLICATE KEY UPDATE (tekrar çalıştırılabilir aktarım için; işlem kaydı yazılmaz) */
    public static function upsert(string $table, array $data, array $updateCols): void
    {
        self::assertIdent($table);
        $cols = array_keys($data);
        array_map([self::class, 'assertIdent'], $cols);
        $upd = implode(', ', array_map(fn ($c) => "`$c` = VALUES(`$c`)", array_map([self::class, 'assertIdent'], $updateCols)));
        self::run(sprintf('INSERT INTO `%s` (`%s`) VALUES (%s) ON DUPLICATE KEY UPDATE %s', $table, implode('`,`', $cols),
            implode(',', array_fill(0, count($cols), '?')), $upd), array_values(array_map([self::class, 'scalar'], $data)));
    }

    /**
     * İç içe çağrılabilir transaction. Hata olursa en dıştaki seviyede geri alınır; yarıda kalan kayıt olmaz.
     */
    public static function transaction(callable $fn): mixed
    {
        $pdo = self::pdo();
        if (self::$depth === 0) $pdo->beginTransaction();
        self::$depth++;
        try {
            $result = $fn();
            self::$depth--;
            if (self::$depth === 0) $pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            self::$depth--;
            if (self::$depth === 0 && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    public static function inTransaction(): bool { return self::$depth > 0; }

    /** "?,?,?" — IN (...) listeleri için */
    public static function marks(array $values): string
    {
        return $values ? implode(',', array_fill(0, count($values), '?')) : 'NULL';
    }

    private static function scalar(mixed $v): mixed
    {
        if (is_bool($v)) return $v ? 1 : 0;
        if (is_array($v)) return json_encode($v, JSON_UNESCAPED_UNICODE);
        return $v;
    }

    private static function mask(array $values): array
    {
        foreach (['password'] as $secret) if (array_key_exists($secret, $values)) $values[$secret] = '***';
        return $values;
    }

    /** Tablo/sütun adları koddan gelir; yine de yalnızca güvenli karakterlere izin verilir. */
    private static function assertIdent(string $name): string
    {
        if (!preg_match('/^[a-z_][a-z0-9_]*$/', $name)) throw new \InvalidArgumentException("Geçersiz ad: $name");
        return $name;
    }
}
