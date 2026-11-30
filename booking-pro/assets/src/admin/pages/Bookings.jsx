import { useState, useEffect, useMemo } from '../lib/wp';
import { can } from '../lib/wp';
import { api } from '../lib/api';
import { useRoute, setParams, navigate, toast, useLookups } from '../lib/store';
import { money, fmtDate, fmtTime, relDay, parts, todayStr, addDays, STATUS, fmtDateTimeShort, fmtDateStr, rutFormat } from '../lib/format';
import { Button, Card, PageHead, Select, Input, SearchBox, DataTable, Pagination, EmptyState, Drawer, Modal, Field, Textarea, Switch, Segmented, Badge, Notice, Skeleton, Icon, Menu, confirm, useAsync, copyText, Checkbox, TimeSelect } from '../ui/kit';
import { StatusBadge, PayBadge, PaymentStateBadge, KV, SlotPicker, CustomerPicker } from '../ui/domain';

const VIEWS = [
  { value: 'all', label: 'Todas' },
  { value: 'upcoming', label: 'Próximas' },
  { value: 'past', label: 'Pasadas' },
];

const STATUS_TABS = [
  { value: '', label: 'Todos los estados' },
  { value: 'pending,pending_payment', label: 'Pendientes' },
  { value: 'confirmed', label: 'Confirmadas' },
  { value: 'completed', label: 'Completadas' },
  { value: 'cancelled,no_show,expired', label: 'Canceladas / otras' },
];

