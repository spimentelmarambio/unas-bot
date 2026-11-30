import { useState, useEffect, useMemo, useRef } from 'preact/hooks';
import Calendar from './Calendar';
import { money, dayLabel, todayIn, monthRange, rutValid, rutFormat, track, attribution, gaClientId, postForm } from './util';

const T = (cfg, k) => cfg.i18n[k] || k;

function Icon({ name }) {
  const p = {
    pin: 'M12 21s-7-6.2-7-11.5a7 7 0 0 1 14 0C19 14.8 12 21 12 21zM12 12a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5z',
    clock: 'M12 7v5l3 2M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0z',
    user: 'M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM4.5 21c0-4 3.4-6.5 7.5-6.5s7.5 2.5 7.5 6.5',
    video: 'M3 7.5A2.5 2.5 0 0 1 5.5 5h7A2.5 2.5 0 0 1 15 7.5v9a2.5 2.5 0 0 1-2.5 2.5h-7A2.5 2.5 0 0 1 3 16.5zM15 10l6-3v10l-6-3',
    check: 'M5 12.5l4.6 4.6L19 7.5',
    cal: 'M5 4h14a2 2 0 0 1 2 2v13a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2zM8 2.5V6M16 2.5V6M3 10h18',
    tag: 'M3 12V4.5A1.5 1.5 0 0 1 4.5 3H12l9 9-8.5 8.5L3 12zM7.8 7.8h.01',
    users: 'M9 11a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7zM2.5 20c0-3.5 2.9-6 6.5-6s6.5 2.5 6.5 6M17 4.5a3.5 3.5 0 0 1 0 6.5M19 14.5c1.8.7 2.5 2.6 2.5 5.5',
  }[name];
  return <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true"><path d={p} /></svg>;
}

function Avatar({ name, src, color, size = 44 }) {
  const ini = String(name || '?').split(/\s+/).filter(Boolean).slice(0, 2).map((s) => s[0].toUpperCase()).join('');
  if (src) return <img className="bkp-avatar" src={src} alt="" width={size} height={size} loading="lazy" />;
  return <span className="bkp-avatar" style={{ width: size, height: size, background: (color || '#0B2A5B') + '22', color: color ? `color-mix(in srgb, ${color} 35%, var(--bkp-text))` : 'var(--bkp-primary)' }}>{ini}</span>;
}

