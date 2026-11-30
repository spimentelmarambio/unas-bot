import { useState, useMemo } from '../lib/wp';
import { can } from '../lib/wp';
import { api } from '../lib/api';
import { toast, refreshLookups, useLookups, navigate } from '../lib/store';
import { money } from '../lib/format';
import { Button, PageHead, Select, Input, SearchBox, EmptyState, Field, Textarea, Switch, Badge, Icon, Modal, ColorInput, MediaPicker, Notice, Skeleton, confirm, useAsync, Checkbox, Segmented } from '../ui/kit';
import FormDrawer from '../ui/FormDrawer';

const BLANK = { name: '', description: '', category_id: 0, duration_min: 30, buffer_before_min: 0, buffer_after_min: 0, price: 0, currency: 'CLP', capacity: 1, is_online: false, payment_mode: 'inherit', deposit_type: 'inherit', deposit_value: 0, min_notice_min: '', max_advance_days: '', color: '#14B8A6', image_id: 0, image_url: '', status: 'active', branch_ids: [] };

export default function Services() {
  const [q, setQ] = useState('');
  const [cat, setCat] = useState('');
  const [status, setStatus] = useState('');
  const [edit, setEdit] = useState(null);
  const [cats, setCats] = useState(false);
  const lookups = useLookups();
  const { data, loading, reload } = useAsync(() => api.list('/services', { per_page: 200, search: q, category_id: cat, status }), [q, cat, status]);
  const done = () => { setEdit(null); reload(); refreshLookups(); };
  const items = data ? data.items : [];
  const catName = (id) => (lookups.categories.find((c) => c.id === id) || {}).name;
  const branchName = (id) => (lookups.branches.find((b) => b.id === id) || {}).name;

  return (
    <>
      <PageHead
        title="Servicios"
        subtitle="Lo que ofreces: duración, precio, tiempos de preparación y condiciones de pago."
        actions={can('bkp_manage_services') ? (<><Button icon="tag" onClick={() => setCats(true)}>Categorías</Button><Button variant="primary" icon="plus" onClick={() => setEdit({ ...BLANK })}>Nuevo servicio</Button></>) : null}
      />
      <div className="bkp-filters">
        <div style={{ width: 280 }}><SearchBox value={q} onChange={setQ} placeholder="Buscar servicio…" /></div>
        <Select value={cat} onChange={setCat} placeholder="Todas las categorías" options={lookups.categories.map((c) => ({ value: c.id, label: c.name }))} />
        <Select value={status} onChange={setStatus} placeholder="Todos los estados" options={[{ value: 'active', label: 'Activos' }, { value: 'inactive', label: 'Inactivos' }]} />
      </div>
      {loading && !data ? <div className="bkp-cards-list">{Array.from({ length: 6 }).map((_, i) => <Skeleton key={i} h={190} r={14} />)}</div> : items.length === 0 ? (
        <div className="bkp-card"><EmptyState icon="services" title="Aún no tienes servicios" text="Crea tu primer servicio para empezar a recibir reservas." action={can('bkp_manage_services') ? <Button variant="primary" icon="plus" onClick={() => setEdit({ ...BLANK })}>Crear servicio</Button> : null} /></div>
      ) : (
        <div className="bkp-cards-list">
          {items.map((s) => (
            <div key={s.id} className="bkp-itemcard" style={{ '--c': s.color }} onClick={() => setEdit({ ...BLANK, ...s, min_notice_min: s.min_notice_min ?? '', max_advance_days: s.max_advance_days ?? '' })} role="button" tabIndex={0} onKeyDown={(e) => e.key === 'Enter' && setEdit({ ...BLANK, ...s, min_notice_min: s.min_notice_min ?? '', max_advance_days: s.max_advance_days ?? '' })}>
              <span className="bkp-itemcard__bar" />
              <div className="bkp-row bkp-row--between"><h4>{s.name}</h4>{s.status !== 'active' ? <Badge>Inactivo</Badge> : null}</div>
              {catName(s.category_id) ? <div><Badge tone="info">{catName(s.category_id)}</Badge></div> : null}
              {s.description ? <p>{s.description}</p> : null}
              <div className="bkp-itemcard__meta">
                <span><Icon name="clock" size={15} />{s.duration_min} min</span>
                {s.capacity > 1 ? <span><Icon name="users" size={15} />Hasta {s.capacity}</span> : null}
                {s.is_online ? <span><Icon name="video" size={15} />Online</span> : null}
                <span><Icon name="branches" size={15} />{(s.branch_ids || []).map(branchName).filter(Boolean).join(', ') || 'Sin sucursal'}</span>
              </div>
              <div className="bkp-itemcard__foot"><span className="bkp-price">{s.price > 0 ? money(s.price, s.currency) : 'Gratis'}</span>{s.payment_mode !== 'inherit' ? <Badge tone="accent">Pago {{ none: 'en local', optional: 'opcional', required: 'obligatorio' }[s.payment_mode]}</Badge> : null}</div>
            </div>
          ))}
        </div>
      )}
      {edit ? <ServiceDrawer service={edit} onClose={() => setEdit(null)} onDone={done} /> : null}
      {cats ? <CategoriesModal onClose={() => { setCats(false); refreshLookups(); reload(); }} /> : null}
    </>
  );
}

