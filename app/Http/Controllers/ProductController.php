<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\Warehouse;
use App\Services\StockService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProductController extends Controller
{
    public function index(Request $request)
    {
        $stock = DB::table('stock_movements')->select('product_id', 'warehouse_id', DB::raw('SUM(qty) as qty'))->groupBy('product_id', 'warehouse_id');
        $products = Product::query()
            ->when($request->string('q')->toString(), fn ($w, $s) => $w->where(fn ($x) => $x->where('name', 'like', "%$s%")->orWhere('code', 'like', "%$s%")->orWhere('barcode', $s)))
            ->when($request->input('kategori'), fn ($w, $c) => $w->where('category', $c))
            ->orderBy('code')->paginate(50)->withQueryString();
        $levels = $stock->whereIn('product_id', $products->pluck('id'))->get()->groupBy('product_id');
        return view('products.index', [
            'products' => $products, 'levels' => $levels, 'warehouses' => Warehouse::orderBy('id')->get(),
            'categories' => Product::distinct()->orderBy('category')->pluck('category'),
        ]);
    }

    /** Ürün kartı: depo bazında stok, geçmiş tarihli stok sorgusu, hareketler. */
    public function show(Request $request, Product $product)
    {
        $at = $request->input('tarih');
        $warehouses = Warehouse::orderBy('id')->get();
        $levels = $warehouses->mapWithKeys(fn ($w) => [$w->id => $product->stock($w->id, $at ? "$at 23:59:59" : null)]);
        return view('products.show', [
            'product' => $product->load('units', 'supplier'),
            'warehouses' => $warehouses, 'levels' => $levels, 'at' => $at,
            'movements' => $product->movements()->with('warehouse', 'document')->latest('moved_at')->latest('id')->paginate(30),
        ]);
    }

    public function critical(StockService $stock)
    {
        return view('products.critical', ['products' => $stock->criticalProducts()->paginate(100)]);
    }

    public function transfer(Request $request, Product $product, StockService $stock)
    {
        $d = $request->validate([
            'from' => ['required', 'exists:warehouses,id'], 'to' => ['required', 'exists:warehouses,id', 'different:from'],
            'qty' => ['required', 'regex:/^\d+([.,]\d{1,3})?$/'], 'unit' => ['required', 'string'], 'note' => ['nullable', 'string', 'max:255'],
        ]);
        $stock->transfer($product, (int) $d['from'], (int) $d['to'], $d['qty'], $d['unit'], $request->user(), $d['note'] ?? null);
        return back()->with('ok', 'Transfer kaydedildi.');
    }

    public function count(Request $request, Product $product, StockService $stock)
    {
        $d = $request->validate(['warehouse_id' => ['required', 'exists:warehouses,id'], 'qty' => ['required', 'regex:/^\d+([.,]\d{1,3})?$/']]);
        $m = $stock->count($product, (int) $d['warehouse_id'], $d['qty'], $request->user());
        return back()->with('ok', $m ? 'Sayım farkı kaydedildi.' : 'Sayım sistemle aynı, fark yok.');
    }
}
