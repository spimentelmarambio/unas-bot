import { useState, useMemo } from '../lib/wp';
import { BKP, can } from '../lib/wp';
import { api } from '../lib/api';
import { navigate, useLookups } from '../lib/store';
import { money, moneyCompact, delta, todayStr, addDays, monthStart, monthEnd, fmtDate, fmtTime, num, pct, STATUS, PAY_STATUS, fmtDateStr } from '../lib/format';
import { Button, Card, PageHead, StatCard, Select, Segmented, Badge, Avatar, EmptyState, Icon, Skeleton, Input, useAsync, Notice } from '../ui/kit';
import { AreaChart, BarChart, Donut, Ring, HBars, Heatmap } from '../ui/charts';

const PRESETS = [
  { value: 'today', label: 'Hoy' },
  { value: '7d', label: '7 días' },
  { value: '30d', label: '30 días' },
  { value: 'month', label: 'Este mes' },
  { value: 'lastmonth', label: 'Mes anterior' },
  { value: 'custom', label: 'Personalizado' },
];

function presetRange(p) {
  const t = todayStr();
  switch (p) {
    case 'today': return [t, t];
    case '7d': return [addDays(t, -6), t];
    case '30d': return [addDays(t, -29), t];
    case 'month': return [monthStart(t), monthEnd(t)];
    case 'lastmonth': { const lm = addDays(monthStart(t), -1); return [monthStart(lm), monthEnd(lm)]; }
    default: return [addDays(t, -29), t];
  }
}

function greeting() {
  const h = Number(new Intl.DateTimeFormat('en-GB', { timeZone: BKP.timezone, hour: '2-digit', hourCycle: 'h23' }).format(new Date()));
  return h < 6 ? 'Buenas noches' : h < 13 ? 'Buenos días' : h < 20 ? 'Buenas tardes' : 'Buenas noches';
}

