import { useState } from '../lib/wp';
import { can } from '../lib/wp';
import { api } from '../lib/api';
import { toast, useRoute, setParams, navigate } from '../lib/store';
import { money, fmtDateTimeShort, todayStr, addDays, monthStart, num } from '../lib/format';
import { Button, Card, PageHead, Input, SearchBox, DataTable, Pagination, EmptyState, Select, Badge, Drawer, Notice, Skeleton, Segmented, StatCard, useAsync } from '../ui/kit';
import { PaymentStateBadge, KV } from '../ui/domain';
import { RefundModal, BookingDrawer } from './Bookings';

const TYPES = { VD: 'Débito', VN: 'Crédito', VC: 'Crédito en cuotas', SI: 'Cuotas sin interés', S2: 'Cuotas sin interés', NC: 'Cuotas sin interés', VP: 'Prepago', cash: 'Efectivo', transfer: 'Transferencia', card_pos: 'Tarjeta (POS)', other: 'Otro' };
const toTs = (s) => Math.floor(new Date((s || '').replace(' ', 'T') + 'Z').getTime() / 1000);

export default function Payments() {
  const { params } = useRoute();
  const [page, setPage] = useState(1);
  const [refund, setRefund] = useState(null);
  const [booking, setBooking] = useState(null);
  const f = { status: params.status || '', kind: params.kind || '', gateway: params.gateway || '', from: params.from || '', to: params.to || '', search: params.search || '' };
  const set = (p) => { setPage(1); setParams(p); };
  const list = useAsync(() => api.list('/payments', { ...f, page, per_page: 25 }), [JSON.stringify(f), page]);
  const sum = useAsync(() => api.get('/payments/summary', { from: f.from || monthStart(todayStr()), to: f.to || todayStr() }), [f.from, f.to]);
  const rows = list.data ? list.data.items : [];
  const s = sum.data;

  const cols = [
    { key: 'date', label: 'Fecha', render: (p) => <span className="bkp-tnum">{fmtDateTimeShort(toTs(p.paid_at || p.created_at))}</span> },
    { key: 'booking', label: 'Reserva', render: (p) => (<div className="bkp-cell-main"><div><b>{p.customer_name || '—'}</b><small>{p.service_name} · <span className="bkp-mono">{p.booking_code}</span></small></div></div>) },
    { key: 'method', label: 'Medio', hideOnMobile: true, render: (p) => (<div><b>{p.kind === 'refund' ? 'Reembolso' : p.gateway === 'webpay' ? 'Webpay Plus' : p.gateway === 'manual' ? 'Manual' : p.gateway}</b><small className="bkp-muted" style={{ display: 'block' }}>{TYPES[p.payment_type] || ''}{p.card_last4 ? ` •••• ${p.card_last4}` : ''}{p.environment === 'integration' ? ' · pruebas' : ''}</small></div>) },
    { key: 'auth', label: 'Autorización', hideOnMobile: true, render: (p) => <span className="bkp-mono">{p.authorization_code || '—'}</span> },
    { key: 'status', label: 'Estado', render: (p) => <PaymentStateBadge status={p.status} /> },
    { key: 'amount', label: 'Monto', align: 'right', render: (p) => <b className="bkp-tnum" style={{ color: p.kind === 'refund' ? 'var(--bkp-danger)' : undefined }}>{p.kind === 'refund' ? '−' : ''}{money(p.amount, p.currency)}</b> },
  ];

  return (
    <>
      <PageHead title="Pagos" subtitle="Historial de cobros y reembolsos, con códigos de autorización y comprobantes." actions={can('bkp_export_data') ? <Button icon="download" onClick={() => { window.location.href = api.downloadUrl('/payments/export', f); }}>Exportar CSV</Button> : null} />
      <div className="bkp-grid bkp-grid--stats" style={{ marginBottom: 16, gridTemplateColumns: 'repeat(auto-fit, minmax(200px, 1fr))' }}>
        <StatCard loading={!s} icon="wallet" tone="success" label="Cobrado" value={s && money(s.collected)} hint={s ? `${s.paid_count} pagos` : ''} />
        <StatCard loading={!s} icon="undo" tone="warning" label="Reembolsado" value={s && money(s.refunded)} />
        <StatCard loading={!s} icon="payments" tone="accent" label="Neto" value={s && money(s.net)} />
        <StatCard loading={!s} icon="clock" tone="primary" label="En proceso" value={s && num(s.pending)} hint="transacciones abiertas" />
        <StatCard loading={!s} icon="alert" tone="danger" label="Rechazados / cancelados" value={s && num(s.failed)} />
      </div>
      <Card flush>
        <div className="bkp-toolbar">
          <SearchBox value={f.search} onChange={(v) => set({ search: v })} placeholder="Cliente, código, orden o autorización" />
          <Select value={f.status} onChange={(v) => set({ status: v })} placeholder="Todos los estados" options={[{ value: 'paid', label: 'Aprobados' }, { value: 'pending', label: 'En proceso' }, { value: 'failed', label: 'Rechazados' }, { value: 'cancelled', label: 'Cancelados' }, { value: 'initiated', label: 'Iniciados' }]} />
          <Select value={f.kind} onChange={(v) => set({ kind: v })} placeholder="Cobros y reembolsos" options={[{ value: 'charge', label: 'Solo cobros' }, { value: 'refund', label: 'Solo reembolsos' }]} />
          <Select value={f.gateway} onChange={(v) => set({ gateway: v })} placeholder="Todos los medios" options={[{ value: 'webpay', label: 'Webpay' }, { value: 'manual', label: 'Manual' }]} />
          <Input type="date" value={f.from} onChange={(v) => set({ from: v })} aria-label="Desde" />
          <Input type="date" value={f.to} onChange={(v) => set({ to: v })} aria-label="Hasta" />
        </div>
        {list.error ? <div style={{ padding: 16 }}><Notice tone="danger">{list.error.message}</Notice></div> : null}
        <DataTable columns={cols} rows={rows} loading={list.loading} onRowClick={(p) => setParams({ open: p.id })} empty={<EmptyState icon="payments" title="Sin pagos para mostrar" text="Los pagos con Webpay y los registrados manualmente aparecerán aquí." />} />
        {list.data ? <Pagination page={page} pages={list.data.pages} total={list.data.total} perPage={25} onChange={setPage} /> : null}
      </Card>
      {params.open ? <PaymentDrawer id={Number(params.open)} onClose={() => setParams({ open: '' })} onRefund={setRefund} onBooking={setBooking} /> : null}
      {refund ? <RefundModal payment={refund} onClose={() => setRefund(null)} onDone={() => { setRefund(null); list.reload(); sum.reload(); setParams({ open: '' }); }} /> : null}
      {booking ? <BookingDrawer id={booking} onClose={() => setBooking(null)} onChanged={() => list.reload()} /> : null}
    </>
  );
}