function ServiceDrawer({ service, onClose, onDone }) {
  const lookups = useLookups();
  const [f, setF] = useState(service);
  const [errors, setErrors] = useState({});
  const [saving, setSaving] = useState(false);
  const set = (k, v) => setF((o) => ({ ...o, [k]: v }));
  const isNew = !service.id;
  const toggleBranch = (id) => set('branch_ids', f.branch_ids.includes(id) ? f.branch_ids.filter((x) => x !== id) : [...f.branch_ids, id]);

  async function save() {
    setSaving(true);
    setErrors({});
    const body = { ...f, min_notice_min: f.min_notice_min === '' ? null : Number(f.min_notice_min), max_advance_days: f.max_advance_days === '' ? null : Number(f.max_advance_days), is_online: f.is_online ? 1 : 0 };
    delete body.image_url;
    try {
      if (isNew) await api.post('/services', body); else await api.put('/services/' + service.id, body);
      toast(isNew ? 'Servicio creado' : 'Servicio actualizado');
      onDone();
    } catch (e) { setErrors(e.fields || {}); toast(e.message, 'danger'); setSaving(false); }
  }
  async function remove() {
    if (!(await confirm({ title: 'Eliminar servicio', message: `¿Eliminar "${service.name}"? Si tiene reservas asociadas no se podrá eliminar (desactívalo en su lugar).`, confirmLabel: 'Eliminar', tone: 'danger' }))) return;
    try { await api.del('/services/' + service.id); toast('Servicio eliminado'); onDone(); } catch (e) { toast(e.message, 'danger'); }
  }

  return (
    <FormDrawer title={isNew ? 'Nuevo servicio' : service.name} subtitle={isNew ? 'Define qué ofreces y cómo se reserva.' : 'Editar servicio'} onClose={onClose} onSave={save} onDelete={!isNew && can('bkp_manage_services') ? remove : null} saving={saving} canSave={!!f.name && f.duration_min >= 5}>
      <div className="bkp-form-grid">
        <Field label="Nombre" required error={errors.name} className="is-full"><Input value={f.name} onChange={(v) => set('name', v)} placeholder="Ej: Limpieza dental" /></Field>
        <Field label="Descripción" className="is-full" hint="Se muestra al cliente al elegir el servicio."><Textarea value={f.description || ''} onChange={(v) => set('description', v)} rows={3} /></Field>
        <Field label="Categoría"><Select value={f.category_id || ''} onChange={(v) => set('category_id', Number(v) || 0)} placeholder="Sin categoría" options={lookups.categories.map((c) => ({ value: c.id, label: c.name }))} /></Field>
        <Field label="Color" hint="Se usa en el calendario."><ColorInput value={f.color} onChange={(v) => set('color', v)} /></Field>
        <div className="is-full"><MediaPicker id={f.image_id} url={f.image_url} onChange={(id, url) => setF((o) => ({ ...o, image_id: id, image_url: url }))} label="Imagen del servicio" /></div>

        <div className="is-full"><span className="bkp-form-section">Duración y precio</span></div>
        <Field label="Duración (min)" required error={errors.duration_min}><Input type="number" min="5" step="5" value={f.duration_min} onChange={(v) => set('duration_min', Number(v))} /></Field>
        <Field label="Precio" error={errors.price}><Input type="number" min="0" value={f.price} onChange={(v) => set('price', Number(v))} /></Field>
        <Field label="Preparación antes (min)" hint="Tiempo libre requerido antes de la cita."><Input type="number" min="0" step="5" value={f.buffer_before_min} onChange={(v) => set('buffer_before_min', Number(v))} /></Field>
        <Field label="Descanso después (min)" hint="Limpieza, notas o traslado entre citas."><Input type="number" min="0" step="5" value={f.buffer_after_min} onChange={(v) => set('buffer_after_min', Number(v))} /></Field>
        <Field label="Moneda"><Select value={f.currency} onChange={(v) => set('currency', v)} options={[{ value: 'CLP', label: 'Peso chileno (CLP)' }, { value: 'USD', label: 'Dólar (USD)' }, { value: 'EUR', label: 'Euro (EUR)' }]} /></Field>
        <Field label="Cupos por sesión" hint="1 = individual. Más de 1 = clase o taller grupal."><Input type="number" min="1" max="500" value={f.capacity} onChange={(v) => set('capacity', Number(v))} /></Field>
        <div className="is-full"><Switch checked={!!f.is_online} onChange={(v) => set('is_online', v)} label="Servicio online" hint="Genera un enlace de Google Meet si el profesional conectó su Google Calendar." /></div>

        <div className="is-full"><span className="bkp-form-section">Dónde se ofrece</span></div>
        <div className="is-full bkp-check-list">
          {lookups.branches.length === 0 ? <Notice tone="warning" action={<Button size="sm" onClick={() => navigate('branches')}>Crear sucursal</Button>}>Primero crea una sucursal.</Notice> : lookups.branches.map((b) => (
            <div key={b.id} className="bkp-check-row" style={{ gridTemplateColumns: '1fr' }}><Checkbox checked={f.branch_ids.includes(b.id)} onChange={() => toggleBranch(b.id)} label={<span><b>{b.name}</b> <span className="bkp-muted">· {b.address || b.city}</span></span>} /></div>
          ))}
        </div>

        <div className="is-full"><span className="bkp-form-section">Reglas de reserva (opcional)</span></div>
        <Field label="Anticipación mínima (min)" hint="Vacío = usar la configuración general."><Input type="number" min="0" value={f.min_notice_min} onChange={(v) => set('min_notice_min', v)} /></Field>
        <Field label="Anticipación máxima (días)" hint="Vacío = usar la configuración general."><Input type="number" min="1" value={f.max_advance_days} onChange={(v) => set('max_advance_days', v)} /></Field>

        <div className="is-full"><span className="bkp-form-section">Pago online</span></div>
        <Field label="Modalidad"><Select value={f.payment_mode} onChange={(v) => set('payment_mode', v)} options={[{ value: 'inherit', label: 'Según configuración general' }, { value: 'none', label: 'Sin pago en línea' }, { value: 'optional', label: 'Pago opcional' }, { value: 'required', label: 'Pago obligatorio' }]} /></Field>
        <Field label="Abono"><Select value={f.deposit_type} onChange={(v) => set('deposit_type', v)} options={[{ value: 'inherit', label: 'Según configuración general' }, { value: 'none', label: 'Sin abono (pago total)' }, { value: 'percent', label: 'Porcentaje del total' }, { value: 'fixed', label: 'Monto fijo' }]} /></Field>
        {['percent', 'fixed'].includes(f.deposit_type) ? <Field label={f.deposit_type === 'percent' ? 'Porcentaje de abono (%)' : 'Monto del abono'} error={errors.deposit_value}><Input type="number" min="0" max={f.deposit_type === 'percent' ? 100 : undefined} value={f.deposit_value} onChange={(v) => set('deposit_value', Number(v))} /></Field> : null}
        <Field label="Estado"><Select value={f.status} onChange={(v) => set('status', v)} options={[{ value: 'active', label: 'Activo (visible para reservar)' }, { value: 'inactive', label: 'Inactivo (oculto)' }]} /></Field>
      </div>
    </FormDrawer>
  );
}

