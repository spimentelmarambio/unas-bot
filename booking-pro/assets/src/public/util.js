const LOCALE = 'es-CL';

export function money(n, currency) {
  const c = currency || 'CLP';
  try {
    return new Intl.NumberFormat(LOCALE, { style: 'currency', currency: c, maximumFractionDigits: c === 'CLP' ? 0 : 2, minimumFractionDigits: c === 'CLP' ? 0 : 2 }).format(Number(n || 0));
  } catch (e) { return String(Math.round(n || 0)); }
}

export function dayLabel(dateStr, opts) {
  return new Intl.DateTimeFormat(LOCALE, { timeZone: 'UTC', ...(opts || { weekday: 'long', day: 'numeric', month: 'long' }) }).format(new Date(dateStr + 'T12:00:00Z'));
}

export function tsDate(ts, tz, opts) {
  return new Intl.DateTimeFormat(LOCALE, { timeZone: tz, ...(opts || { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' }) }).format(new Date(ts * 1000));
}

export function tsTime(ts, tz) {
  return new Intl.DateTimeFormat('en-GB', { timeZone: tz, hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).format(new Date(ts * 1000));
}

export function todayIn(tz) {
  return new Intl.DateTimeFormat('en-CA', { timeZone: tz, year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date());
}

export const ymd = (y, m, d) => `${y}-${String(m).padStart(2, '0')}-${String(d).padStart(2, '0')}`;

export function addDays(dateStr, n) {
  const d = new Date(dateStr + 'T12:00:00Z');
  d.setUTCDate(d.getUTCDate() + n);
  return d.toISOString().slice(0, 10);
}

export function monthRange(year, month) {
  const last = new Date(Date.UTC(year, month, 0)).getUTCDate();
  return [ymd(year, month, 1), ymd(year, month, last)];
}

export function rutValid(rut) {
  const c = String(rut || '').replace(/[^0-9kK]/g, '').toUpperCase();
  if (c.length < 2) return false;
  const body = c.slice(0, -1);
  const dv = c.slice(-1);
  let sum = 0;
  let f = 2;
  for (let i = body.length - 1; i >= 0; i--) { sum += Number(body[i]) * f; f = f === 7 ? 2 : f + 1; }
  const r = 11 - (sum % 11);
  return (r === 11 ? '0' : r === 10 ? 'K' : String(r)) === dv;
}

export function rutFormat(rut) {
  const c = String(rut || '').replace(/[^0-9kK]/g, '').toUpperCase();
  if (c.length < 2) return c;
  return c.slice(0, -1).replace(/\B(?=(\d{3})+(?!\d))/g, '.') + '-' + c.slice(-1);
}

/* ---- API -------------------------------------------------------------------------------- */
export function createApi(base) {
  async function call(method, path, body, query) {
    // Con permalinks simples la base ya trae "?rest_route=…": los parámetros deben unirse con "&".
    const params = query ? new URLSearchParams(Object.entries(query).filter(([, v]) => v !== '' && v !== undefined && v !== null && v !== 0)).toString() : '';
    const qs = params ? (base.indexOf('?') === -1 ? '?' : '&') + params : '';
    let res;
    try {
      res = await fetch(base + path + qs, {
        method,
        headers: body ? { 'Content-Type': 'application/json' } : undefined,
        body: body ? JSON.stringify(body) : undefined,
        credentials: 'omit',
        cache: 'no-store',
      });
    } catch (e) {
      const err = new Error('No pudimos conectarnos. Revisa tu conexión e inténtalo de nuevo.');
      err.status = 0;
      throw err;
    }
    let data = null;
    try { data = await res.json(); } catch (e) { /* sin cuerpo */ }
    if (!res.ok) {
      const err = new Error((data && data.message) || 'Ocurrió un error inesperado.');
      err.status = res.status;
      err.code = data && data.code;
      err.data = data && data.data;
      throw err;
    }
    return data;
  }
  return {
    get: (p, q) => call('GET', p, null, q),
    post: (p, b) => call('POST', p, b || {}),
  };
}

/* ---- Analítica: dataLayer (GTM) y gtag (GA4) ---------------------------------------------- */
export function track(cfg, name, params) {
  try {
    window.dataLayer = window.dataLayer || [];
    window.dataLayer.push({ event: name, ...(params || {}) });
    // Si hay GTM, él administra el envío; con gtag directo se emite el evento a GA4.
    if (!cfg.analytics.gtm && cfg.analytics.ga4 && typeof window.gtag === 'function') window.gtag('event', name, params || {});
    document.dispatchEvent(new CustomEvent('bkp:' + name, { detail: params || {} }));
  } catch (e) { /* la analítica nunca debe romper la reserva */ }
}

/* ---- Atribución (UTM, gclid, referente) ----------------------------------------------------- */
export function attribution() {
  const KEY = 'bkp_attr';
  try {
    const saved = sessionStorage.getItem(KEY);
    if (saved) return JSON.parse(saved);
  } catch (e) { /* sin almacenamiento */ }
  const q = new URLSearchParams(window.location.search);
  const a = {};
  ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'gclid', 'fbclid'].forEach((k) => { if (q.get(k)) a[k] = q.get(k).slice(0, 150); });
  try {
    if (document.referrer) {
      const r = new URL(document.referrer);
      if (r.host !== window.location.host) a.referrer = r.origin + r.pathname;
    }
  } catch (e) { /* referente inválido */ }
  a.landing = window.location.pathname;
  try { sessionStorage.setItem(KEY, JSON.stringify(a)); } catch (e) { /* sin almacenamiento */ }
  return a;
}

/** client_id real de GA4 desde la cookie _ga (solo existe si el visitante aceptó analítica). */
export function gaClientId() {
  const m = document.cookie.match(/(?:^|;\s*)_ga=GA\d\.\d\.(\d+\.\d+)/);
  return m ? m[1] : '';
}

export function postForm(url, fields, method = 'POST') {
  const f = document.createElement('form');
  f.method = method;
  f.action = url;
  Object.entries(fields || {}).forEach(([k, v]) => {
    const i = document.createElement('input');
    i.type = 'hidden';
    i.name = k;
    i.value = v;
    f.appendChild(i);
  });
  document.body.appendChild(f);
  f.submit();
}
