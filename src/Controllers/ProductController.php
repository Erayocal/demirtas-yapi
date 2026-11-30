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
