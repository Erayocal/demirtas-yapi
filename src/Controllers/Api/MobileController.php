<?php

namespace App\Controllers\Api;

use App\Controllers\OrderController;
use App\Controllers\ProductController;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Models\Account;
use App\Models\Order;
use App\Services\ReceivablesService;
use App\Services\RiskService;
use App\Services\SalesService;
use App\Support\Permissions;

/**
 * Saha satış mobil uygulaması API'si (Bearer token).
 * Tutarlar kuruş, miktarlar milli-birim (int) olarak döner: istemcide float hatası olmasın.
 */
final class MobileController
{
    public function login(Request $r): Response
    {
        $d = Validator::validate($r->body, ['email' => 'required|email', 'password' => 'required|string', 'device_name' => 'required|string|max:100'],
            ['email' => 'E-posta', 'password' => 'Parola', 'device_name' => 'Cihaz adı']);
        $user = Auth::attempt($d['email'], $d['password']);
        if (!$user) {
            Audit::record('login_failed', 'system', null, null, ['email' => $d['email'], 'kanal' => 'mobil']);
            return Response::json(['message' => 'E-posta veya parola hatalı.'], 422);
        }
        if (!Permissions::allows($user['role'], 'orders.create')) {
            return Response::json(['message' => 'Bu kullanıcının sipariş girme yetkisi yok.'], 403);
        }
        $token = Auth::issueToken((int) $user['id'], $d['device_name']);
        Auth::setUser($user);
        Audit::record('login', 'users', (int) $user['id'], null, ['kanal' => 'mobil', 'cihaz' => $d['device_name']]);
        return Response::json(['token' => $token, 'user' => ['id' => (int) $user['id'], 'name' => $user['name'], 'role' => $user['role']]]);
    }

    public function logout(Request $r): Response
    {
        Auth::revokeToken((int) Auth::user()['_token_id']);
        return Response::json(['ok' => true]);
    }

    /** Senkron paketi: satışçının carileri (bakiye + risk) + satılabilir ürünler + depolar. */
    public function sync(Request $r): Response
    {
        $user = Auth::user();
        $risk = new RiskService();
        $aging = [];
        foreach ((new ReceivablesService())->agingReport(date('Y-m-d'), $user['role'] === 'satisci' ? (int) $user['id'] : null)['rows'] as $row) {
            $aging[$row['account']['id']] = $row;
        }
        [$vis, $vp] = Account::visibleSql($user);
        $customers = array_map(function ($a) use ($risk, $aging) {
            $ag = $aging[$a['id']] ?? null;
            return [
                'id' => (int) $a['id'], 'code' => $a['code'], 'name' => $a['name'], 'phone' => $a['phone'], 'city' => $a['city'], 'district' => $a['district'],
                'balance' => Account::balance((int) $a['id']), 'exposure' => $risk->exposure($a),
                'overdue' => $ag ? $ag['total'] - $ag['buckets']['not_due'] : 0,
                'risk_limit' => $a['risk_limit'] === null ? null : (int) $a['risk_limit'], 'risk_unlimited' => (bool) $a['risk_unlimited'],
                'cash_only' => (bool) $a['cash_only'], 'sales_blocked' => (bool) $a['sales_blocked'], 'note' => $a['sales_blocked'] ? $a['note'] : null,
            ];
        }, Db::all("SELECT a.* FROM accounts a WHERE a.deleted_at IS NULL AND a.type = 'customer' AND a.is_active = 1$vis ORDER BY a.name", $vp));

        $stock = array_column(Db::all('SELECT product_id, SUM(qty) AS qty FROM stock_movements GROUP BY product_id'), 'qty', 'product_id');
        $units = [];
        foreach (Db::all('SELECT product_id, unit, factor_num, factor_den FROM product_units ORDER BY id') as $u) {
            $units[$u['product_id']][] = ['unit' => $u['unit'], 'num' => (int) $u['factor_num'], 'den' => (int) $u['factor_den']];
        }
        $products = array_map(fn ($p) => [
            'id' => (int) $p['id'], 'code' => $p['code'], 'name' => $p['name'], 'category' => $p['category'], 'unit' => $p['unit'],
            'price' => (int) $p['sale_price'], 'vat' => (int) $p['vat_rate'], 'stock' => (int) ($stock[$p['id']] ?? 0),
            'units' => $units[$p['id']] ?? [],
        ], Db::all('SELECT * FROM products WHERE deleted_at IS NULL AND is_active = 1 AND sale_price IS NOT NULL ORDER BY name'));

        return Response::json([
            'synced_at' => date('c'),
            'customers' => $customers, 'products' => $products,
            'warehouses' => array_map(fn ($w) => ['id' => (int) $w['id'], 'code' => $w['code'], 'name' => $w['name']], ProductController::warehouses()),
        ]);
    }

