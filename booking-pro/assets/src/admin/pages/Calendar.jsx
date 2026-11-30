import { useState, useMemo, useEffect } from '../lib/wp';
import { can } from '../lib/wp';
import { api } from '../lib/api';
import { toast, useLookups } from '../lib/store';
import { todayStr, addDays, weekStart, monthStart, monthEnd, fmtDateStr, parts, fmtTime, STATUS, WEEKDAYS } from '../lib/format';
import { Button, Card, PageHead, Select, Segmented, Modal, Field, Input, Switch, Notice, Icon, confirm, useAsync, Badge, Spinner, TimeSelect, cx } from '../ui/kit';
import { BookingDrawer, NewBookingModal } from './Bookings';

const HOUR_PX = 60;

function layoutDay(events) {
  // Reparte eventos superpuestos en columnas (algoritmo voraz).
  const sorted = [...events].sort((a, b) => a.s - b.s || b.e - a.e);
  const cols = [];
  const out = [];
  let group = [];
  let groupEnd = 0;
  const flush = () => { const n = cols.length || 1; group.forEach((g) => { g.cols = n; }); cols.length = 0; group = []; };
  sorted.forEach((ev) => {
    if (group.length && ev.s >= groupEnd) flush();
    let c = cols.findIndex((end) => end <= ev.s);
    if (c === -1) { c = cols.length; cols.push(ev.e); } else cols[c] = ev.e;
    const item = { ...ev, col: c, cols: 1 };
    group.push(item);
    out.push(item);
    groupEnd = Math.max(groupEnd, ev.e);
  });
  flush();
  return out;
}

