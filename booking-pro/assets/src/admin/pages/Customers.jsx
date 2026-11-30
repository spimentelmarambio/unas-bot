import { useState, useEffect, useMemo } from '../lib/wp';
import { can } from '../lib/wp';
import { api } from '../lib/api';
import { toast, useRoute, setParams } from '../lib/store';
import { money, fmtDate, fmtTime, fmtDateStr, rutFormat, rutValid, num, STATUS } from '../lib/format';
import { Button, Card, PageHead, Input, SearchBox, DataTable, Pagination, EmptyState, Field, Select, Badge, Switch, Textarea, TagInput, Avatar, Notice, Skeleton, Modal, Tabs, Icon, confirm, useAsync } from '../ui/kit';
import FormDrawer from '../ui/FormDrawer';
import { StatusBadge, PayBadge } from '../ui/domain';
import { BookingDrawer } from './Bookings';

const BLANK = { first_name: '', last_name: '', email: '', phone: '', rut: '', tags: [], notes: '', comm_email: true, comm_whatsapp: false, marketing_consent: false };

export default function Customers() {
  const { params } = useRoute();
  const [page, setPage] = useState(1);
  const [creating, setCreating] = useState(false);
  const f = { search: params.search || '', tag: params.tag || '', min_visits: params.min_visits || '', marketing: params.marketing || '', order_by: params.order_by || '' };
  const set = (p) => { setPage(1); setParams(p); };
  const { data, loading, error, reload } = useAsync(() => api.list('/customers', { ...f, page, per_page: 25, order: 'DESC' }), [JSON.stringify(f), page]);
  const tags = useAsync(() => api.get('/customers/tags'), []);
  const rows = data ? data.items : [];

  const cols = [
    { key: 'name', label: 'Cliente', render: (c) => (<div className="bkp-cell-main"><Avatar name={c.name} size={36} /><div><b>{c.name}</b><small>{c.email || c.phone}</small></div></div>) },
    { key: 'rut', label: 'RUT', hideOnMobile: true, render: (c) => c.rut_formatted || '—' },
    { key: 'phone', label: 'Teléfono', hideOnMobile: true, render: (c) => c.phone || '—' },
    { key: 'visits', label: 'Visitas', align: 'right', render: (c) => num(c.visits) },
    { key: 'spent', label: 'Gasto', align: 'right', render: (c) => money(c.total_spent) },
    { key: 'last', label: 'Última reserva', hideOnMobile: true, render: (c) => (c.last_booking_at ? fmtDateStr(c.last_booking_at.slice(0, 10), { day: 'numeric', month: 'short', year: 'numeric' }) : '—') },
    { key: 'tags', label: 'Etiquetas', hideOnMobile: true, render: (c) => <div className="bkp-pill-row">{(c.tags || []).slice(0, 3).map((t) => <Badge key={t} tone="info">{t}</Badge>)}</div> },
  ];

  return (
    <>
      <PageHead
        title="Clientes"
        subtitle="Tu base de pacientes y clientes con su historial y preferencias."
        actions={(<>{can('bkp_export_data') ? <Button icon="download" onClick={() => { window.location.href = api.downloadUrl('/customers/export', f); }}>Exportar CSV</Button> : null}<Button variant="primary" icon="plus" onClick={() => setCreating(true)}>Nuevo cliente</Button></>)}
      />
      <Card flush>
        <div className="bkp-toolbar">
          <SearchBox value={f.search} onChange={(v) => set({ search: v })} placeholder="Nombre, correo, teléfono o RUT" />
          <Select value={f.tag} onChange={(v) => set({ tag: v })} placeholder="Todas las etiquetas" options={(tags.data || []).map((t) => ({ value: t, label: t }))} />
          <Select value={f.min_visits} onChange={(v) => set({ min_visits: v })} placeholder="Cualquier n° de visitas" options={[{ value: 1, label: '1 o más visitas' }, { value: 3, label: '3 o más visitas' }, { value: 5, label: '5 o más visitas' }, { value: 10, label: '10 o más visitas' }]} />
          <Select value={f.marketing} onChange={(v) => set({ marketing: v })} placeholder="Marketing: todos" options={[{ value: 1, label: 'Aceptan comunicaciones' }]} />
          <Select value={f.order_by} onChange={(v) => set({ order_by: v })} placeholder="Orden: más recientes" options={[{ value: 'last_booking_at', label: 'Última reserva' }, { value: 'visits', label: 'Más visitas' }, { value: 'total_spent', label: 'Mayor gasto' }]} />
        </div>
        {error ? <div style={{ padding: 16 }}><Notice tone="danger">{error.message}</Notice></div> : null}
        <DataTable columns={cols} rows={rows} loading={loading} onRowClick={(c) => setParams({ open: c.id })} empty={<EmptyState icon="customers" title="No hay clientes con esos filtros" text="Los clientes se crean solos al reservar, o puedes agregarlos manualmente." action={<Button variant="primary" icon="plus" onClick={() => setCreating(true)}>Nuevo cliente</Button>} />} />
        {data ? <Pagination page={page} pages={data.pages} total={data.total} perPage={25} onChange={setPage} /> : null}
      </Card>
      {params.open ? <CustomerDrawer id={Number(params.open)} onClose={() => setParams({ open: '' })} onChanged={reload} /> : null}
      {creating ? <CustomerForm onClose={() => setCreating(false)} onSaved={(c) => { setCreating(false); reload(); setParams({ open: c.id }); }} /> : null}
    </>
  );
}