    /**
     * Sipariş gönderimi. Aynı client_uuid ile tekrar gelirse yeni sipariş açılmaz, ilki döner (200).
     * Bağlantı kopup uygulama yeniden denediğinde çift sipariş oluşmaz.
     */
    public function storeOrder(Request $r): Response
    {
        $user = Auth::user();
        $d = Validator::validate($r->body, [
            'client_uuid' => 'required|string', 'account_id' => 'required|integer', 'warehouse_id' => 'required|integer',
            'lines' => 'required|array|max:100', 'general_discount_type' => 'nullable|in:pct,amount',
            'general_discount_value' => 'nullable|numeric|min:0', 'note' => 'nullable|string|max:500', 'created_offline_at' => 'nullable|string|max:40',
        ]);
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $d['client_uuid'])) {
            throw new ValidationException(['client_uuid' => 'client_uuid geçerli bir UUID olmalı.']);
        }
        if ($existing = Db::one('SELECT * FROM orders WHERE client_uuid = ?', [$d['client_uuid']])) {
            if ($user['role'] === 'satisci' && (int) $existing['salesperson_id'] !== (int) $user['id']) throw new HttpException(403);
            return Response::json(['duplicate' => true, 'order' => $this->orderJson($existing)], 200);
        }
        ProductController::assertWarehouse($d['warehouse_id']);
        $account = Account::find($d['account_id']);
        if (!$account || !Account::visibleTo($account, $user)) throw new HttpException(404, 'Cari bulunamadı');
        $lines = OrderController::validateLines($d['lines']);
        $general = $d['general_discount_type'] && (float) $d['general_discount_value'] > 0
            ? ['type' => $d['general_discount_type'], 'value' => (string) $d['general_discount_value']] : null;
        $note = trim(($d['note'] ?? '') . ($d['created_offline_at'] ? ' [çevrimdışı girildi: ' . $d['created_offline_at'] . ']' : ''));
        // Satışçı mobilden fiyat gönderemez: liste fiyatı kullanılır
        $lines = array_map(fn ($l) => array_diff_key($l, ['unit_price' => 1]), $lines);
        $order = (new SalesService())->createOrder($account, $lines, $user, $d['warehouse_id'], $general, $d['client_uuid'], 'mobile', $note ?: null);
        return Response::json(['duplicate' => false, 'order' => $this->orderJson($order)], 201);
    }

    /**
     * Sahada tahsilat (nakit, havale, kart, çek). Satışçı yalnızca kendi carisinden alır; tarih sunucu tarihidir (ileri tarih yok).
     * Aynı client_uuid ile tekrar gelirse yeni kayıt açılmaz, ilki döner.
     */
    public function storePayment(Request $r): Response
    {
        $user = Auth::user();
        $d = Validator::validate($r->body, [
            'client_uuid' => 'required|string', 'account_id' => 'required|integer', 'method' => 'required|string|max:10', 'amount' => 'required|string|max:20',
            'cheque_due_date' => 'nullable|date', 'cheque_bank' => 'nullable|string|max:100', 'cheque_number' => 'nullable|string|max:50',
            'note' => 'nullable|string|max:200', 'created_offline_at' => 'nullable|string|max:40',
        ]);
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $d['client_uuid'])) {
            throw new ValidationException(['client_uuid' => 'client_uuid geçerli bir UUID olmalı.']);
        }
        if ($existing = Db::one('SELECT * FROM payments WHERE client_uuid = ?', [$d['client_uuid']])) {
            if ((int) $existing['user_id'] !== (int) $user['id'] && $user['role'] === 'satisci') throw new HttpException(403);
            return Response::json(['duplicate' => true, 'payment' => $this->paymentJson($existing)], 200);
        }
        $account = Account::find($d['account_id']);
        if (!$account || !Account::visibleTo($account, $user)) throw new HttpException(404, 'Cari bulunamadı');
        if (!preg_match('/^\d{1,10}([.,]\d{1,2})?$/', trim($d['amount']))) throw new ValidationException(['amount' => 'Tutar geçersiz.']);
        if ($d['method'] === 'cheque' && !$d['cheque_number']) throw new ValidationException(['cheque_number' => 'Çek no zorunlu.']);
        $note = trim(($d['note'] ?? '') . ' [saha tahsilatı: ' . $user['name'] . ($d['created_offline_at'] ? ', cihaz ' . $d['created_offline_at'] : '') . ']');
        $p = (new SalesService())->receivePayment($account, [
            'client_uuid' => $d['client_uuid'], 'method' => $d['method'], 'amount' => str_replace(',', '.', trim($d['amount'])), 'date' => Db::today(),
            'cheque_due_date' => $d['cheque_due_date'], 'cheque_bank' => $d['cheque_bank'], 'cheque_number' => $d['cheque_number'],
            'description' => mb_substr($note, 0, 255),
        ], $user);
        return Response::json(['duplicate' => false, 'payment' => $this->paymentJson($p)], 201);
    }

    private function paymentJson(array $p): array
    {
        return ['id' => (int) $p['id'], 'number' => $p['number'], 'client_uuid' => $p['client_uuid'], 'amount' => (int) $p['amount'],
            'method' => $p['method'], 'date' => substr((string) $p['date'], 0, 10)];
    }

    public function orders(Request $r): Response
    {
        $user = Auth::user();
        $sql = 'SELECT * FROM orders' . ($user['role'] === 'satisci' ? ' WHERE salesperson_id = ?' : '') . ' ORDER BY id DESC LIMIT 50';
        $rows = Db::all($sql, $user['role'] === 'satisci' ? [(int) $user['id']] : []);
        return Response::json(['orders' => array_map(fn ($o) => $this->orderJson($o), $rows)]);
    }

    private function orderJson(array $o): array
    {
        return ['id' => (int) $o['id'], 'number' => $o['number'], 'client_uuid' => $o['client_uuid'],
            'account' => Db::value('SELECT name FROM accounts WHERE id = ?', [(int) $o['account_id']]),
            'status' => $o['status'], 'status_label' => Order::STATUSES[$o['status']] ?? $o['status'], 'approval_reason' => $o['approval_reason'],
            'total' => (int) $o['total'], 'date' => substr((string) $o['order_date'], 0, 10)];
    }
}
