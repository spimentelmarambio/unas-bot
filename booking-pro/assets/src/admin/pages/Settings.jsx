import { useState, useEffect, useMemo } from '../lib/wp';
import { can, BKP } from '../lib/wp';
import { api } from '../lib/api';
import { toast, useRoute, setParams, navigate } from '../lib/store';
import { useSettings } from '../lib/settings';
import { fmtDateTimeShort, money } from '../lib/format';
import { Button, Card, PageHead, Field, Input, Select, Switch, Badge, Notice, Skeleton, Tabs, MediaPicker, Modal, Checkbox, DataTable, Pagination, EmptyState, Icon, copyText, confirm, useAsync } from '../ui/kit';
import SField from '../ui/SField';

export default function SettingsPage() {
  const { params } = useRoute();
  const tab = params.tab || 'business';
  const s = useSettings();
  const tabs = [
    { value: 'business', label: 'Negocio', icon: 'branches' },
    { value: 'booking', label: 'Reservas', icon: 'calendar' },
    { value: 'payments', label: 'Pagos', icon: 'payments' },
    { value: 'policy', label: 'Cancelaciones', icon: 'undo' },
    { value: 'form', label: 'Formulario', icon: 'sparkle' },
    ...(can('bkp_manage_roles') ? [{ value: 'roles', label: 'Roles y equipo', icon: 'shield' }] : []),
    ...(can('bkp_view_audit') ? [{ value: 'audit', label: 'Auditoría', icon: 'history' }] : []),
    { value: 'system', label: 'Sistema y privacidad', icon: 'lock' },
  ];
  const setTab = (t) => setParams({ tab: t });
  const needsSettings = !['roles', 'audit'].includes(tab);
  return (
    <>
      <PageHead title="Configuración" subtitle="Ajustes generales del negocio, del formulario y del equipo." />
      <Tabs tabs={tabs} value={tab} onChange={setTab} />
      {needsSettings && s.loading && !s.data ? <Skeleton h={320} r={14} /> : null}
      {tab === 'business' && s.data ? <BusinessTab s={s} /> : null}
      {tab === 'booking' && s.data ? <BookingTab s={s} /> : null}
      {tab === 'payments' && s.data ? <PaymentsTab s={s} /> : null}
      {tab === 'policy' && s.data ? <PolicyTab s={s} /> : null}
      {tab === 'form' && s.data ? <FormTab s={s} /> : null}
      {tab === 'system' && s.data ? <SystemTab s={s} /> : null}
      {tab === 'roles' ? <RolesTab /> : null}
      {tab === 'audit' ? <AuditTab /> : null}
      {needsSettings && s.dirty ? <div className="bkp-savebar"><span>Tienes cambios sin guardar</span><div className="bkp-row"><Button onClick={s.reset}>Descartar</Button><Button variant="accent" loading={s.saving} onClick={() => s.save()}>Guardar cambios</Button></div></div> : null}
    </>
  );
}

export function BusinessFields({ s }) {
  const [logoUrl, setLogoUrl] = useState('');
  return (
    <div className="bkp-form-grid">
      <SField s={s} k="business.name" label="Nombre comercial" hint="Aparece en el formulario y en los correos." />
      <SField s={s} k="business.legal_name" label="Razón social" />
      <SField s={s} k="business.tax_id" label="RUT de la empresa" placeholder="76.123.456-7" hint="Se muestra en los comprobantes de pago." />
      <SField s={s} k="business.industry" label="Rubro" placeholder="Clínica dental, barbería, centro de estética…" />
      <SField s={s} k="business.email" type="email" label="Correo de contacto" />
      <SField s={s} k="business.phone" label="Teléfono" />
      <SField s={s} k="business.address" label="Dirección" className="is-full" />
      <div className="is-full"><div className="bkp-field__label" style={{ marginBottom: 8 }}>Logo (se usa en los correos)</div><MediaPicker id={s.value('business.logo_id')} url={logoUrl} onChange={(id, url) => { s.set('business.logo_id', id); setLogoUrl(url); }} label="Elegir logo" /></div>
    </div>
  );
}

