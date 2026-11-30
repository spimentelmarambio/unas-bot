import { useState, useEffect } from '../lib/wp';
import { api } from '../lib/api';
import { toast, navigate } from '../lib/store';
import { useSettings } from '../lib/settings';
import { fmtDateTimeShort } from '../lib/format';
import { Button, Card, PageHead, Field, Input, Select, Switch, Badge, Notice, Skeleton, Icon, copyText, confirm, useAsync } from '../ui/kit';
import SField from '../ui/SField';

function CopyLine({ value }) {
  return <div className="bkp-copyline"><span>{value}</span><Button size="sm" icon="copy" aria-label="Copiar" onClick={() => copyText(value).then(() => toast('Copiado'))} /></div>;
}

function Section({ icon, title, status, children, desc, defaultOpen = false }) {
  const [open, setOpen] = useState(defaultOpen);
  return (
    <div className="bkp-card" style={{ marginBottom: 16 }}>
      <button type="button" className="bkp-integration" style={{ width: '100%', border: 0, background: 'none', textAlign: 'left', cursor: 'pointer', color: 'inherit', font: 'inherit' }} onClick={() => setOpen(!open)} aria-expanded={open}>
        <span className="bkp-integration__logo"><Icon name={icon} size={26} /></span>
        <div><h4>{title}{status}</h4><p>{desc}</p></div>
        <Icon name={open ? 'up' : 'down'} size={20} />
      </button>
      {open ? <div style={{ padding: '4px 22px 22px', borderTop: '1px solid var(--bkp-border)' }}><div style={{ paddingTop: 18 }}>{children}</div></div> : null}
    </div>
  );
}

const rand = (n) => Array.from(crypto.getRandomValues(new Uint8Array(n))).map((b) => 'abcdefghijkmnpqrstuvwxyz23456789'[b % 32]).join('');