export default function Bookings() {
  const { params } = useRoute();
  const lookups = useLookups();
  const [page, setPage] = useState(1);
  const [creating, setCreating] = useState(!!params.new);
  const view = params.view || 'all';
  const perPage = 25;

  const q = useMemo(() => {
    const o = { page, per_page: perPage, search: params.search, status: params.status, branch_id: params.branch_id, professional_id: params.professional_id, service_id: params.service_id, payment_status: params.payment_status, from: params.from, to: params.to, needs_review: params.needs_review ? 1 : '' };
    if (view === 'upcoming') { o.from = o.from || todayStr(); o.order = 'ASC'; }
    if (view === 'past') { o.to = o.to || addDays(todayStr(), -1); }
    return o;
  }, [page, params, view]);

  const { data, loading, error, reload } = useAsync(() => api.list('/bookings', q), [JSON.stringify(q)]);
  useEffect(() => { setPage(1); }, [params.search, params.status, params.branch_id, params.professional_id, params.service_id, params.payment_status, params.from, params.to, params.view, params.needs_review]);
  useEffect(() => { if (params.new) setCreating(true); }, [params.new]);

  const rows = data ? data.items : [];
  const set = (patch) => setParams({ ...patch });

  const columns = [
    { key: 'when', label: 'Fecha y hora', render: (b) => (<div className="bkp-cell-main"><div><b>{fmtDate(b.start_ts, b.timezone, { weekday: 'short', day: 'numeric', month: 'short' })}</b><small>{fmtTime(b.start_ts, b.timezone)} – {fmtTime(b.end_ts, b.timezone)}</small></div></div>) },
    { key: 'customer', label: 'Cliente', render: (b) => (<div className="bkp-cell-main"><div><b>{b.customer_name || '—'}</b><small>{b.customer_email || b.customer_phone}</small></div></div>) },
    { key: 'service', label: 'Servicio', render: (b) => (<div className="bkp-cell-main"><span className="bkp-sdot" style={{ background: b.service_color }} /><div><b>{b.service_name}</b><small>{b.professional_name} · {b.branch_name}</small></div></div>) },
    { key: 'status', label: 'Estado', render: (b) => (<div className="bkp-stack" style={{ gap: 4, alignItems: 'flex-start' }}><StatusBadge status={b.status} />{b.needs_review ? <Badge tone="danger">Revisar</Badge> : null}</div>) },
    { key: 'pay', label: 'Pago', align: 'right', render: (b) => (<div style={{ textAlign: 'right' }}><b className="bkp-tnum">{money(b.total, b.currency)}</b><div><PayBadge status={b.payment_status} /></div></div>) },
    { key: 'code', label: 'Código', hideOnMobile: true, render: (b) => <span className="bkp-mono">{b.code}</span> },
  ];

  return (
    <>
      <PageHead
        title="Reservas"
        subtitle="Todas las citas de tu negocio, con su estado y su pago."
        actions={(
          <>
            {can('bkp_export_data') ? <Button icon="download" onClick={() => { window.location.href = api.downloadUrl('/bookings/export', { ...q, page: '', per_page: '' }); }}>Exportar CSV</Button> : null}
            {can('bkp_manage_bookings') ? <Button variant="primary" icon="plus" onClick={() => setCreating(true)}>Nueva reserva</Button> : null}
          </>
        )}
      />
      {params.needs_review ? <div style={{ marginBottom: 16 }}><Notice tone="danger" title="Mostrando reservas que requieren revisión" action={<Button size="sm" onClick={() => set({ needs_review: '' })}>Ver todas</Button>}>Reembolsos pendientes o conflictos de sincronización con Google Calendar.</Notice></div> : null}
      <Card flush>
        <div className="bkp-toolbar">
          <SearchBox value={params.search || ''} onChange={(v) => set({ search: v })} placeholder="Buscar cliente o código" />
          <Segmented size="sm" options={VIEWS} value={view} onChange={(v) => set({ view: v === 'all' ? '' : v })} />
          <Select value={params.status || ''} onChange={(v) => set({ status: v })} options={STATUS_TABS} />
          <Select value={params.branch_id || ''} onChange={(v) => set({ branch_id: v })} placeholder="Sucursal" options={lookups.branches.map((b) => ({ value: b.id, label: b.name }))} />
          <Select value={params.professional_id || ''} onChange={(v) => set({ professional_id: v })} placeholder="Profesional" options={lookups.professionals.map((b) => ({ value: b.id, label: b.name }))} />
          <Select value={params.service_id || ''} onChange={(v) => set({ service_id: v })} placeholder="Servicio" options={lookups.services.map((b) => ({ value: b.id, label: b.name }))} />
          <Select value={params.payment_status || ''} onChange={(v) => set({ payment_status: v })} placeholder="Pago" options={[{ value: 'unpaid', label: 'Sin pagar' }, { value: 'partial', label: 'Abonadas' }, { value: 'paid', label: 'Pagadas' }, { value: 'refunded', label: 'Reembolsadas' }]} />
          <Input type="date" value={params.from || ''} onChange={(v) => set({ from: v })} aria-label="Desde" />
          <Input type="date" value={params.to || ''} onChange={(v) => set({ to: v })} aria-label="Hasta" />
        </div>
        {error ? <div style={{ padding: 16 }}><Notice tone="danger" action={<Button size="sm" onClick={reload}>Reintentar</Button>}>{error.message}</Notice></div> : null}
        <DataTable
          columns={columns}
          rows={rows}
          loading={loading}
          onRowClick={(b) => set({ open: b.id })}
          empty={<EmptyState icon="bookings" title="No hay reservas con esos filtros" text="Cambia los filtros o crea una reserva manual." action={can('bkp_manage_bookings') ? <Button variant="primary" icon="plus" onClick={() => setCreating(true)}>Nueva reserva</Button> : null} />}
        />
        {data ? <Pagination page={page} pages={data.pages} total={data.total} perPage={perPage} onChange={setPage} /> : null}
      </Card>

      {params.open ? <BookingDrawer id={Number(params.open)} onClose={() => set({ open: '' })} onChanged={reload} /> : null}
      {creating ? <NewBookingModal onClose={() => { setCreating(false); set({ new: '' }); }} onCreated={(b) => { setCreating(false); set({ new: '', open: b.id }); reload(); }} /> : null}
    </>
  );
}

/* ------------------------------------------------------------------------------------------
 * Ficha de reserva
 * --------------------------------------------------------------------------------------- */