function PaymentDrawer({ id, onClose, onRefund, onBooking }) {
  const { data: p, error } = useAsync(() => api.get('/payments/' + id), [id]);
  return (
    <Drawer title={p ? `Pago #${p.id}` : 'Pago'} subtitle={p ? `${p.kind === 'refund' ? 'Reembolso' : 'Cobro'} · ${p.gateway === 'webpay' ? 'Webpay Plus' : p.gateway}` : ''} onClose={onClose} width={520}
      footer={p && p.refundable_amount > 0 && can('bkp_refund_payments') ? <Button variant="danger-soft" icon="undo" onClick={() => onRefund(p)}>Reembolsar</Button> : null}>
      {error ? <Notice tone="danger">{error.message}</Notice> : null}
      {!p ? <Skeleton h={200} r={12} /> : (
        <>
          <div className="bkp-row bkp-row--between" style={{ marginBottom: 14 }}><b style={{ fontSize: 28, letterSpacing: '-.02em' }}>{p.kind === 'refund' ? '−' : ''}{money(p.amount, p.currency)}</b><PaymentStateBadge status={p.status} /></div>
          {p.status === 'failed' && p.failure_reason ? <Notice tone="danger" title="Motivo del rechazo">{p.failure_reason}</Notice> : null}
          <section className="bkp-section"><h4>Transacción</h4>
            <KV items={[
              ['Orden de compra', <span className="bkp-mono">{p.buy_order}</span>],
              ['Sesión', <span className="bkp-mono">{p.session_id}</span>],
              ['Autorización', p.authorization_code],
              ['Medio', TYPES[p.payment_type] || p.payment_type],
              ['Tarjeta', p.card_last4 ? `•••• ${p.card_last4}` : ''],
              ['Cuotas', p.installments > 0 ? p.installments : ''],
              ['Código de respuesta', p.response_code],
              ['Ambiente', p.environment === 'integration' ? 'Pruebas (integración)' : p.environment === 'production' ? 'Producción' : p.environment],
              ['Creado', `${p.created_at} UTC`],
              ['Aprobado', p.paid_at ? `${p.paid_at} UTC` : ''],
              ['Motivo / nota', p.kind === 'refund' || p.gateway === 'manual' ? p.failure_reason : ''],
            ]} />
          </section>
          <section className="bkp-section"><h4>Reserva asociada</h4>
            {p.booking ? <div className="bkp-row bkp-row--between"><span className="bkp-mono">{p.booking.code}</span><Button size="sm" iconRight="right" onClick={() => onBooking(p.booking.id)}>Abrir reserva</Button></div> : '—'}
          </section>
          {p.receipt_url ? <section className="bkp-section"><h4>Comprobante</h4><a href={p.receipt_url} target="_blank" rel="noopener noreferrer">Abrir comprobante imprimible ↗</a></section> : null}
          {p.refunds && p.refunds.length ? (
            <section className="bkp-section"><h4>Reembolsos</h4>
              <div className="bkp-stack bkp-stack--sm">{p.refunds.map((r) => <div key={r.id} className="bkp-card" style={{ padding: '10px 14px' }}><div className="bkp-row bkp-row--between"><span className="bkp-muted bkp-small">{r.paid_at || r.created_at} UTC{r.failure_reason ? ` · ${r.failure_reason}` : ''}</span><b>−{money(r.amount, r.currency)}</b></div></div>)}</div>
            </section>
          ) : null}
          {p.raw && Object.keys(p.raw).length ? <section className="bkp-section"><h4>Respuesta de la pasarela (técnico)</h4><pre className="bkp-diff">{JSON.stringify(p.raw, null, 2)}</pre></section> : null}
        </>
      )}
    </Drawer>
  );
}
