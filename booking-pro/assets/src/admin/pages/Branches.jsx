import { useState, useMemo } from '../lib/wp';
import { can } from '../lib/wp';
import { api } from '../lib/api';
import { toast, refreshLookups } from '../lib/store';
import { Button, PageHead, Input, EmptyState, Field, Textarea, Select, Badge, Icon, Notice, Skeleton, confirm, useAsync, Segmented } from '../ui/kit';
import FormDrawer from '../ui/FormDrawer';

const BLANK = { name: '', description: '', address: '', city: '', region: '', country: 'CL', lat: '', lng: '', phone: '', email: '', timezone: '', place_id: '', status: 'active', sort_order: 0 };

function timezones() {
  try { return Intl.supportedValuesOf('timeZone'); } catch (e) { return ['America/Santiago', 'America/Punta_Arenas', 'Pacific/Easter', 'America/Lima', 'America/Bogota', 'America/Argentina/Buenos_Aires', 'America/Mexico_City', 'Europe/Madrid', 'UTC']; }
}

export default function Branches() {
  const { data, loading, reload } = useAsync(() => api.list('/branches', { per_page: 200 }), []);
  const [edit, setEdit] = useState(null);
  const items = data ? data.items : [];
  const done = () => { setEdit(null); reload(); refreshLookups(); };
  return (
    <>
      <PageHead title="Sucursales" subtitle="Cada sede con su dirección, zona horaria y mapa." actions={can('bkp_manage_branches') ? <Button variant="primary" icon="plus" onClick={() => setEdit({ ...BLANK })}>Nueva sucursal</Button> : null} />
      {loading && !data ? <div className="bkp-cards-list"><Skeleton h={170} r={14} /><Skeleton h={170} r={14} /></div> : items.length === 0 ? (
        <div className="bkp-card"><EmptyState icon="branches" title="Aún no tienes sucursales" text="Agrega tu primera sede para que los clientes puedan reservar." action={<Button variant="primary" icon="plus" onClick={() => setEdit({ ...BLANK })}>Crear sucursal</Button>} /></div>
      ) : (
        <div className="bkp-cards-list">
          {items.map((b) => (
            <div key={b.id} className="bkp-itemcard" onClick={() => setEdit({ ...BLANK, ...b, lat: b.lat ?? '', lng: b.lng ?? '' })} role="button" tabIndex={0} onKeyDown={(e) => e.key === 'Enter' && setEdit({ ...BLANK, ...b, lat: b.lat ?? '', lng: b.lng ?? '' })}>
              <span className="bkp-itemcard__bar" />
              <div className="bkp-row bkp-row--between"><h4>{b.name}</h4>{b.status !== 'active' ? <Badge>Inactiva</Badge> : <Badge tone="success" dot>Activa</Badge>}</div>
              <div className="bkp-itemcard__meta" style={{ flexDirection: 'column', gap: 6 }}>
                <span><Icon name="branches" size={15} />{[b.address, b.city].filter(Boolean).join(', ') || 'Sin dirección'}</span>
                {b.phone ? <span><Icon name="phone" size={15} />{b.phone}</span> : null}
                <span><Icon name="globe" size={15} />{b.timezone_effective}</span>
              </div>
              <div className="bkp-itemcard__foot">{b.directions_url ? <a href={b.directions_url} target="_blank" rel="noopener noreferrer" onClick={(e) => e.stopPropagation()} className="bkp-small">Cómo llegar ↗</a> : <span className="bkp-muted bkp-small">Sin ubicación en el mapa</span>}</div>
            </div>
          ))}
        </div>
      )}
      {edit ? <BranchDrawer branch={edit} onClose={() => setEdit(null)} onDone={done} /> : null}
    </>
  );
}