export function BookingDrawer({ id, onClose, onChanged }) {
  const { data, loading, error, reload } = useAsync(() => api.get('/bookings/' + id), [id]);
  const [modal, setModal] = useState(null);
  const [busy, setBusy] = useState(false);
  const [notes, setNotes] = useState(null);

  useEffect(() => { if (data) setNotes(data.booking.internal_notes || ''); }, [data && data.booking.id, data && data.booking.updated_at]);

  const refresh = () => { reload(); if (onChanged) onChanged(); };
  const b = data && data.booking;

  async function act(fn, ok) {
    setBusy(true);
    try { await fn(); if (ok) toast(ok); refresh(); } catch (e) { toast(e.message, 'danger'); } finally { setBusy(false); }
  }
  const setStatus = (status, ok) => act(() => api.post(`/bookings/${id}/status`, { status }), ok);

  async function saveNotes() {
    await act(() => api.put('/bookings/' + id, { internal_notes: notes }), 'Notas guardadas');
  }

  const title = b ? (
    <div>
      <div className="bkp-row bkp-row--wrap"><h3>{b.customer_name || 'Reserva'}</h3><StatusBadge status={b.status} /></div>
      <p><span className="bkp-mono">{b.code}</span> · {b.service_name}</p>
    </div>
  ) : 'Reserva';

  const canManage = can('bkp_manage_bookings');
  const open = b && ['pending', 'pending_payment', 'confirmed'].includes(b.status);

  return (
    <Drawer
      title={title}
      onClose={onClose}
      width={560}
      footer={b && canManage ? (
        <>
          {open ? <Button icon="clock" onClick={() => setModal('reschedule')}>Reprogramar</Button> : null}
          {data.transitions.includes('confirmed') && b.status !== 'confirmed' ? <Button variant="primary" icon="check" loading={busy} onClick={() => setStatus('confirmed', b.status === 'pending' || b.status === 'pending_payment' ? 'Reserva confirmada' : 'Reserva reactivada')}>{open ? 'Confirmar' : 'Reactivar'}</Button> : null}
          {b.status === 'confirmed' ? <Button icon="check" loading={busy} onClick={() => setStatus('completed', 'Marcada como completada')}>Completada</Button> : null}
          {b.status === 'confirmed' ? <Button loading={busy} onClick={() => setStatus('no_show', 'Marcada como no asistió')}>No asistió</Button> : null}
          {open ? <Button variant="danger" icon="x" onClick={() => setModal('cancel')}>Cancelar reserva</Button> : null}
        </>
      ) : null}
    >
      {error ? <Notice tone="danger" action={<Button size="sm" onClick={reload}>Reintentar</Button>}>{error.message}</Notice> : null}
      {!b ? <div className="bkp-stack"><Skeleton h={22} w="50%" /><Skeleton h={120} r={12} /><Skeleton h={160} r={12} /></div> : (
        <>
          {b.needs_review ? (
            <Notice tone="danger" title="Esta reserva requiere tu revisión" action={canManage ? <Button size="sm" onClick={() => act(() => api.post(`/bookings/${id}/resolve`), 'Marcada como revisada')}>Marcar revisada</Button> : null}>
              Puede haber un reembolso pendiente por decidir o un conflicto con Google Calendar.
            </Notice>
          ) : null}
          {b.status === 'pending_payment' ? <div style={{ marginTop: b.needs_review ? 12 : 0 }}><Notice tone="warning" title="Esperando pago">El horario está retenido hasta que el cliente pague o venza el plazo.</Notice></div> : null}

          <section className="bkp-section" style={{ marginTop: 4 }}>
            <h4>Cita</h4>
            <KV items={[
              ['Fecha', (() => { const r = relDay(parts(b.start_ts, b.timezone).date); const full = fmtDate(b.start_ts, b.timezone, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' }); return ['Hoy', 'Mañana', 'Ayer'].includes(r) ? `${r} · ${full}` : full; })()],
              ['Horario', `${fmtTime(b.start_ts, b.timezone)} – ${fmtTime(b.end_ts, b.timezone)}`],
              ['Servicio', b.service_name],
              ['Profesional', b.professional_name],
              ['Sucursal', b.branch_name],
              ['Personas', b.participants > 1 ? b.participants : ''],
              ['Origen', b.source === 'admin' ? 'Manual (administración)' : 'Formulario web'],
              ['Serie', b.series_id ? <Badge tone="info">Recurrente · {b.series_id}</Badge> : ''],
              ['Videollamada', b.meeting_url ? <span className="bkp-row"><a href={b.meeting_url} target="_blank" rel="noopener noreferrer">Google Meet</a><Button size="sm" variant="ghost" icon="copy" aria-label="Copiar enlace" onClick={() => copyText(b.meeting_url).then(() => toast('Enlace copiado'))} /></span> : data.meet_possible ? <span className="bkp-muted">Se genera al conectar Google Calendar del profesional</span> : ''],
            ]} />
          </section>

          <section className="bkp-section">
            <h4>Cliente</h4>
            <div className="bkp-card" style={{ padding: 14 }}>
              <div className="bkp-row bkp-row--between">
                <div><b>{b.customer_name}</b>{b.customer_rut ? <div className="bkp-muted bkp-small">RUT {rutFormat(b.customer_rut)}</div> : null}</div>
                {can('bkp_manage_customers') ? <Button size="sm" iconRight="right" onClick={() => navigate('customers', { open: b.customer_id })}>Ver ficha</Button> : null}
              </div>
              <div className="bkp-row bkp-row--wrap" style={{ marginTop: 10, gap: 14 }}>
                {b.customer_email ? <a className="bkp-row" style={{ gap: 6 }} href={`mailto:${b.customer_email}`}><Icon name="mail" size={15} />{b.customer_email}</a> : null}
                {b.customer_phone ? <a className="bkp-row" style={{ gap: 6 }} href={`tel:${b.customer_phone}`}><Icon name="phone" size={15} />{b.customer_phone}</a> : null}
                {b.customer_phone ? <a href={`https://wa.me/${String(b.customer_phone).replace(/\D/g, '')}`} target="_blank" rel="noopener noreferrer">WhatsApp</a> : null}
              </div>
              {b.notes ? <p className="bkp-muted" style={{ marginTop: 10 }}>“{b.notes}”</p> : null}
            </div>
          </section>

          <section className="bkp-section">
            <h4>Pago</h4>
            <div className="bkp-summary">
              <div><span className="bkp-muted">Precio</span><span>{money(b.price, b.currency)}</span></div>
              {b.discount > 0 ? <div><span className="bkp-muted">Descuento {b.coupon_code ? `(${b.coupon_code})` : ''}</span><span>−{money(b.discount, b.currency)}</span></div> : null}
              <div className="is-total"><span>Total</span><span>{money(b.total, b.currency)}</span></div>
              <div><span className="bkp-muted">Pagado</span><span>{money(b.paid, b.currency)}</span></div>
              {b.refunded > 0 ? <div><span className="bkp-muted">Reembolsado</span><span>−{money(b.refunded, b.currency)}</span></div> : null}
              <div><span className="bkp-muted">Saldo pendiente</span><b>{money(Math.max(0, b.total - (b.paid - b.refunded)), b.currency)}</b></div>
              <div><span className="bkp-muted">Estado</span><PayBadge status={b.payment_status} /></div>
            </div>
            {data.payments.length ? (
              <div className="bkp-stack" style={{ marginTop: 14, gap: 8 }}>
                {data.payments.map((p) => (
                  <div className="bkp-card" key={p.id} style={{ padding: '10px 14px' }}>
                    <div className="bkp-row bkp-row--between">
                      <div className="bkp-row"><Badge tone={p.kind === 'refund' ? 'neutral' : 'accent'}>{p.kind === 'refund' ? 'Reembolso' : p.gateway === 'webpay' ? 'Webpay' : p.gateway === 'manual' ? 'Manual' : p.gateway}</Badge><PaymentStateBadge status={p.status} /></div>
                      <b className="bkp-tnum">{p.kind === 'refund' ? '−' : ''}{money(p.amount, p.currency)}</b>
                    </div>
                    <div className="bkp-muted bkp-small" style={{ marginTop: 6 }}>
                      {fmtDateTimeShort(Math.floor(new Date((p.paid_at || p.created_at).replace(' ', 'T') + 'Z').getTime() / 1000), b.timezone)}
                      {p.authorization_code ? ` · Aut. ${p.authorization_code}` : ''}{p.card_last4 ? ` · •••• ${p.card_last4}` : ''}
                      {p.failure_reason ? ` · ${p.failure_reason}` : ''}
                    </div>
                    <div className="bkp-row" style={{ marginTop: 8 }}>
                      {p.receipt_url ? <a href={p.receipt_url} target="_blank" rel="noopener noreferrer" className="bkp-small">Comprobante</a> : null}
                      {p.refundable_amount > 0 && can('bkp_refund_payments') ? <Button size="sm" icon="undo" onClick={() => setModal({ refund: p })}>Reembolsar</Button> : null}
                    </div>
                  </div>
                ))}
              </div>
            ) : null}
            {canManage && ['pending', 'pending_payment', 'confirmed', 'completed'].includes(b.status) && b.total - (b.paid - b.refunded) > 0 ? (
              <div style={{ marginTop: 12 }}><Button size="sm" icon="wallet" onClick={() => setModal('payment')}>Registrar pago manual</Button></div>
            ) : null}
          </section>

          {canManage ? (
            <section className="bkp-section">
              <h4>Notas internas</h4>
              <Textarea value={notes || ''} onChange={setNotes} rows={3} placeholder="Solo visibles para tu equipo" />
              <div style={{ marginTop: 8 }}><Button size="sm" onClick={saveNotes} disabled={(notes || '') === (b.internal_notes || '')} loading={busy}>Guardar notas</Button></div>
            </section>
          ) : null}

          {b.cancel_reason || b.status === 'cancelled' ? (
            <section className="bkp-section"><h4>Cancelación</h4><KV items={[['Motivo', b.cancel_reason || '—'], ['Cancelada por', { customer: 'Cliente', admin: 'Administración', system: 'Sistema', google: 'Google Calendar' }[b.cancelled_by] || b.cancelled_by]]} /></section>
          ) : null}

          <section className="bkp-section">
            <h4>Comunicaciones</h4>
            {data.notifications.length === 0 ? <p className="bkp-muted bkp-small">Aún no se han enviado correos para esta reserva.</p> : (
              <ul className="bkp-timeline">
                {data.notifications.map((n) => (
                  <li key={n.id} className={n.status === 'sent' ? 'is-ok' : n.status === 'failed' ? 'is-bad' : ''}>
                    {n.subject || n.template}
                    <small>{n.channel === 'whatsapp' ? 'WhatsApp' : 'Correo'} · {n.recipient} · {{ sent: 'Enviado', pending: 'Programado', failed: 'Falló', cancelled: 'Cancelado', sending: 'Enviando' }[n.status] || n.status}{n.last_error ? ` · ${n.last_error}` : ''}</small>
                  </li>
                ))}
              </ul>
            )}
          </section>
        </>
      )}

      {modal === 'cancel' && b ? <CancelModal booking={b} onClose={() => setModal(null)} onDone={() => { setModal(null); refresh(); }} /> : null}
      {modal === 'reschedule' && b ? <RescheduleModal booking={b} onClose={() => setModal(null)} onDone={() => { setModal(null); refresh(); }} /> : null}
      {modal === 'payment' && b ? <ManualPaymentModal booking={b} onClose={() => setModal(null)} onDone={() => { setModal(null); refresh(); }} /> : null}
      {modal && modal.refund ? <RefundModal payment={modal.refund} onClose={() => setModal(null)} onDone={() => { setModal(null); refresh(); }} /> : null}
    </Drawer>
  );
}

function CancelModal({ booking, onClose, onDone }) {
  const [reason, setReason] = useState('');
  const [refund, setRefund] = useState(false);
  const [busy, setBusy] = useState(false);
  const net = booking.paid - booking.refunded;
  async function go() {
    setBusy(true);
    try {
      const r = await api.post(`/bookings/${booking.id}/cancel`, { reason, refund });
      if (r.refund_error) toast('Reserva cancelada, pero el reembolso falló: ' + r.refund_error, 'danger'); else toast('Reserva cancelada');
      onDone();
    } catch (e) { toast(e.message, 'danger'); setBusy(false); }
  }
  return (
    <Modal title="Cancelar reserva" subtitle={`${booking.customer_name} · ${booking.service_name}`} size="sm" onClose={onClose} footer={<><Button onClick={onClose}>Volver</Button><Button variant="danger" loading={busy} onClick={go}>Cancelar reserva</Button></>}>
      <div className="bkp-stack">
        <Field label="Motivo (opcional)"><Textarea value={reason} onChange={setReason} rows={2} placeholder="Se guarda en la reserva y aparece en el correo al cliente" /></Field>
        {net > 0 && can('bkp_refund_payments') ? <Switch checked={refund} onChange={setRefund} label={`Reembolsar ${money(net, booking.currency)}`} hint="Se anula el cobro en Webpay automáticamente." /> : null}
        <p className="bkp-muted bkp-small">Se enviará un aviso al cliente y se liberará el horario. Los recordatorios pendientes se cancelan.</p>
      </div>
    </Modal>
  );
}

function RescheduleModal({ booking, onClose, onDone }) {
  const [ts, setTs] = useState(null);
  const [proId, setProId] = useState(String(booking.professional_id));
  const [force, setForce] = useState(false);
  const [fdate, setFdate] = useState(parts(booking.start_ts, booking.timezone).date);
  const [ftime, setFtime] = useState(parts(booking.start_ts, booking.timezone).time);
  const [busy, setBusy] = useState(false);
  const lookups = useLookups();
  const pros = lookups.professionals.filter((p) => (p.branches || []).includes(booking.branch_id) && (p.services || []).some((s) => s.service_id === booking.service_id));
  async function go() {
    setBusy(true);
    try {
      const body = { professional_id: Number(proId) };
      if (force) { body.start = `${fdate}T${ftime}`; body.ignore_schedule = true; } else body.start_ts = ts;
      await api.post(`/bookings/${booking.id}/reschedule`, body);
      toast('Reserva reprogramada');
      onDone();
    } catch (e) { toast(e.message, 'danger'); setBusy(false); }
  }
  return (
    <Modal title="Reprogramar reserva" subtitle={`Actual: ${fmtDate(booking.start_ts, booking.timezone, { weekday: 'long', day: 'numeric', month: 'long' })} · ${fmtTime(booking.start_ts, booking.timezone)}`} onClose={onClose} footer={<><Button onClick={onClose}>Volver</Button><Button variant="primary" loading={busy} disabled={force ? !fdate || !ftime : !ts} onClick={go}>Guardar cambio</Button></>}>
      <div className="bkp-stack">
        <Field label="Profesional"><Select value={proId} onChange={setProId} options={pros.length ? pros.map((p) => ({ value: p.id, label: p.name })) : [{ value: booking.professional_id, label: booking.professional_name }]} /></Field>
        {!force ? <SlotPicker serviceId={booking.service_id} branchId={booking.branch_id} professionalId={Number(proId)} participants={booking.participants} value={ts} onChange={setTs} excludeBooking={booking.id} excludeKey={booking.id} /> : (
          <div className="bkp-form-grid"><Field label="Fecha"><Input type="date" value={fdate} onChange={setFdate} /></Field><Field label="Hora"><TimeSelect value={ftime} onChange={setFtime} /></Field></div>
        )}
        <Switch checked={force} onChange={setForce} label="Forzar un horario fuera de turno" hint="Ignora el horario laboral y la anticipación mínima. Igualmente no permite doble reserva del profesional." />
      </div>
    </Modal>
  );
}

function ManualPaymentModal({ booking, onClose, onDone }) {
  const due = Math.max(0, booking.total - (booking.paid - booking.refunded));
  const [amount, setAmount] = useState(due);
  const [method, setMethod] = useState('cash');
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);
  async function go() {
    setBusy(true);
    try { await api.post(`/bookings/${booking.id}/payments`, { amount, method, note }); toast('Pago registrado'); onDone(); } catch (e) { toast(e.message, 'danger'); setBusy(false); }
  }
  return (
    <Modal title="Registrar pago manual" subtitle="Para pagos recibidos fuera de línea." size="sm" onClose={onClose} footer={<><Button onClick={onClose}>Volver</Button><Button variant="primary" loading={busy} onClick={go} disabled={!(amount > 0)}>Registrar</Button></>}>
      <div className="bkp-stack">
        <Field label="Monto"><Input type="number" min="0" value={amount} onChange={(v) => setAmount(Number(v))} /></Field>
        <Field label="Medio"><Select value={method} onChange={setMethod} options={[{ value: 'cash', label: 'Efectivo' }, { value: 'transfer', label: 'Transferencia' }, { value: 'card_pos', label: 'Tarjeta (POS)' }, { value: 'other', label: 'Otro' }]} /></Field>
        <Field label="Nota (opcional)"><Input value={note} onChange={setNote} placeholder="N° de transferencia, observaciones…" /></Field>
        {['pending', 'pending_payment'].includes(booking.status) ? <Notice tone="info">Al registrar el pago, la reserva se confirmará automáticamente.</Notice> : null}
      </div>
    </Modal>
  );
}

export function RefundModal({ payment, onClose, onDone }) {
  const [amount, setAmount] = useState(payment.refundable_amount);
  const [reason, setReason] = useState('');
  const [busy, setBusy] = useState(false);
  async function go() {
    if (!(await confirm({ title: 'Confirmar reembolso', message: `Se devolverán ${money(amount, payment.currency)}${payment.gateway === 'webpay' ? ' a través de Webpay. Esta acción no se puede deshacer.' : '.'}`, confirmLabel: 'Reembolsar', tone: 'danger' }))) return;
    setBusy(true);
    try { await api.post(`/payments/${payment.id}/refund`, { amount, reason }); toast('Reembolso procesado'); onDone(); } catch (e) { toast(e.message, 'danger'); setBusy(false); }
  }
  return (
    <Modal title="Reembolsar pago" subtitle={`Disponible para reembolso: ${money(payment.refundable_amount, payment.currency)}`} size="sm" onClose={onClose} footer={<><Button onClick={onClose}>Volver</Button><Button variant="danger" loading={busy} onClick={go} disabled={!(amount > 0) || amount > payment.refundable_amount}>Reembolsar</Button></>}>
      <div className="bkp-stack">
        <Field label="Monto a reembolsar" hint="Puedes hacer un reembolso parcial."><Input type="number" min="0" max={payment.refundable_amount} value={amount} onChange={(v) => setAmount(Number(v))} /></Field>
        <Field label="Motivo (opcional)"><Input value={reason} onChange={setReason} /></Field>
        {payment.gateway === 'webpay' ? <Notice tone="info">Webpay permite anular o reembolsar compras con tarjeta dentro del plazo definido por Transbank. Si el banco rechaza la operación verás el motivo.</Notice> : null}
      </div>
    </Modal>
  );
}

/* ------------------------------------------------------------------------------------------
 * Nueva reserva (manual, individual, grupal o recurrente)
 * --------------------------------------------------------------------------------------- */
export function NewBookingModal({ onClose, onCreated, preset }) {
  const lookups = useLookups();
  const p = preset || {};
  const [f, setF] = useState({ branch_id: p.branch_id || '', service_id: p.service_id || '', professional_id: p.professional_id || '', participants: 1, ts: null, customer_id: 0, mode: 'existing', status: 'confirmed', notes: '', internal_notes: '', repeat: false, repeat_count: 4, every: 1, force: false, fdate: p.date || todayStr(), ftime: '10:00' });
  const [cust, setCust] = useState({ first_name: '', last_name: '', email: '', phone: '', rut: '' });
  const [errors, setErrors] = useState({});
  const [busy, setBusy] = useState(false);
  const set = (k, v) => setF((o) => ({ ...o, [k]: v }));

  const services = lookups.services.filter((s) => s.status === 'active' && (!f.branch_id || (s.branch_ids || []).includes(Number(f.branch_id))));
  const service = lookups.services.find((s) => String(s.id) === String(f.service_id));
  const pros = lookups.professionals.filter((x) => x.status === 'active' && (!f.branch_id || (x.branches || []).includes(Number(f.branch_id))) && (!f.service_id || (x.services || []).some((l) => String(l.service_id) === String(f.service_id))));
  useEffect(() => { set('ts', null); }, [f.branch_id, f.service_id, f.professional_id, f.participants]);

  async function go() {
    setBusy(true);
    setErrors({});
    try {
      const body = { branch_id: Number(f.branch_id), service_id: Number(f.service_id), professional_id: Number(f.professional_id) || 0, participants: Number(f.participants) || 1, status: f.status, notes: f.notes, internal_notes: f.internal_notes };
      if (f.mode === 'existing') body.customer_id = f.customer_id; else body.customer = cust;
      if (f.force) { body.start = `${f.fdate}T${f.ftime}`; body.ignore_schedule = true; } else body.start_ts = f.ts;
      if (f.repeat) { body.repeat_count = Number(f.repeat_count); body.repeat_every_weeks = Number(f.every); }
      const r = await api.post('/bookings', body);
      if (r.created) toast(`${r.created.length} reservas creadas${r.skipped.length ? ` · ${r.skipped.length} omitidas por falta de disponibilidad` : ''}`, r.skipped.length ? 'info' : 'success');
      else toast('Reserva creada');
      onCreated(r.booking);
    } catch (e) { setErrors(e.fields || {}); toast(e.message, 'danger'); setBusy(false); }
  }

  const ready = f.branch_id && f.service_id && (f.force ? f.fdate && f.ftime && f.professional_id : f.ts) && (f.mode === 'existing' ? f.customer_id : cust.first_name && (cust.email || cust.phone));

  return (
    <Modal title="Nueva reserva" subtitle="Crea una cita manualmente: valida disponibilidad real y evita dobles reservas." size="lg" onClose={onClose} dismissable={false} footer={<><Button onClick={onClose}>Cancelar</Button><Button variant="primary" loading={busy} disabled={!ready} onClick={go}>{f.repeat ? `Crear ${f.repeat_count} reservas` : 'Crear reserva'}</Button></>}>
      <div className="bkp-form-grid">
        <Field label="Sucursal" required><Select value={f.branch_id} onChange={(v) => { set('branch_id', v); set('service_id', ''); set('professional_id', ''); }} placeholder="Elige sucursal" options={lookups.branches.filter((b) => b.status === 'active').map((b) => ({ value: b.id, label: b.name }))} /></Field>
        <Field label="Servicio" required error={errors.service_id}><Select value={f.service_id} onChange={(v) => { set('service_id', v); set('professional_id', ''); }} placeholder="Elige servicio" options={services.map((s) => ({ value: s.id, label: `${s.name} · ${s.duration_min} min · ${money(s.price, s.currency)}` }))} /></Field>
        <Field label="Profesional" hint="Déjalo en automático para asignar según disponibilidad."><Select value={f.professional_id} onChange={(v) => set('professional_id', v)} placeholder="Cualquiera disponible" options={pros.map((x) => ({ value: x.id, label: x.name }))} /></Field>
        {service && service.capacity > 1 ? <Field label="Personas" hint={`Cupo máximo: ${service.capacity}`}><Input type="number" min="1" max={service.capacity} value={f.participants} onChange={(v) => set('participants', v)} /></Field> : <div />}
        <div className="is-full">
          <div className="bkp-row bkp-row--between" style={{ marginBottom: 8 }}><span className="bkp-field__label">Fecha y hora *</span></div>
          {f.force ? (
            <div className="bkp-form-grid"><Field label="Fecha"><Input type="date" value={f.fdate} onChange={(v) => set('fdate', v)} /></Field><Field label="Hora"><TimeSelect value={f.ftime} onChange={(v) => set('ftime', v)} /></Field></div>
          ) : <SlotPicker serviceId={Number(f.service_id)} branchId={Number(f.branch_id)} professionalId={Number(f.professional_id)} participants={Number(f.participants) || 1} value={f.ts} onChange={(ts) => set('ts', ts)} initialDate={p.date} />}
          <div style={{ marginTop: 10 }}><Switch checked={f.force} onChange={(v) => { set('force', v); }} label="Elegir un horario manualmente (fuera de turno)" hint={f.force && !f.professional_id ? 'Elige un profesional específico.' : 'Ignora horarios laborales y anticipación mínima.'} /></div>
        </div>

        <div className="is-full"><hr className="bkp-hr" style={{ margin: '2px 0 10px' }} /><div className="bkp-row bkp-row--between"><span className="bkp-form-section">Cliente</span><Segmented size="sm" value={f.mode} onChange={(v) => set('mode', v)} options={[{ value: 'existing', label: 'Existente' }, { value: 'new', label: 'Nuevo' }]} /></div></div>
        {f.mode === 'existing' ? <div className="is-full"><CustomerPicker value={f.customer_id} onChange={(id) => set('customer_id', id)} /></div> : (
          <>
            <Field label="Nombre" required error={errors.first_name}><Input value={cust.first_name} onChange={(v) => setCust({ ...cust, first_name: v })} /></Field>
            <Field label="Apellido"><Input value={cust.last_name} onChange={(v) => setCust({ ...cust, last_name: v })} /></Field>
            <Field label="Correo"><Input type="email" value={cust.email} onChange={(v) => setCust({ ...cust, email: v })} /></Field>
            <Field label="Teléfono"><Input value={cust.phone} onChange={(v) => setCust({ ...cust, phone: v })} placeholder="+56 9 1234 5678" /></Field>
            <Field label="RUT" hint="Opcional. Se valida el dígito verificador."><Input value={cust.rut} onChange={(v) => setCust({ ...cust, rut: v })} placeholder="12.345.678-5" /></Field>
          </>
        )}

        <div className="is-full"><hr className="bkp-hr" style={{ margin: '2px 0 10px' }} /><span className="bkp-form-section">Detalles</span></div>
        <Field label="Estado inicial"><Select value={f.status} onChange={(v) => set('status', v)} options={[{ value: 'confirmed', label: 'Confirmada' }, { value: 'pending', label: 'Pendiente de aprobación' }]} /></Field>
        <Field label="Comentarios del cliente"><Input value={f.notes} onChange={(v) => set('notes', v)} /></Field>
        <Field label="Notas internas" className="is-full"><Input value={f.internal_notes} onChange={(v) => set('internal_notes', v)} placeholder="Solo visibles para tu equipo" /></Field>
        <div className="is-full">
          <Switch checked={f.repeat} onChange={(v) => set('repeat', v)} label="Reserva recurrente" hint="Repite la cita a la misma hora local; las fechas sin disponibilidad se omiten." />
          {f.repeat ? <div className="bkp-form-grid" style={{ marginTop: 12 }}><Field label="Cada (semanas)"><Input type="number" min="1" max="8" value={f.every} onChange={(v) => set('every', v)} /></Field><Field label="Cantidad de citas" hint="Máximo 52."><Input type="number" min="2" max="52" value={f.repeat_count} onChange={(v) => set('repeat_count', v)} /></Field></div> : null}
        </div>
      </div>
    </Modal>
  );
}
