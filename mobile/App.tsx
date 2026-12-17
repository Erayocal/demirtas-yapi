import NetInfo from '@react-native-community/netinfo';
import * as Crypto from 'expo-crypto';
import { StatusBar } from 'expo-status-bar';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import {
  ActivityIndicator, Alert, FlatList, Platform, Pressable, ScrollView, StatusBar as RNStatusBar, StyleSheet, Text, TextInput, View,
} from 'react-native';
import { api, ApiError, sendOrder, sendPayment, tokenStore, type Customer, type SyncData } from './src/api';
import { effectiveDiscountBp, parsePct, parseQty, parseTl, qtyText, searchKey, tl, totals, unitPrice, wholeUnitError, type Line, type Product } from './src/money';
import { enqueue, flush, type PaymentMethod, type QueuedOrder, type QueuedPayment } from './src/queue';
import { cache, paymentStore, queueStore } from './src/storage';

type Screen = { name: 'customers' } | { name: 'orders' } | { name: 'payments' } | { name: 'customer'; customer: Customer }
  | { name: 'newOrder'; customer: Customer } | { name: 'newPayment'; customer: Customer };

export default function App() {
  const [booting, setBooting] = useState(true);
  const [user, setUser] = useState<{ id: number; name: string } | null>(null);
  const [data, setData] = useState<SyncData | null>(null);
  const [queue, setQueue] = useState<QueuedOrder[]>([]);
  const [payments, setPayments] = useState<QueuedPayment[]>([]);
  const [online, setOnline] = useState(true);
  const [busy, setBusy] = useState(false);
  const [screen, setScreen] = useState<Screen>({ name: 'customers' });

  const reloadQueue = useCallback(async () => { setQueue(await queueStore.load()); setPayments(await paymentStore.load()); }, []);

  /** Bekleyen siparişleri gönder, sonra müşteri/ürün verisini ve sipariş durumlarını tazele. */
  const syncAll = useCallback(async (silent = false) => {
    if (busy) return;
    setBusy(true);
    try {
      const r = await flush(queueStore, sendOrder);
      const rp = await flush(paymentStore, sendPayment);
      await reloadQueue();
      const fresh = await api.sync();
      await cache.save(fresh);
      setData(fresh);
      // Gönderilmiş siparişlerin sunucudaki güncel durumu (onaylandı / sevk edildi ...)
      const { orders } = await api.orders();
      const q = await queueStore.load();
      for (const item of q) {
        const s = orders.find((o) => o.client_uuid === item.client_uuid);
        if (s && item.server) item.server = { ...item.server, status: s.status, status_label: s.status_label, approval_reason: s.approval_reason };
      }
      await queueStore.save(q);
      await reloadQueue();
      const parts = [r.sent && `${r.sent} sipariş`, rp.sent && `${rp.sent} tahsilat`].filter(Boolean).join(', ');
      const rej = [r.failed && `${r.failed} sipariş`, rp.failed && `${rp.failed} tahsilat`].filter(Boolean).join(', ');
      if (!silent && (parts || rej)) Alert.alert('Senkronizasyon', `${parts ? parts + ' gönderildi' : ''}${parts && rej ? '; ' : ''}${rej ? rej + ' reddedildi' : ''}.`);
    } catch (e) {
      const err = e as ApiError;
      if (err.status === 401) { await tokenStore.clear(); setUser(null); }
      else if (!silent) Alert.alert('Senkronizasyon yapılamadı', `${err.message}\nVeriler cihazda kayıtlı; siparişler bağlantı gelince gönderilecek.`);
    } finally {
      setBusy(false);
    }
  }, [busy, reloadQueue]);

  // Açılış: token ve önbellek varsa internet olmasa da doğrudan çalış
  useEffect(() => {
    (async () => {
      const [t, u, c] = await Promise.all([tokenStore.get(), cache.user(), cache.load()]);
      if (t && u) { setUser(u); setData(c); }
      await reloadQueue();
      setBooting(false);
    })();
  }, [reloadQueue]);

  // Bağlantı geri geldiğinde bekleyen siparişleri otomatik gönder
  const syncRef = useRef(syncAll);
  syncRef.current = syncAll;
  useEffect(() => NetInfo.addEventListener((s) => {
    const isOnline = !!s.isConnected && s.isInternetReachable !== false;
    setOnline((prev) => {
      if (isOnline && !prev && user) setTimeout(() => syncRef.current(true), 500);
      return isOnline;
    });
  }), [user]);

  useEffect(() => { if (user && !data) syncAll(true); }, [user]);   // eslint-disable-line react-hooks/exhaustive-deps

  if (booting) return <Center><ActivityIndicator size="large" color={C.brand} /></Center>;
  if (!user) return <Login onLogin={async (u) => { await cache.saveUser(u); setUser(u); }} />;

  const pending = queue.filter((q) => q.state === 'pending').length;
  const pendingPay = payments.filter((q) => q.state === 'pending').length;
  const logout = () => Alert.alert('Çıkış', pending + pendingPay ? `${pending + pendingPay} gönderilmemiş kayıt cihazda kalacak ve tekrar giriş yapınca gönderilecek.` : 'Çıkış yapılsın mı?', [
    { text: 'Vazgeç', style: 'cancel' },
    { text: 'Çıkış', style: 'destructive', onPress: async () => { api.logout().catch(() => {}); await tokenStore.clear(); await cache.clear(); setUser(null); setData(null); } },
  ]);

  return (
    <View style={s.root}>
      <StatusBar style="light" />
      <View style={s.header}>
        <View style={{ flex: 1 }}>
          <Text style={s.hTitle}>Demirtaş Saha</Text>
          <Text style={s.hSub}>{user.name} · <Text style={{ color: online ? '#86efac' : '#fca5a5' }}>{online ? 'çevrimiçi' : 'ÇEVRİMDIŞI'}</Text>
            {data ? ` · ${new Date(data.synced_at).toLocaleString('tr-TR', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' })}` : ''}</Text>
        </View>
        <Pressable style={s.hBtn} onPress={() => syncAll()} disabled={busy}>
          {busy ? <ActivityIndicator color="#fff" /> : <Text style={s.hBtnT}>Senkronize{pending + pendingPay ? ` (${pending + pendingPay})` : ''}</Text>}
        </Pressable>
        <Pressable onPress={logout} style={{ paddingLeft: 10 }}><Text style={s.hBtnT}>Çıkış</Text></Pressable>
      </View>
      {!online && <Text style={s.offline}>İnternet yok. Sipariş girebilirsiniz; bağlantı gelince otomatik gönderilecek.</Text>}
      <View style={s.tabs}>
        <Tab label="Müşteriler" active={!['orders', 'payments'].includes(screen.name)} onPress={() => setScreen({ name: 'customers' })} />
        <Tab label={`Siparişler${pending ? ` · ${pending}` : ''}`} active={screen.name === 'orders'} onPress={() => setScreen({ name: 'orders' })} />
        <Tab label={`Tahsilatlar${pendingPay ? ` · ${pendingPay}` : ''}`} active={screen.name === 'payments'} onPress={() => setScreen({ name: 'payments' })} />
      </View>
      {!data ? <Center><Text style={s.muted}>{busy ? 'Veriler indiriliyor…' : 'Henüz veri yok. İnternete bağlanıp "Senkronize"ye basın.'}</Text></Center>
        : screen.name === 'customers' ? <Customers data={data} queue={queue} onOpen={(c) => setScreen({ name: 'customer', customer: c })} />
        : screen.name === 'customer' ? <CustomerDetail c={screen.customer} queue={queue} payments={payments} onBack={() => setScreen({ name: 'customers' })}
            onNew={() => setScreen({ name: 'newOrder', customer: screen.customer })} onPay={() => setScreen({ name: 'newPayment', customer: screen.customer })} />
        : screen.name === 'newPayment' ? <NewPayment c={screen.customer} onCancel={() => setScreen({ name: 'customer', customer: screen.customer })}
            onSaved={async (p) => { await enqueue(paymentStore, p); await reloadQueue(); setScreen({ name: 'payments' }); if (online) syncAll(true); }} />
        : screen.name === 'payments' ? <Payments items={payments} />
        : screen.name === 'newOrder' ? <NewOrder c={screen.customer} data={data} queue={queue} onCancel={() => setScreen({ name: 'customer', customer: screen.customer })}
            onSaved={async (o) => { await enqueue(queueStore, o); await reloadQueue(); setScreen({ name: 'orders' }); if (online) syncAll(true); }} />
        : <Orders queue={queue} />}
    </View>
  );
}

