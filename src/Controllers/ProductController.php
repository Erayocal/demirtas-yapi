<?php

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Paginator;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Core\View;
use App\Models\Product;
use App\Services\StockService;

final class ProductController
{
    public function index(Request $r): Response
    {
        $sql = 'SELECT * FROM products WHERE deleted_at IS NULL';
        $p = [];
        $q = trim((string) $r->input('q', ''));
        if ($q !== '') { $sql .= ' AND (name LIKE ? OR code LIKE ? OR barcode = ?)'; array_push($p, "%$q%", "%$q%", $q); }
        $cat = (string) $r->input('kategori', '');
        if ($cat !== '') { $sql .= ' AND category = ?'; $p[] = $cat; }
        $products = Paginator::query($sql . ' ORDER BY code', $p);
        $levels = [];
        $ids = array_map(fn ($x) => (int) $x['id'], $products->items);
        if ($ids) {
            foreach (Db::all('SELECT product_id, warehouse_id, SUM(qty) AS qty FROM stock_movements WHERE product_id IN (' . Db::marks($ids) . ')
                    GROUP BY product_id, warehouse_id', $ids) as $l) {
                $levels[$l['product_id']][$l['warehouse_id']] = (int) $l['qty'];
            }
        }
        return View::page('products/index', [
            'products' => $products, 'levels' => $levels, 'warehouses' => self::warehouses(),
            'categories' => array_column(Db::all('SELECT DISTINCT category FROM products ORDER BY category'), 'category'),
            'q' => $q, 'cat' => $cat,
        ]);
    }

    /** Ürün kartı: depo bazında stok, geçmiş tarihli stok sorgusu, hareketler. */
    public function show(Request $r): Response
    {
        $product = Product::find((int) $r->param('id')) ?? throw new HttpException(404);
        $at = (string) $r->input('tarih', '');
        if ($at !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $at)) $at = '';
        $warehouses = self::warehouses();
        $levels = [];
        foreach ($warehouses as $w) $levels[$w['id']] = Product::stock((int) $product['id'], (int) $w['id'], $at ? "$at 23:59:59" : null);
        return View::page('products/show', [
            'product' => $product, 'units' => Product::units((int) $product['id']),
            'supplier' => $product['supplier_account_id'] ? Db::find('accounts', (int) $product['supplier_account_id']) : null,
            'warehouses' => $warehouses, 'levels' => $levels, 'at' => $at,
            'movements' => Paginator::query("SELECT m.*, w.code AS warehouse_code,
                    COALESCE(d.number, '') AS document_number
                FROM stock_movements m JOIN warehouses w ON w.id = m.warehouse_id
                LEFT JOIN dispatches d ON m.document_type = 'dispatch' AND d.id = m.document_id
                WHERE m.product_id = ? ORDER BY m.moved_at DESC, m.id DESC", [(int) $product['id']], 30),
        ]);
    }

    public function critical(Request $r): Response
    {
        return View::page('products/critical', ['products' => (new StockService())->criticalProducts()]);
    }

    public function transfer(Request $r): Response
    {
        $product = Product::find((int) $r->param('id')) ?? throw new HttpException(404);
        $d = Validator::validate($r->body, ['from' => 'required|integer', 'to' => 'required|integer', 'qty' => 'required|string',
            'unit' => 'required|string|max:10', 'note' => 'nullable|string|max:255'], ['from' => 'Kaynak depo', 'to' => 'Hedef depo', 'qty' => 'Miktar', 'unit' => 'Birim']);
        self::assertQty($d['qty']);
        self::assertWarehouse($d['from']);
        self::assertWarehouse($d['to']);
        (new StockService())->transfer($product, $d['from'], $d['to'], $d['qty'], $d['unit'], Auth::user(), $d['note']);
        return Response::back()->with('ok', 'Transfer kaydedildi.');
    }

    public function count(Request $r): Response
    {
        $product = Product::find((int) $r->param('id')) ?? throw new HttpException(404);
        $d = Validator::validate($r->body, ['warehouse_id' => 'required|integer', 'qty' => 'required|string'], ['warehouse_id' => 'Depo', 'qty' => 'Sayılan miktar']);
        self::assertQty($d['qty']);
        self::assertWarehouse($d['warehouse_id']);
        $m = (new StockService())->count($product, $d['warehouse_id'], $d['qty'], Auth::user());
        return Response::back()->with('ok', $m ? 'Sayım farkı kaydedildi.' : 'Sayım sistemle aynı, fark yok.');
    }

    public function create(Request $r): Response
    {
        return View::page('products/form', ['product' => ['vat_rate' => 20, 'is_active' => 1, 'unit' => 'ADET'], 'units' => [],
            'categories' => $this->categories(), 'suppliers' => $this->suppliers(), 'usedUnits' => []]);
    }

    public function store(Request $r): Response
    {
        $d = $this->validated($r);
        $id = Db::transaction(function () use ($d) {
            $id = Db::insert('products', $d['product']);
            foreach ($d['units'] as $u => [$n, $den]) Db::insert('product_units', ['product_id' => $id, 'unit' => $u, 'factor_num' => $n, 'factor_den' => $den], false);
            return $id;
        });
        return Response::redirect(route('products.show', $id))->with('ok', 'Ürün oluşturuldu.' . $d['warning']);
    }

    public function edit(Request $r): Response
    {
        $product = Product::find((int) $r->param('id')) ?? throw new HttpException(404);
        return View::page('products/form', ['product' => $product, 'units' => Product::units((int) $product['id']),
            'categories' => $this->categories(), 'suppliers' => $this->suppliers(), 'usedUnits' => $this->usedUnits($product)]);
    }

    public function update(Request $r): Response
    {
        $product = Product::find((int) $r->param('id')) ?? throw new HttpException(404);
        $d = $this->validated($r, $product);
        Db::transaction(function () use ($product, $d) {
            Db::update('products', (int) $product['id'], $d['product']);
            $existing = Product::units((int) $product['id']);
            foreach ($d['units'] as $u => [$n, $den]) {
                if (isset($existing[$u])) {
                    if ($existing[$u] !== [$n, $den]) Db::run('UPDATE product_units SET factor_num = ?, factor_den = ? WHERE product_id = ? AND unit = ?', [$n, $den, (int) $product['id'], $u]);
                } else {
                    Db::insert('product_units', ['product_id' => (int) $product['id'], 'unit' => $u, 'factor_num' => $n, 'factor_den' => $den], false);
                }
            }
            foreach (array_diff_key($existing, $d['units']) as $u => $_) {
                Db::run('DELETE FROM product_units WHERE product_id = ? AND unit = ?', [(int) $product['id'], $u]);
            }
            if ($existing != $d['units']) \App\Core\Audit::record('units_changed', 'products', (int) $product['id'], $existing, $d['units']);
        });
        return Response::redirect(route('products.show', $product))->with('ok', 'Ürün güncellendi.' . $d['warning']);
    }

    public function receive(Request $r): Response
    {
        $product = Product::find((int) $r->param('id')) ?? throw new HttpException(404);
        $d = Validator::validate($r->body, ['warehouse_id' => 'required|integer', 'qty' => 'required|string', 'unit' => 'required|string|max:10',
            'document_no' => 'required|string|max:50', 'unit_cost' => 'nullable|string|max:20'],
            ['warehouse_id' => 'Depo', 'qty' => 'Miktar', 'unit' => 'Birim', 'document_no' => 'İrsaliye / fatura no', 'unit_cost' => 'Birim alış fiyatı']);
        self::assertQty($d['qty']);
        self::assertWarehouse($d['warehouse_id']);
        if ($d['unit_cost'] !== null && !preg_match('/^\d{1,8}([.,]\d{1,2})?$/', $d['unit_cost'])) throw new ValidationException(['unit_cost' => 'Fiyat geçersiz.']);
        (new StockService())->receive($product, $d['warehouse_id'], $d['qty'], $d['unit'], Auth::user(), $d['document_no'], $d['unit_cost']);
        return Response::back()->with('ok', 'Mal kabul kaydedildi, stok arttı.');
    }

    /**
     * Ürün kartı doğrulaması. Kurallar:
     *  - satış fiyatı > 0 (bedelsiz ürün satılamaz); maliyetin altındaysa kaydedilir ama uyarı verilir
     *  - KDV yalnızca yürürlükteki oranlar (%0, %1, %10, %20)
     *  - stok hareketi olan ürünün temel birimi değişemez (geçmiş miktarlar yanlış okunur)
     *  - siparişte kullanılmış ek birim silinemez / katsayısı değişemez
     * @return array{product: array, units: array<string, array{0:int,1:int}>, warning: string}
     */
    private function validated(Request $r, ?array $old = null): array
    {
        $d = Validator::validate($r->body, [
            'code' => 'required|string|max:20', 'name' => 'required|string|max:255', 'category' => 'required|string|max:50',
            'unit' => 'required|string|max:10', 'vat_rate' => 'required|in:0,1,10,20',
            'sale_price' => 'required|string|max:20', 'cost_price' => 'nullable|string|max:20', 'critical_stock' => 'nullable|string|max:20',
            'barcode' => 'nullable|string|max:14', 'supplier_account_id' => 'nullable|integer', 'units' => 'nullable|array',
        ], ['code' => 'Ürün kodu', 'name' => 'Ürün adı', 'category' => 'Kategori', 'unit' => 'Temel birim', 'vat_rate' => 'KDV',
            'sale_price' => 'Satış fiyatı', 'cost_price' => 'Alış fiyatı', 'critical_stock' => 'Kritik stok', 'barcode' => 'Barkod']);
        $errors = [];
        $money = function (?string $v, string $field, bool $required) use (&$errors): ?int {
            $v = trim((string) $v);
            if ($v === '') { if ($required) $errors[$field] = 'Zorunlu.'; return null; }
            if (!preg_match('/^\d{1,8}([.,]\d{1,2})?$/', $v)) { $errors[$field] = 'Tutar geçersiz (en fazla 2 ondalık).'; return null; }
            $k = \App\Domain\Support\Money::toKurus(str_replace(',', '.', $v));
            if ($k <= 0) { $errors[$field] = 'Sıfırdan büyük olmalı.'; return null; }
            return $k;
        };
        $sale = $money($d['sale_price'], 'sale_price', true);
        $cost = $money($d['cost_price'], 'cost_price', false);
        $unit = mb_strtoupper(trim($d['unit']));
        if (!preg_match('/^[A-ZÇĞİÖŞÜ0-9]{1,10}$/u', $unit)) $errors['unit'] = 'Birim geçersiz.';
        $code = mb_strtoupper(trim($d['code']));
        if (Db::value('SELECT id FROM products WHERE code = ? AND id <> ?', [$code, (int) ($old['id'] ?? 0)])) $errors['code'] = 'Bu ürün kodu kullanılıyor.';
        $barcode = $d['barcode'] !== null ? trim($d['barcode']) : null;
        if ($barcode !== null && $barcode !== '') {
            if (!preg_match('/^\d{8,14}$/', $barcode)) $errors['barcode'] = 'Barkod 8–14 rakam olmalı.';
            elseif (Db::value('SELECT id FROM products WHERE barcode = ? AND id <> ?', [$barcode, (int) ($old['id'] ?? 0)])) $errors['barcode'] = 'Bu barkod başka üründe.';
        } else $barcode = null;
        if ($d['supplier_account_id'] && !Db::value("SELECT id FROM accounts WHERE id = ? AND type = 'supplier'", [$d['supplier_account_id']])) {
            $errors['supplier_account_id'] = 'Geçersiz tedarikçi.';
        }
        $critical = null;
        if ($d['critical_stock'] !== null && trim($d['critical_stock']) !== '') {
            if (!preg_match('/^\d{1,7}([.,]\d{1,3})?$/', trim($d['critical_stock']))) $errors['critical_stock'] = 'Miktar geçersiz.';
            else $critical = \App\Domain\Support\Quantity::toMilli(trim($d['critical_stock']));
        }
        if ($old && $old['unit'] !== $unit && Db::value('SELECT id FROM stock_movements WHERE product_id = ? LIMIT 1', [(int) $old['id']])) {
            $errors['unit'] = 'Stok hareketi olan ürünün temel birimi değiştirilemez.';
        }

        // Ek birimler: units[i][unit], units[i][factor] = "1 ek birim kaç temel birim" (ör. TON → 1000, KG için torba ürününde 0,02 yerine 1/50)
        $units = [];
        foreach (($d['units'] ?? []) as $i => $row) {
            $u = mb_strtoupper(trim((string) ($row['unit'] ?? '')));
            $f = str_replace(',', '.', trim((string) ($row['factor'] ?? '')));
            if ($u === '' && $f === '') continue;
            if (!preg_match('/^[A-ZÇĞİÖŞÜ0-9]{1,10}$/u', $u) || $u === $unit) { $errors["units.$i"] = 'Ek birim geçersiz.'; continue; }
            if (preg_match('/^(\d{1,7})\/(\d{1,7})$/', $f, $m) && (int) $m[1] > 0 && (int) $m[2] > 0) $units[$u] = [(int) $m[1], (int) $m[2]];
            elseif (preg_match('/^\d{1,7}(\.\d{1,6})?$/', $f) && (float) $f > 0) {
                $den = 10 ** (strlen(explode('.', $f . '.')[1]));
                $num = (int) round((float) $f * $den);
                $g = self::gcd($num, $den);
                $units[$u] = [intdiv($num, $g), intdiv($den, $g)];
            } else $errors["units.$i"] = "$u katsayısı geçersiz (ör. 1000 veya 1/50).";
        }
        if ($old) {
            $existing = Product::units((int) $old['id']);
            foreach ($this->usedUnits($old) as $u) {
                if (isset($existing[$u]) && ($units[$u] ?? null) !== $existing[$u]) $errors['units'] = "$u birimi siparişlerde kullanılmış; silinemez ve katsayısı değişemez.";
            }
        }
        if ($errors) throw new ValidationException($errors);

        $warning = ($cost !== null && $sale < $cost) ? ' Uyarı: satış fiyatı alış fiyatının altında; bu üründeki siparişler patron onayına düşer.' : '';
        return ['product' => [
            'code' => $code, 'name' => trim($d['name']), 'category' => trim($d['category']), 'unit' => $unit, 'vat_rate' => (int) $d['vat_rate'],
            'sale_price' => $sale, 'cost_price' => $cost, 'critical_stock' => $critical, 'barcode' => $barcode,
            'supplier_account_id' => $d['supplier_account_id'] ?: null, 'is_active' => (int) (bool) $r->input('is_active'),
        ], 'units' => $units, 'warning' => $warning];
    }

    private static function gcd(int $a, int $b): int
    {
        while ($b !== 0) [$a, $b] = [$b, $a % $b];
        return max(1, $a);
    }

    private function usedUnits(array $p): array
    {
        return array_column(Db::all('SELECT DISTINCT unit FROM order_lines WHERE product_id = ?', [(int) $p['id']]), 'unit');
    }

    private function categories(): array
    {
        return array_column(Db::all('SELECT DISTINCT category FROM products ORDER BY category'), 'category');
    }

    private function suppliers(): array
    {
        return Db::all("SELECT id, code, name FROM accounts WHERE type = 'supplier' AND deleted_at IS NULL ORDER BY name");
    }

    public static function warehouses(): array
    {
        return Db::all('SELECT * FROM warehouses ORDER BY id');
    }

    /** Miktar: en fazla 3 ondalık (milli-birim) */
    public static function assertQty(string $qty, string $field = 'qty'): void
    {
        if (!preg_match('/^\d+([.,]\d{1,3})?$/', $qty)) throw new ValidationException([$field => 'Miktar geçersiz (en fazla 3 ondalık).']);
    }

    public static function assertWarehouse(int $id): void
    {
        if (!Db::value('SELECT id FROM warehouses WHERE id = ?', [$id])) throw new ValidationException(['warehouse_id' => 'Geçersiz depo.']);
    }
}