export default function CalendarPage() {
  const lookups = useLookups();
  const [view, setView] = useState(() => { try { return localStorage.getItem('bkp_cal_view') || 'week'; } catch (e) { return 'week'; } });
  const [cursor, setCursor] = useState(todayStr());
  const [f, setF] = useState({ professional_id: '', branch_id: '', service_id: '' });
  const [cancelled, setCancelled] = useState(false);
  const [open, setOpen] = useState(null);
  const [creating, setCreating] = useState(null);
  const [blocking, setBlocking] = useState(false);

  const changeView = (v) => { setView(v); try { localStorage.setItem('bkp_cal_view', v); } catch (e) { /* sin almacenamiento */ } };

  const range = useMemo(() => {
    if (view === 'month') { const s = weekStart(monthStart(cursor)); return [s, addDays(s, 41)]; }
    if (view === 'week') { const s = weekStart(cursor); return [s, addDays(s, 6)]; }
    return [cursor, cursor];
  }, [view, cursor]);

  const { data, loading, error, reload } = useAsync(() => api.get('/calendar', { start: range[0], end: range[1], ...f, show_cancelled: cancelled ? 1 : '' }), [range.join(), JSON.stringify(f), cancelled]);
  const tz = (data && data.timezone) || 'UTC';
  const events = data ? data.events : [];
  const blocks = data ? data.blocks : [];

  const byDay = useMemo(() => {
    const m = {};
    events.forEach((e) => {
      const p = parts(e.start_ts, e.timezone || tz);
      const q = parts(e.end_ts, e.timezone || tz);
      (m[p.date] = m[p.date] || []).push({ ...e, s: p.hour * 60 + p.minute, e: q.date === p.date ? q.hour * 60 + q.minute : 24 * 60 });
    });
    return m;
  }, [events, tz]);

  const move = (dir) => {
    if (view === 'month') { const d = new Date(monthStart(cursor) + 'T12:00:00Z'); d.setUTCMonth(d.getUTCMonth() + dir); setCursor(d.toISOString().slice(0, 10)); }
    else setCursor(addDays(cursor, dir * (view === 'week' ? 7 : 1)));
  };

  const title = view === 'month' ? fmtDateStr(cursor, { month: 'long', year: 'numeric' })
    : view === 'week' ? `${fmtDateStr(range[0], { day: 'numeric', month: 'short' })} – ${fmtDateStr(range[1], { day: 'numeric', month: 'short', year: 'numeric' })}`
      : fmtDateStr(cursor, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });

  const colorOf = (e) => e.professional_color || e.service_color || '#0B2A5B';
  const visiblePros = lookups.professionals.filter((p) => p.status === 'active' && (!f.professional_id || String(p.id) === String(f.professional_id)));
  const resource = view === 'day' && visiblePros.length > 1;
  const today = todayStr();
  const columns = resource
    ? visiblePros.map((p) => ({ key: 'p' + p.id, date: cursor, pro: p, today: cursor === today, events: (byDay[cursor] || []).filter((e) => e.professional_id === p.id), blocks: blocks.filter((b) => !b.professional_id || b.professional_id === p.id) }))
    : (view === 'week' ? Array.from({ length: 7 }, (_, i) => addDays(range[0], i)) : [cursor]).map((d) => ({ key: d, date: d, today: d === today, events: byDay[d] || [], blocks }));

  return (
    <>
      <PageHead
        title="Calendario"
        subtitle="Vista diaria, semanal y mensual de toda tu agenda."
        actions={(
          <>
            {can('bkp_manage_professionals') ? <Button icon="lock" onClick={() => setBlocking(true)}>Bloquear horario</Button> : null}
            {can('bkp_manage_bookings') ? <Button variant="primary" icon="plus" onClick={() => setCreating({ date: view === 'month' ? todayStr() : cursor })}>Nueva reserva</Button> : null}
          </>
        )}
      />
      <Card flush>
        <div className="bkp-cal">
          <div className="bkp-cal__head">
            <div className="bkp-row">
              <Button icon="left" size="sm" onClick={() => move(-1)} aria-label="Anterior" />
              <Button size="sm" onClick={() => setCursor(todayStr())}>Hoy</Button>
              <Button icon="right" size="sm" onClick={() => move(1)} aria-label="Siguiente" />
            </div>
            <h2 className="bkp-cal__title">{title}</h2>
            {loading ? <Spinner size={16} /> : null}
            <span className="bkp-spacer" />
            <Segmented size="sm" value={view} onChange={changeView} options={[{ value: 'day', label: 'Día' }, { value: 'week', label: 'Semana' }, { value: 'month', label: 'Mes' }]} />
          </div>
          <div className="bkp-cal__legend">
            <Select value={f.professional_id} onChange={(v) => setF({ ...f, professional_id: v })} placeholder="Todos los profesionales" options={lookups.professionals.map((p) => ({ value: p.id, label: p.name }))} />
            <Select value={f.branch_id} onChange={(v) => setF({ ...f, branch_id: v })} placeholder="Todas las sucursales" options={lookups.branches.map((p) => ({ value: p.id, label: p.name }))} />
            <Select value={f.service_id} onChange={(v) => setF({ ...f, service_id: v })} placeholder="Todos los servicios" options={lookups.services.map((p) => ({ value: p.id, label: p.name }))} />
            <span className="bkp-spacer" />
            {visiblePros.map((p) => <span key={p.id}><i style={{ background: p.color }} />{p.name}</span>)}
            <Switch checked={cancelled} onChange={setCancelled} label="Mostrar canceladas" />
          </div>
          {error ? <div style={{ padding: 16 }}><Notice tone="danger" action={<Button size="sm" onClick={reload}>Reintentar</Button>}>{error.message}</Notice></div> : null}

          {view === 'month' ? (
            <div className="bkp-month">
              {WEEKDAYS.map((d) => <div key={d} className="bkp-month__dow">{d.slice(0, 3)}</div>)}
              {Array.from({ length: 42 }).map((_, i) => {
                const date = addDays(range[0], i);
                const list = (byDay[date] || []).sort((a, b) => a.s - b.s);
                const out = date.slice(0, 7) !== cursor.slice(0, 7);
                return (
                  <div key={date} className={cx('bkp-month__cell', out && 'is-out', date === todayStr() && 'is-today')} onClick={() => { setCursor(date); changeView('day'); }}>
                    <span className="bkp-month__num">{Number(date.slice(8))}</span>
                    {list.slice(0, 3).map((e) => (
                      <div key={e.id} className={cx('bkp-evt', ['pending', 'pending_payment'].includes(e.status) && 'is-pending', ['cancelled', 'expired'].includes(e.status) && 'is-cancelled')} style={{ '--c': colorOf(e) }} onClick={(ev) => { ev.stopPropagation(); setOpen(e.id); }} title={`${e.customer_name} · ${e.service_name}`}>
                        <b>{fmtTime(e.start_ts, e.timezone || tz)}</b><span>{e.customer_name}</span>
                      </div>
                    ))}
                    {list.length > 3 ? <button type="button" className="bkp-more" onClick={(ev) => { ev.stopPropagation(); setCursor(date); changeView('day'); }}>+{list.length - 3} más</button> : null}
                  </div>
                );
              })}
            </div>
          ) : (
            <TimeGrid columns={columns} tz={tz} colorOf={colorOf} onOpen={setOpen} onCreate={(date, pro) => can('bkp_manage_bookings') && setCreating({ date, professional_id: pro || f.professional_id })} />
          )}
        </div>
      </Card>

      {open ? <BookingDrawer id={open} onClose={() => setOpen(null)} onChanged={reload} /> : null}
      {creating ? <NewBookingModal preset={{ ...creating, professional_id: f.professional_id, branch_id: f.branch_id, service_id: f.service_id }} onClose={() => setCreating(null)} onCreated={(b) => { setCreating(null); setOpen(b.id); reload(); }} /> : null}
      {blocking ? <BlockModal onClose={() => setBlocking(false)} onChanged={reload} defaults={f} /> : null}
    </>
  );
}

