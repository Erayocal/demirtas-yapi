// Tutarlar kuruş, miktarlar milli-birim (×1000) tam sayı. Sunucudaki App\Domain\Sales\InvoiceCalculator ile aynı kurallar.
// Uygulamadaki tutarlar ÖN İZLEMEDİR; kesin hesap sunucuda yapılır.

export type Unit = { unit: string; num: number; den: number };
export type Product = { id: number; code: string; name: string; category: string; unit: string; price: number; vat: number; stock: number; units: Unit[] };

/** a / b yarım-yukarı (ticari yuvarlama), negatifler simetrik */
export function divRound(a: number, b: number): number {
  const sign = a < 0 ? -1 : 1;
  return sign * Math.floor((2 * Math.abs(a) + b) / (2 * b));
}

/** "12,5" | "12.5" -> 12500 (milli). Geçersizse null */
export function parseQty(s: string): number | null {
  const t = s.trim().replace(',', '.');
  if (!/^\d+(\.\d{1,3})?$/.test(t)) return null;
  const [i, f = ''] = t.split('.');
  return Number(i) * 1000 + Number((f + '000').slice(0, 3));
}

/** "12,5" -> 1250 baz puan (yüzde × 100). %100 ve üzeri geçersiz: bedelsiz satış yapılamaz (sunucu da reddeder) */
export function parsePct(s: string): number | null {
  const t = (s || '0').trim().replace(',', '.');
  if (!/^\d+(\.\d{1,2})?$/.test(t)) return null;
  const bp = Math.round(Number(t) * 100);
  return bp < 10000 ? bp : null;
}

/** Bölünemeyen birimler (sunucudaki Product::WHOLE_UNITS ile aynı) */
export const WHOLE_UNITS = ['ADET', 'TORBA', 'KOVA', 'KUTU', 'PAKET', 'RULO', 'MAKARA', 'BOY', 'PALET'];

/** 1,5 torba veya yarım torbaya denk gelen 25 kg girilemez. null = geçerli, metin = hata */
export function wholeUnitError(p: Product, unit: string, qtyMilli: number): string | null {
  if (WHOLE_UNITS.includes(unit) && qtyMilli % 1000 !== 0) return `${unit} bölünemez, tam sayı girin`;
  if (WHOLE_UNITS.includes(p.unit) && toBaseQty(p, unit, qtyMilli) % 1000 !== 0) return `Miktar tam ${p.unit} etmiyor`;
  return null;
}

/** Liste fiyatına göre toplam indirim (baz puan): satışçı sınırı (%10) aşılırsa sipariş patron onayına düşer */
export function effectiveDiscountBp(lines: Line[], t: Totals): number {
  const list = lines.reduce((a, l) => a + divRound(l.qty * unitPrice(l.product, l.unit), 1000), 0);
  return list > 0 ? divRound((list - t.base) * 10000, list) : 0;
}

/** 1 [unit] kaç temel birim: [pay, payda] */
export function factor(p: Product, unit: string): [number, number] {
  if (unit === p.unit) return [1, 1];
  const u = p.units.find((x) => x.unit === unit);
  if (!u) throw new Error(`Tanımsız birim: ${unit}`);
  return [u.num, u.den];
}

/** Liste fiyatı temel birim başınadır; seçilen birime çevir (1 TON = 1000 × kg fiyatı) */
export function unitPrice(p: Product, unit: string): number {
  const [n, d] = factor(p, unit);
  return divRound(p.price * n, d);
}

export function toBaseQty(p: Product, unit: string, qtyMilli: number): number {
  const [n, d] = factor(p, unit);
  return divRound(qtyMilli * n, d);
}

export type Line = { product: Product; unit: string; qty: number; discountBp: number };
export type Totals = { net: number; general: number; base: number; vat: number; total: number; byRate: Record<number, { base: number; vat: number }> };

/** En büyük kalan yöntemiyle oransal dağıtım: toplam her zaman birebir */
export function allocate(total: number, weights: number[]): number[] {
  const sum = weights.reduce((a, b) => a + b, 0);
  if (!total || !sum) return weights.map(() => 0);
  const shares = weights.map((w) => Math.floor((total * w) / sum));
  const rema = weights.map((w, i) => ({ i, r: (total * w) % sum }));
  let left = total - shares.reduce((a, b) => a + b, 0);
  rema.sort((a, b) => b.r - a.r || a.i - b.i);
  for (const { i } of rema) { if (left-- <= 0) break; shares[i]++; }
  return shares;
}

export function totals(lines: Line[], general?: { type: 'pct' | 'amount'; value: number }): Totals {
  const nets = lines.map((l) => {
    const gross = divRound(l.qty * unitPrice(l.product, l.unit), 1000);
    return gross - divRound(gross * l.discountBp, 10000);
  });
  const net = nets.reduce((a, b) => a + b, 0);
  let g = 0;
  if (general && general.value > 0) g = Math.min(net, general.type === 'pct' ? divRound(net * general.value, 10000) : general.value);
  const shares = allocate(g, nets);
  const byRate: Totals['byRate'] = {};
  lines.forEach((l, i) => {
    const base = nets[i] - shares[i];
    const r = l.product.vat;
    byRate[r] ??= { base: 0, vat: 0 };
    byRate[r].base += base;
    byRate[r].vat += divRound(base * r, 100);
  });
  const base = Object.values(byRate).reduce((a, v) => a + v.base, 0);
  const vat = Object.values(byRate).reduce((a, v) => a + v.vat, 0);
  return { net, general: g, base, vat, total: base + vat, byRate };
}

export function tl(kurus: number): string {
  const neg = kurus < 0;
  const k = Math.abs(kurus);
  const lira = Math.floor(k / 100).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.');
  return `${neg ? '-' : ''}${lira},${String(k % 100).padStart(2, '0')}`;
}

export function qtyText(milli: number): string {
  const s = (milli / 1000).toFixed(3).replace(/\.?0+$/, '');
  return s.replace('.', ',');
}

/** Türkçe aksan/harf duyarsız arama anahtarı */
export function searchKey(s: string): string {
  return s.replace(/İ/g, 'i').replace(/I/g, 'ı').toLocaleLowerCase('tr-TR')
    .replace(/[çğıöşü]/g, (c) => ({ ç: 'c', ğ: 'g', ı: 'i', ö: 'o', ş: 's', ü: 'u' } as Record<string, string>)[c]);
}

/** "1250,50" | "1250.5" -> 125050 kuruş. Binlik ayıracı kabul edilmez (yanlış okunmasın). Geçersizse null */
export function parseTl(s: string): number | null {
  const t = (s || '').trim().replace(',', '.');
  if (!/^\d{1,10}(\.\d{1,2})?$/.test(t)) return null;
  const [i, f = ''] = t.split('.');
  const k = Number(i) * 100 + Number((f + '00').slice(0, 2));
  return k > 0 ? k : null;
}
