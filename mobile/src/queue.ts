// Çevrimdışı kuyruk (siparişler ve tahsilatlar). React Native'e bağımlı değildir (depolama ve ağ dışarıdan verilir) -> test edilebilir.
//
// Kural: Her kayıt cihazda oluşturulurken tekil bir client_uuid alır ve kuyruğa yazılır.
// Gönderim başarısız olursa (internet yok, zaman aşımı) aynı uuid ile tekrar denenir. Sunucu aynı uuid'i
// ikinci kez görürse yeni kayıt AÇMAZ, ilkini döndürür -> cevap yolda kaybolsa bile çift kayıt oluşmaz.

export type ItemState = 'pending' | 'sent' | 'rejected';
export type QueueItem<S> = { client_uuid: string; state: ItemState; attempts: number; last_error?: string; server?: S };

export type OrderServer = { number: string; status: string; status_label: string; approval_reason?: string | null; total: number };
export type QueuedOrder = QueueItem<OrderServer> & {
  account_id: number;
  account_name: string;
  warehouse_id: number;
  lines: { product_id: number; unit: string; qty: string; discount_pct: string }[];
  general_discount_type: 'pct' | 'amount' | null;
  general_discount_value: string | null;
  note: string | null;
  created_offline_at: string;
  preview_total: number;
};

export type PaymentServer = { number: string; amount: number };
export type PaymentMethod = 'cash' | 'transfer' | 'card' | 'cheque';
export type QueuedPayment = QueueItem<PaymentServer> & {
  account_id: number;
  account_name: string;
  method: PaymentMethod;
  amount: string;               // "1250,50" gibi; kuruş hesabı sunucuda
  amount_kurus: number;         // ön izleme / toplamlar için
  cheque_due_date: string | null;
  cheque_bank: string | null;
  cheque_number: string | null;
  note: string | null;
  created_offline_at: string;
};

export interface Store<T = QueuedOrder> { load(): Promise<T[]>; save(q: T[]): Promise<void> }
export type SendResult<S = OrderServer> =
  | { ok: true; order: S; duplicate: boolean }
  | { ok: false; retry: boolean; message: string };
export type Sender<T = QueuedOrder, S = OrderServer> = (o: T) => Promise<SendResult<S>>;
type FlushResult = { sent: number; failed: number; pending: number };

// Her kuyruğun (depo nesnesinin) kendi kilidi: aynı kuyrukta iki flush aynı anda çalışmaz, farklı kuyruklar birbirini beklemez
const flushing = new WeakMap<object, Promise<FlushResult>>();

export async function enqueue<T extends QueueItem<unknown>>(store: Store<T>, o: T): Promise<void> {
  const q = await store.load();
  if (q.some((x) => x.client_uuid === o.client_uuid)) return;   // aynı kayıt iki kez kuyruğa girmez
  await store.save([...q, o]);
}

/** Bekleyenleri sırayla gönderir. Aynı kuyrukta ikinci bir flush başlatılırsa ilkini bekler (yarış yok). */
export function flush<T extends QueueItem<S>, S>(store: Store<T>, send: Sender<T, S>): Promise<FlushResult> {
  const running = flushing.get(store);
  if (running) return running;
  const p = (async () => {
    let sent = 0, failed = 0;
    try {
      for (const o of (await store.load()).filter((x) => x.state === 'pending')) {
        const r = await send(o);
        const q = await store.load();
        const item = q.find((x) => x.client_uuid === o.client_uuid);
        if (!item) continue;
        item.attempts++;
        if (r.ok) { item.state = 'sent'; item.server = r.order; item.last_error = undefined; sent++; }
        else if (r.retry) { item.last_error = r.message; await store.save(q); break; }   // ağ yok: kalanları da sonra dene
        else { item.state = 'rejected'; item.last_error = r.message; failed++; }          // iş kuralı hatası: tekrar denenmez
        await store.save(q);
      }
      return { sent, failed, pending: (await store.load()).filter((x) => x.state === 'pending').length };
    } finally {
      flushing.delete(store);
    }
  })();
  flushing.set(store, p);
  return p;
}