// ------------------------------------------------------------------------------------------------

function Login({ onLogin }: { onLogin: (u: { id: number; name: string }) => void }) {
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState('');
  const submit = async () => {
    setBusy(true); setErr('');
    try {
      const r = await api.login(email.trim(), password, `${Platform.OS} saha uygulaması`);
      await tokenStore.set(r.token);
      onLogin(r.user);
    } catch (e) { setErr((e as Error).message); } finally { setBusy(false); }
  };
  return (
    <View style={[s.root, { justifyContent: 'center', padding: 24, backgroundColor: C.dark }]}>
      <StatusBar style="light" />
      <View style={s.card}>
        <Text style={s.title}>Demirtaş Yapı Market</Text>
        <Text style={[s.muted, { marginBottom: 16 }]}>Saha satış uygulaması</Text>
        {!!err && <Text style={s.error}>{err}</Text>}
        <Text style={s.label}>E-posta</Text>
        <TextInput style={s.input} value={email} onChangeText={setEmail} autoCapitalize="none" keyboardType="email-address" autoComplete="email" />
        <Text style={s.label}>Parola</Text>
        <TextInput style={s.input} value={password} onChangeText={setPassword} secureTextEntry autoComplete="password" onSubmitEditing={submit} />
        <Btn label={busy ? 'Giriş yapılıyor…' : 'Giriş yap'} onPress={submit} disabled={busy || !email || !password} />
      </View>
    </View>
  );
}

