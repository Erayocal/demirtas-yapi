import { describe, expect, it } from 'vitest';
import { enqueue, flush, type PaymentServer, type QueuedOrder, type QueuedPayment, type SendResult, type Store } from '../queue';

const memStore = (): Store & { data: QueuedOrder[] } => {
  const s = { data: [] as QueuedOrder[], async load() { return JSON.parse(JSON.stringify(s.data)); }, async save(q: QueuedOrder[]) { s.data = JSON.parse(JSON.stringify(q)); } };
  return s;
};
const order = (uuid: string): QueuedOrder => ({
  client_uuid: uuid, account_id: 1, account_name: 'X', warehouse_id: 1, lines: [{ product_id: 1, unit: 'TORBA', qty: '1', discount_pct: '0' }],
  general_discount_type: null, general_discount_value: null, note: null, created_offline_at: '2026-11-29T10:00:00Z', preview_total: 100, state: 'pending', attempts: 0,
});
const okResp = (n: string): SendResult => ({ ok: true, duplicate: false, order: { number: n, status: 'approved', status_label: 'Onaylı', total: 100 } });

describe('çevrimdışı kuyruk', () => {
  it('internet yokken bekler, gelince gönderir', async () => {
    const st = memStore();
    await enqueue(st, order('a'));
    await enqueue(st, order('b'));
    let online = false;
    const send = async (o: QueuedOrder): Promise<SendResult> => online ? okResp('SIP-' + o.client_uuid) : { ok: false, retry: true, message: 'Ağ yok' };
    expect(await flush(st, send)).toEqual({ sent: 0, failed: 0, pending: 2 });
    expect(st.data.map((o) => o.state)).toEqual(['pending', 'pending']);
    online = true;
    expect(await flush(st, send)).toEqual({ sent: 2, failed: 0, pending: 0 });
    expect(st.data.map((o) => o.server?.number)).toEqual(['SIP-a', 'SIP-b']);
  });

  it('aynı sipariş kuyruğa iki kez girmez', async () => {
    const st = memStore();
    await enqueue(st, order('a'));
    await enqueue(st, order('a'));
    expect(st.data).toHaveLength(1);
  });

  it('cevap yolda kaybolursa aynı uuid ile tekrar denenir (sunucu tek sipariş tutar)', async () => {
    const st = memStore();
    await enqueue(st, order('a'));
    const server = new Map<string, string>();
    let drop = true;
    const send = async (o: QueuedOrder): Promise<SendResult> => {
      if (!server.has(o.client_uuid)) server.set(o.client_uuid, 'SIP-' + (server.size + 1));   // sunucu kaydetti
      if (drop) { drop = false; return { ok: false, retry: true, message: 'zaman aşımı' }; }   // ama cevap gelmedi
      return { ok: true, duplicate: true, order: { number: server.get(o.client_uuid)!, status: 'approved', status_label: 'Onaylı', total: 100 } };
    };
    await flush(st, send);
    await flush(st, send);
    expect(server.size).toBe(1);
    expect(st.data[0].state).toBe('sent');
    expect(st.data[0].attempts).toBe(2);
  });

  it('iş kuralı hatası (ör. bloke cari) tekrar denenmez', async () => {
    const st = memStore();
    await enqueue(st, order('a'));
    let calls = 0;
    const send = async (): Promise<SendResult> => { calls++; return { ok: false, retry: false, message: 'Bu cariye satış BLOKELİ' }; };
    await flush(st, send);
    await flush(st, send);
    expect(calls).toBe(1);
    expect(st.data[0].state).toBe('rejected');
  });

  it('eşzamanlı iki flush aynı siparişi iki kez göndermez', async () => {
    const st = memStore();
    await enqueue(st, order('a'));
    let calls = 0;
    const send = async (o: QueuedOrder): Promise<SendResult> => { calls++; await new Promise((r) => setTimeout(r, 20)); return okResp(o.client_uuid); };
    await Promise.all([flush(st, send), flush(st, send)]);
    expect(calls).toBe(1);
  });
  it('tahsilat kuyruğu ayrı çalışır; aynı tahsilat iki kez gitmez, cevap kaybolsa da tek kayıt', async () => {
    const mem = <T,>() => { const st = { data: [] as T[], async load() { return JSON.parse(JSON.stringify(st.data)) as T[]; }, async save(q: T[]) { st.data = JSON.parse(JSON.stringify(q)); } }; return st; };
    const orders = mem<QueuedOrder>();
    const pays = mem<QueuedPayment>();
    const pay: QueuedPayment = { client_uuid: 'p1', account_id: 1, account_name: 'X', method: 'cash', amount: '100', amount_kurus: 10000,
      cheque_due_date: null, cheque_bank: null, cheque_number: null, note: null, created_offline_at: '2026-12-17T10:00:00Z', state: 'pending', attempts: 0 };
    await enqueue(pays, pay);
    await enqueue(pays, pay);
    await enqueue(orders, order('o1'));
    expect(pays.data).toHaveLength(1);
    const server = new Set<string>();
    let lose = true;
    const send = async (p: QueuedPayment): Promise<SendResult<PaymentServer>> => {
      server.add(p.client_uuid);                                 // sunucu aynı uuid'i bir kez kaydeder
      if (lose) { lose = false; return { ok: false, retry: true, message: 'Zaman aşımı' }; }   // kayıt oldu ama cevap kayboldu
      return { ok: true, duplicate: true, order: { number: 'THS-2026-000001', amount: 10000 } };
    };
    // İki kuyruk aynı anda boşaltılabilir (birbirini beklemez)
    const [a, b] = await Promise.all([flush(pays, send), flush(orders, async (o) => okResp('SIP-' + o.client_uuid))]);
    expect(a.pending).toBe(1);
    expect(b.sent).toBe(1);
    expect((await flush(pays, send)).sent).toBe(1);
    expect(server.size).toBe(1);
    expect(pays.data[0].server?.number).toBe('THS-2026-000001');
  });
});