function CategoriesModal({ onClose }) {
  const { data, reload } = useAsync(() => api.list('/categories', { per_page: 200 }), []);
  const [name, setName] = useState('');
  async function add() {
    if (!name.trim()) return;
    try { await api.post('/categories', { name }); setName(''); reload(); } catch (e) { toast(e.message, 'danger'); }
  }
  async function rename(c, v) {
    if (v === c.name || !v.trim()) return;
    try { await api.put('/categories/' + c.id, { name: v }); toast('Categoría actualizada'); reload(); } catch (e) { toast(e.message, 'danger'); }
  }
  async function remove(c) {
    if (!(await confirm({ title: 'Eliminar categoría', message: 'Los servicios de esta categoría quedarán sin categoría.', confirmLabel: 'Eliminar', tone: 'danger' }))) return;
    try { await api.del('/categories/' + c.id); reload(); } catch (e) { toast(e.message, 'danger'); }
  }
  return (
    <Modal title="Categorías de servicios" subtitle="Agrupan los servicios en el formulario de reservas." size="sm" onClose={onClose} footer={<Button variant="primary" onClick={onClose}>Listo</Button>}>
      <div className="bkp-stack bkp-stack--sm">
        {(data ? data.items : []).map((c) => (
          <div key={c.id} className="bkp-row"><Input defaultValue={c.name} onBlur={(e) => rename(c, e.target.value)} aria-label="Nombre de la categoría" /><Button variant="ghost" size="sm" icon="trash" aria-label="Eliminar" onClick={() => remove(c)} /></div>
        ))}
        <div className="bkp-row"><Input value={name} onChange={setName} placeholder="Nueva categoría" onKeyDown={(e) => e.key === 'Enter' && add()} /><Button icon="plus" onClick={add}>Agregar</Button></div>
      </div>
    </Modal>
  );
}
