import { useState, useEffect } from '../lib/wp';
import { BKP } from '../lib/wp';
import { api } from '../lib/api';
import { toast, navigate, refreshLookups, useLookups } from '../lib/store';
import { useSettings } from '../lib/settings';
import { money } from '../lib/format';
import { Button, Card, PageHead, Field, Input, Select, Switch, Badge, Notice, Skeleton, Icon, Checkbox, MediaPicker, cx, useAsync } from '../ui/kit';
import SField from '../ui/SField';
import { BusinessFields, PaymentRulesFields } from './Settings';
import { ScheduleEditor } from './Professionals';

const STEPS = [
  { key: 'business', title: 'Negocio', icon: 'branches' },
  { key: 'branches', title: 'Sucursales', icon: 'map' },
  { key: 'services', title: 'Servicios', icon: 'services' },
  { key: 'professionals', title: 'Profesionales', icon: 'professionals' },
  { key: 'schedules', title: 'Horarios', icon: 'clock' },
  { key: 'google', title: 'Google', icon: 'calendar' },
  { key: 'webpay', title: 'Webpay', icon: 'payments' },
  { key: 'form', title: 'Formulario', icon: 'sparkle' },
];

export default function Setup({ onSetupChange }) {
  const state = useAsync(() => api.get('/setup'), []);
  const s = useSettings();
  const lookups = useLookups();
  const [i, setI] = useState(0);
  const st = state.data;

  useEffect(() => { if (st && onSetupChange) onSetupChange(st); }, [st]);
  useEffect(() => {
    if (st && !window.__bkpSetupInit) { window.__bkpSetupInit = true; const first = STEPS.findIndex((x) => !st.steps[x.key].done); setI(first === -1 ? 0 : first); }
  }, [st]);

  const refresh = () => { state.reload(); refreshLookups(); };
  const mark = async (step, dismiss) => { try { await api.post('/setup/mark', { step, dismiss: !!dismiss }); } catch (e) { /* no crítico */ } refresh(); };
  const next = () => setI((x) => Math.min(STEPS.length - 1, x + 1));
  const prev = () => setI((x) => Math.max(0, x - 1));
  const cur = STEPS[i];

  async function saveAndNext(step, keys) {
    if (s.dirty && !(await s.save(null, true))) return;
    await mark(step);
    next();
  }
  async function finish() {
    try { await api.post('/setup/finish'); toast('¡Configuración completa! Ya puedes recibir reservas'); window.__bkpSetupInit = false; refresh(); navigate('dashboard'); } catch (e) { toast(e.message, 'danger'); }
  }

  if (!st || (s.loading && !s.data)) return <Skeleton h={420} r={16} />;
  const stepOf = (k) => st.steps[k];

  return (
    <div className="bkp-wizard">
      <PageHead title="Asistente de configuración" subtitle="Deja todo listo en pocos minutos. Puedes salir y continuar después: tu avance se guarda." actions={<Button variant="ghost" onClick={() => { mark('business', true); navigate('dashboard'); }}>Hacerlo más tarde</Button>} />
      <div className="bkp-card" style={{ padding: '14px 18px', marginBottom: 16 }}>
        <div className="bkp-row bkp-row--between" style={{ marginBottom: 8 }}><b>Progreso de la configuración</b><span className="bkp-muted">{st.done} de {st.total} pasos · {st.percent}%</span></div>
        <div className="bkp-progress" style={{ margin: 0, background: 'var(--bkp-surface-2)' }}><i style={{ width: `${st.percent}%` }} /></div>
      </div>
      <div className="bkp-steps">
        {STEPS.map((x, idx) => {
          const done = stepOf(x.key).done;
          return <button key={x.key} className={cx('bkp-step', idx === i && 'is-active', done && 'is-done')} onClick={() => setI(idx)} aria-current={idx === i ? 'step' : undefined}><span className="bkp-step__n">{done ? <Icon name="check" size={13} /> : idx + 1}</span>{x.title}</button>;
        })}
      </div>

      <Card className="bkp-wizard__card" title={`${i + 1}. ${cur.title}`} subtitle={SUB[cur.key]}>
        {cur.key === 'business' ? <BusinessFields s={s} /> : null}
        {cur.key === 'branches' ? <QuickBranches onChange={refresh} /> : null}
        {cur.key === 'services' ? <QuickServices onChange={refresh} /> : null}
        {cur.key === 'professionals' ? <QuickProfessionals onChange={refresh} /> : null}
        {cur.key === 'schedules' ? <QuickSchedules onChange={refresh} /> : null}
        {cur.key === 'google' ? <GoogleStep s={s} /> : null}
        {cur.key === 'webpay' ? <WebpayStep s={s} /> : null}
        {cur.key === 'form' ? <FormStep s={s} onDone={finish} /> : null}

        <div className="bkp-wizard__foot">
          <Button icon="left" onClick={prev} disabled={i === 0}>Anterior</Button>
          <div className="bkp-row">
            {STEPS[i].key !== 'form' && ['google', 'webpay'].includes(cur.key) ? <Button variant="ghost" onClick={async () => { await mark(cur.key); next(); }}>Omitir por ahora</Button> : null}
            {cur.key === 'form' ? <Button variant="primary" iconRight="check" onClick={async () => { if (s.dirty) await s.save(null, true); await mark('form'); finish(); }}>Finalizar</Button> : <Button variant="primary" iconRight="right" onClick={() => (['business', 'google', 'webpay'].includes(cur.key) ? saveAndNext(cur.key) : (mark(cur.key), next()))} disabled={['branches', 'services', 'professionals', 'schedules'].includes(cur.key) && !stepOf(cur.key).done}>Guardar y continuar</Button>}
          </div>
        </div>
      </Card>
    </div>
  );
}