function BusinessTab({ s }) { return <Card title="Información del negocio"><BusinessFields s={s} /></Card>; }

function BookingTab({ s }) {
  const [busy, setBusy] = useState(false);
  async function createPages() {
    setBusy(true);
    try { const r = await api.post('/setup/pages'); toast('Páginas creadas'); s.reload(); window.open(r.booking_page.url, '_blank'); } catch (e) { toast(e.message, 'danger'); } finally { setBusy(false); }
  }
  const pages = s.pages.map((p) => ({ value: p.id, label: p.title }));
  return (
    <div className="bkp-stack">
      <Card title="Disponibilidad">
        <div className="bkp-form-grid">
          <SField s={s} k="general.slot_interval" type="number" min={5} max={240} step={5} label="Intervalo entre horarios" suffix="minutos" hint="Cada cuánto se ofrece un horario (15 = 9:00, 9:15, 9:30…)." />
          <SField s={s} k="general.min_notice_hours" type="number" min={0} label="Anticipación mínima" suffix="horas" hint="Los clientes no pueden reservar con menos tiempo." />
          <SField s={s} k="general.max_advance_days" type="number" min={1} max={730} label="Anticipación máxima" suffix="días" />
          <SField s={s} k="general.assignment" type="select" label="Asignación automática de profesional" options={[{ value: 'least_busy', label: 'Quien tenga menos reservas ese día' }, { value: 'round_robin', label: 'Por turnos (rotativa)' }, { value: 'first', label: 'Según el orden de la lista' }]} />
        </div>
      </Card>
      <Card title="Confirmación">
        <div className="bkp-stack">
          <SField s={s} k="general.auto_confirm" type="switch" label="Confirmar reservas automáticamente" hint="Si lo apagas, cada reserva queda «Pendiente» hasta que la apruebes." />
          <div className="bkp-form-grid">
            <SField s={s} k="general.hold_minutes" type="number" min={5} max={120} label="Retención de horario durante el pago" suffix="minutos" hint="Un horario queda reservado mientras el cliente paga; si no paga, se libera." />
            <SField s={s} k="general.currency" type="select" label="Moneda por defecto" options={[{ value: 'CLP', label: 'Peso chileno (CLP)' }, { value: 'USD', label: 'Dólar (USD)' }, { value: 'EUR', label: 'Euro (EUR)' }]} hint="Webpay Plus solo cobra en CLP." />
          </div>
        </div>
      </Card>
      <Card title="Páginas del sitio" subtitle="El formulario se inserta con el shortcode [booking_pro], el bloque «Booking Pro · Reservas» de Gutenberg o el widget de Elementor.">
        <div className="bkp-form-grid">
          <SField s={s} k="general.booking_page_id" type="select" label="Página del formulario de reservas" options={[{ value: 0, label: '— Elegir —' }, ...pages]} hint="A ella vuelve el cliente tras pagar con Webpay." />
          <SField s={s} k="general.manage_page_id" type="select" label="Página «Gestionar mi reserva»" options={[{ value: 0, label: '— Elegir —' }, ...pages]} hint="Con el shortcode [booking_pro_manage]. Los correos enlazan aquí." />
          <div className="is-full bkp-row bkp-row--wrap"><Button icon="plus" loading={busy} onClick={createPages}>Crear las páginas automáticamente</Button><span className="bkp-muted bkp-small">Crea «Reservar hora» y «Gestionar mi reserva» con sus shortcodes.</span></div>
        </div>
      </Card>
    </div>
  );
}