function riskInfo(c: Customer, pendingTotal = 0) {
  if (c.risk_unlimited) return { remaining: null as number | null, over: false };
  const remaining = (c.risk_limit ?? 0) - c.exposure - pendingTotal;
  return { remaining, over: remaining < 0 };
}

function Customers({ data, queue, onOpen }: { data: SyncData; queue: QueuedOrder[]; onOpen: (c: Customer) => void }) {
  const [q, setQ] = useState('');
  const list = useMemo(() => {
    const k = searchKey(q);
    return data.customers.filter((c) => !k || searchKey(`${c.name} ${c.code} ${c.district ?? ''}`).includes(k));
  }, [q, data]);
  return (
    <View style={{ flex: 1 }}>
      <TextInput style={[s.input, { margin: 12 }]} placeholder={`Müşteri ara (${data.customers.length})`} value={q} onChangeText={setQ} />
      <FlatList data={list} keyExtractor={(c) => String(c.id)} renderItem={({ item: c }) => {
        const pend = queue.filter((o) => o.account_id === c.id && o.state === 'pending').reduce((a, o) => a + o.preview_total, 0);
        const r = riskInfo(c, pend);
        return (
          <Pressable style={s.row} onPress={() => onOpen(c)}>
            <View style={{ flex: 1 }}>
              <Text style={s.rowT}>{c.name}</Text>
              <Text style={s.muted}>{c.code} · {c.district ?? ''}</Text>
              <View style={{ flexDirection: 'row', gap: 6, marginTop: 4 }}>
                {c.sales_blocked && <Badge text="SATIŞ BLOKE" color="#b91c1c" />}
                {c.cash_only && <Badge text="PEŞİN" color="#b45309" />}
                {!c.sales_blocked && r.over && <Badge text="LİMİT AŞIMI" color="#b45309" />}
                {c.overdue > 0 && <Badge text="vadesi geçmiş" color="#78716c" />}
              </View>
            </View>
            <View style={{ alignItems: 'flex-end' }}>
              <Text style={s.amount}>{tl(Math.abs(c.balance))}</Text>
              <Text style={s.muted}>{c.balance > 0 ? 'borçlu' : c.balance < 0 ? 'alacaklı' : 'kapalı'}</Text>
            </View>
          </Pressable>
        );
      }} />
    </View>
  );
}

