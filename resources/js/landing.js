// Kalfa tanıtım sitesi: çerez onayı (KVKK), GA4 + Meta Pixel, UTM/gclid yakalama, dönüşüm olayları.
// Inline script yok (CSP). Kimlikler <meta> etiketlerinden okunur.
const meta = (n) => document.querySelector(`meta[name="${n}"]`)?.content || '';
const GA4 = meta('kalfa-ga4');
const PIXEL = meta('kalfa-pixel');
const KEY = 'kalfa_consent';

function loadScript(src) {
    const s = document.createElement('script');
    s.async = true;
    s.src = src;
    document.head.appendChild(s);
}

function startTracking() {
    if (window.__kalfaTracking) return;
    window.__kalfaTracking = true;
    if (GA4) {
        window.dataLayer = window.dataLayer || [];
        window.gtag = function () { window.dataLayer.push(arguments); };
        window.gtag('js', new Date());
        window.gtag('config', GA4);
        loadScript(`https://www.googletagmanager.com/gtag/js?id=${encodeURIComponent(GA4)}`);
    }
    if (PIXEL) {
        // Meta'nın resmi fbq başlatma kodunun eşdeğeri (inline olmadan)
        const n = (window.fbq = function () { n.callMethod ? n.callMethod.apply(n, arguments) : n.queue.push(arguments); });
        if (!window._fbq) window._fbq = n;
        n.push = n; n.loaded = true; n.version = '2.0'; n.queue = [];
        loadScript('https://connect.facebook.net/en_US/fbevents.js');
        window.fbq('init', PIXEL);
        window.fbq('track', 'PageView');
    }
}

/** Olay hem GA4'e hem Pixel'e gider (onay yoksa hiçbir yere gitmez). */
export function track(event, params = {}, pixelEvent = null) {
    if (!window.__kalfaTracking) return;
    window.gtag?.('event', event, params);
    if (pixelEvent) window.fbq?.('track', pixelEvent, params);
}

function consentBanner() {
    const bar = document.getElementById('consent');
    if (!bar) return;
    const state = localStorage.getItem(KEY);
    if (state === 'granted') return startTracking();
    if (state === 'denied') return;
    bar.hidden = false;
    bar.querySelector('[data-accept]').addEventListener('click', () => { localStorage.setItem(KEY, 'granted'); bar.hidden = true; startTracking(); afterConsent(); });
    bar.querySelector('[data-reject]').addEventListener('click', () => { localStorage.setItem(KEY, 'denied'); bar.hidden = true; });
}

// Reklam tıklama kimliklerini ve UTM'leri oturum boyunca sakla; forma gizli alan olarak ekle.
// Böylece her demo talebinin hangi kampanyadan geldiği sunucuda da kayıtlı olur (çerez onayı olmasa bile).
function captureAttribution() {
    const p = new URLSearchParams(location.search);
    for (const k of ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'gclid', 'fbclid']) {
        if (p.get(k)) sessionStorage.setItem(k, p.get(k).slice(0, 150));
    }
    document.querySelectorAll('form[data-demo-form] input[data-attr]').forEach((i) => { i.value = sessionStorage.getItem(i.name) || ''; });
}

function afterConsent() {
    // Teşekkür sayfası: dönüşüm yalnızca gerçek form gönderiminden sonra (sunucu flash'i) tetiklenir, sayfa yenilenince tekrar sayılmaz
    if (meta('kalfa-lead') === '1') {
        track('generate_lead', { currency: 'TRY', value: 2990, lead_source: sessionStorage.getItem('utm_source') || 'direct' }, 'Lead');
    }
}

document.addEventListener('DOMContentLoaded', () => {
    captureAttribution();
    consentBanner();
    afterConsent();
    document.querySelectorAll('[data-cta]').forEach((a) => a.addEventListener('click', () => track('cta_click', { location: a.dataset.cta })));
    const form = document.querySelector('form[data-demo-form]');
    if (form) {
        let started = false;
        form.addEventListener('focusin', () => { if (!started) { started = true; track('form_start', { form: 'demo' }); } });
        form.addEventListener('submit', () => { form.querySelector('button[type=submit]').disabled = true; });
    }
    document.querySelectorAll('[data-price-toggle]').forEach((b) => b.addEventListener('click', () => {
        const yearly = b.dataset.priceToggle === 'yearly';
        document.querySelectorAll('[data-price-toggle]').forEach((x) => x.classList.toggle('is-active', x === b));
        document.querySelectorAll('[data-monthly]').forEach((el) => { el.textContent = yearly ? el.dataset.yearly : el.dataset.monthly; });
        document.querySelectorAll('[data-period-note]').forEach((el) => { el.hidden = !yearly; });
        track('pricing_toggle', { period: yearly ? 'yearly' : 'monthly' });
    }));
});