export function PaymentRulesFields({ s }) {
  const mode = s.value('payments.mode');
  const dep = s.value('payments.deposit_type');
  return (
    <div className="bkp-form-grid">
      <SField s={s} k="payments.mode" type="select" label="Pago online" className="is-full" options={[{ value: 'none', label: 'Desactivado: se paga en el local' }, { value: 'optional', label: 'Opcional: el cliente elige pagar ahora o en el local' }, { value: 'required', label: 'Obligatorio: la reserva se confirma al pagar' }]} />
      {mode !== 'none' ? (
        <>
          <SField s={s} k="payments.deposit_type" type="select" label="Tipo de cobro inicial" options={[{ value: 'none', label: 'Pago del total' }, { value: 'percent', label: 'Abono porcentual' }, { value: 'fixed', label: 'Abono de monto fijo' }]} />
          {dep !== 'none' ? <SField s={s} k="payments.deposit_value" type="number" min={0} step={dep === 'percent' ? 1 : 500} label={dep === 'percent' ? 'Porcentaje de anticipo' : 'Monto del abono'} suffix={dep === 'percent' ? '%' : 'CLP'} hint="Se calcula en el servidor sobre el total con descuentos." /> : <div />}
          {dep !== 'none' ? <div className="is-full"><SField s={s} k="payments.allow_full" type="switch" label="Permitir que el cliente pague el total en lugar del abono" /></div> : null}
        </>
      ) : null}
      <div className="is-full"><Notice tone={mode === 'none' ? 'info' : 'warning'} title="Pasarela: Webpay Plus (Transbank)">Configura las credenciales y el ambiente (pruebas/producción) en <a href="#" onClick={(e) => { e.preventDefault(); navigate('integrations'); }}>Integraciones</a>. Cada servicio puede sobrescribir estas reglas en su ficha.</Notice></div>
    </div>
  );
}
function PaymentsTab({ s }) { return <Card title="Reglas de pago"><PaymentRulesFields s={s} /></Card>; }

function PolicyTab({ s }) {
  return (
    <Card title="Política de cancelación y reprogramación" subtitle="Se aplica a lo que hacen los clientes desde su enlace. Tu equipo siempre puede cancelar o reprogramar.">
      <div className="bkp-stack">
        <div className="bkp-form-grid">
          <div className="bkp-stack bkp-stack--sm"><SField s={s} k="policy.allow_cancel" type="switch" label="Permitir que el cliente cancele" /><SField s={s} k="policy.cancel_hours" type="number" min={0} label="Hasta cuántas horas antes" suffix="horas" /></div>
          <div className="bkp-stack bkp-stack--sm"><SField s={s} k="policy.allow_reschedule" type="switch" label="Permitir que el cliente reprograme" /><SField s={s} k="policy.reschedule_hours" type="number" min={0} label="Hasta cuántas horas antes" suffix="horas" /></div>
        </div>
        <SField s={s} k="policy.refund_mode" type="select" label="Reembolso cuando el cliente cancela a tiempo" options={[{ value: 'manual', label: 'Manual: la reserva queda marcada para que tú decidas' }, { value: 'auto', label: 'Automático: se devuelve todo lo pagado por Webpay' }, { value: 'none', label: 'Sin reembolso (el abono no es devolvible)' }]} />
        <SField s={s} k="policy.text" type="textarea" rows={3} label="Texto de la política" hint="Se muestra en el formulario, en la confirmación y en los correos ({{policy_text}})." />
      </div>
    </Card>
  );
}