const SUB = {
  business: 'Estos datos aparecen en el formulario, en los correos y en los comprobantes.',
  branches: 'Cada sede donde atiendes. Si trabajas en un solo lugar, crea una.',
  services: 'Lo que ofreces: duración, precio y dónde se da.',
  professionals: 'Las personas que atienden y qué servicios hacen.',
  schedules: 'Los días y horas en que cada profesional recibe reservas.',
  google: 'Opcional: sincroniza con Google Calendar, genera enlaces de Meet y mide con Analytics.',
  webpay: 'Opcional: cobra reservas con tarjeta. Puedes probar sin dinero real.',
  form: 'Elige los colores, crea la página y publica tu formulario.',
};

function Done({ children }) { return <Notice tone="success" title="Listo">{children}</Notice>; }

function QuickBranches({ onChange }) {
  const { data, reload } = useAsync(() => api.list('/branches', { per_page: 100 }), []);
  const [f, setF] = useState({ name: '', address: '', city: '', timezone: 'America/Santiago' });
  const [busy, setBusy] = useState(false);
  async function add() { setBusy(true); try { await api.post('/branches', f); setF({ name: '', address: '', city: '', timezone: f.timezone }); reload(); onChange(); toast('Sucursal agregada'); } catch (e) { toast(e.message, 'danger'); } finally { setBusy(false); } }
  return (
    <div className="bkp-stack">
      {(data ? data.items : []).map((b) => <div key={b.id} className="bkp-card" style={{ padding: '10px 14px' }}><b>{b.name}</b><span className="bkp-muted"> · {[b.address, b.city].filter(Boolean).join(', ')}</span></div>)}
      <div className="bkp-form-grid">
        <Field label="Nombre de la sucursal"><Input value={f.name} onChange={(v) => setF({ ...f, name: v })} placeholder="Providencia" /></Field>
        <Field label="Dirección"><Input value={f.address} onChange={(v) => setF({ ...f, address: v })} /></Field>
        <Field label="Comuna o ciudad"><Input value={f.city} onChange={(v) => setF({ ...f, city: v })} /></Field>
        <Field label="Zona horaria"><Select value={f.timezone} onChange={(v) => setF({ ...f, timezone: v })} options={[{ value: 'America/Santiago', label: 'Chile continental (Santiago)' }, { value: 'America/Punta_Arenas', label: 'Magallanes (Punta Arenas)' }, { value: 'Pacific/Easter', label: 'Isla de Pascua' }, { value: 'UTC', label: 'UTC' }]} /></Field>
      </div>
      <div><Button icon="plus" variant={data && data.items.length ? 'secondary' : 'primary'} loading={busy} disabled={!f.name} onClick={add}>Agregar sucursal</Button></div>
    </div>
  );
}