function CustomerDetail({ c, queue, payments, onBack, onNew, onPay }: { c: Customer; queue: QueuedOrder[]; payments: QueuedPayment[]; onBack: () => void; onNew: () => void; onPay: () => void }) {
  const pend = queue.filter((o) => o.account_id === c.id && o.state === 'pending').reduce((a, o) => a + o.preview_total, 0);
  const paidPending = payments.filter((p) => p.account_id === c.id && p.state === 'pending').reduce((a, p) => a + p.amount_kurus, 0);
  const r = riskInfo(c, pend);
  return (
    <ScrollView contentContainerStyle={{ padding: 12, gap: 12 }}>
      <Pressable onPress={onBack}><Text style={s.link}>‹ Müşteriler</Text></Pressable>
      <View style={s.card}>
        <Text style={s.title}>{c.name}</Text>
        <Text style={s.muted}>{c.code} · {c.city} / {c.district} {c.phone ? `· ${c.phone}` : ''}</Text>
      </View>
      {c.sales_blocked && <Text style={[s.error, { fontWeight: '700' }]}>SATIŞA BLOKELİ — {c.note ?? 'yönetim kararı'}. Sipariş girilemez.</Text>}
      <View style={s.card}>
        <KV k="Bakiye" v={`${tl(Math.abs(c.balance))} ₺ ${c.balance > 0 ? '(borçlu)' : c.balance < 0 ? '(alacaklı)' : ''}`} />
        <KV k="Vadesi geçen" v={`${tl(c.overdue)} ₺`} danger={c.overdue > 0} />
        <KV k="Risk limiti" v={c.risk_unlimited ? 'Limitsiz' : `${tl(c.risk_limit ?? 0)} ₺`} />
        <KV k="Toplam risk" v={`${tl(c.exposure)} ₺`} />
        {pend > 0 && <KV k="Gönderilmemiş siparişler" v={`${tl(pend)} ₺`} />}
        {paidPending > 0 && <KV k="Gönderilmemiş tahsilat" v={`${tl(paidPending)} ₺`} />}
        {r.remaining !== null && <KV k="Kalan limit" v={`${tl(r.remaining)} ₺`} danger={r.over} />}
        {c.cash_only && <Text style={[s.muted, { color: '#b45309', marginTop: 6 }]}>Bu müşteri peşin çalışıyor: siparişler patron onayına düşer.</Text>}
        {r.over && !c.sales_blocked && <Text style={[s.muted, { color: '#b45309', marginTop: 6 }]}>Risk limiti aşılmış: yeni sipariş patron onayına düşer.</Text>}
      </View>
      {!c.sales_blocked && <Btn label="+ Yeni sipariş" onPress={onNew} />}
      <Btn label="Tahsilat al" onPress={onPay} />
    </ScrollView>
  );
}

type DraftLine = { product: Product; unit: string; qty: string; disc: string };