function FormTab({ s }) {
  const primary = s.value('form.primary_color');
  const accent = s.value('form.accent_color');
  return (
    <div className="bkp-grid bkp-grid--main">
      <div className="bkp-stack">
        <Card title="Pasos y campos">
          <div className="bkp-stack">
            <SField s={s} k="form.show_professional_step" type="switch" label="Dejar elegir al profesional" />
            <SField s={s} k="form.allow_any_professional" type="switch" label="Ofrecer «cualquier profesional» (asignación automática)" />
            <SField s={s} k="form.show_prices" type="switch" label="Mostrar precios" />
            <SField s={s} k="form.show_photos" type="switch" label="Mostrar fotografías de profesionales y servicios" />
            <SField s={s} k="form.ask_rut" type="switch" label="Pedir RUT" hint="Es opcional por ley de minimización de datos: pídelo solo si lo necesitas." />
            <SField s={s} k="form.require_rut" type="switch" label="RUT obligatorio" />
            <SField s={s} k="form.require_phone" type="switch" label="Teléfono obligatorio" />
            <SField s={s} k="form.show_notes" type="switch" label="Campo de comentarios" />
          </div>
        </Card>
        <Card title="Textos y consentimiento">
          <div className="bkp-form-grid">
            <SField s={s} k="form.title" label="Título" className="is-full" />
            <SField s={s} k="form.subtitle" label="Subtítulo" className="is-full" />
            <SField s={s} k="form.success_message" type="textarea" rows={2} label="Mensaje tras reservar (opcional)" className="is-full" />
            <SField s={s} k="form.consent_text" type="textarea" rows={2} label="Texto del consentimiento de datos personales" className="is-full" hint="El cliente debe aceptarlo para reservar. Se registra fecha y versión." />
            <SField s={s} k="form.privacy_url" type="url" label="Enlace a la política de privacidad" />
            <SField s={s} k="form.terms_url" type="url" label="Enlace a términos y condiciones" />
          </div>
        </Card>
      </div>
      <div className="bkp-stack">
        <Card title="Apariencia">
          <div className="bkp-stack">
            <SField s={s} k="form.primary_color" type="color" label="Color principal" />
            <SField s={s} k="form.accent_color" type="color" label="Color de acento" />
            <SField s={s} k="form.radius" type="number" min={0} max={28} label="Redondeo de esquinas" suffix="px" />
            <SField s={s} k="form.theme" type="select" label="Tema" options={[{ value: 'light', label: 'Claro' }, { value: 'dark', label: 'Oscuro' }, { value: 'auto', label: 'Automático (según el dispositivo)' }]} />
          </div>
        </Card>
        <Card title="Vista previa">
          <div className="bkp-swatch-preview" style={{ borderRadius: Number(s.value('form.radius')) + 4 }}>
            <i style={{ background: primary, borderRadius: Number(s.value('form.radius')) / 2 }} /><i style={{ background: accent, borderRadius: Number(s.value('form.radius')) / 2 }} />
            <div><b style={{ color: primary }}>{s.value('form.title')}</b><div className="bkp-muted bkp-small">{s.value('form.subtitle')}</div></div>
          </div>
          <div className="bkp-stack bkp-stack--sm" style={{ marginTop: 14 }}>
            <div className="bkp-muted bkp-small">Para verlo en tu sitio, inserta <code>[booking_pro]</code> en una página, o usa el bloque de Gutenberg / widget de Elementor.</div>
            {s.pages.find((p) => p.id === Number(s.value('general.booking_page_id'))) ? <a href={s.pages.find((p) => p.id === Number(s.value('general.booking_page_id'))).url} target="_blank" rel="noopener noreferrer">Abrir página de reservas ↗</a> : null}
          </div>
        </Card>
      </div>
    </div>
  );
}