function CustomerForm({ customer, onClose, onSaved }) {
  const [f, setF] = useState(customer || BLANK);
  const [errors, setErrors] = useState({});
  const [saving, setSaving] = useState(false);
  const tags = useAsync(() => api.get('/customers/tags'), []);
  const set = (k, v) => setF((o) => ({ ...o, [k]: v }));
  const isNew = !customer;
  const rutBad = f.rut && !rutValid(f.rut);
  async function save() {
    setSaving(true); setErrors({});
    try {
      const body = { first_name: f.first_name, last_name: f.last_name, email: f.email, phone: f.phone, rut: f.rut, tags: f.tags, notes: f.notes, comm_email: f.comm_email, comm_whatsapp: f.comm_whatsapp, marketing_consent: f.marketing_consent };
      const r = isNew ? await api.post('/customers', body) : await api.put('/customers/' + customer.id, body);
      toast(isNew ? 'Cliente creado' : 'Cliente actualizado'); onSaved(r);
    } catch (e) { setErrors(e.fields || {}); toast(e.message, 'danger'); setSaving(false); }
  }
  return (
    <Modal title={isNew ? 'Nuevo cliente' : 'Editar cliente'} size="md" onClose={onClose} dismissable={false} footer={<><Button onClick={onClose}>Cancelar</Button><Button variant="primary" loading={saving} disabled={!f.first_name || rutBad} onClick={save}>Guardar</Button></>}>
      <div className="bkp-form-grid">
        <Field label="Nombre" required error={errors.first_name}><Input value={f.first_name} onChange={(v) => set('first_name', v)} /></Field>
        <Field label="Apellido"><Input value={f.last_name} onChange={(v) => set('last_name', v)} /></Field>
        <Field label="Correo" error={errors.email}><Input type="email" value={f.email} onChange={(v) => set('email', v)} /></Field>
        <Field label="Teléfono" error={errors.phone}><Input value={f.phone} onChange={(v) => set('phone', v)} placeholder="+56 9 1234 5678" /></Field>
        <Field label="RUT" error={errors.rut || (rutBad ? 'El dígito verificador no coincide.' : '')} hint="Se valida con módulo 11 y se guarda normalizado."><Input value={f.rut} onChange={(v) => set('rut', v)} onBlur={() => f.rut && rutValid(f.rut) && set('rut', rutFormat(f.rut))} placeholder="12.345.678-5" /></Field>
        <Field label="Etiquetas"><TagInput value={f.tags} onChange={(v) => set('tags', v)} suggestions={tags.data || []} placeholder="VIP, Ortodoncia…" /></Field>
        <Field label="Observaciones" className="is-full"><Textarea value={f.notes || ''} onChange={(v) => set('notes', v)} rows={3} placeholder="Alergias, preferencias, comentarios internos…" /></Field>
        <div className="is-full"><span className="bkp-form-section">Preferencias de comunicación</span></div>
        <div className="is-full bkp-stack bkp-stack--sm">
          <Switch checked={!!f.comm_email} onChange={(v) => set('comm_email', v)} label="Recordatorios por correo" />
          <Switch checked={!!f.comm_whatsapp} onChange={(v) => set('comm_whatsapp', v)} label="Mensajes por WhatsApp" hint="Solo si el cliente dio su consentimiento (requisito de Meta)." />
          <Switch checked={!!f.marketing_consent} onChange={(v) => set('marketing_consent', v)} label="Acepta novedades y promociones" />
        </div>
      </div>
    </Modal>
  );
}

