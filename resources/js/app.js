import { initOrderForm } from './order-form';

document.addEventListener('DOMContentLoaded', () => {
    initOrderForm();
    // Asistan: cevap beklenirken butonu kilitle (çift soru gönderilmesin)
    const af = document.getElementById('assistant-form');
    if (af) af.addEventListener('submit', () => { const b = af.querySelector('button'); b.disabled = true; b.textContent = 'Düşünüyor…'; });
    // Geri alınamaz işlemler için onay (CSP uyumlu: inline onclick yok)
    document.querySelectorAll('form[data-confirm]').forEach((f) =>
        f.addEventListener('submit', (e) => { if (!window.confirm(f.dataset.confirm)) e.preventDefault(); }));
});
