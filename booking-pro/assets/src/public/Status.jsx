import { useState, useEffect, useRef } from 'preact/hooks';
import Calendar from './Calendar';
import { money, tsDate, tsTime, dayLabel, todayIn, monthRange, track, postForm } from './util';

const T = (cfg, k) => cfg.i18n[k] || k;

function Hero({ tone, icon, title, text }) {
  return (
    <div className={`bkp-hero bkp-hero--${tone}`}>
      <span className="bkp-hero__icon" aria-hidden="true">{icon}</span>
      <div><h2>{title}</h2><p>{text}</p></div>
    </div>
  );
}

function Countdown({ until, onEnd }) {
  const [left, setLeft] = useState(Math.max(0, until - Math.floor(Date.now() / 1000)));
  useEffect(() => {
    const t = setInterval(() => { const l = Math.max(0, until - Math.floor(Date.now() / 1000)); setLeft(l); if (l === 0) { clearInterval(t); onEnd && onEnd(); } }, 1000);
    return () => clearInterval(t);
  }, [until]);
  const m = Math.floor(left / 60);
  const s = String(left % 60).padStart(2, '0');
  return <b className="bkp-tnum">{m}:{s}</b>;
}

/** Estado de una reserva: confirmación, pago pendiente/fallido y gestión (reprogramar, cancelar). */
export default function Status({ cfg, api, code, k, pay }) {
  const [b, setB] = useState(null);
  const [err, setErr] = useState('');
  const [panel, setPanel] = useState('');
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState('');
  const purchased = useRef(false);

  const load = () => api.get(`/bookings/${code}`, { k }).then(setB).catch((e) => setErr(e.message));
  useEffect(() => { load(); }, [code, k]);

  // Conversión (solo cuando el SERVIDOR confirma que hay pago): una vez por reserva.
  useEffect(() => {
    if (!b || pay !== 'paid' || b.paid <= 0 || purchased.current) return;
    purchased.current = true;
    let seen = false;
    try { seen = sessionStorage.getItem('bkp_pur_' + b.code) === '1'; sessionStorage.setItem('bkp_pur_' + b.code, '1'); } catch (e) { /* sin almacenamiento */ }
    if (!seen) track(cfg, 'purchase', { transaction_id: b.code, value: b.paid, currency: b.currency, items: [{ item_id: b.service.id, item_name: b.service.name, price: b.total, quantity: b.participants }] });
  }, [b && b.status, pay]);

  if (err && !b) return <div className="bkp-wrap"><div className="bkp-banner bkp-banner--err" role="alert">{err}</div><Lookup cfg={cfg} api={api} /></div>;
  if (!b) return <div className="bkp-wrap"><div className="bkp-skel-card" aria-busy="true" /></div>;

  const confirmed = ['confirmed', 'completed'].includes(b.status);
  // Avisos de por qué no se puede reprogramar/cancelar, sin repetir el mismo texto.
  const blockedNotes = Array.from(new Set([
    !b.can_reschedule ? b.reschedule_message : '',
    !b.can_cancel ? b.cancel_message : '',
  ].filter(Boolean)));
  const st = b.status;
  let hero;
  if (pay === 'conflict') hero = <Hero tone="warn" icon="!" title="Recibimos tu pago, pero el horario ya no estaba disponible" text="Te devolveremos el monto completo automáticamente. Puedes reservar otro horario cuando quieras." />;
  else if (confirmed) hero = <Hero tone="ok" icon="✓" title="¡Reserva confirmada!" text={b.success_message || `Te enviamos los detalles a tu correo. Código: ${b.code}`} />;
  else if (st === 'pending') hero = <Hero tone="info" icon="…" title="Recibimos tu solicitud" text="Tu reserva quedó pendiente de confirmación. Te avisaremos por correo apenas esté aprobada." />;
  else if (st === 'pending_payment') hero = ['failed', 'aborted', 'timeout', 'error'].includes(pay)
    ? <Hero tone="warn" icon="!" title={pay === 'failed' ? 'El pago fue rechazado' : pay === 'error' ? 'No pudimos confirmar tu pago' : 'El pago no se completó'} text={pay === 'error' ? 'Si tu banco ya te cobró, tu reserva se confirmará sola en unos minutos. Si no, puedes reintentar.' : 'Tu horario sigue retenido por unos minutos. Puedes reintentar el pago.'} />
    : <Hero tone="info" icon="…" title="Esperando tu pago" text="Tu horario está retenido mientras completas el pago." />;
  else if (st === 'cancelled') hero = <Hero tone="neutral" icon="×" title="Reserva cancelada" text={b.refunded > 0 ? `Se reembolsó ${money(b.refunded, b.currency)}. Puede tardar algunos días en reflejarse según tu banco.` : 'Esta reserva fue cancelada.'} />;
  else hero = <Hero tone="neutral" icon="×" title={st === 'expired' ? 'La retención del horario expiró' : 'Reserva no vigente'} text="Puedes hacer una nueva reserva cuando quieras." />;

  async function retry() {
    setBusy(true); setMsg('');
    try { const r = await api.post(`/bookings/${code}/pay`, { k }); postForm(r.checkout.redirect.url, r.checkout.redirect.fields, r.checkout.redirect.method); } catch (e) { setMsg(e.message); setBusy(false); }
  }
  const mapUrl = b.branch.embed_url;

  return (
    <div className="bkp-wrap bkp-status">
      {hero}
      {msg ? <div className="bkp-banner bkp-banner--err" role="alert">{msg}</div> : null}

      {b.can_pay ? (
        <div className="bkp-banner bkp-banner--warn bkp-pay">
          <span>Completa tu pago de <b>{money(b.deposit_due, b.currency)}</b>{b.hold_expires_ts ? <> · Horario retenido por <Countdown until={b.hold_expires_ts} onEnd={load} /></> : null}</span>
          <button type="button" className="bkp-btn bkp-btn--primary" onClick={retry} disabled={busy}>{busy ? '…' : T(cfg, 'retry_pay')}</button>
        </div>
      ) : null}

      <div className="bkp-card">
        <div className="bkp-card__row"><span className="bkp-k">Servicio</span><b>{b.service.name}</b></div>
        <div className="bkp-card__row"><span className="bkp-k">Fecha</span><b className="bkp-cap">{tsDate(b.start_ts, b.timezone)}</b></div>
        <div className="bkp-card__row"><span className="bkp-k">Hora</span><b>{tsTime(b.start_ts, b.timezone)} – {tsTime(b.end_ts, b.timezone)}</b></div>
        <div className="bkp-card__row"><span className="bkp-k">Profesional</span><b>{b.professional.name}</b></div>
        {!b.service.is_online ? <div className="bkp-card__row"><span className="bkp-k">Lugar</span><b>{b.branch.name}{b.branch.address ? ` · ${b.branch.address}` : ''}{b.branch.city ? `, ${b.branch.city}` : ''}</b></div> : null}
        <div className="bkp-card__row"><span className="bkp-k">Código</span><b className="bkp-mono">{b.code}</b></div>
        {b.total > 0 ? (
          <>
            <hr />
            {b.discount > 0 ? <div className="bkp-card__row"><span className="bkp-k">Descuento {b.coupon_code}</span><b>−{money(b.discount, b.currency)}</b></div> : null}
            <div className="bkp-card__row"><span className="bkp-k">Total</span><b>{money(b.total, b.currency)}</b></div>
            {b.paid > 0 ? <div className="bkp-card__row"><span className="bkp-k">Pagado</span><b>{money(b.paid, b.currency)}</b></div> : null}
            {b.refunded > 0 ? <div className="bkp-card__row"><span className="bkp-k">Reembolsado</span><b>−{money(b.refunded, b.currency)}</b></div> : null}
            {confirmed && b.total - (b.paid - b.refunded) > 0 ? <div className="bkp-card__row"><span className="bkp-k">{T(cfg, 'balance')}</span><b>{money(b.total - (b.paid - b.refunded), b.currency)}</b></div> : null}
          </>
        ) : null}
      </div>

      {confirmed && b.service.is_online ? (
        <div className="bkp-card bkp-card--meet">
          <div><b>Consulta online</b><p>{b.meeting_url ? 'Entra a la videollamada a la hora de tu cita.' : 'Te enviaremos el enlace de la videollamada por correo antes de la cita.'}</p></div>
          {b.meeting_url ? <a className="bkp-btn bkp-btn--primary" href={b.meeting_url} target="_blank" rel="noopener noreferrer">{T(cfg, 'join_meet')}</a> : null}
        </div>
      ) : null}

      {!b.service.is_online && (b.branch.directions_url || mapUrl) && st !== 'cancelled' && st !== 'expired' ? (
        <div className="bkp-card bkp-card--map">
          {mapUrl ? <iframe title={`Mapa de ${b.branch.name}`} src={mapUrl} loading="lazy" referrerPolicy="no-referrer-when-downgrade" /> : null}
          {b.branch.directions_url ? <a className="bkp-btn" href={b.branch.directions_url} target="_blank" rel="noopener noreferrer">📍 {T(cfg, 'directions')}</a> : null}
        </div>
      ) : null}

      <div className="bkp-linkrow">
        {confirmed || st === 'pending' ? <a className="bkp-btn" href={b.ics_url}>🗓 {T(cfg, 'add_calendar')}</a> : null}
        {b.receipt_url ? <a className="bkp-btn" href={b.receipt_url} target="_blank" rel="noopener noreferrer">🧾 {T(cfg, 'receipt')}</a> : null}
      </div>

      {['pending', 'pending_payment', 'confirmed'].includes(st) ? (
        <div className="bkp-manage">
          <h3>{T(cfg, 'manage')}</h3>
          <div className="bkp-row">
            <button type="button" className="bkp-btn" disabled={!b.can_reschedule} onClick={() => setPanel(panel === 'resch' ? '' : 'resch')}>{T(cfg, 'reschedule')}</button>
            <button type="button" className="bkp-btn bkp-btn--danger" disabled={!b.can_cancel} onClick={() => setPanel(panel === 'cancel' ? '' : 'cancel')}>{T(cfg, 'cancel_booking')}</button>
          </div>
          {blockedNotes.map((n) => <small key={n} className="bkp-muted">{n}</small>)}
          {panel === 'cancel' ? <CancelPanel cfg={cfg} api={api} b={b} k={k} onDone={(nb) => { setB(nb); setPanel(''); }} onClose={() => setPanel('')} /> : null}
          {panel === 'resch' ? <ReschedulePanel cfg={cfg} api={api} b={b} k={k} onDone={(nb) => { setB(nb); setPanel(''); setMsg(''); }} onClose={() => setPanel('')} /> : null}
        </div>
      ) : null}

      {b.policy_text && !blockedNotes.length ? <p className="bkp-policy">{b.policy_text}</p> : null}
      <p className="bkp-muted bkp-small">Guarda este enlace para gestionar tu reserva más tarde: <a href={b.manage_url}>{b.manage_url.length > 60 ? 'enlace de gestión' : b.manage_url}</a></p>
      <p><a className="bkp-btn bkp-btn--ghost" href={cfg.page_url}>Hacer otra reserva</a></p>
    </div>
  );
}

