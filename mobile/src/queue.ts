// Çevrimdışı sipariş kuyruğu. React Native'e bağımlı değildir (depolama ve ağ dışarıdan verilir) -> test edilebilir.
//
// Kural: Her sipariş cihazda oluşturulurken tekil bir client_uuid alır ve kuyruğa yazılır.
// Gönderim başarısız olursa (internet yok, zaman aşımı) aynı uuid ile tekrar denenir. Sunucu aynı uuid'i
// ikinci kez görürse yeni sipariş AÇMAZ, ilkini döndürür -> cevap yolda kaybolsa bile çift sipariş oluşmaz.

export type QueuedOrder = {
  client_uuid: string;
  account_id: number;
  account_name: string;
  warehouse_id: number;
  lines: { product_id: number; unit: string; qty: string; discount_pct: string }[];
  general_discount_type: 'pct' | 'amount' | null;
  general_discount_value: string | null;
  note: string | null;
  created_offline_at: string;
  preview_total: number;
  state: 'pending' | 'sent' | 'rejected';
  attempts: number;
  last_error?: string;
  server?: { number: string; status: string; status_label: string; approval_reason?: string | null; total: number };
};

export interface Store { load(): Promise<QueuedOrder[]>; save(q: QueuedOrder[]): Promise<void> }
export type SendResult =
  | { ok: true; order: NonNullable<QueuedOrder['server']>; duplicate: boolean }
  | { ok: false; retry: boolean; message: string };
export type Sender = (o: QueuedOrder) => Promise<SendResult>;

let flushing: Promise<{ sent: number; failed: number; pending: number }> | null = null;

export async function enqueue(store: Store, o: QueuedOrder): Promise<void> {
  const q = await store.load();
  if (q.some((x) => x.client_uuid === o.client_uuid)) return;   // aynı sipariş iki kez kuyruğa girmez
  await store.save([...q, o]);
}

/** Bekleyenleri sırayla gönderir. Aynı anda ikinci bir flush başlatılırsa ilkini bekler (yarış yok). */
export function flush(store: Store, send: Sender): Promise<{ sent: number; failed: number; pending: number }> {
  if (flushing) return flushing;
  flushing = (async () => {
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
      flushing = null;
    }
  })();
  return flushing;
}
