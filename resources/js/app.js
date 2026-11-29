import { initOrderForm } from './order-form';

document.addEventListener('DOMContentLoaded', () => {
    initOrderForm();
    // Geri alınamaz işlemler için onay (CSP uyumlu: inline onclick yok)
    document.querySelectorAll('form[data-confirm]').forEach((f) =>
        f.addEventListener('submit', (e) => { if (!window.confirm(f.dataset.confirm)) e.preventDefault(); }));
});