function TimeGrid({ columns, tz, colorOf, onOpen, onCreate }) {
  const all = columns.flatMap((c) => c.events);
  const minH = Math.max(0, Math.min(8, ...all.map((e) => Math.floor(e.s / 60))));
  const maxH = Math.min(24, Math.max(19, ...all.map((e) => Math.ceil(e.e / 60))) + 1);
  const hours = Array.from({ length: maxH - minH }, (_, i) => minH + i);
  const nowP = parts(Math.floor(Date.now() / 1000), tz);
  return (
    <div className="bkp-tg">
      <div className="bkp-tg__hours">
        <div style={{ height: 53 }} />
        {hours.map((hr) => <div key={hr} className="bkp-tg__hour">{String(hr).padStart(2, '0')}:00</div>)}
      </div>
      <div className="bkp-tg__days" style={{ gridTemplateColumns: `repeat(${columns.length}, minmax(0, 1fr))`, minWidth: columns.length > 4 ? 640 : 0 }}>
        {columns.map((c) => (
          c.pro ? (
            <div key={c.key + 'h'} className="bkp-tg__dayhead is-pro"><span className="bkp-swatch" style={{ background: c.pro.color }} /><div><b>{c.pro.name}</b><small>{c.pro.title || 'Profesional'}</small></div></div>
          ) : (
            <div key={c.key + 'h'} className={cx('bkp-tg__dayhead', c.today && 'is-today')}>{fmtDateStr(c.date, { weekday: 'short' })}<b>{Number(c.date.slice(8))}</b></div>
          )
        ))}
        {columns.map((c) => {
          const d = c.date;
          const laid = layoutDay(c.events);
          const dayBlocks = c.blocks.filter((b) => { const s = parts(b.start_ts, tz); const e = parts(b.end_ts - 1, tz); return s.date <= d && e.date >= d; });
          return (
            <div key={c.key} className={cx('bkp-tg__col', c.today && 'is-today')} style={{ height: hours.length * HOUR_PX }} onClick={(ev) => { if (ev.target === ev.currentTarget) onCreate(d, c.pro && c.pro.id); }}>
              {dayBlocks.map((b) => {
                const s = parts(b.start_ts, tz);
                const e = parts(b.end_ts - 1, tz);
                const sm = s.date < d ? 0 : s.hour * 60 + s.minute;
                const em = e.date > d ? 24 * 60 : e.hour * 60 + e.minute + 1;
                return <div key={b.id} className="bkp-tg__block" style={{ top: ((sm - minH * 60) / 60) * HOUR_PX, height: Math.max(18, ((em - sm) / 60) * HOUR_PX) }}>{b.kind === 'holiday' ? 'Feriado' : b.kind === 'vacation' ? 'Vacaciones' : 'Bloqueado'}{b.reason ? ` · ${b.reason}` : ''}</div>;
              })}
              {laid.map((e) => (
                <div
                  key={e.id}
                  className={cx('bkp-tg__evt', e.cols >= 3 && 'is-narrow', ['cancelled', 'expired'].includes(e.status) && 'is-cancelled')}
                  style={{ '--c': colorOf(e), top: ((e.s - minH * 60) / 60) * HOUR_PX, height: Math.max(26, ((e.e - e.s) / 60) * HOUR_PX - 2), left: `calc(${(e.col / e.cols) * 100}% + 3px)`, width: `calc(${100 / e.cols}% - 6px)`, right: 'auto', opacity: ['pending', 'pending_payment'].includes(e.status) ? 0.82 : 1 }}
                  onClick={(ev) => { ev.stopPropagation(); onOpen(e.id); }}
                  title={`${e.customer_name} · ${e.service_name} · ${STATUS[e.status].label}`}
                >
                  <b>{fmtTime(e.start_ts, e.timezone || tz)} {e.cols >= 3 ? e.customer_name.split(' ')[0] : e.customer_name}</b>
                  <small>{e.service_name}{c.pro ? '' : ` · ${e.professional_name}`}</small>
                </div>
              ))}
              {c.today && nowP.hour >= minH && nowP.hour < maxH ? <div className="bkp-now" style={{ top: ((nowP.hour * 60 + nowP.minute - minH * 60) / 60) * HOUR_PX }} /> : null}
            </div>
          );
        })}
      </div>
    </div>
  );
}