function NewOrder({ c, data, queue, onCancel, onSaved }: { c: Customer; data: SyncData; queue: QueuedOrder[]; onCancel: () => void; onSaved: (o: QueuedOrder) => void }) {
  const [lines, setLines] = useState<DraftLine[]>([]);
  const [search, setSearch] = useState('');
  const [general, setGeneral] = useState('');
  const [note, setNote] = useState('');
  const [wh, setWh] = useState(data.warehouses[0]?.id);
  // Formun tekil anahtarı: kaydet'e iki kez basılsa da aynı sipariş tek kez kuyruğa girer
  const uuid = useRef(Crypto.randomUUID()).current;

  const found = useMemo(() => {
    const k = searchKey(search);
    if (k.length < 2) return [];
    return data.products.filter((p) => searchKey(`${p.code} ${p.name} ${p.category}`).includes(k)).slice(0, 15);
  }, [search, data]);

  const parsed = lines.map((l) => {
    const qty = parseQty(l.qty);
    return { l, qty, bp: parsePct(l.disc), err: qty ? wholeUnitError(l.product, l.unit, qty) : null };
  });
  const valid = lines.length > 0 && parsed.every((x) => x.qty !== null && x.qty > 0 && x.bp !== null && !x.err);
  const genBp = parsePct(general);
  const t = valid && genBp !== null
    ? totals(parsed.map((x) => ({ product: x.l.product, unit: x.l.unit, qty: x.qty!, discountBp: x.bp! } as Line)), genBp ? { type: 'pct', value: genBp } : undefined)
    : null;
  const pend = queue.filter((o) => o.account_id === c.id && o.state === 'pending').reduce((a, o) => a + o.preview_total, 0);
  const overLimit = t && !c.risk_unlimited && c.exposure + pend + t.total > (c.risk_limit ?? 0);
  const overDiscount = t && effectiveDiscountBp(parsed.map((x) => ({ product: x.l.product, unit: x.l.unit, qty: x.qty!, discountBp: x.bp! })), t) > 1000;

  const save = () => {
    if (!t) return;
    onSaved({
      client_uuid: uuid, account_id: c.id, account_name: c.name, warehouse_id: wh!,
      lines: lines.map((l) => ({ product_id: l.product.id, unit: l.unit, qty: l.qty.replace(',', '.'), discount_pct: (l.disc || '0').replace(',', '.') })),
      general_discount_type: genBp ? 'pct' : null, general_discount_value: genBp ? (general || '0').replace(',', '.') : null,
      note: note || null, created_offline_at: new Date().toISOString(), preview_total: t.total, state: 'pending', attempts: 0,
    });
  };

  return (
    <ScrollView contentContainerStyle={{ padding: 12, gap: 10 }} keyboardShouldPersistTaps="handled">
      <Pressable onPress={onCancel}><Text style={s.link}>‹ {c.name}</Text></Pressable>
      <TextInput style={s.input} placeholder="Ürün ara (kod veya ad, en az 2 harf)" value={search} onChangeText={setSearch} />
      {found.map((p) => (
        <Pressable key={p.id} style={s.row} onPress={() => { setLines([...lines, { product: p, unit: p.unit, qty: '', disc: '' }]); setSearch(''); }}>
          <View style={{ flex: 1 }}><Text style={s.rowT}>{p.name}</Text><Text style={s.muted}>{p.code} · stok {qtyText(p.stock)} {p.unit}</Text></View>
          <Text style={s.amount}>{tl(p.price)}/{p.unit}</Text>
        </Pressable>
      ))}
      {lines.map((l, i) => {
        const upd = (patch: Partial<DraftLine>) => setLines(lines.map((x, j) => (j === i ? { ...x, ...patch } : x)));
        return (
          <View key={i} style={s.card}>
            <View style={{ flexDirection: 'row', justifyContent: 'space-between' }}>
              <Text style={[s.rowT, { flex: 1 }]}>{l.product.name}</Text>
              <Pressable onPress={() => setLines(lines.filter((_, j) => j !== i))}><Text style={{ color: '#b91c1c', fontSize: 18 }}>✕</Text></Pressable>
            </View>
            <View style={{ flexDirection: 'row', gap: 6, marginVertical: 6 }}>
              {[l.product.unit, ...l.product.units.map((u) => u.unit)].map((u) => <Chip key={u} label={u} active={l.unit === u} onPress={() => upd({ unit: u })} />)}
            </View>
            <View style={{ flexDirection: 'row', gap: 8 }}>
              <TextInput style={[s.input, { flex: 2 }]} placeholder={`Miktar (${l.unit})`} keyboardType="decimal-pad" value={l.qty} onChangeText={(v) => upd({ qty: v })} />
              <TextInput style={[s.input, { flex: 1 }]} placeholder="İsk. %" keyboardType="decimal-pad" value={l.disc} onChangeText={(v) => upd({ disc: v })} />
            </View>
            <Text style={s.muted}>Liste fiyatı: {tl(unitPrice(l.product, l.unit))} ₺ / {l.unit} · KDV %{l.product.vat}</Text>
            {parsed[i]?.err ? <Text style={[s.muted, { color: '#b91c1c' }]}>{parsed[i].err}</Text> : null}
            {l.disc !== '' && parsePct(l.disc) === null ? <Text style={[s.muted, { color: '#b91c1c' }]}>İskonto %0 ile %99,99 arasında olmalı</Text> : null}
          </View>
        );
      })}
      {lines.length > 0 && (
        <View style={s.card}>
          <Text style={s.label}>Sevk deposu</Text>
          <View style={{ flexDirection: 'row', gap: 6, marginBottom: 8 }}>{data.warehouses.map((w) => <Chip key={w.id} label={w.code} active={wh === w.id} onPress={() => setWh(w.id)} />)}</View>
          <TextInput style={s.input} placeholder="Genel iskonto %" keyboardType="decimal-pad" value={general} onChangeText={setGeneral} />
          <TextInput style={[s.input, { marginTop: 8 }]} placeholder="Not (isteğe bağlı)" value={note} onChangeText={setNote} />
          {t ? (
            <View style={{ marginTop: 10 }}>
              <KV k="Satır net toplamı" v={tl(t.net)} />
              {t.general > 0 && <KV k="Genel iskonto" v={`−${tl(t.general)}`} />}
              {Object.entries(t.byRate).map(([r, v]) => <KV key={r} k={`KDV %${r}`} v={tl(v.vat)} />)}
              <KV k="Genel toplam" v={`${tl(t.total)} ₺`} bold />
              <Text style={[s.muted, { marginTop: 4 }]}>Ön izleme; kesin tutar sunucuda hesaplanır.</Text>
              {overLimit && <Text style={[s.muted, { color: '#b45309', marginTop: 4 }]}>Bu sipariş risk limitini aşıyor: patron onayına düşecek.</Text>}
              {overDiscount && <Text style={[s.muted, { color: '#b45309', marginTop: 4 }]}>Toplam indirim %10'u aşıyor: patron onayına düşecek.</Text>}
            </View>
          ) : <Text style={[s.muted, { marginTop: 8 }]}>Miktarları girin (ör. 12 veya 12,5).</Text>}
          <Btn label="Siparişi kaydet" onPress={save} disabled={!t} />
        </View>
      )}
    </ScrollView>
  );
}

const METHODS: { key: PaymentMethod; label: string }[] = [
  { key: 'cash', label: 'Nakit' }, { key: 'transfer', label: 'Havale/EFT' }, { key: 'card', label: 'Kredi kartı' }, { key: 'cheque', label: 'Çek' },
];

function NewPayment({ c, onCancel, onSaved }: { c: Customer; onCancel: () => void; onSaved: (p: QueuedPayment) => void }) {
  const [method, setMethod] = useState<PaymentMethod>('cash');
  const [amount, setAmount] = useState('');
  const [due, setDue] = useState('');
  const [bank, setBank] = useState('');
  const [no, setNo] = useState('');
  const [note, setNote] = useState('');
  const uuid = useRef(Crypto.randomUUID()).current;   // iki kez "Kaydet" = tek tahsilat
  const kurus = parseTl(amount);
  const today = new Date().toISOString().slice(0, 10);
  const dueOk = method !== 'cheque' || (/^\d{4}-\d{2}-\d{2}$/.test(due) && due >= today);
  const valid = kurus !== null && dueOk && (method !== 'cheque' || no.trim() !== '');
  const save = () => {
    if (!valid) return;
    Alert.alert('Tahsilat', `${c.name}\n${METHODS.find((m) => m.key === method)!.label} · ${tl(kurus!)} ₺ kaydedilsin mi?`, [
      { text: 'Vazgeç', style: 'cancel' },
      { text: 'Kaydet', onPress: () => onSaved({
        client_uuid: uuid, account_id: c.id, account_name: c.name, method, amount: amount.trim().replace(',', '.'), amount_kurus: kurus!,
        cheque_due_date: method === 'cheque' ? due : null, cheque_bank: method === 'cheque' ? bank.trim() || null : null,
        cheque_number: method === 'cheque' ? no.trim() : null, note: note.trim() || null,
        created_offline_at: new Date().toISOString(), state: 'pending', attempts: 0,
      }) },
    ]);
  };
  return (
    <ScrollView contentContainerStyle={{ padding: 12, gap: 10 }} keyboardShouldPersistTaps="handled">
      <Pressable onPress={onCancel}><Text style={s.link}>‹ {c.name}</Text></Pressable>
      <View style={s.card}>
        <Text style={s.label}>Ödeme şekli</Text>
        <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 6, marginBottom: 8 }}>{METHODS.map((m) => <Chip key={m.key} label={m.label} active={method === m.key} onPress={() => setMethod(m.key)} />)}</View>
        <TextInput style={s.input} placeholder="Tutar (TL), ör. 1250,50" keyboardType="decimal-pad" value={amount} onChangeText={setAmount} />
        {amount !== '' && kurus === null && <Text style={s.error}>Tutar geçersiz (binlik ayıracı kullanmayın, en fazla 2 ondalık).</Text>}
        {method === 'cheque' && (
          <View style={{ gap: 8, marginTop: 8 }}>
            <TextInput style={s.input} placeholder="Çek vadesi (YYYY-AA-GG)" value={due} onChangeText={setDue} />
            {due !== '' && !dueOk && <Text style={s.error}>Vade YYYY-AA-GG biçiminde ve bugün veya sonrası olmalı.</Text>}
            <TextInput style={s.input} placeholder="Banka" value={bank} onChangeText={setBank} />
            <TextInput style={s.input} placeholder="Çek no" value={no} onChangeText={setNo} />
          </View>
        )}
        <TextInput style={[s.input, { marginTop: 8 }]} placeholder="Not (isteğe bağlı)" value={note} onChangeText={setNote} />
        {kurus !== null && <KV k="Tahsil edilecek" v={`${tl(kurus)} ₺`} bold />}
        <Text style={[s.muted, { marginTop: 4 }]}>Tarih sunucuda kayıt günüdür. İnternet yoksa cihazda saklanır, bağlantı gelince gönderilir.</Text>
        <Btn label="Tahsilatı kaydet" onPress={save} disabled={!valid} />
      </View>
    </ScrollView>
  );
}

