<?php

namespace Tests\Feature;

use App\Core\Config;
use App\Core\Db;
use App\Services\BackupService;
use App\Services\SalesService;
use Tests\TestCase;

/** Yedek alınır, boş bir veritabanına geri yüklenir ve veriler (bakiye, stok, belgeler) birebir aynı çıkar. */
class BackupTest extends TestCase
{
    public function test_yedek_bos_veritabanina_geri_yuklenince_veriler_ayni(): void
    {
        $patron = $this->user('patron');
        $c = $this->customer(['code' => '120.03.001', 'name' => "O'Brien \"Yapı\"; DROP TABLE users; --\nİkinci satır", 'risk_limit' => 1_000_000_00]);
        $p = $this->product(['code' => 'YDK-1', 'name' => 'Ürün', 'unit' => 'ADET', 'sale_price' => 10_00, 'cost_price' => 5_00], [], ['MERKEZ' => 100_000]);
        $s = new SalesService();
        $o = $s->createOrder($c, [['product_id' => $p['id'], 'qty' => 7]], $patron, $this->warehouses['MERKEZ']);
        $s->shipAllAndInvoice($o, $patron);
        $s->receivePayment($c, ['method' => 'cash', 'amount' => '20', 'date' => Db::today(), 'description' => "satır1\nsatır2;\nDROP TABLE accounts"], $patron);

        $sql = (new BackupService())->toString();
        $this->assertStringNotContainsString('api_tokens', $sql);
        $name = Config::get('DB_DATABASE') . '_geri';
        $root = new \PDO('mysql:host=' . Config::get('DB_HOST') . ';port=' . Config::get('DB_PORT'), (string) Config::get('DB_USERNAME'), (string) Config::get('DB_PASSWORD'));
        $root->exec("DROP DATABASE IF EXISTS `$name`");
        $root->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $target = new \PDO('mysql:host=' . Config::get('DB_HOST') . ';port=' . Config::get('DB_PORT') . ";dbname=$name;charset=utf8mb4",
            (string) Config::get('DB_USERNAME'), (string) Config::get('DB_PASSWORD'), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        BackupService::restore($target, $sql);
        try {
            foreach (['accounts', 'products', 'orders', 'order_lines', 'invoices', 'invoice_lines', 'stock_movements', 'payments', 'account_transactions', 'users', 'sequences', 'audit_logs'] as $t) {
                $this->assertSame($this->rows($t), (int) $target->query("SELECT COUNT(*) FROM `$t`")->fetchColumn(), "$t satır sayısı");
            }
            $q = fn (\PDO $db, string $sql) => $db->query($sql)->fetchColumn();
            $this->assertSame((string) $q(Db::pdo(), 'SELECT SUM(debit - credit) FROM account_transactions'), (string) $q($target, 'SELECT SUM(debit - credit) FROM account_transactions'));
            $this->assertSame((string) $q(Db::pdo(), 'SELECT SUM(qty) FROM stock_movements'), (string) $q($target, 'SELECT SUM(qty) FROM stock_movements'));
            $this->assertSame($c['name'], $q($target, "SELECT name FROM accounts WHERE code = '120.03.001'"));
            $this->assertStringContainsString("satır2;\nDROP TABLE accounts", (string) $q($target, 'SELECT description FROM payments'));
            // Belge numarası sayaçları da geri gelir: geri yükleme sonrası numara tekrar etmez
            $this->assertSame((string) $q(Db::pdo(), "SELECT value FROM sequences WHERE name = 'invoice'"), (string) $q($target, "SELECT value FROM sequences WHERE name = 'invoice'"));
        } finally {
            $root->exec("DROP DATABASE IF EXISTS `$name`");
        }
    }

    public function test_web_indirme_parola_teyidi_ve_yetki(): void
    {
        $patron = $this->user('patron');
        $this->http('GET', '/yedek', [], $patron)->assertOk()->assertSee('Yedeği indir');
        $this->http('POST', '/yedek', ['password' => 'yanlis'], $patron)->assertSessionHasErrors('password');
        $res = $this->http('POST', '/yedek', ['password' => 'Demirtas!2026'], $patron)->assertOk()->assertHeader('Content-Type', 'application/gzip');
        $this->assertStringContainsString('CREATE TABLE `accounts`', gzdecode($res->body()));
        $this->assertSame(1, $this->rows('audit_logs', "event = 'backup_downloaded'"));
        foreach (['muhasebe', 'depo', 'emre@demirtas.test'] as $who) $this->http('POST', '/yedek', ['password' => 'Demirtas!2026'], $this->user($who))->assertForbidden();
    }
}