export default function Booking({ cfg, api }) {
  const pre = cfg.preset;
  const S = cfg.settings;
  const branches = cfg.branches;
  const tzOf = (id) => (branches.find((b) => b.id === id) || {}).timezone || 'America/Santiago';

  const [st, setSt] = useState(() => ({
    branch: pre.branch || (branches.length === 1 ? branches[0].id : 0),
    service: pre.service || 0,
    pro: pre.professional || 0,
    participants: 1,
    date: '',
    slot: null,
    cat: pre.category || 0,
  }));
  const set = (p) => setSt((o) => ({ ...o, ...p }));
  const service = cfg.services.find((s) => s.id === st.service);
  const branch = branches.find((b) => b.id === st.branch);
  const showPros = S['form.show_professional_step'] && !pre.professional;
  const prosFor = useMemo(() => cfg.professionals.filter((p) => p.branch_ids.includes(st.branch) && p.links[String(st.service)]), [st.branch, st.service]);
  const pro = prosFor.find((p) => p.id === st.pro);

  const steps = useMemo(() => {
    const a = [];
    if (branches.length > 1 && !pre.branch) a.push('branch');
    if (!pre.service) a.push('service');
    if (showPros && (S['form.allow_any_professional'] ? true : true)) a.push('pro');
    a.push('time', 'details');
    return a;
  }, []);
  const [qt, setQt] = useState(null);
  useEffect(() => { setQt(null); }, [st.service, st.pro, st.participants]);
  const [si, setSi] = useState(0);
  const step = steps[si];
  const root = useRef(null);

  useEffect(() => { track(cfg, 'bkp_view_form', { page: window.location.pathname }); }, []);
  // Abandono: al salir sin terminar, se informa el último paso alcanzado.
  const doneRef = useRef(false);
  useEffect(() => {
    const f = () => { if (!doneRef.current && si > 0) track(cfg, 'bkp_abandon', { last_step: steps[si], step_index: si + 1 }); };
    window.addEventListener('pagehide', f);
    return () => window.removeEventListener('pagehide', f);
  }, [si]);

  const go = (n) => { setSi(n); if (root.current) root.current.scrollIntoView({ behavior: 'smooth', block: 'start' }); };
  const next = () => go(Math.min(steps.length - 1, si + 1));
  const back = () => go(Math.max(0, si - 1));

  const labels = { branch: T(cfg, 'step_branch'), service: T(cfg, 'step_service'), pro: T(cfg, 'step_pro'), time: T(cfg, 'step_date'), details: T(cfg, 'step_details') };

  const priceFor = () => {
    if (!service) return 0;
    const o = pro && pro.links[String(service.id)] && pro.links[String(service.id)].price;
    return (o !== null && o !== undefined ? o : service.price) * st.participants;
  };

  return (
    <div className="bkp-wrap" ref={root}>
      <header className="bkp-head">
        <h2>{S['form.title']}</h2>
        {S['form.subtitle'] ? <p>{S['form.subtitle']}</p> : null}
        {cfg.payments.test_mode && cfg.payments.available && S['payments.mode'] !== 'none' && step !== 'details' ? <div className="bkp-banner bkp-banner--warn">{T(cfg, 'test_mode')}</div> : null}
      </header>

      <ol className="bkp-stepper" aria-label="Progreso">
        {steps.map((s, i) => (
          <li key={s} className={(i === si ? 'is-active ' : '') + (i < si ? 'is-done' : '')} aria-current={i === si ? 'step' : undefined}>
            <button type="button" disabled={i > si} onClick={() => go(i)}><span>{i < si ? '✓' : i + 1}</span><em>{labels[s]}</em></button>
          </li>
        ))}
      </ol>

      <div className="bkp-grid">
        <section className="bkp-panel" aria-live="polite">
          {step === 'branch' ? (
            <div className="bkp-list">
              {branches.map((b) => (
                <button key={b.id} type="button" className={'bkp-choice' + (st.branch === b.id ? ' is-sel' : '')} onClick={() => { set({ branch: b.id, service: pre.service || 0, pro: 0, date: '', slot: null }); track(cfg, 'bkp_select_branch', { branch_id: b.id, branch_name: b.name }); next(); }}>
                  <span className="bkp-choice__icon"><Icon name="pin" /></span>
                  <span className="bkp-choice__body"><b>{b.name}</b><small>{[b.address, b.city].filter(Boolean).join(', ')}</small></span>
                  <span className="bkp-choice__go">›</span>
                </button>
              ))}
            </div>
          ) : null}

          {step === 'service' ? <ServiceStep cfg={cfg} st={st} set={set} next={next} /> : null}

          {step === 'pro' ? (
            <div className="bkp-list">
              {S['form.allow_any_professional'] ? (
                <button type="button" className={'bkp-choice' + (st.pro === 0 ? ' is-sel' : '')} onClick={() => { set({ pro: 0, date: '', slot: null }); track(cfg, 'bkp_select_professional', { professional: 'any' }); next(); }}>
                  <span className="bkp-choice__icon"><Icon name="users" /></span>
                  <span className="bkp-choice__body"><b>{T(cfg, 'any_pro')}</b><small>{T(cfg, 'any_pro_desc')}</small></span>
                  <span className="bkp-choice__go">›</span>
                </button>
              ) : null}
              {prosFor.map((p) => {
                const o = p.links[String(st.service)];
                return (
                  <button key={p.id} type="button" className={'bkp-choice' + (st.pro === p.id ? ' is-sel' : '')} onClick={() => { set({ pro: p.id, date: '', slot: null }); track(cfg, 'bkp_select_professional', { professional_id: p.id, professional: p.name }); next(); }}>
                    {S['form.show_photos'] ? <Avatar name={p.name} src={p.photo_url} color={p.color} /> : <span className="bkp-choice__icon"><Icon name="user" /></span>}
                    <span className="bkp-choice__body"><b>{p.name}</b><small>{p.title}{p.bio ? ` · ${p.bio.slice(0, 80)}${p.bio.length > 80 ? '…' : ''}` : ''}</small></span>
                    {S['form.show_prices'] && o && o.price !== null && service && o.price !== service.price ? <span className="bkp-price">{money(o.price, service.currency)}</span> : null}
                    <span className="bkp-choice__go">›</span>
                  </button>
                );
              })}
              {prosFor.length === 0 ? <p className="bkp-empty">No hay profesionales disponibles para este servicio en la sucursal elegida.</p> : null}
            </div>
          ) : null}

          {step === 'time' ? <TimeStep cfg={cfg} api={api} st={st} set={set} service={service} tz={tzOf(st.branch)} next={next} /> : null}
          {step === 'details' ? <DetailsStep cfg={cfg} api={api} onQuote={setQt} st={st} service={service} pro={pro} branch={branch} tz={tzOf(st.branch)} onDone={() => { doneRef.current = true; }} onBackToTime={() => go(steps.indexOf('time'))} /> : null}

          {si > 0 ? <div className="bkp-nav"><button type="button" className="bkp-btn bkp-btn--ghost" onClick={back}>‹ {T(cfg, 'back')}</button></div> : null}
        </section>

        <aside className="bkp-summary" aria-label={T(cfg, 'summary')}>
          <h3>{T(cfg, 'summary')}</h3>
          <ul>
            <li className={branch ? 'ok' : ''}><Icon name="pin" /><span>{branch ? <><b>{branch.name}</b><small>{branch.address}</small></> : <em>{T(cfg, 'step_branch')}</em>}</span></li>
            <li className={service ? 'ok' : ''}><Icon name="tag" /><span>{service ? <><b>{service.name}</b><small>{service.duration} {T(cfg, 'minutes')}{service.is_online ? ` · ${T(cfg, 'online')}` : ''}</small></> : <em>{T(cfg, 'step_service')}</em>}</span></li>
            {showPros ? <li className={service ? 'ok' : ''}><Icon name="user" /><span>{service ? <b>{pro ? pro.name : T(cfg, 'any_pro')}</b> : <em>{T(cfg, 'step_pro')}</em>}</span></li> : null}
            <li className={st.slot ? 'ok' : ''}><Icon name="cal" /><span>{st.slot ? <><b className="bkp-cap">{dayLabel(st.date, { weekday: 'long', day: 'numeric', month: 'long' })}</b><small>{st.slot.time} hrs</small></> : <em>{T(cfg, 'step_date')}</em>}</span></li>
          </ul>
          {service && S['form.show_prices'] ? (
            <>
              {qt && qt.discount > 0 ? <div className="bkp-summary__disc"><span>{T(cfg, 'discount')}</span><b>−{money(qt.discount, qt.currency)}</b></div> : null}
              <div className="bkp-summary__total"><span>{T(cfg, 'total')}</span><b>{(qt ? qt.total : priceFor()) > 0 ? money(qt ? qt.total : priceFor(), service.currency) : T(cfg, 'free')}</b></div>
            </>
          ) : null}
        </aside>
      </div>
    </div>
  );
}

