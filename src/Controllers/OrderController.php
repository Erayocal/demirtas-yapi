<?php

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Db;
use App\Core\Paginator;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Core\View;
use App\Models\Account;
use App\Models\Order;
use App\Models\Product;
use App\Services\SalesService;

final class OrderController
{
    private const LIST_SQL = 'SELECT o.*, a.name AS account_name, a.code AS account_code, u.name AS salesperson_name
        FROM orders o JOIN accounts a ON a.id = o.account_id LEFT JOIN users u ON u.id = o.salesperson_id WHERE 1 = 1';

    public function index(Request $r): Response
    {
        $sql = self::LIST_SQL;
        $p = [];
        if (Auth::role() === 'satisci') { $sql .= ' AND o.salesperson_id = ?'; $p[] = Auth::id(); }
        $status = (string) $r->input('durum', '');
        if (isset(Order::STATUSES[$status])) { $sql .= ' AND o.status = ?'; $p[] = $status; }
        return View::page('orders/index', ['orders' => Paginator::query($sql . ' ORDER BY o.id DESC', $p), 'status' => $status]);
    }

    public function approvals(Request $r): Response
    {
        return View::page('orders/index', ['orders' => Paginator::query(self::LIST_SQL . " AND o.status = 'pending_approval' ORDER BY o.id DESC", []),
            'approvalMode' => true, 'status' => '']);
    }

