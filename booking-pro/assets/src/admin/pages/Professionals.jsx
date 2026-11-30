import { useState, useEffect, useMemo } from '../lib/wp';
import { can } from '../lib/wp';
import { api } from '../lib/api';
import { toast, refreshLookups, useLookups, navigate } from '../lib/store';
import { WEEKDAYS, money } from '../lib/format';
import { Button, PageHead, Select, Input, EmptyState, Field, Textarea, Switch, Badge, Icon, Avatar, Notice, Skeleton, ColorInput, MediaPicker, Tabs, Checkbox, TimeSelect, confirm, useAsync, Segmented } from '../ui/kit';
import FormDrawer from '../ui/FormDrawer';
import { BlockModal } from './Calendar';

const BLANK = { name: '', title: '', email: '', phone: '', bio: '', photo_id: 0, photo_url: '', color: '#0B2A5B', wp_user_id: 0, status: 'active', services: [], branches: [], schedule: [] };

export default function Professionals() {
  const { data, loading, reload } = useAsync(() => api.list('/professionals', { per_page: 200 }), []);
  const lookups = useLookups();
  const [edit, setEdit] = useState(null);
  const items = data ? data.items : [];
  const done = () => { setEdit(null); reload(); refreshLookups(); };
  const bname = (id) => (lookups.branches.find((b) => b.id === id) || {}).name;
  return (
    <>
      <PageHead title="Profesionales" subtitle="Tu equipo: qué atiende cada persona, dónde y en qué horarios." actions={can('bkp_manage_professionals') ? <Button variant="primary" icon="plus" onClick={() => setEdit({ ...BLANK })}>Nuevo profesional</Button> : null} />
      {loading && !data ? <div className="bkp-cards-list"><Skeleton h={190} r={14} /><Skeleton h={190} r={14} /><Skeleton h={190} r={14} /></div> : items.length === 0 ? (
        <div className="bkp-card"><EmptyState icon="professionals" title="Aún no hay profesionales" text="Agrega a las personas que atienden para configurar sus servicios y horarios." action={<Button variant="primary" icon="plus" onClick={() => setEdit({ ...BLANK })}>Agregar profesional</Button>} /></div>
      ) : (
        <div className="bkp-cards-list">
          {items.map((p) => (
            <div key={p.id} className="bkp-itemcard" style={{ '--c': p.color }} onClick={() => setEdit({ ...BLANK, ...p })} role="button" tabIndex={0} onKeyDown={(e) => e.key === 'Enter' && setEdit({ ...BLANK, ...p })}>
              <span className="bkp-itemcard__bar" />
              <div className="bkp-row" style={{ gap: 14 }}>
                <Avatar name={p.name} src={p.photo_url} color={p.color} size={52} />
                <div style={{ minWidth: 0, flex: 1 }}><h4>{p.name}</h4><span className="bkp-muted bkp-small">{p.title || 'Profesional'}</span></div>
                {p.status !== 'active' ? <Badge>Inactivo</Badge> : null}
              </div>
              <div className="bkp-itemcard__meta">
                <span><Icon name="services" size={15} />{p.services.length} servicios</span>
                <span><Icon name="branches" size={15} />{p.branches.map(bname).filter(Boolean).join(', ') || 'Sin sucursal'}</span>
                <span><Icon name="clock" size={15} />{p.schedule.length ? `${new Set(p.schedule.map((s) => s.weekday)).size} días a la semana` : 'Sin horario'}</span>
              </div>
              <div className="bkp-itemcard__foot">
                {p.google && p.google.status === 'active' ? <Badge tone="success" dot>Google Calendar</Badge> : p.google ? <Badge tone="danger">Google desconectado</Badge> : <Badge>Sin Google Calendar</Badge>}
                {!p.schedule.length ? <Badge tone="warning">No recibe reservas</Badge> : null}
              </div>
            </div>
          ))}
        </div>
      )}
      {edit ? <ProDrawer pro={edit} onClose={() => setEdit(null)} onDone={done} /> : null}
    </>
  );
}

/* ---- Editor de horario semanal -------------------------------------------------------------------- */
function toMap(rows, branchId) {
  const m = {};
  rows.filter((r) => r.branch_id === branchId).forEach((r) => { (m[r.weekday] = m[r.weekday] || []).push({ start: r.start_time, end: r.end_time }); });
  return m;
}
function fromMap(map, branchId) {
  const out = [];
  Object.entries(map).forEach(([wd, ranges]) => ranges.forEach((r) => out.push({ branch_id: branchId, weekday: Number(wd), start_time: r.start, end_time: r.end })));
  return out;
}