/* ---- Paso: servicio ---------------------------------------------------------------------------- */
function ServiceStep({ cfg, st, set, next }) {
  const S = cfg.settings;
  const list = cfg.services.filter((s) => s.branch_ids.includes(st.branch) && (!cfg.preset.category || s.category_id === cfg.preset.category));
  const cats = cfg.categories.filter((c) => list.some((s) => s.category_id === c.id));
  const shown = st.cat ? list.filter((s) => s.category_id === st.cat) : list;
  return (
    <div>
      {cats.length > 1 ? (
        <div className="bkp-chips" role="tablist">
          <button type="button" className={!st.cat ? 'is-sel' : ''} onClick={() => set({ cat: 0 })}>Todos</button>
          {cats.map((c) => <button key={c.id} type="button" className={st.cat === c.id ? 'is-sel' : ''} onClick={() => set({ cat: c.id })}>{c.name}</button>)}
        </div>
      ) : null}
      <div className="bkp-list">
        {shown.map((s) => (
          <button key={s.id} type="button" className={'bkp-choice bkp-choice--service' + (st.service === s.id ? ' is-sel' : '')} onClick={() => { set({ service: s.id, pro: cfg.preset.professional || 0, date: '', slot: null, participants: 1 }); track(cfg, 'bkp_select_service', { item_id: s.id, item_name: s.name, price: s.price, currency: s.currency }); next(); }}>
            {S['form.show_photos'] && s.image_url ? <img className="bkp-thumb" src={s.image_url} alt="" loading="lazy" /> : <span className="bkp-dotbar" style={{ background: s.color }} />}
            <span className="bkp-choice__body">
              <b>{s.name}</b>
              {s.description ? <small>{s.description.length > 110 ? s.description.slice(0, 110) + '…' : s.description}</small> : null}
              <span className="bkp-meta"><span><Icon name="clock" /> {s.duration} {T(cfg, 'minutes')}</span>{s.is_online ? <span><Icon name="video" /> {T(cfg, 'online')}</span> : null}{s.capacity > 1 ? <span><Icon name="users" /> hasta {s.capacity}</span> : null}</span>
            </span>
            {S['form.show_prices'] ? <span className="bkp-price">{s.price > 0 ? money(s.price, s.currency) : T(cfg, 'free')}</span> : null}
            <span className="bkp-choice__go">›</span>
          </button>
        ))}
        {shown.length === 0 ? <p className="bkp-empty">No hay servicios disponibles en esta sucursal.</p> : null}
      </div>
    </div>
  );
}

