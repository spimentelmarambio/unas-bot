# Integraciones: checklist de pruebas con credenciales reales

El código usa los endpoints y contratos oficiales, pero **las pruebas automáticas usan respuestas
simuladas con el formato documentado** (el entorno de desarrollo no tiene acceso a Transbank,
Google ni Meta). Antes de vender o poner en producción, ejecuta este checklist en tu sitio con tus
propias credenciales. Marca cada punto; si algo falla, revisa el registro de errores de PHP
(`wp-content/debug.log` con `WP_DEBUG_LOG` activado; el plugin escribe ahí el motivo con los
campos sensibles —tokens, llaves, tarjetas— ya enmascarados) y la pestaña **Configuración → Auditoría**.

> Requisitos generales: sitio con **HTTPS válido**, WP-Cron funcionando (o un cron del sistema que
> llame a `wp-cron.php` cada 5 minutos) y la hora/zona del servidor correcta.

---

## 1. Webpay Plus (Transbank)

**Credenciales de integración** (públicas, para pruebas): en Integraciones → Webpay, ambiente
«Integración». El plugin trae el código de comercio y la llave de integración publicados por
Transbank; no necesitas contratar nada para esta parte.

| # | Prueba | Resultado esperado |
|---|---|---|
| 1.1 | Reservar con pago **total** usando la tarjeta de prueba aprobada de Transbank | Vuelves a la página de reserva con «¡Reserva confirmada!»; el pago aparece **Pagado** con código de autorización, últimos 4 dígitos y cuotas |
| 1.2 | Reservar con **abono** (30 %) | Pagado = abono, «Saldo en el local» = resto |
| 1.3 | Pagar con la tarjeta de prueba **rechazada** | «El pago fue rechazado» + botón **Reintentar pago**; el cupo se mantiene hasta que vence la retención |
| 1.4 | En Webpay, **anular** la compra (botón de la pasarela) | «El pago no se completó» + opción de reintentar; la reserva **no** se confirma |
| 1.5 | Cerrar la pestaña en Webpay y no volver | A los `hold_minutes` la reserva pasa a **Expirada** y el horario se libera |
| 1.6 | Abrir `/?bkp_endpoint=webpay_return&token_ws=INVENTADO` | Error genérico; no se confirma nada |
| 1.7 | Reembolsar desde Pagos → «Reembolsar» (total y parcial) | El reembolso aparece como fila `refund` y el estado de la reserva cambia a Reembolsado / Parcialmente reembolsado |
| 1.8 | Cancelar como cliente con política de reembolso **automático** | El abono se reembolsa y la página pública muestra «Reembolsado» |
| 1.9 | Ver comprobante (enlace del correo y de la página de estado) | Se abre con el enlace original y da 404 si alteras el parámetro `k` |

**Paso a producción:** contrata Webpay Plus con Transbank, copia **código de comercio** y **llave
secreta** en Integraciones → Webpay (ambiente «Producción»; o define en `wp-config.php` las
constantes `BKP_PAYMENTS_WEBPAY_ENV`, `BKP_PAYMENTS_WEBPAY_COMMERCE_CODE` y
`BKP_PAYMENTS_WEBPAY_API_SECRET`, que tienen prioridad y evitan guardar la llave en la base de
datos; la regla general es `BKP_` + la clave del ajuste en mayúsculas con `.` → `_`). Repite 1.1, 1.3 y 1.7 con montos mínimos reales.

## 2. Google (OAuth, Calendar, Meet, Maps, GA4, GTM)

Crea un proyecto en Google Cloud Console y habilita **Google Calendar API** (y **Maps Embed API** si
usas el mapa). Pantalla de consentimiento: tipo «Externo»; agrega tu correo como usuario de prueba
mientras no la publiques. Credenciales → **ID de cliente OAuth (aplicación web)** con la URI de
redirección que muestra el plugin en Integraciones → Google.

| # | Prueba | Resultado esperado |
|---|---|---|
| 2.1 | Conectar la cuenta Google de un profesional | Estado «Conectado» con el correo y el calendario elegido |
| 2.2 | Crear una reserva | Aparece un evento en el calendario con título, cliente y descripción |
| 2.3 | Reprogramar y cancelar la reserva | El evento se mueve / se elimina |
| 2.4 | Servicio **online** con Meet | La reserva trae enlace de Google Meet; llega en el correo y en la página de estado |
| 2.5 | Crear un evento personal en ese horario directamente en Google Calendar | El horario deja de ofrecerse en el formulario (≤ 60 s por la caché) |
| 2.6 | Mover/borrar en Google el evento de una reserva | La reserva se marca **para revisión** (conflicto de sincronización), no se altera en silencio |
| 2.7 | Revocar el acceso desde tu cuenta Google | El dashboard muestra «Google Calendar desconectado» |
| 2.8 | Maps: pegar la clave de Maps Embed | La página de estado muestra el mapa de la sucursal |
| 2.9 | GA4: ID de medición + secreto de API; hacer una reserva con cookies de analítica aceptadas | Eventos `booking_confirmed` y `purchase` visibles en GA4 → Tiempo real |
| 2.10 | GTM: ID `GTM-XXXX` | El contenedor carga y recibe los eventos `bkp_*` en `dataLayer` (Vista previa de GTM) |

Nota GA4: el envío servidor-a-servidor (Measurement Protocol) solo se hace cuando existe un
`client_id` real (cookie `_ga`); sin consentimiento de analítica no se envía nada.

## 3. WhatsApp Business Cloud API (Meta)

Solo envía **plantillas aprobadas** (los mensajes libres solo están permitidos dentro de la ventana
de 24 h y este plugin no los usa) y solo a clientes con consentimiento.

| # | Prueba | Resultado esperado |
|---|---|---|
| 3.1 | Ingresar ID del número de teléfono y token permanente; «Enviar mensaje de prueba» a tu propio teléfono | Llega el mensaje (o la Graph API devuelve un error legible en pantalla) |
| 3.2 | Activar un recordatorio por WhatsApp con una plantilla aprobada | El cliente con opt-in recibe el mensaje; sin opt-in no se envía |
| 3.3 | Plantilla inexistente | La notificación reintenta con espera creciente y termina «fallida»; el dashboard avisa «Correos que no se pudieron enviar» |

La recepción de estados de entrega (webhook de Meta) **no está implementada en 1.0**.

## 4. Correo

| # | Prueba | Resultado esperado |
|---|---|---|
| 4.1 | Reservar con un correo propio | Llega confirmación con `.ics` adjunto |
| 4.2 | Reprogramar | Llega «cambio de horario»; el recordatorio de 24 h se reprograma |
| 4.3 | Cancelar | Llega aviso de cancelación al cliente y al administrador/profesional |
| 4.4 | Recordatorio | Llega a la hora configurada (revisa que WP-Cron corra) |

Recomendado: un plugin SMTP (o un servicio transaccional) y registros SPF/DKIM/DMARC para que los
correos no caigan en spam.

## 5. Dónde mirar si algo falla

* `wp-content/debug.log` (con `WP_DEBUG_LOG`): errores de pasarela, Google y cola de correo, sin secretos.
* Configuración → Auditoría: quién cambió qué y cuándo.
* Dashboard → «Alertas y avisos»: Webpay sin configurar, Google desconectado, WP-Cron detenido, correos fallidos, falta la página del formulario.
* Pagos → detalle: respuesta de Transbank (código, estado) y reintentos de conciliación.
