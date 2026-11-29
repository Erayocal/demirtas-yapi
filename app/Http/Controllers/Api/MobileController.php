<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ReceivablesService;
use App\Services\RiskService;
use App\Services\SalesService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Saha satış mobil uygulaması API'si (Sanctum token).
 * Tutarlar kuruş, miktarlar milli-birim (int) olarak döner: istemcide float hatası olmasın.
 */
class MobileController extends Controller
{
    public function login(Request $request)
    {
        $d = $request->validate(['email' => ['required', 'email'], 'password' => ['required', 'string'], 'device_name' => ['required', 'string', 'max:100']]);
        $user = User::where('email', $d['email'])->where('is_active', true)->first();
        if (!$user || !Hash::check($d['password'], $user->password)) {
            AuditLog::record('login_failed', null, null, ['email' => $d['email'], 'kanal' => 'mobil']);
            return response()->json(['message' => 'E-posta veya parola hatalı.'], 422);
        }
        if (!$user->can('orders.create')) {
            return response()->json(['message' => 'Bu kullanıcının sipariş girme yetkisi yok.'], 403);
        }
        // Yalnızca sipariş için gerekli yetkiler token'a verilir
        $token = $user->createToken($d['device_name'], ['mobile'])->plainTextToken;
        AuditLog::record('login', $user, null, ['kanal' => 'mobil', 'cihaz' => $d['device_name']]);
        return ['token' => $token, 'user' => ['id' => $user->id, 'name' => $user->name, 'role' => $user->role]];
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();
        return ['ok' => true];
    }

    /** Senkron paketi: satışçının carileri (bakiye + risk) + satılabilir ürünler + depolar. */
    public function sync(Request $request, RiskService $risk, ReceivablesService $rec)
    {
        $user = $request->user();
        $today = now()->toDateString();
        $aging = collect($rec->agingReport($today, $user->role === 'satisci' ? $user->id : null)['rows'])->keyBy(fn ($r) => $r['account']->id);
        $accounts = Account::visibleTo($user)->customers()->where('is_active', true)->orderBy('name')->get()
            ->map(function (Account $a) use ($risk, $aging) {
                $ag = $aging[$a->id] ?? null;
                return [
                    'id' => $a->id, 'code' => $a->code, 'name' => $a->name, 'phone' => $a->phone, 'city' => $a->city, 'district' => $a->district,
                    'balance' => $a->balance(), 'exposure' => $risk->exposure($a),
                    'overdue' => $ag ? $ag['total'] - $ag['buckets']['not_due'] : 0,
                    'risk_limit' => $a->risk_limit, 'risk_unlimited' => $a->risk_unlimited,
                    'cash_only' => $a->cash_only, 'sales_blocked' => $a->sales_blocked, 'note' => $a->sales_blocked ? $a->note : null,
                ];
            });
        $stock = DB::table('stock_movements')->select('product_id', DB::raw('SUM(qty) as qty'))->groupBy('product_id')->pluck('qty', 'product_id');
        $products = Product::with('units')->where('is_active', true)->whereNotNull('sale_price')->orderBy('name')->get()
            ->map(fn (Product $p) => [
                'id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'category' => $p->category, 'unit' => $p->unit,
                'price' => $p->sale_price, 'vat' => $p->vat_rate, 'stock' => (int) ($stock[$p->id] ?? 0),
                'units' => $p->units->map(fn ($u) => ['unit' => $u->unit, 'num' => $u->factor_num, 'den' => $u->factor_den])->values(),
            ]);
        return [
            'synced_at' => now()->toIso8601String(),
            'customers' => $accounts, 'products' => $products,
            'warehouses' => Warehouse::orderBy('id')->get(['id', 'code', 'name']),
        ];
    }

    /**
     * Sipariş gönderimi. Aynı client_uuid ile tekrar gelirse yeni sipariş açılmaz, ilki döner (200).
     * Bağlantı kopup uygulama yeniden denediğinde çift sipariş oluşmaz.
     */
    public function storeOrder(Request $request, SalesService $sales)
    {
        $d = $request->validate([
            'client_uuid' => ['required', 'uuid'], 'account_id' => ['required', 'integer'], 'warehouse_id' => ['required', 'exists:warehouses,id'],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.product_id' => ['required', 'exists:products,id'], 'lines.*.unit' => ['required', 'string', 'max:10'],
            'lines.*.qty' => ['required', 'regex:/^\d+([.,]\d{1,3})?$/'], 'lines.*.discount_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'general_discount_type' => ['nullable', 'in:pct,amount'], 'general_discount_value' => ['nullable', 'numeric', 'min:0'],
            'note' => ['nullable', 'string', 'max:500'], 'created_offline_at' => ['nullable', 'date'],
        ]);
        if ($existing = Order::where('client_uuid', $d['client_uuid'])->first()) {
            abort_if($existing->salesperson_id !== $request->user()->id && $request->user()->role === 'satisci', 403);
            return response()->json(['duplicate' => true, 'order' => $this->orderJson($existing)], 200);
        }
        $account = Account::visibleTo($request->user())->findOrFail($d['account_id']);
        $general = !empty($d['general_discount_type']) && (float) ($d['general_discount_value'] ?? 0) > 0
            ? ['type' => $d['general_discount_type'], 'value' => $d['general_discount_value']] : null;
        $note = trim(($d['note'] ?? '') . (!empty($d['created_offline_at']) ? ' [çevrimdışı girildi: ' . $d['created_offline_at'] . ']' : ''));
        // Satışçı mobilden fiyat gönderemez: liste fiyatı kullanılır
        $lines = array_map(fn ($l) => array_diff_key($l, ['unit_price' => 1]), $d['lines']);
        $order = $sales->createOrder($account, $lines, $request->user(), (int) $d['warehouse_id'], $general, $d['client_uuid'], 'mobile', $note ?: null);
        return response()->json(['duplicate' => false, 'order' => $this->orderJson($order)], 201);
    }

    public function orders(Request $request)
    {
        return ['orders' => Order::visibleTo($request->user())->with('account')->latest('id')->limit(50)->get()->map(fn ($o) => $this->orderJson($o))];
    }

    private function orderJson(Order $o): array
    {
        return ['id' => $o->id, 'number' => $o->number, 'client_uuid' => $o->client_uuid, 'account' => $o->account?->name,
            'status' => $o->status, 'status_label' => Order::STATUSES[$o->status] ?? $o->status, 'approval_reason' => $o->approval_reason,
            'total' => $o->total, 'date' => $o->order_date?->toDateString()];
    }
}