/* ---- Paso: fecha y hora ----------------------------------------------------------------------------- */
function TimeStep({ cfg, api, st, set, service, tz, next }) {
  const today = todayIn(tz);
  const [ym, setYm] = useState(() => ({ y: Number(today.slice(0, 4)), m: Number(today.slice(5, 7)) }));
  const [days, setDays] = useState({});
  const [loading, setLoading] = useState(false);
  const [err, setErr] = useState('');
  const [wl, setWl] = useState(false);
  const aborted = useRef(0);
  const hops = useRef(0);

  useEffect(() => {
    const id = ++aborted.current;
    setLoading(true);
    setErr('');
    const [from, to] = monthRange(ym.y, ym.m);
    api.get('/availability', { service_id: st.service, branch_id: st.branch, professional_id: st.pro, participants: st.participants, from: from < today ? today : from, to })
      .then((r) => {
        if (id !== aborted.current) return;
        setDays(r.days || {});
        const keys = Object.keys(r.days || {}).sort();
        // Sin horarios este mes: avanza solo al siguiente (hasta 6 meses) para no mostrar un calendario vacío.
        if (!keys.length && !st.date && hops.current < 6) { hops.current += 1; setYm((o) => (o.m === 12 ? { y: o.y + 1, m: 1 } : { y: o.y, m: o.m + 1 })); return; }
        // Salta al primer día con horarios si todavía no se eligió uno.
        if (!st.date && keys[0] && keys[0].slice(0, 7) === from.slice(0, 7)) set({ date: keys[0] });
      })
      .catch((e) => { if (id === aborted.current) setErr(e.message); })
      .finally(() => { if (id === aborted.current) setLoading(false); });
  }, [ym.y, ym.m, st.service, st.branch, st.pro, st.participants]);

  const slots = (days[st.date] || []);
  const groups = [[T(cfg, 'morning'), slots.filter((s) => Number(s.time.slice(0, 2)) < 12)], [T(cfg, 'afternoon'), slots.filter((s) => Number(s.time.slice(0, 2)) >= 12 && Number(s.time.slice(0, 2)) < 19)], [T(cfg, 'evening'), slots.filter((s) => Number(s.time.slice(0, 2)) >= 19)]].filter(([, l]) => l.length);
  const move = (d) => setYm((o) => { const n = o.m + d; return n < 1 ? { y: o.y - 1, m: 12 } : n > 12 ? { y: o.y + 1, m: 1 } : { y: o.y, m: n }; });
  const anyDay = Object.keys(days).length > 0;

  return (
    <div>
      {service && service.capacity > 1 ? (
        <div className="bkp-field bkp-field--inline">
          <label>{T(cfg, 'people')}</label>
          <div className="bkp-stepper-num">
            <button type="button" onClick={() => set({ participants: Math.max(1, st.participants - 1), slot: null })} aria-label="Menos">−</button>
            <span>{st.participants}</span>
            <button type="button" onClick={() => set({ participants: Math.min(service.capacity, st.participants + 1), slot: null })} aria-label="Más">+</button>
          </div>
        </div>
      ) : null}
      <div className="bkp-datetime">
        <Calendar year={ym.y} month={ym.m} days={days} loading={loading} selected={st.date} tz={tz} onSelect={(d) => set({ date: d, slot: null })} onMonth={move} />
        <div className="bkp-slots">
          <h4>{st.date ? <span className="bkp-cap">{dayLabel(st.date)}</span> : 'Elige un día'}</h4>
          {loading && !slots.length ? <div className="bkp-skel-grid">{Array.from({ length: 8 }).map((_, i) => <i key={i} />)}</div> : null}
          {err ? <div className="bkp-banner bkp-banner--err">{err}</div> : null}
          {!loading && st.date && slots.length === 0 && !err ? (
            <div className="bkp-noslots">
              <p>{T(cfg, 'no_slots')}</p>
              {!wl ? <button type="button" className="bkp-btn bkp-btn--ghost" onClick={() => setWl(true)}>{T(cfg, 'waitlist')}</button> : <Waitlist cfg={cfg} api={api} st={st} onClose={() => setWl(false)} />}
            </div>
          ) : null}
          {groups.map(([label, list]) => (
            <div key={label} className="bkp-slotgroup">
              <h5>{label}</h5>
              <div className="bkp-slotgrid">
                {list.map((s) => (
                  <button key={s.ts} type="button" className={'bkp-slot' + (st.slot && st.slot.ts === s.ts ? ' is-sel' : '')} onClick={() => { set({ slot: s }); track(cfg, 'bkp_select_slot', { date: st.date, time: s.time }); }}>
                    {s.time}{service && service.capacity > 1 ? <small>{s.spots} {T(cfg, 'spots_left')}</small> : null}
                  </button>
                ))}
              </div>
            </div>
          ))}
          {!loading && !anyDay && !err ? <p className="bkp-muted">No encontramos horarios este mes. Prueba con el mes siguiente ›</p> : null}
        </div>
      </div>
      <div className="bkp-actions"><button type="button" className="bkp-btn bkp-btn--primary" disabled={!st.slot} onClick={next}>{T(cfg, 'next')}</button></div>
    </div>
  );
}

