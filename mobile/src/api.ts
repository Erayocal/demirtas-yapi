import Constants from 'expo-constants';
import * as SecureStore from 'expo-secure-store';
import type { PaymentServer, QueuedOrder, QueuedPayment, SendResult } from './queue';

export const API_URL: string = (Constants.expoConfig?.extra as { apiUrl?: string } | undefined)?.apiUrl ?? '';

// Token cihazın güvenli deposunda (Android Keystore) tutulur, düz AsyncStorage'da değil.
export const tokenStore = {
  get: () => SecureStore.getItemAsync('token'),
  set: (t: string) => SecureStore.setItemAsync('token', t),
  clear: () => SecureStore.deleteItemAsync('token'),
};

export class ApiError extends Error {
  constructor(message: string, public status: number, public network = false) { super(message); }
}

async function request<T>(path: string, init: RequestInit = {}, timeoutMs = 15000): Promise<T> {
  const token = await tokenStore.get();
  const ctrl = new AbortController();
  const timer = setTimeout(() => ctrl.abort(), timeoutMs);
  let res: Response;
  try {
    res = await fetch(API_URL + path, {
      ...init, signal: ctrl.signal,
      headers: { Accept: 'application/json', 'Content-Type': 'application/json', ...(token ? { Authorization: `Bearer ${token}` } : {}), ...(init.headers ?? {}) },
    });
  } catch {
    throw new ApiError('Sunucuya ulaşılamadı (internet yok veya zaman aşımı).', 0, true);
  } finally {
    clearTimeout(timer);
  }
  const body = await res.json().catch(() => ({}));
  if (!res.ok) throw new ApiError(body?.message ?? `Sunucu hatası (${res.status})`, res.status, res.status >= 500 || res.status === 429);
  return body as T;
}

export const api = {
  login: (email: string, password: string, device: string) =>
    request<{ token: string; user: { id: number; name: string; role: string } }>('/api/mobile/login', { method: 'POST', body: JSON.stringify({ email, password, device_name: device }) }),
  logout: () => request('/api/mobile/logout', { method: 'POST' }),
  sync: () => request<SyncData>('/api/mobile/sync', {}, 30000),
  orders: () => request<{ orders: ServerOrder[] }>('/api/mobile/orders'),
};

export type Customer = {
  id: number; code: string; name: string; phone: string | null; city: string | null; district: string | null;
  balance: number; exposure: number; overdue: number; risk_limit: number | null; risk_unlimited: boolean;
  cash_only: boolean; sales_blocked: boolean; note: string | null;
};
export type SyncData = { synced_at: string; customers: Customer[]; products: import('./money').Product[]; warehouses: { id: number; code: string; name: string }[] };
export type ServerOrder = { id: number; number: string; client_uuid: string; account: string; status: string; status_label: string; approval_reason: string | null; total: number; date: string };

/** Kuyruktaki siparişi gönderir. 5xx/ağ hatası -> tekrar denenecek; 4xx (iş kuralı) -> reddedildi. */
export async function sendOrder(o: QueuedOrder): Promise<SendResult> {
  try {
    const { client_uuid, account_id, warehouse_id, lines, general_discount_type, general_discount_value, note, created_offline_at } = o;
    const r = await request<{ duplicate: boolean; order: ServerOrder }>('/api/mobile/orders', {
      method: 'POST', body: JSON.stringify({ client_uuid, account_id, warehouse_id, lines, general_discount_type, general_discount_value, note, created_offline_at }),
    });
    return { ok: true, duplicate: r.duplicate, order: r.order };
  } catch (e) {
    const err = e as ApiError;
    if (err.status === 401) return { ok: false, retry: true, message: 'Oturum süresi doldu, tekrar giriş yapın.' };
    return { ok: false, retry: err.network, message: err.message };
  }
}

/** Kuyruktaki tahsilatı gönderir. Aynı kurallar: ağ/5xx tekrar denenir, 4xx (iş kuralı) reddedilir. */
export async function sendPayment(p: QueuedPayment): Promise<SendResult<PaymentServer>> {
  try {
    const { client_uuid, account_id, method, amount, cheque_due_date, cheque_bank, cheque_number, note, created_offline_at } = p;
    const r = await request<{ duplicate: boolean; payment: PaymentServer }>('/api/mobile/payments', {
      method: 'POST', body: JSON.stringify({ client_uuid, account_id, method, amount, cheque_due_date, cheque_bank, cheque_number, note, created_offline_at }),
    });
    return { ok: true, duplicate: r.duplicate, order: r.payment };
  } catch (e) {
    const err = e as ApiError;
    if (err.status === 401) return { ok: false, retry: true, message: 'Oturum süresi doldu, tekrar giriş yapın.' };
    return { ok: false, retry: err.network, message: err.message };
  }
}
