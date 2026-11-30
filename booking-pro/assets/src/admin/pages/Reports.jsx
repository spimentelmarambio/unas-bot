import { useState, useMemo } from '../lib/wp';
import { can } from '../lib/wp';
import { api } from '../lib/api';
import { useLookups } from '../lib/store';
import { money, num, pct, todayStr, addDays, monthStart, monthEnd, fmtDateStr } from '../lib/format';
import { Button, Card, PageHead, Select, Input, Segmented, DataTable, EmptyState, Notice, useAsync } from '../ui/kit';

const PRESETS = [
  { value: '30d', label: '30 días' },
  { value: 'month', label: 'Este mes' },
  { value: 'lastmonth', label: 'Mes anterior' },
  { value: 'year', label: 'Este año' },
  { value: 'custom', label: 'Personalizado' },
];
function range(p) {
  const t = todayStr();
  if (p === 'month') return [monthStart(t), monthEnd(t)];
  if (p === 'lastmonth') { const lm = addDays(monthStart(t), -1); return [monthStart(lm), monthEnd(lm)]; }
  if (p === 'year') return [t.slice(0, 4) + '-01-01', t];
  return [addDays(t, -29), t];
}

const DESCRIPTIONS = {
  revenue_by_service: 'Cuánto vendes por servicio: precio de lista, descuentos, cobrado y reembolsado.',
  professional_performance: 'Reservas, cancelaciones, inasistencias e ingresos de cada profesional.',
  daily: 'Evolución día a día de reservas, cancelaciones e ingresos.',
  channels: 'De dónde vienen tus reservas (UTM, anuncios, referidos, directo).',
  cancellations: 'Quién cancela, por qué motivo y cuánto dinero se retuvo.',
  coupons: 'Uso de cada cupón y descuento total otorgado.',
  top_customers: 'Tus 100 clientes con mayor gasto neto.',
};

export default function Reports() {
  const lookups = useLookups();
  const types = useAsync(() => api.get('/reports'), []);
  const [type, setType] = useState('revenue_by_service');
  const [preset, setPreset] = useState('30d');
  const [r, setR] = useState(range('30d'));
  const [f, setF] = useState({ branch_id: '', professional_id: '', service_id: '' });
  const q = { from: r[0], to: r[1], ...f };
  const { data, loading, error } = useAsync(() => api.get('/reports/' + type, q), [type, JSON.stringify(q)]);

  const cols = useMemo(() => (data ? data.columns.map((c, i) => ({
    key: c.key,
    label: c.label,
    align: ['int', 'money', 'percent'].includes(c.type) ? 'right' : undefined,
    render: (row) => { const v = row[i]; return c.type === 'money' ? money(v) : c.type === 'int' ? num(v) : c.type === 'percent' ? pct(v, 1) : (v === null || v === '' ? '—' : String(v)); },
  })) : []), [data]);
  const rows = data ? data.rows.map((row, i) => { const o = [...row]; o.id = i; return o; }) : [];
  const totals = data ? data.columns.map((c, i) => (['int', 'money'].includes(c.type) ? data.rows.reduce((s, row) => s + Number(row[i] || 0), 0) : null)) : [];

  return (
    <>
      <PageHead title="Reportes" subtitle="Analiza tu negocio y descarga los datos." actions={can('bkp_export_data') ? <Button icon="download" onClick={() => { window.location.href = api.downloadUrl(`/reports/${type}/export`, q); }}>Descargar CSV</Button> : null} />
      <div className="bkp-filters">
        <Select value={type} onChange={setType} options={types.data ? Object.entries(types.data).map(([value, label]) => ({ value, label })) : []} aria-label="Reporte" />
        <Segmented size="sm" options={PRESETS} value={preset} onChange={(p) => { setPreset(p); if (p !== 'custom') setR(range(p)); }} />
        {preset === 'custom' ? <><Input type="date" value={r[0]} onChange={(v) => v && setR([v, r[1] < v ? v : r[1]])} /><Input type="date" value={r[1]} onChange={(v) => v && setR([r[0] > v ? v : r[0], v])} /></> : <span className="bkp-muted bkp-small">{fmtDateStr(r[0], { day: 'numeric', month: 'short' })} – {fmtDateStr(r[1], { day: 'numeric', month: 'short', year: 'numeric' })}</span>}
      </div>
      <div className="bkp-filters">
        <Select value={f.branch_id} onChange={(v) => setF({ ...f, branch_id: v })} placeholder="Todas las sucursales" options={lookups.branches.map((b) => ({ value: b.id, label: b.name }))} />
        <Select value={f.professional_id} onChange={(v) => setF({ ...f, professional_id: v })} placeholder="Todos los profesionales" options={lookups.professionals.map((b) => ({ value: b.id, label: b.name }))} />
        <Select value={f.service_id} onChange={(v) => setF({ ...f, service_id: v })} placeholder="Todos los servicios" options={lookups.services.map((b) => ({ value: b.id, label: b.name }))} />
      </div>
      <Card title={data ? data.title : 'Reporte'} subtitle={DESCRIPTIONS[type]} flush>
        {error ? <div style={{ padding: 16 }}><Notice tone="danger">{error.message}</Notice></div> : null}
        <DataTable columns={cols} rows={rows} loading={loading} rowKey={(x) => x.id} empty={<EmptyState icon="reports" title="Sin datos en este período" text="Prueba con otro rango de fechas o quita algún filtro." />} />
        {data && rows.length && totals.some((t) => t !== null) ? (
          <div className="bkp-table-wrap"><table className="bkp-table"><tbody><tr className="bkp-totals">{data.columns.map((c, i) => <td key={c.key} className={['int', 'money', 'percent'].includes(c.type) ? 'is-right' : ''}>{i === 0 ? 'Total' : totals[i] === null ? '' : c.type === 'money' ? money(totals[i]) : num(totals[i])}</td>)}</tr></tbody></table></div>
        ) : null}
      </Card>
    </>
  );
}