function Waitlist({ cfg, api, st, onClose }) {
  const [f, setF] = useState({ name: '', email: '', phone: '', consent: false, website: '' });
  const [busy, setBusy] = useState(false);
  const [ok, setOk] = useState(false);
  const [err, setErr] = useState('');
  async function go(e) {
    e.preventDefault(); setBusy(true); setErr('');
    try { await api.post('/waitlist', { service_id: st.service, branch_id: st.branch, professional_id: st.pro, date: st.date, ...f }); setOk(true); } catch (x) { setErr(x.message); } finally { setBusy(false); }
  }
  if (ok) return <div className="bkp-banner bkp-banner--ok">{T(cfg, 'waitlist_ok')}</div>;
  return (
    <form className="bkp-miniform" onSubmit={go}>
      <input aria-label={T(cfg, 'first_name')} placeholder={T(cfg, 'first_name')} required value={f.name} onInput={(e) => setF({ ...f, name: e.target.value })} />
      <input aria-label={T(cfg, 'email')} placeholder={T(cfg, 'email')} type="email" required value={f.email} onInput={(e) => setF({ ...f, email: e.target.value })} />
      <input className="bkp-hp" tabIndex={-1} autoComplete="off" aria-hidden="true" value={f.website} onInput={(e) => setF({ ...f, website: e.target.value })} />
      <label className="bkp-check"><input type="checkbox" checked={f.consent} onChange={(e) => setF({ ...f, consent: e.target.checked })} required /><span>{cfg.settings['form.consent_text']}</span></label>
      {err ? <div className="bkp-banner bkp-banner--err">{err}</div> : null}
      <div className="bkp-row"><button type="submit" className="bkp-btn bkp-btn--primary" disabled={busy}>{busy ? '…' : T(cfg, 'waitlist')}</button><button type="button" className="bkp-btn bkp-btn--ghost" onClick={onClose}>Cancelar</button></div>
    </form>
  );
}