function Payments({ items }: { items: QueuedPayment[] }) {
  const sorted = [...items].reverse();
  if (!sorted.length) return <Center><Text style={s.muted}>Henüz tahsilat yok.</Text></Center>;
  return (
    <FlatList data={sorted} keyExtractor={(p) => p.client_uuid} contentContainerStyle={{ padding: 12, gap: 8 }} renderItem={({ item: p }) => (
      <View style={s.card}>
        <View style={{ flexDirection: 'row', justifyContent: 'space-between' }}>
          <Text style={[s.rowT, { flex: 1 }]}>{p.account_name}</Text>
          <Text style={s.amount}>{tl(p.server?.amount ?? p.amount_kurus)} ₺</Text>
        </View>
        <Text style={s.muted}>{new Date(p.created_offline_at).toLocaleString('tr-TR')} · {METHODS.find((m) => m.key === p.method)?.label}{p.cheque_number ? ` · çek ${p.cheque_number}` : ''}</Text>
        {p.state === 'pending' && <Badge text={`Gönderilmeyi bekliyor${p.attempts ? ` · ${p.attempts} deneme` : ''}`} color="#b45309" />}
        {p.state === 'sent' && <Text style={{ marginTop: 4 }}>Makbuz no: <Text style={{ fontWeight: '700' }}>{p.server?.number}</Text></Text>}
        {p.state === 'rejected' && <Text style={s.error}>Reddedildi: {p.last_error}</Text>}
        {p.state === 'pending' && p.last_error && <Text style={s.muted}>{p.last_error}</Text>}
      </View>
    )} />
  );
}

