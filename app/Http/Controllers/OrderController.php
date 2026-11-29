<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Order;
use App\Models\Product;
use App\Models\Warehouse;
use App\Services\SalesService;
use Illuminate\Http\Request;

class OrderController extends Controller
{
    public function index(Request $request)
    {
        $orders = Order::visibleTo($request->user())->with('account', 'salesperson')
            ->when($request->input('durum'), fn ($q, $s) => $q->where('status', $s))
            ->latest('id')->paginate(50)->withQueryString();
        return view('orders.index', ['orders' => $orders]);
    }

    public function approvals()
    {
        return view('orders.index', ['orders' => Order::where('status', 'pending_approval')->with('account', 'salesperson')->latest('id')->paginate(50), 'approvalMode' => true]);
    }

    public function create(Request $request)
    {
        $accounts = Account::visibleTo($request->user())->customers()->where('is_active', true)->where('sales_blocked', false)->orderBy('name')->get(['id', 'code', 'name']);
        $products = Product::with('units')->whereNotNull('sale_price')->where('is_active', true)->orderBy('name')->get()
            ->map(fn ($p) => ['id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'units' => $p->sellableUnits(), 'vat' => $p->vat_rate,
                'price' => $p->sale_price, 'unit' => $p->unit, 'factors' => $p->units->mapWithKeys(fn ($u) => [$u->unit => [$u->factor_num, $u->factor_den]])]);
        return view('orders.create', ['accounts' => $accounts, 'products' => $products, 'warehouses' => Warehouse::orderBy('id')->get(),
            'canSetPrice' => $request->user()->role !== 'satisci', 'selected' => $request->input('cari')]);
    }

    public function store(Request $request, SalesService $sales)
    {
        $d = $request->validate([
            'account_id' => ['required', 'exists:accounts,id'], 'warehouse_id' => ['required', 'exists:warehouses,id'],
            'client_uuid' => ['nullable', 'uuid'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.product_id' => ['required', 'exists:products,id'],
            'lines.*.unit' => ['required', 'string', 'max:10'],
            'lines.*.qty' => ['required', 'regex:/^\d+([.,]\d{1,3})?$/'],
            'lines.*.unit_price' => ['nullable', 'regex:/^\d+([.,]\d{1,2})?$/'],
            'lines.*.discount_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'general_discount_type' => ['nullable', 'in:pct,amount'],
            'general_discount_value' => ['nullable', 'numeric', 'min:0'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $general = !empty($d['general_discount_type']) && (float) ($d['general_discount_value'] ?? 0) > 0
            ? ['type' => $d['general_discount_type'], 'value' => $d['general_discount_value']] : null;
        $order = $sales->createOrder(Account::findOrFail($d['account_id']), array_values($d['lines']), $request->user(),
            (int) $d['warehouse_id'], $general, $d['client_uuid'] ?? null, 'web', $d['note'] ?? null);
        return redirect()->route('orders.show', $order)->with($order->status === 'pending_approval' ? 'error' : 'ok',
            $order->status === 'pending_approval' ? 'Sipariş patron onayına düştü: ' . $order->approval_reason : 'Sipariş oluşturuldu.');
    }

    public function show(Request $request, Order $order, SalesService $sales)
    {
        abort_if($request->user()->role === 'satisci' && $order->salesperson_id !== $request->user()->id, 403);
        $order->load('account', 'lines.product.units', 'dispatches.lines', 'dispatches.invoice', 'salesperson', 'warehouse');
        $rows = $order->lines->map(fn ($l) => $l->only(['qty', 'unit_price', 'discount_bp', 'vat_rate']))->all();
        $general = $order->general_discount_type ? ['type' => $order->general_discount_type, 'value' => $order->general_discount_value] : null;
        return view('orders.show', ['order' => $order, 'totals' => $sales->totalsFor($rows, $general), 'warehouses' => Warehouse::orderBy('id')->get()]);
    }

    public function approve(Request $request, Order $order, SalesService $sales)
    {
        $sales->approve($order, $request->user(), $request->input('karar') === 'onay');
        return back()->with('ok', $request->input('karar') === 'onay' ? 'Sipariş onaylandı.' : 'Sipariş reddedildi.');
    }

    public function dispatch(Request $request, Order $order, SalesService $sales)
    {
        $d = $request->validate(['qty' => ['required', 'array'], 'qty.*' => ['nullable', 'regex:/^\d+([.,]\d{1,3})?$/'], 'warehouse_id' => ['required', 'exists:warehouses,id']]);
        $dispatch = $sales->dispatch($order, array_filter($d['qty'], fn ($q) => $q !== null && $q !== ''), $request->user(), (int) $d['warehouse_id']);
        return back()->with('ok', "İrsaliye {$dispatch->number} oluşturuldu, stok düşüldü.");
    }

    public function invoice(Request $request, Order $order, SalesService $sales)
    {
        $invoice = $request->boolean('tumunu_sevk_et') ? $sales->shipAllAndInvoice($order, $request->user()) : $sales->invoiceOrder($order, $request->user());
        return redirect()->route('invoices.show', $invoice)->with('ok', "Fatura {$invoice->number} kesildi, cari borçlandırıldı.");
    }
}