export function ScheduleEditor({ branches, value, onChange }) {
  const [bid, setBid] = useState(branches[0] ? branches[0].id : 0);
  useEffect(() => { if (!branches.some((b) => b.id === bid)) setBid(branches[0] ? branches[0].id : 0); }, [branches.map((b) => b.id).join()]);
  if (!branches.length) return <Notice tone="info">Primero marca en qué sucursales trabaja (pestaña Sucursales).</Notice>;
  const map = toMap(value, bid);
  const commit = (m) => onChange([...value.filter((r) => r.branch_id !== bid), ...fromMap(m, bid)]);
  const setDay = (wd, ranges) => { const m = { ...map }; if (ranges.length) m[wd] = ranges; else delete m[wd]; commit(m); };
  const applyWeek = () => { const m = {}; [1, 2, 3, 4, 5].forEach((d) => { m[d] = [{ start: '09:00', end: '13:00' }, { start: '14:00', end: '18:00' }]; }); commit(m); };
  const copyFrom = (wd) => { const src = map[wd]; if (!src) return; const m = { ...map }; [1, 2, 3, 4, 5, 6, 7].forEach((d) => { if (d !== wd && map[d]) m[d] = src.map((r) => ({ ...r })); }); commit(m); toast('Copiado a los demás días con horario'); };
  return (
    <div>
      {branches.length > 1 ? <div style={{ marginBottom: 14 }}><Segmented size="sm" value={bid} onChange={setBid} options={branches.map((b) => ({ value: b.id, label: b.name }))} /></div> : null}
      <div className="bkp-row bkp-row--wrap" style={{ marginBottom: 6 }}>
        <Button size="sm" icon="clock" onClick={applyWeek}>Lun–Vie 9:00–13:00 y 14:00–18:00</Button>
        <span className="bkp-muted bkp-small">Un día con varios tramos permite colación o pausas.</span>
      </div>
      <div className="bkp-sched">
        {WEEKDAYS.map((name, i) => {
          const wd = i + 1;
          const ranges = map[wd] || [];
          return (
            <div key={wd} className="bkp-sched__day">
              <Switch checked={ranges.length > 0} onChange={(on) => setDay(wd, on ? [{ start: '09:00', end: '18:00' }] : [])} label={name} />
              {ranges.length === 0 ? <span className="bkp-sched__off">No atiende</span> : (
                <div className="bkp-sched__ranges">
                  {ranges.map((r, ri) => (
                    <div key={ri} className="bkp-sched__range">
                      <TimeSelect value={r.start} onChange={(v) => setDay(wd, ranges.map((x, xi) => (xi === ri ? { ...x, start: v } : x)))} aria-label={`${name}: inicio`} />
                      <span className="bkp-muted">a</span>
                      <TimeSelect value={r.end} onChange={(v) => setDay(wd, ranges.map((x, xi) => (xi === ri ? { ...x, end: v } : x)))} aria-label={`${name}: término`} />
                      <Button size="sm" variant="ghost" icon="trash" aria-label="Quitar tramo" onClick={() => setDay(wd, ranges.filter((_, xi) => xi !== ri))} />
                    </div>
                  ))}
                  <div className="bkp-row"><Button size="sm" variant="ghost" icon="plus" onClick={() => { const last = ranges[ranges.length - 1]; setDay(wd, [...ranges, { start: last.end < '17:00' ? last.end : '14:00', end: '18:00' }]); }}>Agregar tramo</Button><Button size="sm" variant="ghost" icon="copy" onClick={() => copyFrom(wd)}>Copiar a otros días</Button></div>
                </div>
              )}
            </div>
          );
        })}
      </div>
    </div>
  );
}

