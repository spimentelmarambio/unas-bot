import { useState, useEffect } from './wp';
import { api } from './api';

/* ---- Toasts ------------------------------------------------------------------------- */
let toasts = [];
const toastSubs = new Set();
let toastId = 1;

function emitToasts() { toastSubs.forEach((f) => f(toasts)); }

export function toast(message, tone = 'success', ms = 4200) {
  const id = toastId++;
  toasts = [...toasts, { id, message, tone }];
  emitToasts();
  setTimeout(() => dismissToast(id), ms);
}
export function dismissToast(id) {
  toasts = toasts.filter((t) => t.id !== id);
  emitToasts();
}
export function useToasts() {
  const [list, setList] = useState(toasts);
  useEffect(() => { toastSubs.add(setList); return () => toastSubs.delete(setList); }, []);
  return list;
}

/* ---- Catálogos compartidos (sucursales, servicios, profesionales…) ------------------ */
let lookups = null;
let lookupPromise = null;
const lookupSubs = new Set();

async function loadLookups() {
  const get = (p) => api.list(p, { per_page: 200 }).then((r) => r.items).catch(() => []);
  const [branches, services, professionals, categories] = await Promise.all([
    get('/branches'), get('/services'), get('/professionals'), get('/categories'),
  ]);
  lookups = { branches, services, professionals, categories };
  lookupSubs.forEach((f) => f(lookups));
  return lookups;
}

export function refreshLookups() {
  lookupPromise = loadLookups();
  return lookupPromise;
}

export function useLookups() {
  const [data, setData] = useState(lookups);
  useEffect(() => {
    lookupSubs.add(setData);
    if (!lookups && !lookupPromise) lookupPromise = loadLookups();
    return () => lookupSubs.delete(setData);
  }, []);
  return data || { branches: [], services: [], professionals: [], categories: [], loading: true };
}

/* ---- Router sencillo (historial del navegador) ---------------------------------------- */
const routeSubs = new Set();

function readLocation() {
  const q = new URLSearchParams(window.location.search);
  const page = q.get('page') || 'booking-pro';
  const route = page === 'booking-pro' ? (window.BKP.home || 'dashboard') : page.replace('booking-pro-', '');
  const params = {};
  q.forEach((v, k) => { if (k !== 'page') params[k] = v; });
  return { route, params };
}

let loc = readLocation();

export function navigate(route, params = {}, replace = false) {
  const q = new URLSearchParams();
  q.set('page', route === (window.BKP.home || 'dashboard') ? 'booking-pro' : 'booking-pro-' + route);
  Object.entries(params).forEach(([k, v]) => { if (v !== '' && v !== null && v !== undefined && v !== false) q.set(k, v); });
  const url = `${window.BKP.adminUrl}?${q.toString()}`;
  window.history[replace ? 'replaceState' : 'pushState']({}, '', url);
  loc = { route, params: Object.fromEntries([...q.entries()].filter(([k]) => k !== 'page')) };
  routeSubs.forEach((f) => f(loc));
  window.scrollTo({ top: 0 });
}

export function setParams(patch) {
  const next = { ...loc.params, ...patch };
  navigate(loc.route, next, true);
}

window.addEventListener('popstate', () => {
  loc = readLocation();
  routeSubs.forEach((f) => f(loc));
});

export function useRoute() {
  const [l, setL] = useState(loc);
  useEffect(() => { routeSubs.add(setL); return () => routeSubs.delete(setL); }, []);
  return l;
}

/* ---- Tema ---------------------------------------------------------------------------- */
export function applyTheme(theme) {
  const t = theme === 'auto' ? (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light') : theme;
  const root = document.getElementById('bkp-admin-root');
  if (root) root.setAttribute('data-theme', t);
  document.body.classList.toggle('bkp-dark', t === 'dark');
}