export default function Dashboard({ onSetupChange }) {
  const lookups = useLookups();
  const [preset, setPreset] = useState('30d');
  const [range, setRange] = useState(presetRange('30d'));
  const [f, setF] = useState({ branch_id: '', professional_id: '', service_id: '', status: '' });
  const [group, setGroup] = useState('auto');
  const [revMode, setRevMode] = useState('cumulative');

  const choose = (p) => { setPreset(p); if (p !== 'custom') setRange(presetRange(p)); };
  const query = useMemo(() => ({ from: range[0], to: range[1], group: group === 'auto' ? '' : group, ...f }), [range, f, group]);
  const { data: d, loading, error, reload } = useAsync(() => api.get('/dashboard', query), [JSON.stringify(query)]);

  const cur = (d && d.currency) || BKP.currency;
  const k = d ? d.kpis : null;
  const first = (BKP.user.name || '').split(' ')[0];
  const series = d ? d.series : [];
  const g = d ? d.range.group : 'day';

  const revSeries = useMemo(() => {
    if (revMode !== 'cumulative') return series.map((s) => ({ key: s.key, a: s.revenue, b: s.prev_revenue }));
    let ca = 0;
    let cb = 0;
    return series.map((s) => { ca += s.revenue; cb += s.prev_revenue; return { key: s.key, a: ca, b: cb }; });
  }, [series, revMode]);

  const statusSegments = d ? [
    { label: 'Confirmadas', value: d.statuses.confirmed + d.statuses.completed, color: 'var(--bkp-accent)' },
    { label: 'Pendientes', value: d.statuses.pending + d.statuses.pending_payment, color: '#F59E0B' },
    { label: 'Canceladas', value: d.statuses.cancelled, color: '#F87171' },
    { label: 'No asistió', value: d.statuses.no_show, color: '#94A3B8' },
  ] : [];

  return (
    <>
      <PageHead
        title={`${greeting()}${first ? ', ' + first : ''}`}
        subtitle={`${fmtDateStr(todayStr())} · ${BKP.siteName}`}
        actions={(
          <>
            <Button icon="refresh" onClick={reload} loading={loading && !!d} aria-label="Actualizar">Actualizar</Button>
            {can('bkp_manage_bookings') ? <Button variant="primary" icon="plus" onClick={() => navigate('bookings', { new: 1 })}>Nueva reserva</Button> : null}
          </>
        )}
      />

      <div className="bkp-filters">
        <Segmented options={PRESETS} value={preset} onChange={choose} size="sm" />
        {preset === 'custom' ? (
          <>
            <Input type="date" value={range[0]} onChange={(v) => v && setRange([v, range[1] < v ? v : range[1]])} aria-label="Desde" />
            <Input type="date" value={range[1]} onChange={(v) => v && setRange([range[0] > v ? v : range[0], v])} aria-label="Hasta" />
          </>
        ) : <span className="bkp-muted bkp-small">{fmtDateStr(range[0], { day: 'numeric', month: 'short' })} – {fmtDateStr(range[1], { day: 'numeric', month: 'short', year: 'numeric' })}</span>}
      </div>
      <div className="bkp-filters">
        <Select value={f.branch_id} onChange={(v) => setF({ ...f, branch_id: v })} placeholder="Todas las sucursales" options={lookups.branches.map((b) => ({ value: b.id, label: b.name }))} aria-label="Sucursal" />
        <Select value={f.professional_id} onChange={(v) => setF({ ...f, professional_id: v })} placeholder="Todos los profesionales" options={lookups.professionals.map((b) => ({ value: b.id, label: b.name }))} aria-label="Profesional" />
        <Select value={f.service_id} onChange={(v) => setF({ ...f, service_id: v })} placeholder="Todos los servicios" options={lookups.services.map((b) => ({ value: b.id, label: b.name }))} aria-label="Servicio" />
        <Select value={f.status} onChange={(v) => setF({ ...f, status: v })} placeholder="Todos los estados" options={Object.entries(STATUS).map(([value, s]) => ({ value, label: s.label }))} aria-label="Estado" />
        {Object.values(f).some(Boolean) ? <Button size="sm" variant="ghost" icon="x" onClick={() => setF({ branch_id: '', professional_id: '', service_id: '', status: '' })}>Limpiar</Button> : null}
      </div>

      {error ? <Notice tone="danger" title="No pudimos cargar el dashboard" action={<Button size="sm" onClick={reload}>Reintentar</Button>}>{error.message}</Notice> : null}

      <div className="bkp-grid bkp-grid--stats" style={{ marginBottom: 16 }}>
        <StatCard loading={!k} icon="bookings" tone="primary" label="Reservas" value={k && num(k.total.value)} delta={k && delta(k.total.value, k.total.prev)} hint="vs. anterior" />
        <StatCard loading={!k} icon="check" tone="success" label="Confirmadas" value={k && num(k.confirmed.value)} delta={k && delta(k.confirmed.value, k.confirmed.prev)} hint="vs. anterior" />
        <StatCard loading={!k} icon="clock" tone="warning" label="Pendientes" value={k && num(k.pending.value)} delta={k && delta(k.pending.value, k.pending.prev)} hint="por aprobar o pagar" />
        <StatCard loading={!k} icon="x" tone="danger" label="Canceladas" value={k && num(k.cancelled.value)} delta={k && delta(k.cancelled.value, k.cancelled.prev)} hint="incluye no asistió" />
        <StatCard loading={!k} icon="wallet" tone="accent" label="Ingresos" value={k && moneyCompact(k.revenue.value, cur)} delta={k && delta(k.revenue.value, k.revenue.prev)} hint={k ? `Proyectado ${moneyCompact(k.projected.value, cur)}` : ''} />
        <div className="bkp-stat">
          <div className="bkp-stat__top"><span className="bkp-stat__icon is-primary"><Icon name="calendar" size={18} /></span><span className="bkp-stat__label">Ocupación</span></div>
          {k ? (
            <div className="bkp-row" style={{ marginTop: 10 }}>
              <Ring value={k.occupancy.value}><span>{pct(k.occupancy.value)}</span></Ring>
              <span className="bkp-stat__hint" style={{ lineHeight: 1.4 }}>Horas reservadas sobre horas disponibles según horarios</span>
            </div>
          ) : <Skeleton h={76} w="100%" r={12} className="bkp-stat__skel" />}
        </div>
      </div>

      <div className="bkp-grid bkp-grid--main">
        <Card
          title="Reservas"
          subtitle="Evolución en el período seleccionado"
          actions={<Segmented size="sm" value={group} onChange={setGroup} options={[{ value: 'auto', label: 'Auto' }, { value: 'day', label: 'Día' }, { value: 'week', label: 'Semana' }, { value: 'month', label: 'Mes' }]} />}
        >
          {d ? <BarChart data={series.map((s) => ({ key: s.key, a: s.bookings, b: s.cancelled }))} group={g} height={270} /> : <Skeleton h={270} r={12} />}
        </Card>
        <Card title="Estado de las reservas" subtitle="Distribución del período">
          {d ? (
            <div className="bkp-donutcard">
              <Donut segments={statusSegments} centerValue={num(k.total.value)} centerLabel="reservas" size={150} thickness={16} />
              <ul className="bkp-legend bkp-legend--grid">
                {statusSegments.map((s) => <li key={s.label}><i style={{ background: s.color }} /><span>{s.label}</span><strong>{num(s.value)}</strong></li>)}
              </ul>
            </div>
          ) : <Skeleton h={168} r={12} />}
        </Card>
      </div>

      <div className="bkp-grid bkp-grid--main" style={{ marginTop: 16 }}>
        <Card
          title="Comparación de ingresos"
          subtitle="Período actual frente al período anterior de igual duración"
          actions={<Segmented size="sm" value={revMode} onChange={setRevMode} options={[{ value: 'cumulative', label: 'Acumulado' }, { value: 'daily', label: 'Por período' }]} />}
        >
          {d ? <AreaChart data={revSeries} group={g} height={316} format={(v, axis) => (axis ? moneyCompact(v, cur) : money(v, cur))} /> : <Skeleton h={316} r={12} />}
        </Card>
        <Card title="Próximas reservas" actions={<Button size="sm" variant="ghost" iconRight="right" onClick={() => navigate('bookings', { status: 'confirmed,pending' })}>Ver todas</Button>} flush>
          {!d ? <div style={{ padding: 20 }}><Skeleton h={220} r={12} /></div> : d.upcoming.length === 0 ? (
            <EmptyState icon="calendar" title="Sin reservas próximas" text="Cuando alguien reserve, aparecerá aquí." />
          ) : (
            <div className="bkp-upnext">
              {d.upcoming.slice(0, 6).map((b) => (
                <div key={b.id} className="bkp-upnext__item" onClick={() => navigate('bookings', { open: b.id })} role="button" tabIndex={0} onKeyDown={(e) => e.key === 'Enter' && navigate('bookings', { open: b.id })}>
                  <div className="bkp-upnext__time"><b>{fmtTime(b.start_ts, b.timezone)}</b><small>{fmtDate(b.start_ts, b.timezone, { weekday: 'short', day: 'numeric' })}</small></div>
                  <span className="bkp-upnext__bar" style={{ background: b.service_color || 'var(--bkp-accent)' }} />
                  <div className="bkp-upnext__main"><b>{b.customer_name}</b><small>{b.service_name} · {b.professional_name}</small></div>
                  <span className={`bkp-sdot is-${STATUS[b.status].tone}`} title={STATUS[b.status].label} role="img" aria-label={STATUS[b.status].label} />
                </div>
              ))}
            </div>
          )}
        </Card>
      </div>

      <div className="bkp-grid bkp-grid--3" style={{ marginTop: 16 }}>
        <Card title="Rendimiento por profesional" subtitle="Reservas confirmadas e ingresos" flush>
          {!d ? <div style={{ padding: 20 }}><Skeleton h={200} r={12} /></div> : d.professionals.length === 0 ? <EmptyState icon="professionals" title="Aún no hay profesionales" /> : d.professionals.slice(0, 6).map((p) => (
            <div key={p.id} className="bkp-prorow">
              <Avatar name={p.name} src={p.photo_url} color={p.color} />
              <div>
                <b>{p.name}</b>
                <small>{p.bookings} reservas · {pct(p.occupancy)} ocupación</small>
                <div className="bkp-mini-bar"><i style={{ width: `${Math.min(100, p.occupancy)}%` }} /></div>
              </div>
              <div className="bkp-prorow__right"><b>{moneyCompact(p.revenue, cur)}</b></div>
            </div>
          ))}
        </Card>
        <Card title="Servicios más reservados">
          {!d ? <Skeleton h={200} r={12} /> : d.services.length === 0 ? <EmptyState icon="services" title="Sin datos todavía" /> : (
            <HBars items={d.services.slice(0, 6).map((s) => ({ label: s.name, value: s.bookings, color: s.color, sub: moneyCompact(s.revenue, cur) }))} />
          )}
        </Card>
        <Card title="Alertas y avisos" flush>
          {!d ? <div style={{ padding: 20 }}><Skeleton h={200} r={12} /></div> : d.alerts.length === 0 ? (
            <EmptyState icon="shield" title="Todo en orden" text="No hay alertas pendientes." />
          ) : d.alerts.map((a, i) => (
            <div className="bkp-alert" key={i}>
              <span className={`bkp-alert__icon is-${a.level}`}><Icon name={a.level === 'info' ? 'info' : 'alert'} size={17} /></span>
              <div><b>{a.title}</b><p>{a.text}</p></div>
              {a.route ? <Button size="sm" variant="ghost" icon="right" aria-label="Ir" onClick={() => { const [r, q] = a.route.split('?'); navigate(r, Object.fromEntries(new URLSearchParams(q || ''))); }} /> : null}
            </div>
          ))}
        </Card>
      </div>

      <div className="bkp-grid bkp-grid--main" style={{ marginTop: 16 }}>
        <Card title="Calendario de actividad" subtitle="Reservas por día; más oscuro = más movimiento">
          {d ? <Heatmap data={d.activity} end={d.range.to} weeks={Math.min(17, Math.max(6, Math.ceil(d.range.days / 7) + 1))} /> : <Skeleton h={150} r={12} />}
        </Card>
        <Card title="Canales de adquisición" subtitle="Origen de las reservas (UTM, anuncios, referidos)">
          {!d ? <Skeleton h={150} r={12} /> : d.channels.length === 0 ? <EmptyState icon="globe" title="Sin datos de canales" /> : (
            <HBars items={d.channels.slice(0, 6).map((c) => ({ label: c.name, value: c.bookings, sub: moneyCompact(c.revenue, cur) }))} />
          )}
        </Card>
      </div>
    </>
  );
}
