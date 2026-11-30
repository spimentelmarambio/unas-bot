import { useState, useRef, useMemo, useEffect } from '../lib/wp';
import { api } from '../lib/api';
import { toast } from '../lib/store';
import { useSettings } from '../lib/settings';
import { fmtDateTimeShort } from '../lib/format';
import { Button, Card, PageHead, Input, Field, Textarea, Switch, Badge, Notice, Skeleton, Tabs, EmptyState, DataTable, Pagination, Select, SearchBox, Icon, confirm, useAsync, cx } from '../ui/kit';
import SField from '../ui/SField';

const SAMPLE = {
  business_name: 'Clínica Dental Sonríe', business_phone: '+56 2 2345 6789', business_email: 'contacto@clinica.cl', customer_name: 'Camila Rojas', customer_first_name: 'Camila', customer_email: 'camila@correo.cl', customer_phone: '+56 9 1234 5678',
  booking_code: 'AB12CD34EF', service_name: 'Limpieza dental', professional_name: 'Dra. Fernanda Soto', branch_name: 'Providencia', branch_address: 'Av. Providencia 1234, Santiago', date: 'martes 3 de diciembre de 2030', time: '10:30', end_time: '11:15', duration: '45', participants: '1',
  price_total: '$35.000', price_paid: '$10.500', price_pending: '$24.500', payment_status: 'Abonada', manage_url: '#', ics_url: '#', receipt_url: '#', map_url: '#', meeting_url: '#', cancel_reason: 'Motivo: cambio de planes', policy_text: 'Puedes cancelar gratis hasta 24 horas antes.', notes: '',
  meeting_block: '', location_block: '<p style="margin:14px 0;">📍 <strong>Providencia</strong><br>Av. Providencia 1234, Santiago</p>',
};
const RAW = ['meeting_block', 'location_block'];
const esc = (s) => String(s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const render = (t, html) => t.replace(/\{\{\s*([a-z_]+)\s*\}\}/g, (m, k) => (html ? (RAW.includes(k) ? SAMPLE[k] || '' : esc(SAMPLE[k] || '')) : (SAMPLE[k] || '').replace(/<[^>]+>/g, '')));

const STATUS = { sent: ['Enviado', 'success'], pending: ['Programado', 'info'], sending: ['Enviando', 'info'], failed: ['Falló', 'danger'], cancelled: ['Cancelado', 'neutral'] };

export default function Automations() {
  const [tab, setTab] = useState('templates');
  return (
    <>
      <PageHead title="Automatizaciones" subtitle="Correos y avisos automáticos: confirmaciones, recordatorios, cambios y pagos." />
      <Tabs value={tab} onChange={setTab} tabs={[{ value: 'templates', label: 'Plantillas', icon: 'mail' }, { value: 'rules', label: 'Recordatorios y remitente', icon: 'clock' }, { value: 'log', label: 'Registro de envíos', icon: 'history' }]} />
      {tab === 'templates' ? <Templates /> : tab === 'rules' ? <Rules /> : <Log />}
    </>
  );
}

function Templates() {
  const { data, loading, reload } = useAsync(() => api.get('/templates'), []);
  const [key, setKey] = useState('');
  const list = data ? data.templates : [];
  const cur = list.find((t) => t.key === key) || list[0];
  if (loading && !data) return <Skeleton h={420} r={14} />;
  return (
    <div className="bkp-split">
      <Card flush title="Plantillas">
        <ul className="bkp-list">
          {list.map((t) => (
            <li key={t.key}><button className={cx(cur && cur.key === t.key && 'is-active')} onClick={() => setKey(t.key)}>
              <Icon name={t.audience === 'customer' ? 'user' : 'users'} size={17} />
              <span style={{ flex: 1 }}>{t.label}</span>
              {!t.enabled ? <Badge>Apagada</Badge> : t.customized ? <Badge tone="info">Editada</Badge> : null}
            </button></li>
          ))}
        </ul>
      </Card>
      {cur ? <Editor key={cur.key} tpl={cur} variables={data.variables} onSaved={reload} /> : null}
    </div>
  );
}

function Editor({ tpl, variables, onSaved }) {
  const [f, setF] = useState({ subject: tpl.subject, body: tpl.body, enabled: tpl.enabled });
  const [saving, setSaving] = useState(false);
  const [to, setTo] = useState(window.BKP.user.email || '');
  const [sending, setSending] = useState(false);
  const ta = useRef(null);
  const dirty = f.subject !== tpl.subject || f.body !== tpl.body || f.enabled !== tpl.enabled;
  const set = (k, v) => setF((o) => ({ ...o, [k]: v }));

  function insert(v) {
    const el = ta.current;
    const text = `{{${v}}}`;
    if (!el) { set('body', f.body + text); return; }
    const s = el.selectionStart;
    const e = el.selectionEnd;
    set('body', f.body.slice(0, s) + text + f.body.slice(e));
    setTimeout(() => { el.focus(); el.selectionStart = el.selectionEnd = s + text.length; }, 0);
  }
  async function save() {
    setSaving(true);
    try { await api.put('/templates/' + tpl.key, f); toast('Plantilla guardada'); onSaved(); } catch (e) { toast(e.message, 'danger'); } finally { setSaving(false); }
  }
  async function reset() {
    if (!(await confirm({ title: 'Restaurar plantilla', message: 'Se volverá al texto original del plugin.', confirmLabel: 'Restaurar' }))) return;
    await api.del('/templates/' + tpl.key); toast('Plantilla restaurada'); onSaved();
  }
  async function test() {
    setSending(true);
    try {
      if (dirty) await api.put('/templates/' + tpl.key, f);
      const r = await api.post(`/templates/${tpl.key}/test`, { to });
      toast(r.message, r.ok ? 'success' : 'danger');
    } catch (e) { toast(e.message, 'danger'); } finally { setSending(false); }
  }
  const previewDoc = useMemo(() => `<!doctype html><meta charset="utf-8"><body style="margin:0;padding:18px;background:#F6F8FB;font-family:-apple-system,Segoe UI,Roboto,sans-serif"><div style="max-width:560px;margin:auto;background:#fff;border:1px solid #E6EAF1;border-radius:14px;overflow:hidden"><div style="background:#0B2A5B;border-bottom:3px solid #14B8A6;padding:20px 26px;color:#fff;font-weight:700;font-size:18px">Clínica Dental Sonríe</div><div style="padding:26px;font-size:15px;line-height:1.6;color:#0B1B3A">${render(f.body, true)}</div></div></body>`, [f.body]);

  return (
    <div className="bkp-stack">
      <Card title={tpl.label} subtitle={tpl.audience === 'customer' ? 'Se envía al cliente.' : 'Se envía al administrador y al profesional asignado.'} actions={<Switch checked={f.enabled} onChange={(v) => set('enabled', v)} label={f.enabled ? 'Activa' : 'Apagada'} />}>
        <div className="bkp-stack">
          <Field label="Asunto"><Input value={f.subject} onChange={(v) => set('subject', v)} /></Field>
          <Field label="Mensaje (HTML permitido)">
            <textarea ref={ta} className="bkp-input bkp-textarea bkp-mono" rows={12} value={f.body} onChange={(e) => set('body', e.target.value)} spellCheck={false} />
          </Field>
          <div><div className="bkp-field__label" style={{ marginBottom: 8 }}>Variables dinámicas <span className="bkp-muted" style={{ fontWeight: 400 }}>· haz clic para insertar</span></div>
            <div className="bkp-vars">{variables.map((v) => <button key={v.key} type="button" title={v.label} onClick={() => insert(v.key)}>{`{{${v.key}}}`}</button>)}</div>
          </div>
          <div className="bkp-row bkp-row--wrap" style={{ gap: 10 }}>
            <Button variant="primary" loading={saving} disabled={!dirty} onClick={save}>Guardar plantilla</Button>
            {tpl.customized ? <Button variant="ghost" onClick={reset}>Restaurar original</Button> : null}
            <span className="bkp-spacer" />
            <Input type="email" value={to} onChange={setTo} placeholder="Enviar prueba a…" style={{ width: 230 }} aria-label="Correo de prueba" />
            <Button icon="mail" loading={sending} disabled={!to} onClick={test}>Enviar prueba</Button>
          </div>
        </div>
      </Card>
      <Card title="Vista previa" subtitle="Con datos de ejemplo. El envío real usa los datos de cada reserva.">
        <div className="bkp-muted bkp-small" style={{ marginBottom: 8 }}><b>Asunto:</b> {render(f.subject, false)}</div>
        <iframe className="bkp-iframe" title="Vista previa del correo" sandbox="" srcDoc={previewDoc} style={{ minHeight: 420 }} />
      </Card>
    </div>
  );
}

function Rules() {
  const s = useSettings();
  const [hours, setHours] = useState('');
  if (s.loading && !s.data) return <Skeleton h={300} r={14} />;
  const reminders = (s.value('notifications.reminders') || []);
  const add = () => { const n = Number(hours); if (n > 0 && !reminders.includes(n)) { s.set('notifications.reminders', [...reminders, n].sort((a, b) => b - a)); } setHours(''); };
  const label = (h) => (h % 24 === 0 && h >= 24 ? `${h / 24} ${h === 24 ? 'día' : 'días'} antes` : `${h} ${h === 1 ? 'hora' : 'horas'} antes`);
  return (
    <div className="bkp-stack">
      <Card title="Recordatorios" subtitle="Se envían automáticamente a los clientes con reserva confirmada. Si cambias la hora de la cita, se reprograman solos.">
        <div className="bkp-stack">
          <div className="bkp-pill-row">{reminders.length === 0 ? <span className="bkp-muted">Sin recordatorios.</span> : reminders.map((hr) => (<span key={hr} className="bkp-chip">{label(hr)}<button type="button" aria-label="Quitar" onClick={() => s.set('notifications.reminders', reminders.filter((x) => x !== hr))}>×</button></span>))}</div>
          <div className="bkp-row" style={{ maxWidth: 380 }}><Input type="number" min="1" max="336" value={hours} onChange={setHours} placeholder="Horas antes de la cita (ej: 24)" onKeyDown={(e) => e.key === 'Enter' && add()} /><Button icon="plus" onClick={add}>Agregar</Button></div>
          <p className="bkp-muted bkp-small">Los recordatorios cuyo momento ya pasó al reservar (p. ej. «24 h antes» para una cita de mañana temprano) se omiten.</p>
        </div>
      </Card>
      <Card title="Avisos internos">
        <div className="bkp-stack">
          <SField s={s} k="notifications.notify_admin" type="switch" label="Avisar al administrador de cada reserva nueva, cambio o cancelación" />
          <SField s={s} k="notifications.admin_email" type="email" label="Correo del administrador" />
          <SField s={s} k="notifications.notify_professional" type="switch" label="Avisar al profesional asignado" hint="Usa el correo de la ficha del profesional." />
        </div>
      </Card>
      <Card title="Remitente y pie">
        <div className="bkp-form-grid">
          <SField s={s} k="notifications.from_name" label="Nombre del remitente" />
          <SField s={s} k="notifications.from_email" type="email" label="Correo del remitente" hint="Usa un correo de tu propio dominio para mejor entrega (SPF/DKIM)." />
          <SField s={s} k="notifications.reply_to" type="email" label="Responder a" className="is-full" />
          <SField s={s} k="notifications.footer" type="textarea" label="Texto al pie de los correos" className="is-full" rows={2} />
        </div>
      </Card>
      <Notice tone="info" title="WhatsApp Business">Para enviar confirmaciones y recordatorios por WhatsApp configura la API en Integraciones. Meta solo permite mensajes con plantillas aprobadas y clientes que dieron su consentimiento.</Notice>
      {s.dirty ? <div className="bkp-savebar"><span>Tienes cambios sin guardar</span><div className="bkp-row"><Button onClick={s.reset}>Descartar</Button><Button variant="accent" loading={s.saving} onClick={() => s.save()}>Guardar cambios</Button></div></div> : null}
    </div>
  );
}

function Log() {
  const [page, setPage] = useState(1);
  const [f, setF] = useState({ status: '', channel: '', search: '' });
  const { data, loading, reload } = useAsync(() => api.list('/notifications', { ...f, page, per_page: 25 }), [JSON.stringify(f), page]);
  const rows = data ? data.items : [];
  const toTs = (s) => Math.floor(new Date((s || '').replace(' ', 'T') + 'Z').getTime() / 1000);
  async function retry(n) { try { await api.post(`/notifications/${n.id}/retry`); toast('Reintentando envío'); reload(); } catch (e) { toast(e.message, 'danger'); } }
  const cols = [
    { key: 'when', label: 'Programado', render: (n) => <span className="bkp-tnum">{fmtDateTimeShort(toTs(n.sent_at || n.scheduled_at))}</span> },
    { key: 'tpl', label: 'Mensaje', render: (n) => (<div><b>{n.template_label}</b><small className="bkp-muted" style={{ display: 'block' }}>{n.subject}</small></div>) },
    { key: 'to', label: 'Destinatario', hideOnMobile: true, render: (n) => (<span>{n.channel === 'whatsapp' ? <Badge tone="success">WhatsApp</Badge> : null} {n.recipient}</span>) },
    { key: 'st', label: 'Estado', render: (n) => (<div><Badge tone={STATUS[n.status][1]} dot>{STATUS[n.status][0]}</Badge>{n.last_error ? <small className="bkp-muted" style={{ display: 'block', maxWidth: 260 }}>{n.last_error}</small> : null}</div>) },
    { key: 'act', label: '', align: 'right', render: (n) => (['failed', 'cancelled'].includes(n.status) ? <Button size="sm" onClick={() => retry(n)}>Reintentar</Button> : null) },
  ];
  return (
    <Card flush>
      <div className="bkp-toolbar">
        <SearchBox value={f.search} onChange={(v) => { setPage(1); setF({ ...f, search: v }); }} placeholder="Destinatario o asunto" />
        <Select value={f.status} onChange={(v) => { setPage(1); setF({ ...f, status: v }); }} placeholder="Todos los estados" options={Object.entries(STATUS).map(([value, [label]]) => ({ value, label }))} />
        <Select value={f.channel} onChange={(v) => { setPage(1); setF({ ...f, channel: v }); }} placeholder="Todos los canales" options={[{ value: 'email', label: 'Correo' }, { value: 'whatsapp', label: 'WhatsApp' }]} />
        <Button icon="refresh" onClick={reload}>Actualizar</Button>
      </div>
      <DataTable columns={cols} rows={rows} loading={loading} empty={<EmptyState icon="mail" title="Aún no hay envíos" text="Cuando se confirme una reserva verás aquí cada correo, su estado y los reintentos." />} />
      {data ? <Pagination page={page} pages={data.pages} total={data.total} perPage={25} onChange={setPage} /> : null}
    </Card>
  );
}