function BranchDrawer({ branch, onClose, onDone }) {
  const [f, setF] = useState(branch);
  const [errors, setErrors] = useState({});
  const [saving, setSaving] = useState(false);
  const [geo, setGeo] = useState(false);
  const isNew = !branch.id;
  const set = (k, v) => setF((o) => ({ ...o, [k]: v }));
  const tzs = useMemo(timezones, []);

  async function geocode() {
    setGeo(true);
    try {
      const r = await api.post('/branches/geocode', { address: [f.address, f.city, f.region, 'Chile'].filter(Boolean).join(', ') });
      setF((o) => ({ ...o, lat: r.lat, lng: r.lng, place_id: r.place_id }));
      toast('Coordenadas obtenidas: ' + r.formatted);
    } catch (e) { toast(e.message, 'danger'); } finally { setGeo(false); }
  }
  async function save() {
    setSaving(true);
    setErrors({});
    const body = { ...f, lat: f.lat === '' ? null : Number(f.lat), lng: f.lng === '' ? null : Number(f.lng) };
    ['directions_url', 'embed_url', 'timezone_effective'].forEach((k) => delete body[k]);
    try {
      if (isNew) await api.post('/branches', body); else await api.put('/branches/' + branch.id, body);
      toast(isNew ? 'Sucursal creada' : 'Sucursal actualizada');
      onDone();
    } catch (e) { setErrors(e.fields || {}); toast(e.message, 'danger'); setSaving(false); }
  }
  async function remove() {
    if (!(await confirm({ title: 'Eliminar sucursal', message: `¿Eliminar "${branch.name}"? Si tiene reservas no se podrá eliminar (desactívala).`, confirmLabel: 'Eliminar', tone: 'danger' }))) return;
    try { await api.del('/branches/' + branch.id); toast('Sucursal eliminada'); onDone(); } catch (e) { toast(e.message, 'danger'); }
  }
  return (
    <FormDrawer title={isNew ? 'Nueva sucursal' : branch.name} onClose={onClose} onSave={save} onDelete={!isNew ? remove : null} saving={saving} canSave={!!f.name}>
      <div className="bkp-form-grid">
        <Field label="Nombre" required error={errors.name} className="is-full"><Input value={f.name} onChange={(v) => set('name', v)} placeholder="Ej: Providencia" /></Field>
        <Field label="Dirección" className="is-full"><Input value={f.address} onChange={(v) => set('address', v)} placeholder="Av. Providencia 1234" /></Field>
        <Field label="Comuna / ciudad"><Input value={f.city} onChange={(v) => set('city', v)} /></Field>
        <Field label="Región"><Input value={f.region} onChange={(v) => set('region', v)} /></Field>
        <Field label="Teléfono"><Input value={f.phone} onChange={(v) => set('phone', v)} /></Field>
        <Field label="Correo de la sucursal" error={errors.email}><Input type="email" value={f.email} onChange={(v) => set('email', v)} /></Field>
        <Field label="Zona horaria" hint="Los horarios se interpretan en esta zona (maneja el cambio de hora)." className="is-full">
          <Select value={f.timezone} onChange={(v) => set('timezone', v)} placeholder="Usar la zona del sitio" options={tzs.map((t) => ({ value: t, label: t }))} />
        </Field>
        <div className="is-full"><span className="bkp-form-section">Ubicación en el mapa</span></div>
        <Field label="Latitud"><Input value={f.lat} onChange={(v) => set('lat', v)} placeholder="-33.4263" /></Field>
        <Field label="Longitud"><Input value={f.lng} onChange={(v) => set('lng', v)} placeholder="-70.6166" /></Field>
        <div className="is-full bkp-row bkp-row--wrap">
          <Button icon="map" loading={geo} onClick={geocode} disabled={!f.address}>Obtener coordenadas desde la dirección</Button>
          <span className="bkp-muted bkp-small">Usa Google Geocoding (requiere la llave en Integraciones).</span>
        </div>
        <Field label="ID de lugar de Google (Place ID)" hint="Opcional: mejora el enlace «Cómo llegar»." className="is-full"><Input value={f.place_id} onChange={(v) => set('place_id', v)} /></Field>
        {branch.embed_url ? <div className="is-full"><iframe className="bkp-map" title="Mapa de la sucursal" src={branch.embed_url} loading="lazy" referrerPolicy="no-referrer-when-downgrade" /></div> : null}
        <Field label="Descripción" className="is-full"><Textarea value={f.description || ''} onChange={(v) => set('description', v)} rows={2} placeholder="Indicaciones de acceso, estacionamiento…" /></Field>
        <Field label="Estado"><Select value={f.status} onChange={(v) => set('status', v)} options={[{ value: 'active', label: 'Activa' }, { value: 'inactive', label: 'Inactiva' }]} /></Field>
        <Field label="Orden"><Input type="number" value={f.sort_order} onChange={(v) => set('sort_order', Number(v))} /></Field>
      </div>
    </FormDrawer>
  );
}