function QuickServices({ onChange }) {
  const lookups = useLookups();
  const { data, reload } = useAsync(() => api.list('/services', { per_page: 100 }), []);
  const [f, setF] = useState({ name: '', duration_min: 30, price: 0, branch_ids: [] });
  const [busy, setBusy] = useState(false);
  useEffect(() => { if (!f.branch_ids.length && lookups.branches.length) setF((o) => ({ ...o, branch_ids: lookups.branches.map((b) => b.id) })); }, [lookups.branches.length]);
  async function add() { setBusy(true); try { await api.post('/services', { ...f, duration_min: Number(f.duration_min), price: Number(f.price) }); setF({ ...f, name: '', price: 0 }); reload(); onChange(); toast('Servicio agregado'); } catch (e) { toast(e.message, 'danger'); } finally { setBusy(false); } }
  if (!lookups.branches.length) return <Notice tone="warning" title="Primero crea una sucursal">Vuelve al paso anterior.</Notice>;
  return (
    <div className="bkp-stack">
      {(data ? data.items : []).map((s) => <div key={s.id} className="bkp-card" style={{ padding: '10px 14px' }}><b>{s.name}</b><span className="bkp-muted"> · {s.duration_min} min · {s.price > 0 ? money(s.price, s.currency) : 'Gratis'}</span></div>)}
      <div className="bkp-form-grid">
        <Field label="Nombre del servicio" className="is-full"><Input value={f.name} onChange={(v) => setF({ ...f, name: v })} placeholder="Limpieza dental" /></Field>
        <Field label="Duración (min)"><Input type="number" min="5" step="5" value={f.duration_min} onChange={(v) => setF({ ...f, duration_min: v })} /></Field>
        <Field label="Precio"><Input type="number" min="0" value={f.price} onChange={(v) => setF({ ...f, price: v })} /></Field>
        <div className="is-full"><div className="bkp-field__label" style={{ marginBottom: 6 }}>Se ofrece en</div><div className="bkp-pill-row">{lookups.branches.map((b) => <Checkbox key={b.id} checked={f.branch_ids.includes(b.id)} onChange={() => setF({ ...f, branch_ids: f.branch_ids.includes(b.id) ? f.branch_ids.filter((x) => x !== b.id) : [...f.branch_ids, b.id] })} label={b.name} />)}</div></div>
      </div>
      <div><Button icon="plus" variant={data && data.items.length ? 'secondary' : 'primary'} loading={busy} disabled={!f.name || !f.branch_ids.length} onClick={add}>Agregar servicio</Button><span className="bkp-muted bkp-small" style={{ marginLeft: 12 }}>Más opciones (buffers, grupos, abonos) en Servicios.</span></div>
    </div>
  );
}