function SystemTab({ s }) {
  const sys = useAsync(() => api.get('/system'), []);
  const d = sys.data;
  const cron = d && d.cron_url;
  return (
    <div className="bkp-stack">
      <Card title="Estado del sistema" actions={<Button size="sm" icon="refresh" onClick={sys.reload}>Actualizar</Button>}>
        {!d ? <Skeleton h={200} r={12} /> : (
          <table className="bkp-table bkp-table--dense"><tbody>
            {[
              ['Booking Pro', `v${d.plugin_version} (esquema ${d.db_version})`],
              ['WordPress / PHP / MySQL', `${d.wp} · ${d.php} · ${d.mysql}`],
              ['Zona horaria del sitio', d.timezone],
              ['HTTPS', d.https ? <Badge tone="success" dot>Activo</Badge> : <Badge tone="warning">No (necesario para Webpay en producción)</Badge>],
              ['Cifrado de secretos (libsodium)', d.sodium ? <Badge tone="success" dot>Disponible</Badge> : <Badge tone="danger">No disponible</Badge>],
              ['Tareas programadas', d.cron_ok ? <Badge tone="success" dot>Funcionando (hace {Math.round(d.cron_seconds / 60)} min)</Badge> : <Badge tone="danger">No están corriendo</Badge>],
            ].map(([k, v]) => <tr key={k}><td style={{ width: 280, color: 'var(--bkp-text-2)' }}>{k}</td><td>{v}</td></tr>)}
          </tbody></table>
        )}
        {d && !d.cron_ok ? <div style={{ marginTop: 14 }}><Notice tone="warning" title="Activa un cron real para recordatorios y liberación de cupos">WP-Cron depende del tráfico del sitio. Recomendado: agrega <code>define('DISABLE_WP_CRON', true);</code> en wp-config.php y programa en el servidor <code>*/5 * * * * curl -s {cron} &gt; /dev/null</code></Notice></div> : null}
      </Card>
      <Card title="Privacidad y datos personales" subtitle="Orientado a la Ley 19.628 y a la Ley 21.719 de protección de datos personales. No reemplaza asesoría legal.">
        <div className="bkp-stack">
          <SField s={s} k="privacy.consent_version" label="Versión del texto de consentimiento" hint="Súbela cuando cambies tu política: queda registrada con cada cliente." />
          <SField s={s} k="privacy.keep_data_on_uninstall" type="switch" label="Conservar los datos al desinstalar el plugin" hint="Recomendado. Si lo apagas, al borrar el plugin se eliminan todas las tablas y ajustes." />
          <Notice tone="info" title="Cómo ejercer los derechos de los titulares">Acceso y portabilidad: <i>Herramientas → Exportar datos personales</i>. Supresión: <i>Herramientas → Borrar datos personales</i> o «Anonimizar» en la ficha del cliente. Las reservas y pagos se conservan sin datos personales por obligaciones contables y tributarias.</Notice>
        </div>
      </Card>
    </div>
  );
}