function CustomerDrawer({ id, onClose, onChanged }) {
  const { data, loading, error, reload } = useAsync(() => api.get('/customers/' + id), [id]);
  const [editing, setEditing] = useState(false);
  const [booking, setBooking] = useState(null);
  const [tab, setTab] = useState('history');
  const c = data && data.customer;

  async function anonymize() {
    if (!(await confirm({ title: 'Anonimizar cliente', message: 'Se borrarán su nombre, RUT, correo, teléfono y notas. Las reservas y pagos se conservan sin datos personales (obligación contable). Esta acción no se puede deshacer.', confirmLabel: 'Anonimizar', tone: 'danger', requireText: 'ANONIMIZAR' }))) return;
    try { await api.del('/customers/' + id); toast('Cliente anonimizado'); onChanged(); onClose(); } catch (e) { toast(e.message, 'danger'); }
  }
  const nextBooking = data && data.bookings.find((b) => ['pending', 'confirmed'].includes(b.status) && b.start_ts * 1000 > Date.now());

  return (
    <>
      <FormDrawerShell title={c ? c.name : 'Cliente'} subtitle={c ? [c.rut_formatted && `RUT ${c.rut_formatted}`, c.email].filter(Boolean).join(' · ') : ''} onClose={onClose} actions={c ? <Button size="sm" icon="edit" onClick={() => setEditing(true)}>Editar</Button> : null}>
        {error ? <Notice tone="danger">{error.message}</Notice> : null}
        {!c ? <div className="bkp-stack"><Skeleton h={22} w="40%" /><Skeleton h={100} r={12} /></div> : (
          <>
            <div className="bkp-grid bkp-grid--3" style={{ gridTemplateColumns: 'repeat(3, minmax(0, 1fr))', marginBottom: 18 }}>
              <div className="bkp-stat"><span className="bkp-stat__label">Visitas</span><div className="bkp-stat__value" style={{ fontSize: 24 }}>{num(c.visits)}</div></div>
              <div className="bkp-stat"><span className="bkp-stat__label">Gasto total</span><div className="bkp-stat__value" style={{ fontSize: 24 }}>{money(c.total_spent)}</div></div>
              <div className="bkp-stat"><span className="bkp-stat__label">Próxima cita</span><div className="bkp-stat__value" style={{ fontSize: 17, marginTop: 14 }}>{nextBooking ? fmtDate(nextBooking.start_ts, nextBooking.timezone, { day: 'numeric', month: 'short' }) : '—'}</div></div>
            </div>
            <div className="bkp-row bkp-row--wrap" style={{ gap: 14, marginBottom: 14 }}>
              {c.email ? <a className="bkp-row" style={{ gap: 6 }} href={`mailto:${c.email}`}><Icon name="mail" size={15} />{c.email}</a> : null}
              {c.phone ? <a className="bkp-row" style={{ gap: 6 }} href={`tel:${c.phone}`}><Icon name="phone" size={15} />{c.phone}</a> : null}
              {c.phone ? <a href={`https://wa.me/${c.phone.replace(/\D/g, '')}`} target="_blank" rel="noopener noreferrer">WhatsApp</a> : null}
            </div>
            <div className="bkp-pill-row" style={{ marginBottom: 14 }}>
              {(c.tags || []).map((t) => <Badge key={t} tone="info">{t}</Badge>)}
              <Badge tone={c.comm_email ? 'success' : 'neutral'}>Correo {c.comm_email ? 'sí' : 'no'}</Badge>
              <Badge tone={c.comm_whatsapp ? 'success' : 'neutral'}>WhatsApp {c.comm_whatsapp ? 'sí' : 'no'}</Badge>
              <Badge tone={c.marketing_consent ? 'success' : 'neutral'}>Marketing {c.marketing_consent ? 'sí' : 'no'}</Badge>
            </div>
            {c.notes ? <Notice tone="info" title="Observaciones">{c.notes}</Notice> : null}
            <div style={{ marginTop: 20 }}><Tabs tabs={[{ value: 'history', label: 'Reservas', count: data.bookings.length }, { value: 'payments', label: 'Pagos', count: data.payments.length }, { value: 'privacy', label: 'Privacidad' }]} value={tab} onChange={setTab} /></div>
            {tab === 'history' ? (
              data.bookings.length === 0 ? <p className="bkp-muted">Sin reservas todavía.</p> : (
                <div className="bkp-stack bkp-stack--sm">
                  {data.bookings.map((b) => (
                    <div key={b.id} className="bkp-card bkp-upnext__item" style={{ borderTop: 0, cursor: 'pointer' }} onClick={() => setBooking(b.id)} role="button" tabIndex={0} onKeyDown={(e) => e.key === 'Enter' && setBooking(b.id)}>
                      <div className="bkp-upnext__time"><b>{fmtDate(b.start_ts, b.timezone, { day: 'numeric' })}</b><small>{fmtDate(b.start_ts, b.timezone, { month: 'short', year: '2-digit' })}</small></div>
                      <span className="bkp-upnext__bar" style={{ background: b.service_color }} />
                      <div className="bkp-upnext__main"><b>{b.service_name}</b><small>{fmtTime(b.start_ts, b.timezone)} · {b.professional_name}</small></div>
                      <div style={{ textAlign: 'right' }}><StatusBadge status={b.status} /><div className="bkp-small bkp-muted" style={{ marginTop: 4 }}>{money(b.total, b.currency)}</div></div>
                    </div>
                  ))}
                </div>
              )
            ) : null}
            {tab === 'payments' ? (
              data.payments.length === 0 ? <p className="bkp-muted">Sin pagos registrados.</p> : (
                <div className="bkp-stack bkp-stack--sm">
                  {data.payments.map((p) => (
                    <div key={p.id} className="bkp-card" style={{ padding: '10px 14px' }}>
                      <div className="bkp-row bkp-row--between"><div><b>{p.service_name}</b><div className="bkp-muted bkp-small">{p.booking_code} · {p.gateway === 'webpay' ? 'Webpay' : p.gateway}{p.authorization_code ? ` · Aut. ${p.authorization_code}` : ''}</div></div><div style={{ textAlign: 'right' }}><b>{p.kind === 'refund' ? '−' : ''}{money(p.amount, p.currency)}</b><div><Badge tone={p.status === 'paid' ? 'success' : p.status === 'failed' ? 'danger' : 'neutral'}>{p.kind === 'refund' ? 'Reembolso' : p.status === 'paid' ? 'Aprobado' : p.status === 'failed' ? 'Rechazado' : p.status}</Badge></div></div></div>
                    </div>
                  ))}
                </div>
              )
            ) : null}
            {tab === 'privacy' ? (
              <div className="bkp-stack">
                <KVLine k="Consentimiento de datos" v={c.consent_at ? `Otorgado el ${c.consent_at} UTC (versión ${c.consent_version || '1'})` : 'No registrado (cliente creado manualmente)'} />
                <KVLine k="Cliente desde" v={`${c.created_at} UTC`} />
                <Notice tone="info" title="Derechos del titular">Para atender solicitudes de acceso, rectificación o supresión: edita la ficha, exporta los datos desde Herramientas → Exportar datos personales de WordPress, o anonimiza al cliente. Las reservas y pagos se conservan sin datos personales por obligaciones contables.</Notice>
                {can('bkp_manage_customers') ? <div><Button variant="danger-soft" icon="trash" onClick={anonymize}>Anonimizar cliente</Button></div> : null}
              </div>
            ) : null}
          </>
        )}
      </FormDrawerShell>
      {editing && c ? <CustomerForm customer={c} onClose={() => setEditing(false)} onSaved={() => { setEditing(false); reload(); onChanged(); }} /> : null}
      {booking ? <BookingDrawer id={booking} onClose={() => setBooking(null)} onChanged={() => { reload(); onChanged(); }} /> : null}
    </>
  );
}

function KVLine({ k, v }) {
  return <div><div className="bkp-muted bkp-small">{k}</div><div style={{ fontWeight: 500 }}>{v}</div></div>;
}

import { Drawer } from '../ui/kit';
function FormDrawerShell({ title, subtitle, onClose, actions, children }) {
  return <Drawer title={title} subtitle={subtitle} onClose={onClose} width={600} actions={actions}>{children}</Drawer>;
}