/* Bloqueos de agenda: feriados, vacaciones y bloqueos manuales. */
export function BlockModal({ onClose, onChanged, defaults }) {
  const lookups = useLookups();
  const [f, setF] = useState({ professional_id: defaults.professional_id || '', branch_id: defaults.branch_id || '', kind: 'block', reason: '', all_day: true, start: todayStr(), end: todayStr(), stime: '09:00', etime: '18:00', yearly: false });
  const [busy, setBusy] = useState(false);
  const { data, reload } = useAsync(() => api.list('/time-off', { from: todayStr(), per_page: 50 }), []);
  const set = (k, v) => setF((o) => ({ ...o, [k]: v }));

  async function save() {
    setBusy(true);
    try {
      const body = { professional_id: Number(f.professional_id) || 0, branch_id: Number(f.branch_id) || 0, kind: f.kind, reason: f.reason, yearly: f.yearly, start: f.all_day ? f.start : `${f.start}T${f.stime}`, end: f.all_day ? f.end : `${f.end}T${f.etime}` };
      await api.post('/time-off', body);
      toast('Horario bloqueado');
      reload(); onChanged();
      setF((o) => ({ ...o, reason: '' }));
    } catch (e) { toast(e.message, 'danger'); } finally { setBusy(false); }
  }
  async function remove(b) {
    if (!(await confirm({ title: 'Quitar bloqueo', message: 'El horario volverá a estar disponible para reservas.', confirmLabel: 'Quitar', tone: 'danger' }))) return;
    try { await api.del('/time-off/' + b.id); toast('Bloqueo eliminado'); reload(); onChanged(); } catch (e) { toast(e.message, 'danger'); }
  }
  const name = (b) => (b.professional_id ? (lookups.professionals.find((p) => p.id === b.professional_id) || {}).name : 'Todos los profesionales');

  return (
    <Modal title="Bloquear horario" subtitle="Feriados, vacaciones o ausencias: esos horarios dejan de ofrecerse en el formulario." size="lg" onClose={onClose} footer={<Button onClick={onClose}>Cerrar</Button>}>
      <div className="bkp-form-grid">
        <Field label="Profesional"><Select value={f.professional_id} onChange={(v) => set('professional_id', v)} placeholder="Todos (feriado general)" options={lookups.professionals.map((p) => ({ value: p.id, label: p.name }))} /></Field>
        <Field label="Sucursal"><Select value={f.branch_id} onChange={(v) => set('branch_id', v)} placeholder="Todas" options={lookups.branches.map((p) => ({ value: p.id, label: p.name }))} /></Field>
        <Field label="Tipo"><Select value={f.kind} onChange={(v) => set('kind', v)} options={[{ value: 'block', label: 'Bloqueo manual' }, { value: 'holiday', label: 'Feriado' }, { value: 'vacation', label: 'Vacaciones' }]} /></Field>
        <Field label="Motivo"><Input value={f.reason} onChange={(v) => set('reason', v)} placeholder="Ej: Congreso, trámite, feriado…" /></Field>
        <div className="is-full"><Switch checked={f.all_day} onChange={(v) => set('all_day', v)} label="Todo el día" /></div>
        <Field label="Desde"><div className="bkp-row"><Input type="date" value={f.start} onChange={(v) => set('start', v)} />{!f.all_day ? <TimeSelect value={f.stime} onChange={(v) => set('stime', v)} /> : null}</div></Field>
        <Field label="Hasta"><div className="bkp-row"><Input type="date" value={f.end} min={f.start} onChange={(v) => set('end', v)} />{!f.all_day ? <TimeSelect value={f.etime} onChange={(v) => set('etime', v)} /> : null}</div></Field>
        <div className="is-full"><Switch checked={f.yearly} onChange={(v) => set('yearly', v)} label="Repetir cada año" hint="Útil para feriados fijos (1 de enero, 18 de septiembre…)." /></div>
        <div className="is-full"><Button variant="primary" icon="lock" loading={busy} onClick={save}>Bloquear</Button></div>
      </div>
      <section className="bkp-section"><h4>Próximos bloqueos</h4>
        {!data ? <Spinner /> : data.items.length === 0 ? <p className="bkp-muted bkp-small">No hay bloqueos programados.</p> : (
          <div className="bkp-stack" style={{ gap: 8 }}>
            {data.items.map((b) => (
              <div key={b.id} className="bkp-card" style={{ padding: '10px 14px' }}>
                <div className="bkp-row bkp-row--between">
                  <div><b>{b.reason || { block: 'Bloqueo', holiday: 'Feriado', vacation: 'Vacaciones' }[b.kind]}</b><div className="bkp-muted bkp-small">{name(b)} · {b.start.replace('T', ' ')} → {b.end.replace('T', ' ')}{b.yearly ? ' · cada año' : ''}</div></div>
                  <Button size="sm" variant="ghost" icon="trash" aria-label="Eliminar" onClick={() => remove(b)} />
                </div>
              </div>
            ))}
          </div>
        )}
      </section>
    </Modal>
  );
}