/* ---- Roles y equipo --------------------------------------------------------------------------------------- */
function RolesTab() {
  const { data, loading, reload } = useAsync(() => api.get('/roles'), []);
  const staff = useAsync(() => api.get('/staff'), []);
  const [draft, setDraft] = useState({});
  const [creating, setCreating] = useState(false);
  const [assign, setAssign] = useState(false);
  if (loading && !data) return <Skeleton h={300} r={14} />;
  const caps = data ? Object.entries(data.capabilities) : [];
  const roles = data ? data.roles : [];
  const has = (r, c) => (draft[r.slug] ? draft[r.slug].includes(c) : r.caps[c]);
  const toggle = (r, c) => { if (r.locked) return; const cur = draft[r.slug] || Object.keys(r.caps).filter((k) => r.caps[k]); setDraft({ ...draft, [r.slug]: cur.includes(c) ? cur.filter((x) => x !== c) : [...cur, c] }); };
  async function save() {
    try { for (const [slug, list] of Object.entries(draft)) await api.put('/roles/' + slug, { caps: list }); toast('Permisos actualizados'); setDraft({}); reload(); } catch (e) { toast(e.message, 'danger'); }
  }
  async function del(r) {
    if (!(await confirm({ title: 'Eliminar rol', message: `¿Eliminar el rol "${r.name}"?`, confirmLabel: 'Eliminar', tone: 'danger' }))) return;
    try { await api.del('/roles/' + r.slug); toast('Rol eliminado'); reload(); } catch (e) { toast(e.message, 'danger'); }
  }
  return (
    <div className="bkp-stack">
      <Card title="Permisos por rol" subtitle="Cada rol define qué puede hacer una persona dentro de Booking Pro. El administrador de WordPress siempre tiene acceso total." actions={<Button icon="plus" size="sm" onClick={() => setCreating(true)}>Nuevo rol</Button>} flush>
        <div className="bkp-table-wrap"><table className="bkp-matrix">
          <thead><tr><th>Permiso</th>{roles.map((r) => <th key={r.slug}>{r.name}<div className="bkp-muted bkp-small" style={{ fontWeight: 400 }}>{r.users} {r.users === 1 ? 'usuario' : 'usuarios'}</div>{r.custom ? <Button size="sm" variant="ghost" icon="trash" aria-label={`Eliminar ${r.name}`} onClick={() => del(r)} /> : null}</th>)}</tr></thead>
          <tbody>{caps.map(([c, label]) => <tr key={c}><td>{label}</td>{roles.map((r) => <td key={r.slug}><Checkbox checked={!!has(r, c)} disabled={r.locked} onChange={() => toggle(r, c)} /></td>)}</tr>)}</tbody>
        </table></div>
        {Object.keys(draft).length ? <div style={{ padding: 16 }}><Button variant="primary" onClick={save}>Guardar permisos</Button> <Button onClick={() => setDraft({})}>Descartar</Button></div> : null}
      </Card>
      <Card title="Equipo con acceso" subtitle="Usuarios de WordPress con algún permiso de Booking Pro." actions={<Button size="sm" icon="plus" onClick={() => setAssign(true)}>Asignar rol</Button>}>
        {!staff.data ? <Skeleton h={80} r={12} /> : staff.data.length === 0 ? <p className="bkp-muted">Nadie más tiene acceso todavía.</p> : (
          <div className="bkp-stack bkp-stack--sm">{staff.data.map((u) => (
            <div key={u.id} className="bkp-row bkp-row--between bkp-row--wrap" style={{ padding: '6px 0' }}><div><b>{u.name}</b><div className="bkp-muted bkp-small">{u.email}</div></div><div className="bkp-pill-row">{u.roles.map((r) => <Badge key={r} tone="info">{(roles.find((x) => x.slug === r) || {}).name || r}</Badge>)}</div></div>
          ))}</div>
        )}
        <p className="bkp-muted bkp-small" style={{ marginTop: 12 }}>Crea nuevos usuarios en <a href={`${BKP.adminUrl.replace('admin.php', 'user-new.php')}`}>Usuarios → Añadir nuevo</a>. Para que un profesional vea solo sus reservas, vincúlalo en su ficha.</p>
      </Card>
      {creating ? <NewRole caps={caps} onClose={() => setCreating(false)} onDone={() => { setCreating(false); reload(); }} /> : null}
      {assign ? <AssignRole roles={roles} onClose={() => setAssign(false)} onDone={() => { setAssign(false); staff.reload(); reload(); }} /> : null}
    </div>
  );
}

function NewRole({ caps, onClose, onDone }) {
  const [name, setName] = useState('');
  const [sel, setSel] = useState(['bkp_view_dashboard']);
  async function go() { try { await api.post('/roles', { name, caps: sel }); toast('Rol creado'); onDone(); } catch (e) { toast(e.message, 'danger'); } }
  return (
    <Modal title="Nuevo rol personalizado" onClose={onClose} footer={<><Button onClick={onClose}>Cancelar</Button><Button variant="primary" disabled={!name.trim()} onClick={go}>Crear rol</Button></>}>
      <div className="bkp-stack"><Field label="Nombre del rol"><Input value={name} onChange={setName} placeholder="Ej: Coordinadora de agenda" /></Field>
        <div className="bkp-check-list">{caps.map(([c, l]) => <div key={c} className="bkp-check-row" style={{ gridTemplateColumns: '1fr' }}><Checkbox checked={sel.includes(c)} onChange={() => setSel(sel.includes(c) ? sel.filter((x) => x !== c) : [...sel, c])} label={l} /></div>)}</div></div>
    </Modal>
  );
}