function CancelPanel({ cfg, api, b, k, onDone, onClose }) {
  const [reason, setReason] = useState('');
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState('');
  async function go() {
    setBusy(true); setErr('');
    try { const r = await api.post(`/bookings/${b.code}/cancel`, { k, reason }); track(cfg, 'bkp_booking_cancelled', { transaction_id: b.code }); onDone(r.booking); } catch (e) { setErr(e.message); setBusy(false); }
  }
  return (
    <div className="bkp-panel-inline">
      <p>¿Seguro que quieres cancelar tu reserva? Se liberará el horario y te avisaremos por correo.{b.paid > 0 ? ' El reembolso de lo pagado se gestiona según nuestra política.' : ''}</p>
      <textarea rows="2" placeholder="Motivo (opcional)" value={reason} onInput={(e) => setReason(e.target.value)} />
      {err ? <div className="bkp-banner bkp-banner--err" role="alert">{err}</div> : null}
      <div className="bkp-row"><button type="button" className="bkp-btn bkp-btn--danger" disabled={busy} onClick={go}>{busy ? '…' : 'Sí, cancelar reserva'}</button><button type="button" className="bkp-btn bkp-btn--ghost" onClick={onClose}>Volver</button></div>
    </div>
  );
}

function ReschedulePanel({ cfg, api, b, k, onDone, onClose }) {
  const tz = b.timezone;
  const today = todayIn(tz);
  const [ym, setYm] = useState({ y: Number(today.slice(0, 4)), m: Number(today.slice(5, 7)) });
  const [days, setDays] = useState({});
  const [date, setDate] = useState('');
  const [slot, setSlot] = useState(null);
  const [loading, setLoading] = useState(false);
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState('');
  const hops = useRef(0);
  useEffect(() => {
    setLoading(true);
    const [from, to] = monthRange(ym.y, ym.m);
    api.get('/availability', { service_id: b.service.id, branch_id: b.branch.id, professional_id: b.professional.id, participants: b.participants, from: from < today ? today : from, to, booking: b.code, k })
      .then((r) => {
        setDays(r.days || {});
        // Sin horarios este mes: avanza al siguiente (hasta 6 meses) para no mostrar un calendario vacío.
        if (!Object.keys(r.days || {}).length && !date && hops.current < 6) { hops.current += 1; setYm((o) => (o.m === 12 ? { y: o.y + 1, m: 1 } : { y: o.y, m: o.m + 1 })); }
      }).catch((e) => setErr(e.message)).finally(() => setLoading(false));
  }, [ym.y, ym.m]);
  const slots = days[date] || [];
  const move = (d) => setYm((o) => { const n = o.m + d; return n < 1 ? { y: o.y - 1, m: 12 } : n > 12 ? { y: o.y + 1, m: 1 } : { y: o.y, m: n }; });
  async function go() {
    setBusy(true); setErr('');
    try { const r = await api.post(`/bookings/${b.code}/reschedule`, { k, start_ts: slot.ts }); track(cfg, 'bkp_booking_rescheduled', { transaction_id: b.code }); onDone(r); } catch (e) { setErr(e.message); setBusy(false); }
  }
  return (
    <div className="bkp-panel-inline">
      <p>Elige tu nuevo horario con <b>{b.professional.name}</b> (o con quien tenga disponibilidad).</p>
      <div className="bkp-datetime">
        <Calendar year={ym.y} month={ym.m} days={days} loading={loading} selected={date} tz={tz} onSelect={(d) => { setDate(d); setSlot(null); }} onMonth={move} />
        <div className="bkp-slots">
          <h4>{date ? <span className="bkp-cap">{dayLabel(date)}</span> : 'Elige un día'}</h4>
          <div className="bkp-slotgrid">{slots.map((s) => <button key={s.ts} type="button" className={'bkp-slot' + (slot && slot.ts === s.ts ? ' is-sel' : '')} onClick={() => setSlot(s)}>{s.time}</button>)}</div>
          {date && !slots.length && !loading ? <p className="bkp-muted">{T(cfg, 'no_slots')}</p> : null}
        </div>
      </div>
      {err ? <div className="bkp-banner bkp-banner--err" role="alert">{err}</div> : null}
      <div className="bkp-row"><button type="button" className="bkp-btn bkp-btn--primary" disabled={!slot || busy} onClick={go}>{busy ? '…' : 'Confirmar cambio'}</button><button type="button" className="bkp-btn bkp-btn--ghost" onClick={onClose}>Volver</button></div>
    </div>
  );
}