function Orders({ queue }: { queue: QueuedOrder[] }) {
  const sorted = [...queue].reverse();
  if (!sorted.length) return <Center><Text style={s.muted}>Henüz sipariş yok.</Text></Center>;
  return (
    <FlatList data={sorted} keyExtractor={(o) => o.client_uuid} contentContainerStyle={{ padding: 12, gap: 8 }} renderItem={({ item: o }) => (
      <View style={s.card}>
        <View style={{ flexDirection: 'row', justifyContent: 'space-between' }}>
          <Text style={[s.rowT, { flex: 1 }]}>{o.account_name}</Text>
          <Text style={s.amount}>{tl(o.server?.total ?? o.preview_total)} ₺</Text>
        </View>
        <Text style={s.muted}>{new Date(o.created_offline_at).toLocaleString('tr-TR')} · {o.lines.length} kalem</Text>
        {o.state === 'pending' && <Badge text={`Gönderilmeyi bekliyor${o.attempts ? ` · ${o.attempts} deneme` : ''}`} color="#b45309" />}
        {o.state === 'sent' && <Text style={{ marginTop: 4 }}><Text style={{ fontWeight: '700' }}>{o.server?.number}</Text> · {o.server?.status_label}</Text>}
        {o.server?.approval_reason && o.server.status === 'pending_approval' && <Text style={[s.muted, { color: '#b45309' }]}>{o.server.approval_reason}</Text>}
        {o.state === 'rejected' && <Text style={s.error}>Reddedildi: {o.last_error}</Text>}
        {o.state === 'pending' && o.last_error && <Text style={s.muted}>{o.last_error}</Text>}
      </View>
    )} />
  );
}

// ------------------------------------------------------------------------------------------------