export default function Integrations() {
  const s = useSettings();
  const st = useAsync(() => api.get('/integrations/status'), []);
  const [test, setTest] = useState({});
  const [busy, setBusy] = useState('');
  const status = st.data;
  const params = new URLSearchParams(window.location.search);

  useEffect(() => {
    const g = params.get('google');
    if (g === 'connected') { toast('Cuenta de Google conectada correctamente'); st.reload(); } else if (g === 'error') toast(params.get('msg') || 'No se pudo conectar con Google', 'danger');
    if (g) { const u = new URL(window.location.href); u.searchParams.delete('google'); u.searchParams.delete('msg'); window.history.replaceState({}, '', u); }
  }, []);

  async function run(key, path, body) {
    setBusy(key);
    try {
      if (s.dirty) await s.save(null, true);
      const r = await api.post(path, body || {});
      setTest((t) => ({ ...t, [key]: r }));
      if (r.ok === false) toast(r.message, 'danger'); else toast(r.message || 'Listo');
      st.reload();
    } catch (e) { setTest((t) => ({ ...t, [key]: { ok: false, message: e.message } })); toast(e.message, 'danger'); } finally { setBusy(''); }
  }
  const result = (key) => (test[key] ? <div style={{ marginTop: 12 }}><Notice tone={test[key].ok ? 'success' : 'danger'}>{test[key].message}</Notice></div> : null);

  async function connect(pid) {
    if (s.dirty) await s.save(null, true);
    try { const r = await api.post('/integrations/google/connect', { professional_id: pid }); window.location.href = r.url; } catch (e) { toast(e.message, 'danger'); }
  }
  async function disconnect(a) {
    if (!(await confirm({ title: 'Desconectar cuenta de Google', message: `Se revocará el acceso de ${a.email || 'esta cuenta'}.`, confirmLabel: 'Desconectar', tone: 'danger' }))) return;
    await api.post('/integrations/google/disconnect', { account_id: a.id }); toast('Cuenta desconectada'); st.reload();
  }
  async function syncNow(a) {
    setBusy('sync' + a.id);
    try { await api.post('/integrations/google/sync', { account_id: a.id }); toast('Sincronización completada'); st.reload(); } catch (e) { toast(e.message, 'danger'); } finally { setBusy(''); }
  }

  if ((s.loading && !s.data) || !status) return <><PageHead title="Integraciones" /><Skeleton h={90} r={14} /><div style={{ height: 16 }} /><Skeleton h={90} r={14} /><div style={{ height: 16 }} /><Skeleton h={90} r={14} /></>;
  const wp = status.webpay;
  const g = status.google;

  return (
    <>
      <PageHead title="Integraciones" subtitle="Conecta pagos, calendarios, mapas, analítica y mensajería usando las APIs oficiales." />

      <Section defaultOpen icon="payments" title="Webpay Plus · Transbank" desc="Cobra reservas con tarjeta de crédito, débito o prepago."
        status={wp.environment === 'production' ? <Badge tone="success" dot>Producción</Badge> : <Badge tone="warning" dot>Modo de pruebas</Badge>}>
        <div className="bkp-form-grid">
          <SField s={s} k="payments.webpay_env" type="select" label="Ambiente" options={[{ value: 'integration', label: 'Integración (pruebas, sin dinero real)' }, { value: 'production', label: 'Producción (cobros reales)' }]} />
          <div />
          <SField s={s} k="payments.webpay_commerce_code" label="Código de comercio" placeholder={s.value('payments.webpay_env') === 'integration' ? '597055555532 (público de pruebas)' : 'Tu código de comercio Transbank'} hint="En integración, si lo dejas vacío se usan las credenciales públicas de pruebas de Transbank." />
          <SField s={s} k="payments.webpay_api_secret" type="secret" label="Llave secreta (API Key Secret)" hint="Se guarda cifrada y no se vuelve a mostrar." />
        </div>
        {wp.using_public_test ? <div style={{ marginTop: 14 }}><Notice tone="info" title="Usando las credenciales públicas de integración de Transbank">Puedes probar el flujo completo con las tarjetas de prueba de Transbank. Para cobrar de verdad, contrata Webpay Plus, elige «Producción» e ingresa tus credenciales.</Notice></div> : null}
        {s.value('payments.webpay_env') === 'production' && !wp.https ? <div style={{ marginTop: 14 }}><Notice tone="danger" title="Tu sitio no usa HTTPS">Webpay en producción requiere HTTPS en la URL de retorno.</Notice></div> : null}
        <div style={{ marginTop: 16 }}><Field label="URL de retorno (la usa el plugin automáticamente)"><CopyLine value={wp.return_url} /></Field></div>
        <div className="bkp-row" style={{ marginTop: 16 }}>
          <Button icon="shield" loading={busy === 'webpay'} onClick={() => run('webpay', '/integrations/webpay/test')}>Probar conexión</Button>
          <Button variant="ghost" iconRight="right" onClick={() => navigate('settings', { tab: 'payments' })}>Reglas de cobro: abono, obligatorio u opcional</Button>
        </div>
        {result('webpay')}
      </Section>

      <Section icon="calendar" title="Google Calendar y Meet" desc="Sincronización bidireccional por profesional, enlaces de Meet y bloqueo automático por eventos personales."
        status={g.accounts.length ? <Badge tone="success" dot>{g.accounts.length} {g.accounts.length === 1 ? 'cuenta' : 'cuentas'}</Badge> : g.configured ? <Badge tone="info">Listo para conectar</Badge> : <Badge>Sin configurar</Badge>}>
        <Notice tone="info" title="Cómo obtener las credenciales">
          En Google Cloud Console crea un proyecto, habilita «Google Calendar API», configura la pantalla de consentimiento y crea un «ID de cliente OAuth» de tipo Aplicación web. En «URI de redirección autorizados» pega la URL de abajo.
        </Notice>
        <div className="bkp-form-grid" style={{ marginTop: 16 }}>
          <SField s={s} k="google.client_id" label="ID de cliente OAuth" placeholder="xxxx.apps.googleusercontent.com" />
          <SField s={s} k="google.client_secret" type="secret" label="Secreto de cliente" />
          <div className="is-full"><Field label="URI de redirección autorizado"><CopyLine value={g.redirect_uri} /></Field></div>
          <div className="is-full bkp-stack bkp-stack--sm">
            <SField s={s} k="google.meet_enabled" type="switch" label="Generar enlace de Google Meet en servicios online" />
            <SField s={s} k="google.busy_check" type="switch" label="Bloquear horarios cuando el profesional tenga un evento en su Google Calendar" hint="Lee su calendario en tiempo real (con caché de 60 s). Los eventos marcados como «libre» no bloquean." />
            <SField s={s} k="google.pull_sync" type="switch" label="Sincronizar cambios hechos en Google hacia las reservas" hint="Si mueves un evento en Google, la reserva se reprograma (si el horario está libre)." />
          </div>
          <SField s={s} k="google.pull_on_delete" type="select" label="Si borran el evento en Google" options={[{ value: 'alert', label: 'Dejar la reserva activa y avisarme' }, { value: 'cancel', label: 'Cancelar la reserva automáticamente' }, { value: 'ignore', label: 'No hacer nada' }]} className="is-full" />
        </div>
        <h4 style={{ margin: '22px 0 10px', fontSize: 13, textTransform: 'uppercase', letterSpacing: '.06em', color: 'var(--bkp-text-3)' }}>Cuentas conectadas</h4>
        {g.accounts.length === 0 ? <p className="bkp-muted bkp-small">Aún no hay cuentas. Conecta el calendario de cada profesional desde su ficha (Profesionales → Google) o aquí abajo.</p> : (
          <div className="bkp-stack bkp-stack--sm">
            {g.accounts.map((a) => (
              <div key={a.id} className="bkp-card" style={{ padding: '12px 16px' }}>
                <div className="bkp-row bkp-row--between bkp-row--wrap">
                  <div><b>{a.email || 'Cuenta de Google'}</b><div className="bkp-muted bkp-small">{a.professional_name || 'Cuenta general'} · calendario {a.calendar_id}{a.last_sync_at ? ` · última sincronización ${a.last_sync_at.slice(0, 16)} UTC` : ''}</div>{a.last_error ? <div className="bkp-small" style={{ color: 'var(--bkp-danger)' }}>{a.last_error}</div> : null}</div>
                  <div className="bkp-row">{a.status === 'active' ? <Badge tone="success" dot>Activa</Badge> : <Badge tone="danger">Requiere reconexión</Badge>}<Button size="sm" icon="refresh" loading={busy === 'sync' + a.id} onClick={() => syncNow(a)}>Sincronizar</Button><Button size="sm" onClick={() => connect(a.professional_id)}>Reconectar</Button><Button size="sm" variant="danger-soft" onClick={() => disconnect(a)}>Desconectar</Button></div>
                </div>
              </div>
            ))}
          </div>
        )}
        <div className="bkp-row" style={{ marginTop: 14 }}><Button variant="primary" icon="link" onClick={() => navigate('professionals')}>Conectar desde un profesional</Button></div>
      </Section>

      <Section icon="map" title="Google Maps" desc="Mapa en la confirmación de reserva, enlace «Cómo llegar» y coordenadas de las sucursales."
        status={status.maps.key_set ? <Badge tone="success" dot>Llave configurada</Badge> : <Badge>Sin llave</Badge>}>
        <div className="bkp-form-grid">
          <SField s={s} k="google.maps_api_key" label="Llave de API de Google Maps" className="is-full" hint="Habilita «Maps Embed API» y «Geocoding API». El enlace «Cómo llegar» funciona sin llave." />
        </div>
        <Notice tone="warning" title="Restringe tu llave">Para el mapa incrustado puedes restringirla por referente HTTP. Para «Obtener coordenadas» (servidor) la llave no debe tener restricción por referente: limítala por API a Geocoding.</Notice>
        <div className="bkp-row" style={{ marginTop: 14 }}><Button icon="map" loading={busy === 'maps'} onClick={() => run('maps', '/integrations/maps/test')}>Probar Geocoding</Button></div>
        {result('maps')}
      </Section>

      <Section icon="reports" title="Google Analytics 4 y Tag Manager" desc="Mide el embudo de reserva, el abandono, los canales y las conversiones (reservas y pagos)."
        status={status.analytics.ga4_valid || status.analytics.gtm_valid ? <Badge tone="success" dot>Activo</Badge> : <Badge>Inactivo</Badge>}>
        <div className="bkp-form-grid">
          <SField s={s} k="google.ga4_measurement_id" label="ID de medición de GA4" placeholder="G-XXXXXXXXXX" />
          <SField s={s} k="google.gtm_container_id" label="ID del contenedor de GTM" placeholder="GTM-XXXXXXX" hint="Si lo ingresas, se usa GTM en lugar de gtag.js." />
          <SField s={s} k="google.ga4_api_secret" type="secret" label="API secret del Measurement Protocol" hint="Permite enviar compras confirmadas desde el servidor (solo si el visitante aceptó cookies de analítica)." className="is-full" />
          <SField s={s} k="google.analytics_mode" type="select" label="Dónde cargar las etiquetas" className="is-full" options={[{ value: 'booking_pages', label: 'Solo en páginas con el formulario de reservas' }, { value: 'sitewide', label: 'En todo el sitio' }, { value: 'off', label: 'No cargar (ya las tengo instaladas con otro plugin)' }]} />
        </div>
        <Notice tone="info" title="Eventos que emite el formulario (dataLayer / gtag)">
          <code>bkp_view_form</code>, <code>bkp_select_branch</code>, <code>bkp_select_service</code>, <code>bkp_select_professional</code>, <code>bkp_select_slot</code>, <code>begin_checkout</code>, <code>bkp_booking_created</code>, <code>purchase</code> (con valor y moneda) y <code>bkp_abandon</code> con el último paso alcanzado.
        </Notice>
      </Section>

      <Section icon="mail" title="WhatsApp Business Cloud API" desc="Confirmaciones y recordatorios por WhatsApp con plantillas aprobadas por Meta."
        status={status.whatsapp.configured ? <Badge tone="success" dot>Activo</Badge> : <Badge>Inactivo</Badge>}>
        <div className="bkp-form-grid">
          <div className="is-full"><SField s={s} k="whatsapp.enabled" type="switch" label="Enviar notificaciones por WhatsApp" /></div>
          <SField s={s} k="whatsapp.phone_number_id" label="ID del número de teléfono" />
          <SField s={s} k="whatsapp.access_token" type="secret" label="Token de acceso permanente" />
          <SField s={s} k="whatsapp.template_confirmation" label="Plantilla de confirmación" hint="Nombre exacto aprobado en Meta. Variables: {{1}} nombre, {{2}} servicio, {{3}} fecha, {{4}} hora." />
          <SField s={s} k="whatsapp.template_reminder" label="Plantilla de recordatorio" />
          <SField s={s} k="whatsapp.template_lang" label="Idioma de las plantillas" placeholder="es_CL" />
          <div />
          <SField s={s} k="whatsapp.app_secret" type="secret" label="App secret (firma del webhook)" />
          <div>
            <SField s={s} k="whatsapp.verify_token" type="secret" label="Token de verificación del webhook" />
            <Button size="sm" style={{ marginTop: 8 }} onClick={() => { s.set('whatsapp.verify_token', rand(24)); toast('Token generado: guarda los cambios y pégalo en Meta'); }}>Generar token</Button>
          </div>
          <div className="is-full"><Field label="URL del webhook (pégala en la configuración de Meta)"><CopyLine value={status.whatsapp.webhook_url} /></Field></div>
        </div>
        <div className="bkp-row" style={{ marginTop: 14 }}>
          <Input value={test.waTo || ''} onChange={(v) => setTest((t) => ({ ...t, waTo: v }))} placeholder="+56 9 1234 5678" style={{ maxWidth: 220 }} aria-label="Teléfono de prueba" />
          <Button icon="mail" loading={busy === 'wa'} disabled={!test.waTo} onClick={() => run('wa', '/integrations/whatsapp/test', { to: test.waTo })}>Enviar mensaje de prueba</Button>
        </div>
        {result('wa')}
        <p className="bkp-muted bkp-small" style={{ marginTop: 12 }}>Solo se escribe a clientes con consentimiento de WhatsApp y teléfono válido, y siempre con plantillas aprobadas.</p>
      </Section>

      <Section icon="globe" title="Google Business Profile" desc="Enlace de reserva con seguimiento y datos de presencia local."
        status={s.value('google.place_id') ? <Badge tone="success" dot>Vinculado</Badge> : <Badge>Opcional</Badge>}>
        <div className="bkp-form-grid">
          <SField s={s} k="google.place_id" label="ID de lugar (Place ID)" hint="Se usa en el enlace «Cómo llegar» y para vincular tu ficha." />
          <SField s={s} k="google.review_url" type="url" label="Enlace para dejar reseñas" />
          <div className="is-full"><Field label="Enlace de cita para tu perfil de empresa (con UTM para medir)" hint="Pégalo en «Enlaces de cita» de tu ficha: las reservas aparecerán como canal «google / organic» en los reportes."><CopyLine value={status.business_profile.appointment_url} /></Field></div>
        </div>
        <Notice tone="info" title="Alcance de la API oficial">Google Business Profile no ofrece una API pública para crear reservas desde terceros. Esta integración prepara el enlace de reserva medible, la vinculación del lugar y las reseñas; la lectura de métricas de la ficha requiere acceso aprobado por Google.</Notice>
      </Section>

      <Section icon="mail" title="Correo saliente" desc="Verifica que el servidor puede enviar correos (confirmaciones, recordatorios)." status={null}>
        <div className="bkp-row"><Input type="email" value={test.mailTo ?? window.BKP.user.email} onChange={(v) => setTest((t) => ({ ...t, mailTo: v }))} style={{ maxWidth: 280 }} aria-label="Correo de prueba" /><Button icon="mail" loading={busy === 'mail'} onClick={() => run('mail', '/integrations/email/test', { to: test.mailTo ?? window.BKP.user.email })}>Enviar correo de prueba</Button></div>
        {result('mail')}
        <p className="bkp-muted bkp-small" style={{ marginTop: 12 }}>Recomendado: instala un plugin SMTP o de correo transaccional (Brevo, SendGrid, Amazon SES) para mejor entrega.</p>
      </Section>

      {s.dirty ? <div className="bkp-savebar"><span>Tienes cambios sin guardar</span><div className="bkp-row"><Button onClick={s.reset}>Descartar</Button><Button variant="accent" loading={s.saving} onClick={async () => { if (await s.save()) st.reload(); }}>Guardar cambios</Button></div></div> : null}
    </>
  );
}
