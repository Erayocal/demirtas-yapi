// Sipariş formu: dinamik satırlar + canlı tutar ön izlemesi.
// Kesin hesap sunucuda (App\Domain\Sales\InvoiceCalculator) yapılır; burası sadece kullanıcıya fikir verir.
export function initOrderForm() {
    const form = document.getElementById('order-form');
    if (!form) return;
    const data = JSON.parse(document.getElementById('order-data').textContent);
    const byLabel = new Map(data.products.map((p) => [`${p.code} · ${p.name}`, p]));
    const tbody = document.getElementById('lines');
    let idx = 0;
    const tl = (k) => (k / 100).toLocaleString('tr-TR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const num = (s) => parseFloat(String(s || '0').replace(/\./g, '').replace(',', '.')) || 0;

    // Liste fiyatı temel birim başınadır; seçilen birime çevir (1 TON = 1000 KG fiyatı)
    const unitPrice = (p, unit) => {
        if (unit === p.unit) return p.price;
        const [n, d] = p.factors[unit];
        return Math.round((p.price * n) / d);
    };

    function addLine() {
        const i = idx++;
        const tr = document.createElement('tr');
        tr.innerHTML = `
            <td><input class="input" list="product-list" placeholder="Kod veya ad yazın" data-product required>
                <input type="hidden" name="lines[${i}][product_id]"></td>
            <td><select class="input" style="min-width:7rem" name="lines[${i}][unit]"></select></td>
            <td><input class="input text-right w-24" name="lines[${i}][qty]" inputmode="decimal" required></td>
            <td><input class="input text-right w-28" name="lines[${i}][unit_price]" inputmode="decimal" ${data.canSetPrice ? '' : 'readonly'}></td>
            <td><input class="input text-right w-16" name="lines[${i}][discount_pct]" inputmode="decimal" value="0"></td>
            <td class="num" data-vat></td><td class="num" data-net></td>
            <td><button type="button" class="text-red-600 text-lg" data-remove title="Satırı sil">×</button></td>`;
        tbody.appendChild(tr);
        const productInput = tr.querySelector('[data-product]');
        const unitSel = tr.querySelector('select');
        const priceInput = tr.querySelector(`[name="lines[${i}][unit_price]"]`);
        productInput.addEventListener('change', () => {
            const p = byLabel.get(productInput.value);
            tr.querySelector('input[type=hidden]').value = p ? p.id : '';
            productInput.setCustomValidity(p ? '' : 'Listeden bir ürün seçin');
            unitSel.innerHTML = p ? p.units.map((u) => `<option>${u}</option>`).join('') : '';
            tr._product = p;
            if (p) priceInput.value = (unitPrice(p, p.unit) / 100).toFixed(2).replace('.', ',');
            recalc();
        });
        unitSel.addEventListener('change', () => {
            if (tr._product) priceInput.value = (unitPrice(tr._product, unitSel.value) / 100).toFixed(2).replace('.', ',');
            recalc();
        });
        tr.querySelectorAll('input').forEach((el) => el.addEventListener('input', recalc));
        tr.querySelector('[data-remove]').addEventListener('click', () => { tr.remove(); recalc(); });
        productInput.focus();
    }

    function recalc() {
        const rows = [...tbody.querySelectorAll('tr')].filter((tr) => tr._product).map((tr) => {
            const q = num(tr.querySelector('[name$="[qty]"]').value);
            const price = Math.round(num(tr.querySelector('[name$="[unit_price]"]').value) * 100);
            const disc = num(tr.querySelector('[name$="[discount_pct]"]').value);
            const gross = Math.round(q * price);
            const net = gross - Math.round((gross * disc) / 100);
            tr.querySelector('[data-net]').textContent = tl(net);
            tr.querySelector('[data-vat]').textContent = '%' + tr._product.vat;
            return { net, vat: tr._product.vat };
        });
        const sumNet = rows.reduce((s, r) => s + r.net, 0);
        const type = form.querySelector('[name=general_discount_type]').value;
        const gv = num(form.querySelector('[name=general_discount_value]').value);
        const general = Math.min(sumNet, type === 'pct' ? Math.round((sumNet * gv) / 100) : Math.round(gv * 100));
        const byRate = {};
        rows.forEach((r) => {
            const base = r.net - (sumNet ? Math.round((general * r.net) / sumNet) : 0);
            byRate[r.vat] ??= { base: 0, vat: 0 };
            byRate[r.vat].base += base;
            byRate[r.vat].vat += Math.round((base * r.vat) / 100);
        });
        const base = Object.values(byRate).reduce((s, v) => s + v.base, 0);
        const vat = Object.values(byRate).reduce((s, v) => s + v.vat, 0);
        document.getElementById('summary').innerHTML = `
            <div class="flex justify-between"><span>Satır net toplamı</span><span class="tabular-nums">${tl(sumNet)}</span></div>
            ${general ? `<div class="flex justify-between"><span>Genel iskonto</span><span class="tabular-nums">−${tl(general)}</span></div>` : ''}
            ${Object.entries(byRate).map(([r, v]) => `<div class="flex justify-between text-stone-600"><span>KDV %${r} (matrah ${tl(v.base)})</span><span class="tabular-nums">${tl(v.vat)}</span></div>`).join('')}
            <div class="flex justify-between font-semibold text-base border-t pt-2"><span>Genel toplam</span><span class="tabular-nums">${tl(base + vat)} ₺</span></div>`;
    }

    form.querySelector('[data-add-line]').addEventListener('click', addLine);
    form.querySelectorAll('[data-recalc]').forEach((el) => el.addEventListener('input', recalc));
    form.addEventListener('submit', () => form.querySelector('button:not([type=button])').disabled = true);
    addLine();
    recalc();
}