function AssignRole({ roles, onClose, onDone }) {
  const [users, setUsers] = useState([]);
  const [q, setQ] = useState('');
  const [uid, setUid] = useState('');
  const [role, setRole] = useState('bkp_receptionist');
  useEffect(() => { const t = setTimeout(() => api.get('/wp-users', { search: q }).then(setUsers).catch(() => {}), 200); return () => clearTimeout(t); }, [q]);
  async function go() { try { await api.post('/staff', { user_id: Number(uid), role }); toast('Rol asignado'); onDone(); } catch (e) { toast(e.message, 'danger'); } }
  return (
    <Modal title="Asignar rol" size="sm" onClose={onClose} footer={<><Button onClick={onClose}>Cancelar</Button><Button variant="primary" disabled={!uid} onClick={go}>Asignar</Button></>}>
      <div className="bkp-stack"><Field label="Buscar usuario"><Input icon="search" value={q} onChange={setQ} placeholder="Nombre o correo" /></Field>
        <Field label="Usuario"><Select value={uid} onChange={setUid} placeholder="Elige un usuario" options={users.map((u) => ({ value: u.id, label: `${u.name} · ${u.email}` }))} /></Field>
        <Field label="Rol"><Select value={role} onChange={setRole} options={roles.filter((r) => !r.locked).map((r) => ({ value: r.slug, label: r.name }))} /></Field></div>
    </Modal>
  );
}

/* ---- Auditoría ----------------------------------------------------------------------------------------- */
const ACTIONS = { 'booking.create': 'Creó una reserva', 'booking.cancel': 'Canceló una reserva', 'booking.reschedule': 'Reprogramó una reserva', 'booking.status': 'Cambió el estado de una reserva', 'booking.update': 'Editó una reserva', 'booking.review_resolved': 'Marcó una reserva como revisada', 'payment.refund': 'Reembolsó un pago', 'payment.manual': 'Registró un pago manual', 'settings.update': 'Cambió la configuración', 'customer.create': 'Creó un cliente', 'customer.update': 'Editó un cliente', 'customer.anonymize': 'Anonimizó un cliente', 'role.update': 'Cambió permisos de un rol', 'role.create': 'Creó un rol', 'role.delete': 'Eliminó un rol', 'role.assign': 'Asignó un rol', 'google.connect': 'Conectó Google', 'google.disconnect': 'Desconectó Google', 'template.update': 'Editó una plantilla', 'setup.finish': 'Terminó el asistente' };
function AuditTab() {
  const [page, setPage] = useState(1);
  const [action, setAction] = useState('');
  const { data, loading } = useAsync(() => api.list('/audit', { page, per_page: 30, action }), [page, action]);
  const toTs = (s) => Math.floor(new Date(s.replace(' ', 'T') + 'Z').getTime() / 1000);
  const cols = [
    { key: 'when', label: 'Fecha', render: (a) => <span className="bkp-tnum">{fmtDateTimeShort(toTs(a.created_at))}</span> },
    { key: 'user', label: 'Usuario', render: (a) => a.user_name },
    { key: 'action', label: 'Acción', render: (a) => (<div><b>{ACTIONS[a.action] || a.action}</b><small className="bkp-muted" style={{ display: 'block' }}>{a.object_type}{a.object_id ? ` #${a.object_id}` : ''}</small></div>) },
    { key: 'detail', label: 'Detalle', hideOnMobile: true, render: (a) => (a.after_data ? <div className="bkp-diff" style={{ maxHeight: 64, overflow: 'hidden' }}>{JSON.stringify(a.after_data)}</div> : '—') },
  ];
  return (
    <Card flush title="Registro de acciones administrativas" subtitle="Quién hizo qué y cuándo. Los datos sensibles se ocultan.">
      <div className="bkp-toolbar"><Select value={action} onChange={(v) => { setPage(1); setAction(v); }} placeholder="Todas las acciones" options={Object.entries(ACTIONS).map(([value, label]) => ({ value, label }))} /></div>
      <DataTable columns={cols} rows={data ? data.items : []} loading={loading} empty={<EmptyState icon="history" title="Aún no hay acciones registradas" />} />
      {data ? <Pagination page={page} pages={data.pages} total={data.total} perPage={30} onChange={setPage} /> : null}
    </Card>
  );
}
