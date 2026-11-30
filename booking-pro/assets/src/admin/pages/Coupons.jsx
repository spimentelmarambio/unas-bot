import { useState } from '../lib/wp';
import { can } from '../lib/wp';
import { api } from '../lib/api';
import { toast, useLookups } from '../lib/store';
import { money, fmtDateStr, num } from '../lib/format';
import { Button, Card, PageHead, Input, SearchBox, DataTable, Pagination, EmptyState, Field, Select, Badge, Switch, Checkbox, Notice, confirm, useAsync } from '../ui/kit';
import FormDrawer from '../ui/FormDrawer';

const BLANK = { code: '', description: '', type: 'percent', value: 10, max_discount: '', min_amount: 0, usage_limit: 0, per_customer_limit: 0, service_ids: [], status: 'active', starts_on: '', ends_on: '' };

function genCode() {
  const a = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
  return Array.from({ length: 8 }, () => a[Math.floor(Math.random() * a.length)]).join('');
}

export default function Coupons() {
  const [q, setQ] = useState('');
  const [page, setPage] = useState(1);
  const [edit, setEdit] = useState(null);
  const { data, loading, reload } = useAsync(() => api.list('/coupons', { search: q, page, per_page: 25 }), [q, page]);
  const rows = data ? data.items : [];
  const state = (c) => {
    const today = new Date().toISOString().slice(0, 10);
    if (c.status !== 'active') return <Badge>Inactivo</Badge>;
    if (c.ends_on && c.ends_on < today) return <Badge tone="danger">Vencido</Badge>;
    if (c.starts_on && c.starts_on > today) return <Badge tone="info">Programado</Badge>;
    if (c.usage_limit > 0 && c.used_count >= c.usage_limit) return <Badge tone="warning">Agotado</Badge>;
    return <Badge tone="success" dot>Activo</Badge>;
  };
  const cols = [
    { key: 'code', label: 'Código', render: (c) => (<div className="bkp-cell-main"><div><b className="bkp-mono" style={{ fontSize: 14 }}>{c.code}</b><small>{c.description}</small></div></div>) },
    { key: 'disc', label: 'Descuento', render: (c) => <b>{c.type === 'percent' ? `${num(c.value)}%` : money(c.value)}</b> },
    { key: 'uses', label: 'Usos', render: (c) => `${c.used_count}${c.usage_limit > 0 ? ' / ' + c.usage_limit : ''}` },
    { key: 'valid', label: 'Vigencia', hideOnMobile: true, render: (c) => (c.starts_on || c.ends_on ? `${c.starts_on ? fmtDateStr(c.starts_on, { day: 'numeric', month: 'short' }) : '—'} → ${c.ends_on ? fmtDateStr(c.ends_on, { day: 'numeric', month: 'short', year: 'numeric' }) : 'sin fin'}` : 'Siempre') },
    { key: 'st', label: 'Estado', render: state },
  ];
  return (
    <>
      <PageHead title="Cupones" subtitle="Códigos de descuento y promociones que tus clientes aplican al reservar." actions={can('bkp_manage_coupons') ? <Button variant="primary" icon="plus" onClick={() => setEdit({ ...BLANK, code: genCode() })}>Nuevo cupón</Button> : null} />
      <Card flush>
        <div className="bkp-toolbar"><SearchBox value={q} onChange={(v) => { setQ(v); setPage(1); }} placeholder="Buscar código o descripción" /></div>
        <DataTable columns={cols} rows={rows} loading={loading} onRowClick={(c) => setEdit({ ...BLANK, ...c, max_discount: c.max_discount ?? '' })} empty={<EmptyState icon="coupons" title="Aún no hay cupones" text="Crea un código promocional para atraer o fidelizar clientes." action={<Button variant="primary" icon="plus" onClick={() => setEdit({ ...BLANK, code: genCode() })}>Crear cupón</Button>} />} />
        {data ? <Pagination page={page} pages={data.pages} total={data.total} perPage={25} onChange={setPage} /> : null}
      </Card>
      {edit ? <CouponDrawer coupon={edit} onClose={() => setEdit(null)} onDone={() => { setEdit(null); reload(); }} /> : null}
    </>
  );
}

