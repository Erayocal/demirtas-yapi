import { describe, expect, it } from 'vitest';
import { allocate, effectiveDiscountBp, parsePct, parseTl, wholeUnitError, parseQty, qtyText, searchKey, tl, toBaseQty, totals, unitPrice, type Product } from '../money';

const cimento: Product = { id: 1, code: 'CMN', name: 'Çimento 50 kg', category: 'Çimento', unit: 'TORBA', price: 300_00, vat: 20, stock: 0, units: [{ unit: 'KG', num: 1, den: 50 }] };
const demir: Product = { id: 2, code: 'DMR', name: 'Demir', category: 'İnşaat Demiri', unit: 'KG', price: 30_00, vat: 20, stock: 0, units: [{ unit: 'TON', num: 1000, den: 1 }] };
const k10: Product = { id: 3, code: 'K10', name: 'Kapı', category: 'Hırdavat', unit: 'ADET', price: 1000_00, vat: 10, stock: 0, units: [] };

describe('money (sunucudaki InvoiceCalculator ile aynı sonuçlar)', () => {
  it('miktar ve yüzde ayrıştırma', () => {
    expect(parseQty('12,5')).toBe(12500);
    expect(parseQty('2.25')).toBe(2250);
    expect(parseQty('1,2345')).toBeNull();
    expect(parseQty('-1')).toBeNull();
    expect(parsePct('12,5')).toBe(1250);
    expect(parsePct('101')).toBeNull();
    expect(parsePct('100')).toBeNull();          // %100 = bedelsiz satış, geçersiz
    expect(parsePct('99,99')).toBe(9999);
  });

  it('birim fiyat ve temel miktar dönüşümü', () => {
    expect(unitPrice(demir, 'TON')).toBe(30_000_00);
    expect(unitPrice(cimento, 'KG')).toBe(6_00);
    expect(toBaseQty(demir, 'TON', 2500)).toBe(2_500_000);
    expect(toBaseQty(cimento, 'KG', 150_000)).toBe(3_000);
  });

  it('satır + genel iskonto, karışık KDV (sunucu testindeki örnekle aynı)', () => {
    // 2×1000 (%20) + 1×1000 (%10), %10 genel iskonto -> 180.000+36.000, 90.000+9.000
    const t = totals([
      { product: { ...k10, vat: 20 }, unit: 'ADET', qty: 2000, discountBp: 0 },
      { product: k10, unit: 'ADET', qty: 1000, discountBp: 0 },
    ], { type: 'pct', value: 1000 });
    expect(t.byRate[20]).toEqual({ base: 180_000, vat: 36_000 });
    expect(t.byRate[10]).toEqual({ base: 90_000, vat: 9_000 });
    expect(t.total).toBe(315_000);
  });

  it('100 torba %5 satır + %10 genel = 30.780 TL', () => {
    expect(totals([{ product: cimento, unit: 'TORBA', qty: 100_000, discountBp: 500 }], { type: 'pct', value: 1000 }).total).toBe(30_780_00);
  });

  it('kuruş dağıtımı kayıpsız', () => {
    expect(allocate(10000, [1, 1, 1])).toEqual([3334, 3333, 3333]);
  });

  it('biçimlendirme ve Türkçe arama', () => {
    expect(tl(123456789)).toBe('1.234.567,89');
    expect(tl(-5)).toBe('-0,05');
    expect(qtyText(12500)).toBe('12,5');
    expect(searchKey('ÇİMENTO')).toBe(searchKey('çimento'));
    expect(searchKey('Çimento')).toBe('cimento');
  });
  it('bölünemeyen birim: 1,5 torba ve yarım torbaya denk gelen 25 kg girilemez', () => {
    expect(wholeUnitError(cimento, 'TORBA', 1_500)).toContain('bölünemez');
    expect(wholeUnitError(cimento, 'KG', 25_000)).toContain('tam TORBA');
    expect(wholeUnitError(cimento, 'KG', 1_000_000)).toBeNull();      // 1.000 kg = 20 torba
    expect(wholeUnitError(demir, 'KG', 12_500)).toBeNull();
  });

  it('liste fiyatına göre toplam indirim: %5 satır + %6 genel = %10,70', () => {
    const lines = [{ product: cimento, unit: 'TORBA', qty: 10_000, discountBp: 500 }];
    expect(effectiveDiscountBp(lines, totals(lines, { type: 'pct', value: 600 }))).toBe(1070);
  });
  it('tahsilat tutarı: binlik ayıracı ve 0 kabul edilmez', () => {
    expect(parseTl('1250,50')).toBe(125050);
    expect(parseTl('1250.5')).toBe(125050);
    expect(parseTl('1.250,50')).toBeNull();
    expect(parseTl('0')).toBeNull();
    expect(parseTl('-5')).toBeNull();
    expect(parseTl('12,345')).toBeNull();
  });
});