function QuickProfessionals({ onChange }) {
  const lookups = useLookups();
  const { data, reload } = useAsync(() => api.list('/professionals', { per_page: 100 }), []);
  const [f, setF] = useState({ name: '', email: '', title: '', services: [], branches: [] });
  const [busy, setBusy] = useState(false);
  useEffect(() => {
    if (lookups.branches.length && !f.branches.length) setF((o) => ({ ...o, branches: lookups.branches.map((b) => b.id), services: lookups.services.map((s) => s.id) }));
  }, [lookups.branches.length, lookups.services.length]);
  const tog = (k, id) => setF((o) => ({ ...o, [k]: o[k].includes(id) ? o[k].filter((x) => x !== id) : [...o[k], id] }));
  async function add() { setBusy(true); try { await api.post('/professionals', { name: f.name, email: f.email, title: f.title, services: f.services.map((id) => ({ service_id: id })), branches: f.branches }); setF({ ...f, name: '', email: '', title: '' }); reload(); onChange(); toast('Profesional agregado'); } catch (e) { toast(e.message, 'danger'); } finally { setBusy(false); } }
  if (!lookups.services.length) return <Notice tone="warning" title="Primero crea un servicio">Vuelve al paso anterior.</Notice>;
  return (
    <div className="bkp-stack">
      {(data ? data.items : []).map((p) => <div key={p.id} className="bkp-card" style={{ padding: '10px 14px' }}><b>{p.name}</b><span className="bkp-muted"> · {p.services.length} servicios</span></div>)}
      <div className="bkp-form-grid">
        <Field label="Nombre"><Input value={f.name} onChange={(v) => setF({ ...f, name: v })} placeholder="Dra. Fernanda Soto" /></Field>
        <Field label="Cargo o especialidad"><Input value={f.title} onChange={(v) => setF({ ...f, title: v })} /></Field>
        <Field label="Correo (recibe avisos de sus reservas)" className="is-full"><Input type="email" value={f.email} onChange={(v) => setF({ ...f, email: v })} /></Field>
        <div className="is-full"><div className="bkp-field__label" style={{ marginBottom: 6 }}>Servicios que atiende</div><div className="bkp-pill-row">{lookups.services.map((s) => <Checkbox key={s.id} checked={f.services.includes(s.id)} onChange={() => tog('services', s.id)} label={s.name} />)}</div></div>
        <div className="is-full"><div className="bkp-field__label" style={{ marginBottom: 6 }}>Sucursales donde trabaja</div><div className="bkp-pill-row">{lookups.branches.map((b) => <Checkbox key={b.id} checked={f.branches.includes(b.id)} onChange={() => tog('branches', b.id)} label={b.name} />)}</div></div>
      </div>
      <div><Button icon="plus" variant={data && data.items.length ? 'secondary' : 'primary'} loading={busy} disabled={!f.name || !f.branches.length} onClick={add}>Agregar profesional</Button></div>
    </div>
  );
}

function QuickSchedules({ onChange }) {
  const { data, reload } = useAsync(() => api.list('/professionals', { per_page: 100 }), []);
  const lookups = useLookups();
  const [sel, setSel] = useState(0);
  const [rows, setRows] = useState(null);
  const pros = data ? data.items : [];
  const pro = pros.find((p) => p.id === sel) || pros[0];
  useEffect(() => { if (pro) { setSel(pro.id); setRows(pro.schedule); } }, [pro && pro.id, data]);
  const [busy, setBusy] = useState(false);
  async function save() { setBusy(true); try { await api.put('/professionals/' + pro.id, { schedule: rows }); toast('Horario guardado'); reload(); onChange(); } catch (e) { toast(e.message, 'danger'); } finally { setBusy(false); } }
  if (!pros.length) return <Notice tone="warning" title="Primero agrega profesionales">Vuelve al paso anterior.</Notice>;
  return (
    <div className="bkp-stack">
      <Field label="Profesional"><Select value={pro ? pro.id : ''} onChange={(v) => setSel(Number(v))} options={pros.map((p) => ({ value: p.id, label: `${p.name}${p.schedule.length ? ' ✓' : ''}` }))} /></Field>
      {pro && rows ? <ScheduleEditor branches={lookups.branches.filter((b) => pro.branches.includes(b.id))} value={rows} onChange={setRows} /> : null}
      <div><Button variant="primary" loading={busy} onClick={save}>Guardar horario de {pro ? pro.name.split(' ')[0] : ''}</Button></div>
    </div>
  );
}