/* ---- Paso: datos, cupón y pago -------------------------------------------------------------------------- */
function DetailsStep({ cfg, api, onQuote, st, service, pro, branch, tz, onDone, onBackToTime }) {
  const S = cfg.settings;
  const [c, setC] = useState({ first_name: '', last_name: '', email: '', phone: '', rut: '', notes: '', marketing: false });
  const [consent, setConsent] = useState(false);
  const [coupon, setCoupon] = useState('');
  const [applied, setApplied] = useState('');
  const [quote, setQuote] = useState(null);
  const [payOpt, setPayOpt] = useState('');
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState('');
  const [fieldErr, setFieldErr] = useState({});
  const [qErr, setQErr] = useState('');
  const openedAt = useRef(Math.floor(Date.now() / 1000));
  const [hp, setHp] = useState('');
  const set = (k, v) => { setC((o) => ({ ...o, [k]: v })); setFieldErr((e) => ({ ...e, [k]: '' })); };

  const fetchQuote = (code) => api.post('/quote', { service_id: st.service, branch_id: st.branch, professional_id: st.pro, participants: st.participants, coupon_code: code, email: c.email })
    .then((q) => { setQuote(q); if (onQuote) onQuote(q); return q; }).catch((e) => setQErr(e.message));

  useEffect(() => {
    fetchQuote('').then((q) => {
      if (q) track(cfg, 'begin_checkout', { currency: q.currency, value: q.total, items: [{ item_id: service.id, item_name: service.name, price: q.total, quantity: st.participants }] });
    });
  }, []);

  async function applyCoupon() {
    if (!coupon.trim()) return;
    const q = await fetchQuote(coupon.trim());
    if (q) { setApplied(q.coupon ? q.coupon.code : ''); if (!q.coupon) setQErr(q.coupon_message || 'El cupón no es válido.'); else setQErr(''); }
  }
  async function removeCoupon() { setCoupon(''); setApplied(''); setQErr(''); await fetchQuote(''); }

  const terms = quote ? quote.terms : null;
  const payMode = terms ? terms.mode : 'none';
  const canPay = cfg.payments.available && payMode !== 'none' && quote && quote.total > 0;
  useEffect(() => {
    if (!terms) return;
    if (payMode === 'required') setPayOpt(terms.can_deposit ? 'deposit' : 'full');
    else if (payMode === 'optional') setPayOpt((o) => o || 'later');
    else setPayOpt('later');
  }, [quote && quote.total, payMode]);

  function validate() {
    const e = {};
    if (!c.first_name.trim()) e.first_name = 'Ingresa tu nombre.';
    if (!/^\S+@\S+\.\S+$/.test(c.email)) e.email = 'Ingresa un correo válido.';
    if (S['form.require_phone'] && c.phone.replace(/\D/g, '').length < 8) e.phone = 'Ingresa un teléfono de contacto.';
    if (c.rut && !rutValid(c.rut)) e.rut = 'El RUT no es válido. Revisa el dígito verificador.';
    if (S['form.ask_rut'] && S['form.require_rut'] && !c.rut) e.rut = 'Ingresa tu RUT.';
    if (!consent) e.consent = 'Debes aceptar para continuar.';
    setFieldErr(e);
    return Object.keys(e).length === 0;
  }

  async function submit(ev) {
    ev.preventDefault();
    if (!validate()) { const first = document.querySelector('.bkp-root .has-error input'); if (first) first.focus(); return; }
    setBusy(true); setErr('');
    try {
      const r = await api.post('/bookings', {
        service_id: st.service, branch_id: st.branch, professional_id: st.pro, start_ts: st.slot.ts, participants: st.participants,
        customer: { first_name: c.first_name, last_name: c.last_name, email: c.email, phone: c.phone, rut: c.rut, marketing_consent: c.marketing },
        consent, notes: c.notes, coupon_code: applied, pay_option: canPay ? payOpt : 'later',
        attribution: attribution(), ga_client_id: gaClientId(), website: hp, opened_at: openedAt.current,
      });
      onDone();
      track(cfg, 'bkp_booking_created', { transaction_id: r.booking.code, value: r.booking.total, currency: r.booking.currency, payment_pending: !!r.checkout });
      try { sessionStorage.setItem('bkp_last', JSON.stringify({ code: r.booking.code, k: r.access_key })); } catch (e) { /* sin almacenamiento */ }
      if (r.checkout) { postForm(r.checkout.redirect.url, r.checkout.redirect.fields, r.checkout.redirect.method); return; }
      window.location.href = r.confirmation_url;
    } catch (e) {
      setBusy(false);
      if (e.status === 409) { setErr(e.message); } else setErr(e.message);
      if (e.data && e.data.fields) setFieldErr(e.data.fields);
    }
  }

  const due = quote ? (payOpt === 'deposit' ? terms.deposit : payOpt === 'full' ? quote.total : 0) : 0;

  return (
    <form className="bkp-form" onSubmit={submit} noValidate>
      <div className="bkp-formgrid">
        <Field label={T(cfg, 'first_name')} err={fieldErr.first_name} required><input autoComplete="given-name" value={c.first_name} onInput={(e) => set('first_name', e.target.value)} /></Field>
        <Field label={T(cfg, 'last_name')}><input autoComplete="family-name" value={c.last_name} onInput={(e) => set('last_name', e.target.value)} /></Field>
        <Field label={T(cfg, 'email')} err={fieldErr.email} required><input type="email" inputMode="email" autoComplete="email" value={c.email} onInput={(e) => set('email', e.target.value)} /></Field>
        <Field label={T(cfg, 'phone')} err={fieldErr.phone} required={S['form.require_phone']}><input type="tel" inputMode="tel" autoComplete="tel" placeholder="+56 9 1234 5678" value={c.phone} onInput={(e) => set('phone', e.target.value)} /></Field>
        {S['form.ask_rut'] ? <Field label={T(cfg, 'rut')} err={fieldErr.rut} required={S['form.require_rut']}><input autoComplete="off" placeholder="12.345.678-5" value={c.rut} onInput={(e) => set('rut', e.target.value)} onBlur={() => c.rut && rutValid(c.rut) && set('rut', rutFormat(c.rut))} /></Field> : null}
        {S['form.show_notes'] ? <Field label={T(cfg, 'notes')} full><textarea rows="2" value={c.notes} onInput={(e) => set('notes', e.target.value)} /></Field> : null}
        <input className="bkp-hp" tabIndex={-1} autoComplete="off" aria-hidden="true" name="website" value={hp} onInput={(e) => setHp(e.target.value)} />
      </div>

      <div className="bkp-coupon">
        <label>{T(cfg, 'coupon')}</label>
        {applied ? (
          <div className="bkp-banner bkp-banner--ok"><span>✓ <b>{applied}</b> aplicado</span><button type="button" onClick={removeCoupon}>Quitar</button></div>
        ) : (
          <div className="bkp-row"><input value={coupon} onInput={(e) => setCoupon(e.target.value.toUpperCase())} placeholder="CÓDIGO" onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); applyCoupon(); } }} /><button type="button" className="bkp-btn" onClick={applyCoupon} disabled={!coupon.trim()}>{T(cfg, 'apply')}</button></div>
        )}
        {qErr ? <small className="bkp-err" role="alert">{qErr}</small> : null}
      </div>

      {quote ? (
        <div className="bkp-pricebox">
          <div><span>{service.name}{st.participants > 1 ? ` × ${st.participants}` : ''}</span><span>{money(quote.subtotal, quote.currency)}</span></div>
          {quote.discount > 0 ? <div className="is-disc"><span>{T(cfg, 'discount')}</span><span>−{money(quote.discount, quote.currency)}</span></div> : null}
          <div className="is-total"><span>{T(cfg, 'total')}</span><b>{money(quote.total, quote.currency)}</b></div>
        </div>
      ) : null}

      {canPay ? (
        <fieldset className="bkp-payopts">
          <legend>{payMode === 'required' ? 'Pago online' : '¿Cómo quieres pagar?'}</legend>
          {payMode === 'optional' ? <label className={'bkp-radio' + (payOpt === 'later' ? ' is-sel' : '')}><input type="radio" name="pay" checked={payOpt === 'later'} onChange={() => setPayOpt('later')} /><span><b>{T(cfg, 'pay_later')}</b><small>Reserva sin cobro ahora.</small></span></label> : null}
          {terms.can_deposit ? <label className={'bkp-radio' + (payOpt === 'deposit' ? ' is-sel' : '')}><input type="radio" name="pay" checked={payOpt === 'deposit'} onChange={() => setPayOpt('deposit')} /><span><b>{T(cfg, 'pay_deposit')} · {money(terms.deposit, quote.currency)}</b><small>{T(cfg, 'balance')}: {money(quote.total - terms.deposit, quote.currency)}</small></span></label> : null}
          {terms.allow_full ? <label className={'bkp-radio' + (payOpt === 'full' ? ' is-sel' : '')}><input type="radio" name="pay" checked={payOpt === 'full'} onChange={() => setPayOpt('full')} /><span><b>{T(cfg, 'pay_full')} · {money(quote.total, quote.currency)}</b><small>Pago seguro con Webpay (Transbank).</small></span></label> : null}
        </fieldset>
      ) : null}
      {cfg.payments.test_mode && canPay && payOpt !== 'later' ? <div className="bkp-banner bkp-banner--warn">{T(cfg, 'test_mode')}</div> : null}

      <label className={'bkp-check' + (fieldErr.consent ? ' has-error' : '')}>
        <input type="checkbox" checked={consent} onChange={(e) => { setConsent(e.target.checked); setFieldErr((f) => ({ ...f, consent: '' })); }} />
        <span>{S['form.consent_text']} {S['form.privacy_url'] ? <a href={S['form.privacy_url']} target="_blank" rel="noopener noreferrer">({T(cfg, 'privacy')})</a> : null} {S['form.terms_url'] ? <a href={S['form.terms_url']} target="_blank" rel="noopener noreferrer">({T(cfg, 'terms')})</a> : null}</span>
      </label>
      {fieldErr.consent ? <small className="bkp-err" role="alert">{fieldErr.consent}</small> : null}
      <label className="bkp-check"><input type="checkbox" checked={c.marketing} onChange={(e) => set('marketing', e.target.checked)} /><span>{T(cfg, 'marketing')}</span></label>
      {S['policy.text'] ? <p className="bkp-policy">{S['policy.text']}</p> : null}

      {err ? <div className="bkp-banner bkp-banner--err" role="alert"><span>{err}</span>{err.toLowerCase().includes('horario') ? <button type="button" onClick={onBackToTime}>Elegir otro horario</button> : null}</div> : null}
      <div className="bkp-actions">
        <button type="submit" className="bkp-btn bkp-btn--primary bkp-btn--lg" disabled={busy || !quote}>
          {busy ? <span className="bkp-spin" aria-hidden="true" /> : null}
          {busy ? 'Procesando…' : canPay && payOpt !== 'later' ? `${T(cfg, 'pay_and_confirm')} · ${money(due, quote.currency)}` : T(cfg, 'confirm')}
        </button>
      </div>
    </form>
  );
}

function Field({ label, err, required, full, children }) {
  return (
    <div className={'bkp-field' + (full ? ' is-full' : '') + (err ? ' has-error' : '')}>
      <label><span className="bkp-field__text">{label}{required ? <em aria-hidden="true"> *</em> : null}</span>{children}</label>
      {err ? <small className="bkp-err" role="alert">{err}</small> : null}
    </div>
  );
}