    public function create(Request $r): Response
    {
        $user = Auth::user();
        [$vis, $vp] = Account::visibleSql($user);
        $accounts = Db::all("SELECT a.id, a.code, a.name FROM accounts a WHERE a.deleted_at IS NULL AND a.type = 'customer'
            AND a.is_active = 1 AND a.sales_blocked = 0$vis ORDER BY a.name", $vp);
        $units = [];
        foreach (Db::all('SELECT product_id, unit, factor_num, factor_den FROM product_units ORDER BY id') as $u) {
            $units[$u['product_id']][$u['unit']] = [(int) $u['factor_num'], (int) $u['factor_den']];
        }
        $products = array_map(fn ($p) => ['id' => (int) $p['id'], 'code' => $p['code'], 'name' => $p['name'],
            'units' => array_merge([$p['unit']], array_keys($units[$p['id']] ?? [])), 'vat' => (int) $p['vat_rate'],
            'price' => (int) $p['sale_price'], 'unit' => $p['unit'], 'factors' => (object) ($units[$p['id']] ?? [])],
            Db::all('SELECT * FROM products WHERE deleted_at IS NULL AND is_active = 1 AND sale_price IS NOT NULL ORDER BY name'));
        return View::page('orders/create', ['accounts' => $accounts, 'products' => $products, 'warehouses' => ProductController::warehouses(),
            'canSetPrice' => $user['role'] !== 'satisci', 'selected' => (string) $r->input('cari', '')]);
    }

    public function store(Request $r): Response
    {
        $d = Validator::validate($r->body, [
            'account_id' => 'required|integer', 'warehouse_id' => 'required|integer', 'client_uuid' => 'nullable|string|max:36',
            'lines' => 'required|array', 'general_discount_type' => 'nullable|in:pct,amount',
            'general_discount_value' => 'nullable|numeric|min:0', 'note' => 'nullable|string|max:500',
        ], ['account_id' => 'Cari', 'warehouse_id' => 'Depo', 'lines' => 'Sipariş satırları']);
        $lines = self::validateLines($d['lines']);
        ProductController::assertWarehouse($d['warehouse_id']);
        $account = Account::find($d['account_id']) ?? throw new ValidationException(['account_id' => 'Cari bulunamadı.']);
        if ($d['client_uuid'] !== null && !preg_match('/^[0-9a-f-]{36}$/i', $d['client_uuid'])) throw new ValidationException(['client_uuid' => 'Geçersiz kimlik.']);
        $general = $d['general_discount_type'] && (float) str_replace(',', '.', (string) $d['general_discount_value']) > 0
            ? ['type' => $d['general_discount_type'], 'value' => str_replace(',', '.', (string) $d['general_discount_value'])] : null;
        $order = (new SalesService())->createOrder($account, $lines, Auth::user(), $d['warehouse_id'], $general, $d['client_uuid'], 'web', $d['note']);
        $pending = $order['status'] === 'pending_approval';
        // Stok sipariş anında ayrılmaz (sevkte düşer); yetersizse kullanıcı bilgilendirilir
        $short = [];
        foreach (Order::lines((int) $order['id']) as $l) {
            $have = Product::stock((int) $l['product_id'], (int) $order['warehouse_id']);
            if ($have < (int) $l['base_qty']) $short[] = "{$l['product_code']} (depoda " . \App\Domain\Support\Quantity::fromMilli(max(0, $have)) . " {$l['product_unit']})";
        }
        $msg = $pending ? 'Sipariş patron onayına düştü: ' . $order['approval_reason'] : 'Sipariş oluşturuldu.';
        if ($short) $msg .= ' Dikkat, stok yetersiz: ' . implode(', ', $short) . '. Sevk ancak stok girince yapılabilir.';
        return Response::redirect(route('orders.show', $order))->with($pending || $short ? 'error' : 'ok', $msg);
    }

    /** Web formu ve mobil API için ortak satır doğrulaması */
    public static function validateLines(mixed $lines): array
    {
        if (!is_array($lines) || !$lines) throw new ValidationException(['lines' => 'Sipariş en az bir satır içermeli.']);
        $out = [];
        foreach (array_values($lines) as $i => $l) {
            $n = $i + 1;
            if (!is_array($l)) throw new ValidationException(["lines.$i" => "$n. satır geçersiz."]);
            $pid = filter_var($l['product_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$pid || !Product::find($pid)) throw new ValidationException(["lines.$i.product_id" => "$n. satır: ürün bulunamadı."]);
            $unit = trim((string) ($l['unit'] ?? ''));
            if ($unit === '' || mb_strlen($unit) > 10) throw new ValidationException(["lines.$i.unit" => "$n. satır: birim zorunlu."]);
            $qty = str_replace(',', '.', trim((string) ($l['qty'] ?? '')));
            if (!preg_match('/^\d{1,7}(\.\d{1,3})?$/', $qty) || (float) $qty <= 0) throw new ValidationException(["lines.$i.qty" => "$n. satır: miktar geçersiz."]);
            $price = trim((string) ($l['unit_price'] ?? ''));
            if ($price !== '' && (!preg_match('/^\d{1,8}([.,]\d{1,2})?$/', $price) || (float) str_replace(',', '.', $price) <= 0)) throw new ValidationException(["lines.$i.unit_price" => "$n. satır: fiyat geçersiz (sıfırdan büyük olmalı)."]);
            $disc = str_replace(',', '.', trim((string) ($l['discount_pct'] ?? '')));
            if ($disc !== '' && (!preg_match('/^\d{1,2}(\.\d{1,2})?$/', $disc))) throw new ValidationException(["lines.$i.discount_pct" => "$n. satır: iskonto %0 ile %99,99 arasında olmalı (%100 iskonto = bedelsiz satış, yapılamaz)."]);
            $out[] = ['product_id' => $pid, 'unit' => $unit, 'qty' => $qty, 'unit_price' => $price === '' ? null : $price, 'discount_pct' => $disc === '' ? 0 : $disc];
        }
        return $out;
    }

    public function show(Request $r): Response
    {
        $order = Order::findVisible((int) $r->param('id'), Auth::user());
        $lines = Order::lines((int) $order['id']);
        foreach ($lines as &$l) {
            $p = Product::find((int) $l['product_id']);
            $conv = Product::converter($p);
            $l['shipped_qty'] = $conv->convert((int) $l['shipped_base_qty'], $p['unit'], $l['unit']);
            $l['remaining_qty'] = $conv->convert(Order::remaining($l), $p['unit'], $l['unit']);
        }
        unset($l);
        $dispatches = Db::all('SELECT d.*, w.code AS warehouse_code, i.number AS invoice_number FROM dispatches d
            JOIN warehouses w ON w.id = d.warehouse_id LEFT JOIN invoices i ON i.id = d.invoice_id WHERE d.order_id = ? ORDER BY d.id', [(int) $order['id']]);
        $general = $order['general_discount_type'] ? ['type' => $order['general_discount_type'], 'value' => $order['general_discount_value']] : null;
        return View::page('orders/show', [
            'order' => $order, 'lines' => $lines, 'dispatches' => $dispatches,
            'account' => Db::find('accounts', (int) $order['account_id']),
            'salesperson' => $order['salesperson_id'] ? Db::value('SELECT name FROM users WHERE id = ?', [(int) $order['salesperson_id']]) : null,
            'warehouse' => Db::find('warehouses', (int) $order['warehouse_id']),
            'totals' => (new SalesService())->totalsFor($lines, $general), 'warehouses' => ProductController::warehouses(),
        ]);
    }

    public function approve(Request $r): Response
    {
        $order = Order::find((int) $r->param('id')) ?? throw new \App\Core\HttpException(404);
        $ok = $r->input('karar') === 'onay';
        (new SalesService())->approve($order, Auth::user(), $ok);
        return Response::back()->with('ok', $ok ? 'Sipariş onaylandı.' : 'Sipariş reddedildi.');
    }

    public function cancel(Request $r): Response
    {
        $order = Order::find((int) $r->param('id')) ?? throw new \App\Core\HttpException(404);
        $o = (new SalesService())->cancel($order, Auth::user(), (string) $r->input('gerekce', ''));
        return Response::back()->with('ok', $o['status'] === 'closed' ? 'Siparişin sevk edilmemiş kısmı iptal edildi.' : 'Sipariş iptal edildi.');
    }

    public function dispatch(Request $r): Response
    {
        $order = Order::find((int) $r->param('id')) ?? throw new \App\Core\HttpException(404);
        $d = Validator::validate($r->body, ['qty' => 'required|array', 'warehouse_id' => 'required|integer'], ['qty' => 'Sevk miktarı', 'warehouse_id' => 'Depo']);
        ProductController::assertWarehouse($d['warehouse_id']);
        $qty = array_filter($d['qty'], fn ($q) => $q !== null && trim((string) $q) !== '');
        foreach ($qty as $q) ProductController::assertQty(trim((string) $q));
        $dispatch = (new SalesService())->dispatch($order, $qty, Auth::user(), $d['warehouse_id']);
        return Response::back()->with('ok', "İrsaliye {$dispatch['number']} oluşturuldu, stok düşüldü.");
    }

    public function invoice(Request $r): Response
    {
        $order = Order::find((int) $r->param('id')) ?? throw new \App\Core\HttpException(404);
        $s = new SalesService();
        $invoice = $r->input('tumunu_sevk_et') ? $s->shipAllAndInvoice($order, Auth::user()) : $s->invoiceOrder($order, Auth::user());
        return Response::redirect(route('invoices.show', $invoice))->with('ok', "Fatura {$invoice['number']} kesildi, cari borçlandırıldı.");
    }
}