function GoogleStep({ s }) {
  return (
    <div className="bkp-stack">
      <div className="bkp-form-grid">
        <SField s={s} k="google.client_id" label="ID de cliente OAuth" placeholder="xxxx.apps.googleusercontent.com" />
        <SField s={s} k="google.client_secret" type="secret" label="Secreto de cliente" />
        <SField s={s} k="google.ga4_measurement_id" label="ID de GA4 (opcional)" placeholder="G-XXXXXXXXXX" />
        <SField s={s} k="google.gtm_container_id" label="Contenedor de GTM (opcional)" placeholder="GTM-XXXXXXX" />
        <SField s={s} k="google.maps_api_key" label="Llave de Google Maps (opcional)" className="is-full" />
      </div>
      <Notice tone="info">Para conectar el calendario de cada profesional, ve a Profesionales → Google después de terminar. Las instrucciones paso a paso están en Integraciones.</Notice>
    </div>
  );
}

function WebpayStep({ s }) {
  return (
    <div className="bkp-stack">
      <PaymentRulesFields s={s} />
      <div className="bkp-form-grid">
        <SField s={s} k="payments.webpay_env" type="select" label="Ambiente de Webpay" options={[{ value: 'integration', label: 'Pruebas (sin dinero real)' }, { value: 'production', label: 'Producción' }]} />
        <div />
        <SField s={s} k="payments.webpay_commerce_code" label="Código de comercio" placeholder="Vacío = credenciales públicas de pruebas" />
        <SField s={s} k="payments.webpay_api_secret" type="secret" label="Llave secreta" />
      </div>
    </div>
  );
}

function FormStep({ s }) {
  const [busy, setBusy] = useState(false);
  const [pages, setPages] = useState(null);
  async function create() { setBusy(true); try { const r = await api.post('/setup/pages'); setPages(r); s.reload(); toast('Páginas creadas'); } catch (e) { toast(e.message, 'danger'); } finally { setBusy(false); } }
  const bookingPage = s.pages.find((p) => p.id === Number(s.value('general.booking_page_id')));
  return (
    <div className="bkp-stack">
      <div className="bkp-form-grid">
        <SField s={s} k="form.title" label="Título del formulario" className="is-full" />
        <SField s={s} k="form.primary_color" type="color" label="Color principal" />
        <SField s={s} k="form.accent_color" type="color" label="Color de acento" />
        <SField s={s} k="form.theme" type="select" label="Tema" options={[{ value: 'light', label: 'Claro' }, { value: 'dark', label: 'Oscuro' }, { value: 'auto', label: 'Automático' }]} />
        <SField s={s} k="form.show_professional_step" type="switch" label="Dejar elegir al profesional" />
      </div>
      <div className="bkp-card" style={{ padding: 18 }}>
        <h4 style={{ fontSize: 15, fontWeight: 650 }}>Publica el formulario</h4>
        <p className="bkp-muted" style={{ margin: '4px 0 12px' }}>Crea la página «Reservar hora» con el formulario y la página «Gestionar mi reserva» para tus clientes.</p>
        {bookingPage || pages ? <div className="bkp-row bkp-row--wrap"><Badge tone="success" dot>Página lista</Badge><a href={(pages ? pages.booking_page.url : bookingPage.url)} target="_blank" rel="noopener noreferrer">Ver formulario ↗</a></div> : <Button icon="plus" loading={busy} onClick={create}>Crear páginas automáticamente</Button>}
        <p className="bkp-muted bkp-small" style={{ marginTop: 12 }}>También puedes insertarlo donde quieras con <code>[booking_pro]</code>, el bloque de Gutenberg «Booking Pro · Reservas» o el widget de Elementor.</p>
      </div>
    </div>
  );
}
