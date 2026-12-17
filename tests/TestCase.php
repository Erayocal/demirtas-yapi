<?php

namespace Tests;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Db;
use App\Core\Kernel;
use App\Core\Request;
use App\Core\Session;
use App\Support\Seeder;
use PHPUnit\Framework\TestCase as BaseTestCase;

/**
 * Veritabanı kullanan testler için temel sınıf (MySQL/MariaDB).
 * Her testten önce tablolar boşaltılır ve deneme kullanıcıları yeniden oluşturulur; testler birbirinden bağımsızdır.
 * http() yardımcı metodu isteği gerçek yönlendirici + ara katmanlar + denetleyiciden geçirir (sunucu açmadan).
 */
abstract class TestCase extends BaseTestCase
{
    private static bool $schemaReady = false;
    protected array $warehouses = [];

    protected function setUp(): void
    {
        parent::setUp();
        Db::setPdo(null);
        Db::$testNow = null;
        if (!self::$schemaReady) {
            $name = (string) \App\Core\Config::get('DB_DATABASE');
            $root = new \PDO('mysql:host=' . \App\Core\Config::get('DB_HOST') . ';port=' . \App\Core\Config::get('DB_PORT'),
                (string) \App\Core\Config::get('DB_USERNAME'), (string) \App\Core\Config::get('DB_PASSWORD'));
            $root->exec("DROP DATABASE IF EXISTS `$name`");
            $root->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            foreach (array_filter(array_map('trim', preg_split('/;\s*\n/', file_get_contents(dirname(__DIR__) . '/database/schema.sql')))) as $stmt) {
                if (!preg_match('/^(--[^\n]*\n?)+$/', $stmt)) Db::pdo()->exec($stmt);
            }
            self::$schemaReady = true;
        }
        Db::pdo()->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach (Db::all('SHOW TABLES') as $t) Db::pdo()->exec('TRUNCATE TABLE `' . reset($t) . '`');
        Db::pdo()->exec('SET FOREIGN_KEY_CHECKS = 1');
        Session::fake();
        Auth::setUser(null);
        Request::setCurrent(null);
        Seeder::users();
        foreach ([['MERKEZ', 'Merkez Depo'], ['OSB', 'Organize Sanayi Deposu']] as [$code, $name]) {
            $this->warehouses[$code] = Db::insert('warehouses', ['code' => $code, 'name' => $name]);
        }
    }

    protected function tearDown(): void
    {
        Db::$testNow = null;
        parent::tearDown();
    }

    protected function user(string $emailOrRole): array
    {
        $u = str_contains($emailOrRole, '@')
            ? Db::one('SELECT * FROM users WHERE email = ?', [$emailOrRole])
            : Db::one('SELECT * FROM users WHERE role = ? ORDER BY id LIMIT 1', [$emailOrRole]);
        return $u ?? throw new \RuntimeException("Kullanıcı yok: $emailOrRole");
    }

    protected function actingAs(array $user): static
    {
        Auth::setUser($user);
        Session::put('user_id', (int) $user['id']);
        return $this;
    }

    protected function customer(array $attrs = []): array
    {
        $id = Db::insert('accounts', $attrs + ['code' => '120.01.' . random_int(100, 999), 'type' => 'customer', 'name' => 'Test İnşaat',
            'risk_limit' => 100_000_00, 'payment_term_days' => 30, 'is_active' => 1, 'currency' => 'TRY'], false);
        return Db::find('accounts', $id);
    }

    /** @param array<string, array{0:int,1:int}> $units */
    protected function product(array $attrs, array $units = [], array $stock = []): array
    {
        $id = Db::insert('products', $attrs + ['category' => 'Genel', 'vat_rate' => 20, 'is_active' => 1], false);
        foreach ($units as $u => [$n, $d]) Db::insert('product_units', ['product_id' => $id, 'unit' => $u, 'factor_num' => $n, 'factor_den' => $d]);
        foreach ($stock as $wh => $qty) {
            Db::insert('stock_movements', ['product_id' => $id, 'warehouse_id' => $this->warehouses[$wh], 'qty' => $qty,
                'type' => 'opening', 'moved_at' => '2025-12-31 23:59:59'], false);
        }
        return Db::find('products', $id);
    }

    /**
     * Uygulamaya istek gönderir. $as verilirse o kullanıcıyla oturum açılmış sayılır; API isteklerinde Bearer token kullanılır.
     * POST isteklerine CSRF token'ı otomatik eklenir (CSRF testi için $withCsrf = false).
     */
    protected function http(string $method, string $path, array $data = [], ?array $as = null, array $headers = [], bool $withCsrf = true): TestResponse
    {
        if ($as) $this->actingAs($as);
        else Auth::setUser(null);
        if (!$as && Session::get('user_id')) Auth::setUser(null);
        // Adresteki sorgu dizesi (?q=...) ayrıştırılır; yol değişkeni üzerine yazılmadan önce
        parse_str((string) parse_url($path, PHP_URL_QUERY), $query);
        $path = parse_url($path, PHP_URL_PATH) ?: '/';
        $method = strtoupper($method);
        if ($method === 'POST' && $withCsrf && !str_starts_with($path, '/api/')) $data += ['_token' => \App\Core\Csrf::token()];
        $server = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'phpunit', 'HTTP_REFERER' => 'http://localhost/onceki-sayfa'];
        foreach ($headers as $k => $v) $server['HTTP_' . strtoupper(str_replace('-', '_', $k))] = $v;
        // Her istekte kullanıcı oturumdan/tokendan yeniden çözülür (önceki isteğin önbelleği kullanılmaz)
        // Uygulamadaki Auth::user() ile aynı kural: pasif kullanıcının oturumu geçersizdir
        $u = Session::get('user_id') ? Db::one('SELECT * FROM users WHERE id = ? AND is_active = 1', [(int) Session::get('user_id')]) : null;
        Auth::setUser(str_starts_with($path, '/api/') ? null : $u);
        $res = Kernel::handle(new Request($method, $path, $method === 'GET' ? array_merge($query, $data) : $query, $method === 'GET' ? [] : $data, $server));
        Session::ageFlash();
        return new TestResponse($res);
    }

    protected function json(string $method, string $path, array $data = [], ?string $token = null): TestResponse
    {
        Session::put('user_id', null);
        return $this->http($method, $path, $data, null, array_filter(['Accept' => 'application/json', 'Authorization' => $token ? "Bearer $token" : null]));
    }

    protected function rows(string $table, string $where = '1 = 1', array $params = []): int
    {
        return Db::int("SELECT COUNT(*) FROM `$table` WHERE $where", $params);
    }
}