/** Recuperar el acceso a una reserva con correo + código. */
export function Lookup({ cfg, api }) {
  const [f, setF] = useState({ email: '', code: '' });
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState('');
  async function go(e) {
    e.preventDefault(); setBusy(true); setErr('');
    try { const r = await api.post('/lookup', f); const u = new URL(window.location.href); u.searchParams.set('bkp_booking', r.code); u.searchParams.set('bkp_k', r.k); window.location.href = u.toString(); } catch (x) { setErr(x.message); setBusy(false); }
  }
  return (
    <form className="bkp-card bkp-lookup" onSubmit={go}>
      <h3>{T(cfg, 'lookup_title')}</h3>
      <p className="bkp-muted">Ingresa el correo con que reservaste y tu código de reserva (lo recibiste por correo).</p>
      <div className="bkp-field"><label>{T(cfg, 'email')}<input type="email" required value={f.email} onInput={(e) => setF({ ...f, email: e.target.value })} autoComplete="email" /></label></div>
      <div className="bkp-field"><label>{T(cfg, 'booking_code')}<input required value={f.code} onInput={(e) => setF({ ...f, code: e.target.value.toUpperCase() })} placeholder="AB12CD34EF" autoComplete="off" /></label></div>
      {err ? <div className="bkp-banner bkp-banner--err" role="alert">{err}</div> : null}
      <button type="submit" className="bkp-btn bkp-btn--primary" disabled={busy}>{busy ? '…' : T(cfg, 'find')}</button>
    </form>
  );
}