const C = { brand: '#c2410c', dark: '#1c1917', line: '#e7e5e4', muted: '#78716c' };
const Center = ({ children }: { children: React.ReactNode }) => <View style={{ flex: 1, alignItems: 'center', justifyContent: 'center', padding: 24 }}>{children}</View>;
const Badge = ({ text, color }: { text: string; color: string }) => <Text style={[s.badge, { backgroundColor: color }]}>{text}</Text>;
const Chip = ({ label, active, onPress }: { label: string; active: boolean; onPress: () => void }) => (
  <Pressable onPress={onPress} style={[s.chip, active && { backgroundColor: C.brand, borderColor: C.brand }]}><Text style={{ color: active ? '#fff' : C.dark, fontWeight: '600' }}>{label}</Text></Pressable>
);
const Tab = ({ label, active, onPress }: { label: string; active: boolean; onPress: () => void }) => (
  <Pressable onPress={onPress} style={[s.tab, active && { borderBottomColor: C.brand }]}><Text style={{ fontWeight: active ? '700' : '500', color: active ? C.brand : C.dark }}>{label}</Text></Pressable>
);
const Btn = ({ label, onPress, disabled }: { label: string; onPress: () => void; disabled?: boolean }) => (
  <Pressable onPress={onPress} disabled={disabled} style={[s.btn, disabled && { opacity: 0.5 }]}><Text style={s.btnT}>{label}</Text></Pressable>
);
const KV = ({ k, v, danger, bold }: { k: string; v: string; danger?: boolean; bold?: boolean }) => (
  <View style={{ flexDirection: 'row', justifyContent: 'space-between', paddingVertical: 3 }}>
    <Text style={{ color: C.muted }}>{k}</Text><Text style={{ fontWeight: bold ? '700' : '500', color: danger ? '#b91c1c' : C.dark, fontVariant: ['tabular-nums'] }}>{v}</Text>
  </View>
);

const s = StyleSheet.create({
  root: { flex: 1, backgroundColor: '#f5f5f4', paddingTop: Platform.OS === 'android' ? RNStatusBar.currentHeight : 44 },
  header: { backgroundColor: C.dark, paddingHorizontal: 14, paddingVertical: 10, flexDirection: 'row', alignItems: 'center' },
  hTitle: { color: '#fff', fontWeight: '700', fontSize: 16 },
  hSub: { color: '#a8a29e', fontSize: 12 },
  hBtn: { backgroundColor: C.brand, borderRadius: 8, paddingHorizontal: 10, paddingVertical: 7, minWidth: 90, alignItems: 'center' },
  hBtnT: { color: '#fff', fontWeight: '600' },
  offline: { backgroundColor: '#fef3c7', color: '#92400e', padding: 8, fontSize: 12, textAlign: 'center' },
  tabs: { flexDirection: 'row', backgroundColor: '#fff', borderBottomWidth: 1, borderBottomColor: C.line },
  tab: { flex: 1, alignItems: 'center', paddingVertical: 12, borderBottomWidth: 3, borderBottomColor: 'transparent' },
  card: { backgroundColor: '#fff', borderRadius: 12, padding: 14, borderWidth: 1, borderColor: C.line },
  title: { fontSize: 18, fontWeight: '700', color: C.dark },
  muted: { color: C.muted, fontSize: 12 },
  label: { color: C.muted, fontSize: 12, marginTop: 8, marginBottom: 4 },
  input: { backgroundColor: '#fff', borderWidth: 1, borderColor: '#d6d3d1', borderRadius: 8, paddingHorizontal: 12, paddingVertical: 10, fontSize: 15 },
  btn: { backgroundColor: C.brand, borderRadius: 8, paddingVertical: 13, alignItems: 'center', marginTop: 14 },
  btnT: { color: '#fff', fontWeight: '700', fontSize: 15 },
  error: { backgroundColor: '#fee2e2', color: '#991b1b', padding: 10, borderRadius: 8, marginBottom: 8 },
  row: { flexDirection: 'row', alignItems: 'center', backgroundColor: '#fff', paddingHorizontal: 14, paddingVertical: 12, borderBottomWidth: 1, borderBottomColor: C.line },
  rowT: { fontWeight: '600', color: C.dark },
  amount: { fontWeight: '700', color: C.dark, fontVariant: ['tabular-nums'] },
  badge: { color: '#fff', fontSize: 10, fontWeight: '700', paddingHorizontal: 6, paddingVertical: 2, borderRadius: 4, overflow: 'hidden', alignSelf: 'flex-start', marginTop: 4 },
  chip: { borderWidth: 1, borderColor: '#d6d3d1', borderRadius: 16, paddingHorizontal: 12, paddingVertical: 5 },
  link: { color: C.brand, fontWeight: '600', fontSize: 15 },
  hBtnTDisabled: { opacity: 0.5 },
});