function CouponDrawer({ coupon, onClose, onDone }) {
  const lookups = useLookups();
  const [f, setF] = useState(coupon);
  const [errors, setErrors] = useState({});
  const [saving, setSaving] = useState(false);
  const isNew = !coupon.id;
  const set = (k, v) => setF((o) => ({ ...o, [k]: v }));
  async function save() {
    setSaving(true); setErrors({});
    const body = { code: f.code, description: f.description, type: f.type, value: Number(f.value), max_discount: f.max_discount === '' ? null : Number(f.max_discount), min_amount: Number(f.min_amount) || 0, usage_limit: Number(f.usage_limit) || 0, per_customer_limit: Number(f.per_customer_limit) || 0, service_ids: f.service_ids, status: f.status, starts_at: f.starts_on || '', ends_at: f.ends_on || '' };
    try {
      if (isNew) await api.post('/coupons', body); else await api.put('/coupons/' + coupon.id, body);
      toast(isNew ? 'Cupón creado' : 'Cupón actualizado'); onDone();
    } catch (e) { setErrors(e.fields || {}); toast(e.message, 'danger'); setSaving(false); }
  }
  async function remove() {
    if (!(await confirm({ title: 'Eliminar cupón', message: `¿Eliminar el cupón ${coupon.code}?`, confirmLabel: 'Eliminar', tone: 'danger' }))) return;
    try { await api.del('/coupons/' + coupon.id); toast('Cupón eliminado'); onDone(); } catch (e) { toast(e.message, 'danger'); }
  }
  const toggleSvc = (id) => set('service_ids', f.service_ids.includes(id) ? f.service_ids.filter((x) => x !== id) : [...f.service_ids, id]);
  return (
    <FormDrawer title={isNew ? 'Nuevo cupón' : coupon.code} onClose={onClose} onSave={save} onDelete={!isNew ? remove : null} saving={saving} canSave={!!f.code && f.value > 0}>
      <div className="bkp-form-grid">
        <Field label="Código" required error={errors.code} hint="Letras, números, - y _. Se guarda en mayúsculas.">
          <div className="bkp-row"><Input value={f.code} onChange={(v) => set('code', v.toUpperCase())} className="bkp-mono" /><Button size="sm" onClick={() => set('code', genCode())}>Generar</Button></div>
        </Field>
        <Field label="Descripción interna"><Input value={f.description} onChange={(v) => set('description', v)} placeholder="Ej: Campaña de verano" /></Field>
        <Field label="Tipo de descuento"><Select value={f.type} onChange={(v) => set('type', v)} options={[{ value: 'percent', label: 'Porcentaje (%)' }, { value: 'fixed', label: 'Monto fijo' }]} /></Field>
        <Field label={f.type === 'percent' ? 'Porcentaje' : 'Monto'} required error={errors.value}><Input type="number" min="0" max={f.type === 'percent' ? 100 : undefined} value={f.value} onChange={(v) => set('value', v)} /></Field>
        {f.type === 'percent' ? <Field label="Descuento máximo" hint="Opcional: tope en pesos."><Input type="number" min="0" value={f.max_discount} onChange={(v) => set('max_discount', v)} /></Field> : <div />}
        <Field label="Monto mínimo de compra"><Input type="number" min="0" value={f.min_amount} onChange={(v) => set('min_amount', v)} /></Field>
        <Field label="Usos totales" hint="0 = ilimitado."><Input type="number" min="0" value={f.usage_limit} onChange={(v) => set('usage_limit', v)} /></Field>
        <Field label="Usos por cliente" hint="0 = ilimitado."><Input type="number" min="0" value={f.per_customer_limit} onChange={(v) => set('per_customer_limit', v)} /></Field>
        <Field label="Válido desde"><Input type="date" value={f.starts_on} onChange={(v) => set('starts_on', v)} /></Field>
        <Field label="Válido hasta"><Input type="date" value={f.ends_on} onChange={(v) => set('ends_on', v)} /></Field>
        <div className="is-full"><span className="bkp-form-section">Servicios incluidos</span><p className="bkp-muted bkp-small" style={{ margin: '4px 0 10px' }}>Si no eliges ninguno, aplica a todos.</p>
          <div className="bkp-check-list">{lookups.services.map((s) => <div className="bkp-check-row" style={{ gridTemplateColumns: '1fr' }} key={s.id}><Checkbox checked={f.service_ids.includes(s.id)} onChange={() => toggleSvc(s.id)} label={s.name} /></div>)}</div>
        </div>
        <div className="is-full"><Switch checked={f.status === 'active'} onChange={(v) => set('status', v ? 'active' : 'inactive')} label="Cupón activo" /></div>
        {!isNew ? <Notice tone="info">Usado {coupon.used_count} {coupon.used_count === 1 ? 'vez' : 'veces'}. Un cupón usado no puede eliminarse: desactívalo.</Notice> : null}
      </div>
    </FormDrawer>
  );
}
