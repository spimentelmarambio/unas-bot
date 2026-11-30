import './public.css';
import { render } from 'preact';
import Booking from './Booking';
import Status, { Lookup } from './Status';
import { createApi } from './util';

function mount(el) {
  const raw = el.querySelector('script.bkp-config');
  if (!raw) return;
  let cfg;
  try { cfg = JSON.parse(raw.textContent); } catch (e) { return; }
  const S = cfg.settings;
  el.style.setProperty('--bkp-brand', S['form.primary_color']); // el tema oscuro deriva de aquí su propio --bkp-primary
  el.style.setProperty('--bkp-accent', S['form.accent_color']);
  el.style.setProperty('--bkp-radius', `${S['form.radius']}px`);
  el.setAttribute('data-bkp-theme', S['form.theme']);

  const api = createApi(cfg.api);
  const q = new URLSearchParams(window.location.search);
  const code = (q.get('bkp_booking') || '').replace(/[^A-Za-z0-9]/g, '');
  const k = (q.get('bkp_k') || '').replace(/[^A-Za-z0-9]/g, '');
  const pay = q.get('bkp_pay') || '';

  let view;
  if (code && k) view = <Status cfg={cfg} api={api} code={code} k={k} pay={pay} />;
  else if (cfg.mode === 'manage') view = <div className="bkp-wrap"><Lookup cfg={cfg} api={api} /></div>;
  else if (!cfg.services.length) view = <div className="bkp-wrap"><div className="bkp-banner bkp-banner--warn">El formulario de reservas aún no tiene servicios disponibles.</div></div>;
  else view = <Booking cfg={cfg} api={api} />;

  el.innerHTML = '';
  render(view, el);
}

function init() { document.querySelectorAll('.bkp-root').forEach(mount); }
if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
