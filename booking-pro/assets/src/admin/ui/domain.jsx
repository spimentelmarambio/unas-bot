import { useState, useEffect, useMemo } from '../lib/wp';
import { api } from '../lib/api';
import { STATUS, PAY_STATUS, PAYMENT_STATE, todayStr, addDays, fmtDateStr, money, rutFormat } from '../lib/format';
import { Badge, Field, Input, Spinner, Icon, Button, Notice, cx } from './kit';

export function StatusBadge({ status }) {
  const s = STATUS[status] || { label: status, tone: 'neutral' };
  return <Badge tone={s.tone} dot>{s.label}</Badge>;
}

export function PayBadge({ status }) {
  const s = PAY_STATUS[status] || { label: status, tone: 'neutral' };
  return <Badge tone={s.tone}>{s.label}</Badge>;
}

export function PaymentStateBadge({ status }) {
  const s = PAYMENT_STATE[status] || { label: status, tone: 'neutral' };
  return <Badge tone={s.tone} dot>{s.label}</Badge>;
}

/** Buscador de clientes existentes (CRM) con resultados desplegables. */
export function CustomerPicker({ value, onChange }) {
  const [q, setQ] = useState('');
  const [list, setList] = useState([]);
  const [chosen, setChosen] = useState(null);
  useEffect(() => {
    if (q.trim().length < 2) { setList([]); return undefined; }
    const t = setTimeout(() => api.list('/customers', { search: q, per_page: 8 }).then((r) => setList(r.items)).catch(() => setList([])), 250);
    return () => clearTimeout(t);
  }, [q]);
  if (chosen && value) {
    return (
      <div className="bkp-picked">
        <div><b>{chosen.name}</b><small>{[chosen.email, chosen.phone].filter(Boolean).join(' · ')}</small></div>
        <Button size="sm" variant="ghost" onClick={() => { setChosen(null); onChange(0, null); }}>Cambiar</Button>
      </div>
    );
  }
  return (
    <div className="bkp-picker">
      <Input icon="search" value={q} onChange={setQ} placeholder="Buscar por nombre, correo, teléfono o RUT…" />
      {list.length ? (
        <ul className="bkp-picker__list">
          {list.map((c) => (
            <li key={c.id}><button type="button" onClick={() => { setChosen(c); onChange(c.id, c); setList([]); setQ(''); }}><b>{c.name}</b><small>{[c.email, c.phone].filter(Boolean).join(' · ')}</small></button></li>
          ))}
        </ul>
      ) : null}
    </div>
  );
}

export function Person({ name, sub, color, avatar }) {
  return (
    <div className="bkp-cell-main">
      {avatar || null}
      <div style={{ minWidth: 0 }}><b>{name}</b>{sub ? <small>{sub}</small> : null}</div>
    </div>
  );
}

export function KV({ items }) {
  return (
    <dl className="bkp-kv">
      {items.filter(Boolean).map(([k, v]) => (v === undefined || v === null || v === '' ? null : <Fragment key={k}><dt>{k}</dt><dd>{v}</dd></Fragment>))}
    </dl>
  );
}

export const rut = rutFormat;

/**
 * Selector de fecha y hora con disponibilidad real (usa /availability del admin).
 * value: ts (segundos UTC) | null  ·  onChange(ts, slot)
 */
export function SlotPicker({ serviceId, branchId, professionalId, participants = 1, value, onChange, excludeKey, excludeBooking, initialDate }) {
  const [date, setDate] = useState(initialDate && initialDate >= todayStr() ? initialDate : todayStr());
  const [state, setState] = useState({ loading: false, days: {}, tz: '', error: '' });
  const [picked, setPicked] = useState('');

  useEffect(() => {
    if (!serviceId || !branchId) { setState({ loading: false, days: {}, tz: '', error: '' }); return undefined; }
    let live = true;
    setState((s) => ({ ...s, loading: true, error: '' }));
    api.get('/availability', { service_id: serviceId, branch_id: branchId, professional_id: professionalId || '', participants, exclude_booking_id: excludeBooking || '', from: date, to: addDays(date, 20) })
      .then((r) => { if (live) setState({ loading: false, days: r.days || {}, tz: r.timezone, error: '' }); })
      .catch((e) => { if (live) setState({ loading: false, days: {}, tz: '', error: e.message }); });
    return () => { live = false; };
  }, [serviceId, branchId, professionalId, participants, date, excludeKey]);

  const dayKeys = Object.keys(state.days).sort();
  const day = picked && state.days[picked] ? picked : dayKeys[0] || '';
  useEffect(() => { setPicked(''); }, [date, serviceId, branchId, professionalId]);

  if (!serviceId || !branchId) return <p className="bkp-muted bkp-small">Elige primero servicio y sucursal.</p>;
  return (
    <div className="bkp-stack" style={{ gap: 12 }}>
      <Field label="Buscar desde">
        <Input type="date" value={date} min={todayStr()} onChange={(v) => v && setDate(v)} />
      </Field>
      {state.loading ? <div className="bkp-row bkp-muted"><Spinner size={18} /> Buscando horarios…</div> : null}
      {state.error ? <Notice tone="danger">{state.error}</Notice> : null}
      {!state.loading && !state.error && dayKeys.length === 0 ? <Notice tone="warning">No hay horarios disponibles en los próximos 20 días con esos criterios.</Notice> : null}
      {dayKeys.length ? (
        <div className="bkp-row bkp-row--wrap" role="tablist" aria-label="Días con disponibilidad">
          {dayKeys.slice(0, 10).map((d) => (
            <button key={d} type="button" role="tab" aria-selected={d === day} className={cx('bkp-chipbtn', d === day && 'is-active')} onClick={() => setPicked(d)}>
              {fmtDateStr(d, { weekday: 'short', day: 'numeric', month: 'short' })}<small>{state.days[d].length}</small>
            </button>
          ))}
        </div>
      ) : null}
      {day ? (
        <div className="bkp-slotgrid">
          {state.days[day].map((sl) => (
            <button key={sl.ts} type="button" className={cx(value === sl.ts && 'is-active')} onClick={() => onChange(sl.ts, sl)} title={sl.spots > 1 ? `${sl.spots} cupos` : undefined}>{sl.time}</button>
          ))}
        </div>
      ) : null}
    </div>
  );
}
