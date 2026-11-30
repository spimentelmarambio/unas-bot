import { BKP } from './wp';

const apiFetch = window.wp.apiFetch;

/** Error de API con mensaje legible y errores por campo (HTTP 422). */
export class ApiError extends Error {
  constructor(payload, status) {
    super((payload && payload.message) || 'Error inesperado');
    this.code = payload && payload.code;
    this.status = status;
    this.fields = (payload && payload.data && payload.data.fields) || {};
    this.data = (payload && payload.data) || {};
  }
}

async function request(method, path, data, query) {
  const qs = query ? '?' + toQuery(query) : '';
  try {
    const res = await apiFetch({
      path: '/bkp/v1' + path + qs,
      method,
      data,
      parse: false,
    });
    const body = res.status === 204 ? null : await res.json();
    return { body, total: Number(res.headers.get('X-WP-Total') || 0), pages: Number(res.headers.get('X-WP-TotalPages') || 1) };
  } catch (e) {
    // apiFetch con parse:false lanza la Response cruda en errores HTTP.
    if (e instanceof Response) {
      let payload = null;
      try { payload = await e.json(); } catch (_) { /* sin cuerpo */ }
      throw new ApiError(payload, e.status);
    }
    if (e && e.message) throw new ApiError({ message: e.message, code: e.code }, 0);
    throw new ApiError({ message: 'No se pudo conectar con el servidor.' }, 0);
  }
}

export function toQuery(obj) {
  const p = new URLSearchParams();
  Object.entries(obj || {}).forEach(([k, v]) => {
    if (v === undefined || v === null || v === '' || v === false) return;
    if (Array.isArray(v)) { if (v.length) p.set(k, v.join(',')); return; }
    p.set(k, String(v));
  });
  return p.toString();
}

export const api = {
  get: async (path, query) => (await request('GET', path, undefined, query)).body,
  /** Lista paginada: devuelve { items, total, pages }. */
  list: async (path, query) => {
    const r = await request('GET', path, undefined, query);
    return { items: r.body || [], total: r.total, pages: r.pages };
  },
  post: async (path, data) => (await request('POST', path, data || {})).body,
  put: async (path, data) => (await request('PUT', path, data || {})).body,
  del: async (path) => (await request('DELETE', path)).body,
  /** URL de descarga (CSV) autenticada con el nonce del usuario. */
  downloadUrl: (path, query) => `${BKP.root}${path}?${toQuery({ ...query, _wpnonce: BKP.nonce })}`,
};
