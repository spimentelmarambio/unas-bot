import { BKP } from './wp';

const LOCALE = 'es-CL';

export function money(n, currency) {
  const c = currency || BKP.currency || 'CLP';
  const v = Number(n || 0);
  try {
    return new Intl.NumberFormat(LOCALE, {
      style: 'currency',
      currency: c,
      maximumFractionDigits: c === 'CLP' ? 0 : 2,
      minimumFractionDigits: c === 'CLP' ? 0 : 2,
    }).format(v);
  } catch (e) {
    return String(Math.round(v));
  }
}

/** Número compacto: 1,2 M · 35 mil */
export function compact(n) {
  return new Intl.NumberFormat(LOCALE, { notation: 'compact', maximumFractionDigits: 1 }).format(Number(n || 0));
}

export function moneyCompact(n, currency) {
  const c = currency || BKP.currency || 'CLP';
  const v = Number(n || 0);
  if (Math.abs(v) < 100000) return money(v, c);
  return (c === 'CLP' ? '$' : '') + compact(v);
}

export function num(n) {
  return new Intl.NumberFormat(LOCALE).format(Number(n || 0));
}

/** Fecha 'YYYY-MM-DD' de hoy en la zona horaria del sitio. */
export function todayStr(offsetDays = 0) {
  const d = new Date(Date.now() + offsetDays * 86400000);
  return new Intl.DateTimeFormat('en-CA', { timeZone: BKP.timezone, year: 'numeric', month: '2-digit', day: '2-digit' }).format(d);
}

export function addDays(dateStr, n) {
  const d = new Date(dateStr + 'T12:00:00Z');
  d.setUTCDate(d.getUTCDate() + n);
  return d.toISOString().slice(0, 10);
}

/** Lunes de la semana de una fecha 'YYYY-MM-DD'. */
export function weekStart(dateStr) {
  const d = new Date(dateStr + 'T12:00:00Z');
  const dow = (d.getUTCDay() + 6) % 7;
  return addDays(dateStr, -dow);
}

export function monthStart(dateStr) {
  return dateStr.slice(0, 8) + '01';
}

export function monthEnd(dateStr) {
  const d = new Date(dateStr.slice(0, 8) + '01T12:00:00Z');
  d.setUTCMonth(d.getUTCMonth() + 1);
  d.setUTCDate(0);
  return d.toISOString().slice(0, 10);
}

/** ts (segundos UTC) → partes en una zona horaria. */
export function parts(ts, tz) {
  const f = new Intl.DateTimeFormat('en-CA', {
    timeZone: tz || BKP.timezone, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
  });
  const o = {};
  f.formatToParts(new Date(ts * 1000)).forEach((p) => { o[p.type] = p.value; });
  return { date: `${o.year}-${o.month}-${o.day}`, time: `${o.hour}:${o.minute}`, hour: Number(o.hour), minute: Number(o.minute) };
}

export function fmtDate(ts, tz, opts) {
  return new Intl.DateTimeFormat(LOCALE, { timeZone: tz || BKP.timezone, ...(opts || { weekday: 'short', day: 'numeric', month: 'short' }) }).format(new Date(ts * 1000));
}

export function fmtTime(ts, tz) {
  return parts(ts, tz).time;
}

export function fmtDateStr(dateStr, opts) {
  return new Intl.DateTimeFormat(LOCALE, { timeZone: 'UTC', ...(opts || { weekday: 'long', day: 'numeric', month: 'long' }) }).format(new Date(dateStr + 'T12:00:00Z'));
}

export function fmtDateTimeShort(ts, tz) {
  return `${fmtDate(ts, tz, { day: 'numeric', month: 'short' })} · ${fmtTime(ts, tz)}`;
}

export function relDay(dateStr) {
  const t = todayStr();
  if (dateStr === t) return 'Hoy';
  if (dateStr === addDays(t, 1)) return 'Mañana';
  if (dateStr === addDays(t, -1)) return 'Ayer';
  return fmtDateStr(dateStr, { weekday: 'long', day: 'numeric', month: 'short' });
}

export function pct(v, digits = 0) {
  return `${Number(v || 0).toFixed(digits).replace('.', ',')}%`;
}

/** Variación porcentual vs. período anterior → { value, dir } */
export function delta(cur, prev) {
  if (prev === null || prev === undefined) return null;
  if (!prev && !cur) return { value: 0, dir: 'flat' };
  if (!prev) return { value: 100, dir: 'up' };
  const v = ((cur - prev) / Math.abs(prev)) * 100;
  return { value: Math.abs(Math.round(v)), dir: v > 0.5 ? 'up' : v < -0.5 ? 'down' : 'flat' };
}

export const STATUS = {
  pending: { label: 'Pendiente', tone: 'warning' },
  pending_payment: { label: 'Esperando pago', tone: 'warning' },
  confirmed: { label: 'Confirmada', tone: 'success' },
  completed: { label: 'Completada', tone: 'info' },
  cancelled: { label: 'Cancelada', tone: 'danger' },
  no_show: { label: 'No asistió', tone: 'neutral' },
  expired: { label: 'Expirada', tone: 'neutral' },
};

export const PAY_STATUS = {
  not_required: { label: 'Sin cobro', tone: 'neutral' },
  unpaid: { label: 'Sin pagar', tone: 'warning' },
  partial: { label: 'Abonada', tone: 'info' },
  paid: { label: 'Pagada', tone: 'success' },
  refunded: { label: 'Reembolsada', tone: 'neutral' },
  partially_refunded: { label: 'Reemb. parcial', tone: 'neutral' },
};

export const PAYMENT_STATE = {
  initiated: { label: 'Iniciado', tone: 'neutral' },
  pending: { label: 'En proceso', tone: 'warning' },
  paid: { label: 'Aprobado', tone: 'success' },
  failed: { label: 'Rechazado', tone: 'danger' },
  cancelled: { label: 'Cancelado', tone: 'neutral' },
};

export const WEEKDAYS = ['Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado', 'Domingo'];

export function initials(name) {
  return String(name || '?').split(/\s+/).filter(Boolean).slice(0, 2).map((s) => s[0].toUpperCase()).join('');
}

export function debounce(fn, ms) {
  let t;
  const d = (...a) => { clearTimeout(t); t = setTimeout(() => fn(...a), ms); };
  d.cancel = () => clearTimeout(t);
  return d;
}

export function rutFormat(rut) {
  const c = String(rut || '').replace(/[^0-9kK]/g, '').toUpperCase();
  if (c.length < 2) return c;
  return c.slice(0, -1).replace(/\B(?=(\d{3})+(?!\d))/g, '.') + '-' + c.slice(-1);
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
  const exp = r === 11 ? '0' : r === 10 ? 'K' : String(r);
  return exp === dv;
}