function ProDrawer({ pro, onClose, onDone }) {
  const lookups = useLookups();
  const [tab, setTab] = useState('profile');
  const [f, setF] = useState(pro);
  const [errors, setErrors] = useState({});
  const [saving, setSaving] = useState(false);
  const [blocks, setBlocks] = useState(false);
  const [users, setUsers] = useState([]);
  const isNew = !pro.id;
  const set = (k, v) => setF((o) => ({ ...o, [k]: v }));

  useEffect(() => { api.get('/wp-users', { search: '' }).then(setUsers).catch(() => {}); }, []);

  const linkOf = (sid) => f.services.find((l) => l.service_id === sid);
  const toggleService = (s) => set('services', linkOf(s.id) ? f.services.filter((l) => l.service_id !== s.id) : [...f.services, { service_id: s.id, price_override: null, duration_override_min: null }]);
  const patchLink = (sid, patch) => set('services', f.services.map((l) => (l.service_id === sid ? { ...l, ...patch } : l)));
  const toggleBranch = (id) => {
    const on = f.branches.includes(id);
    setF((o) => ({ ...o, branches: on ? o.branches.filter((x) => x !== id) : [...o.branches, id], schedule: on ? o.schedule.filter((r) => r.branch_id !== id) : o.schedule }));
  };

  async function save() {
    setSaving(true); setErrors({});
    const body = { name: f.name, title: f.title, email: f.email, phone: f.phone, bio: f.bio, photo_id: f.photo_id, color: f.color, wp_user_id: Number(f.wp_user_id) || 0, status: f.status, services: f.services, branches: f.branches, schedule: f.schedule };
    try {
      if (isNew) await api.post('/professionals', body); else await api.put('/professionals/' + pro.id, body);
      toast(isNew ? 'Profesional creado' : 'Cambios guardados'); onDone();
    } catch (e) {
      setErrors(e.fields || {});
      toast(e.message, 'danger');
      if (e.fields && (e.fields.name || e.fields.email)) setTab('profile');
      setSaving(false);
    }
  }
  async function remove() {
    if (!(await confirm({ title: 'Eliminar profesional', message: `¿Eliminar a "${pro.name}"? Si tiene reservas no se podrá eliminar (desactívalo).`, confirmLabel: 'Eliminar', tone: 'danger' }))) return;
    try { await api.del('/professionals/' + pro.id); toast('Profesional eliminado'); onDone(); } catch (e) { toast(e.message, 'danger'); }
  }
  async function connectGoogle() {
    try { const r = await api.post('/integrations/google/connect', { professional_id: pro.id }); window.location.href = r.url; } catch (e) { toast(e.message, 'danger'); }
  }
  async function disconnectGoogle() {
    if (!(await confirm({ title: 'Desconectar Google Calendar', message: 'Se revoca el acceso y se deja de sincronizar. Los eventos ya creados permanecen en Google.', confirmLabel: 'Desconectar', tone: 'danger' }))) return;
    try { await api.post('/integrations/google/disconnect', { account_id: pro.google.id }); toast('Cuenta desconectada'); onDone(); } catch (e) { toast(e.message, 'danger'); }
  }

  const proBranches = lookups.branches.filter((b) => f.branches.includes(b.id));
  const tabs = [{ value: 'profile', label: 'Perfil', icon: 'user' }, { value: 'services', label: 'Servicios', icon: 'services', count: f.services.length }, { value: 'branches', label: 'Sucursales', icon: 'branches', count: f.branches.length }, { value: 'schedule', label: 'Horario', icon: 'clock' }, ...(!isNew ? [{ value: 'time', label: 'Bloqueos', icon: 'lock' }, { value: 'google', label: 'Google', icon: 'calendar' }] : [])];

  return (
    <FormDrawer title={isNew ? 'Nuevo profesional' : pro.name} subtitle={isNew ? 'Completa el perfil y luego asigna servicios y horarios.' : pro.title} width={640} onClose={onClose} onSave={save} onDelete={!isNew ? remove : null} saving={saving} canSave={!!f.name}>
      <div className="bkp-drawer-tabs"><Tabs tabs={tabs} value={tab} onChange={setTab} /></div>

      {tab === 'profile' ? (
        <div className="bkp-form-grid">
          <div className="is-full"><MediaPicker round id={f.photo_id} url={f.photo_url} onChange={(id, url) => setF((o) => ({ ...o, photo_id: id, photo_url: url }))} label="Foto del profesional" /></div>
          <Field label="Nombre" required error={errors.name}><Input value={f.name} onChange={(v) => set('name', v)} placeholder="Dra. Fernanda Soto" /></Field>
          <Field label="Cargo o especialidad"><Input value={f.title} onChange={(v) => set('title', v)} placeholder="Odontóloga general" /></Field>
          <Field label="Correo" error={errors.email} hint="Recibe un aviso de cada reserva asignada."><Input type="email" value={f.email} onChange={(v) => set('email', v)} /></Field>
          <Field label="Teléfono"><Input value={f.phone} onChange={(v) => set('phone', v)} /></Field>
          <Field label="Presentación" className="is-full" hint="Se muestra al elegir profesional."><Textarea value={f.bio || ''} onChange={(v) => set('bio', v)} rows={3} /></Field>
          <Field label="Color en el calendario"><ColorInput value={f.color} onChange={(v) => set('color', v)} /></Field>
          <Field label="Estado"><Select value={f.status} onChange={(v) => set('status', v)} options={[{ value: 'active', label: 'Activo' }, { value: 'inactive', label: 'Inactivo (no recibe reservas)' }]} /></Field>
          <Field label="Usuario de WordPress vinculado" error={errors.wp_user_id} hint="Permite que esta persona entre al panel y vea solo sus reservas (rol Profesional)." className="is-full">
            <Select value={f.wp_user_id || ''} onChange={(v) => set('wp_user_id', v)} placeholder="Sin vincular" options={users.map((u) => ({ value: u.id, label: `${u.name} · ${u.email}` }))} />
          </Field>
        </div>
      ) : null}

      {tab === 'services' ? (
        <div className="bkp-check-list">
          {lookups.services.length === 0 ? <Notice tone="warning" action={<Button size="sm" onClick={() => navigate('services')}>Crear servicio</Button>}>Aún no hay servicios.</Notice> : null}
          {lookups.services.map((s) => {
            const l = linkOf(s.id);
            return (
              <div key={s.id} className={`bkp-check-row${l ? '' : ' is-off'}`}>
                <Checkbox checked={!!l} onChange={() => toggleService(s)} label={<span><b>{s.name}</b> <span className="bkp-muted">· {s.duration_min} min · {money(s.price, s.currency)}</span></span>} />
                {l ? (
                  <>
                    <div className="bkp-mini"><label>Precio propio</label><Input type="number" min="0" value={l.price_override ?? ''} placeholder={String(s.price)} onChange={(v) => patchLink(s.id, { price_override: v === '' ? null : Number(v) })} /></div>
                    <div className="bkp-mini"><label>Duración (min)</label><Input type="number" min="5" step="5" value={l.duration_override_min ?? ''} placeholder={String(s.duration_min)} onChange={(v) => patchLink(s.id, { duration_override_min: v === '' ? null : Number(v) })} /></div>
                  </>
                ) : <><span /><span /></>}
              </div>
            );
          })}
        </div>
      ) : null}

      {tab === 'branches' ? (
        <div className="bkp-check-list">
          {lookups.branches.length === 0 ? <Notice tone="warning" action={<Button size="sm" onClick={() => navigate('branches')}>Crear sucursal</Button>}>Aún no hay sucursales.</Notice> : null}
          {lookups.branches.map((b) => <div className="bkp-check-row" style={{ gridTemplateColumns: '1fr' }} key={b.id}><Checkbox checked={f.branches.includes(b.id)} onChange={() => toggleBranch(b.id)} label={<span><b>{b.name}</b> <span className="bkp-muted">· {b.address || b.city}</span></span>} /></div>)}
        </div>
      ) : null}

      {tab === 'schedule' ? <ScheduleEditor branches={proBranches} value={f.schedule} onChange={(v) => set('schedule', v)} /> : null}

      {tab === 'time' ? (
        <div className="bkp-stack">
          <Notice tone="info">Los bloqueos (vacaciones, feriados, ausencias) se gestionan por fecha. Los horarios bloqueados dejan de ofrecerse de inmediato.</Notice>
          <div><Button icon="lock" onClick={() => setBlocks(true)}>Gestionar bloqueos de {pro.name.split(' ')[0]}</Button></div>
        </div>
      ) : null}

      {tab === 'google' ? (
        <div className="bkp-stack">
          {pro.google ? (
            <div className="bkp-card" style={{ padding: 16 }}>
              <div className="bkp-row bkp-row--between"><div><b>{pro.google.email || 'Cuenta de Google'}</b><div className="bkp-muted bkp-small">Calendario: {pro.google.calendar_id}</div></div>{pro.google.status === 'active' ? <Badge tone="success" dot>Conectada</Badge> : <Badge tone="danger">Requiere reconexión</Badge>}</div>
              {pro.google.last_error ? <Notice tone="danger">{pro.google.last_error}</Notice> : null}
              <div className="bkp-row" style={{ marginTop: 12 }}><Button onClick={connectGoogle}>Reconectar</Button><Button variant="danger-soft" onClick={disconnectGoogle}>Desconectar</Button></div>
            </div>
          ) : (
            <div className="bkp-card" style={{ padding: 20 }}>
              <h4 style={{ fontSize: 15, fontWeight: 650 }}>Conecta el Google Calendar de {pro.name.split(' ')[0]}</h4>
              <p className="bkp-muted" style={{ margin: '6px 0 14px' }}>Cada reserva se crea como evento (con Google Meet en servicios online), y los eventos personales bloquean la disponibilidad automáticamente.</p>
              <Button variant="primary" icon="link" onClick={connectGoogle}>Conectar con Google</Button>
            </div>
          )}
          <Notice tone="info">Necesitas configurar antes el cliente OAuth de Google en <a href="#" onClick={(e) => { e.preventDefault(); navigate('integrations'); }}>Integraciones</a>.</Notice>
        </div>
      ) : null}
      {blocks ? <BlockModal defaults={{ professional_id: pro.id, branch_id: '' }} onClose={() => setBlocks(false)} onChanged={() => {}} /> : null}
    </FormDrawer>
  );
}
