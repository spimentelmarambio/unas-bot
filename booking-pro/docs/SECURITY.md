# Seguridad: modelo de amenazas y controles de Booking Pro

Documento para quien audita o instala el plugin. Describe lo que **está implementado**; los
límites conocidos están al final.

## 1. Pagos (Webpay Plus)

* **El navegador nunca confirma un pago.** Al volver de Webpay solo se usa el `token_ws`, que se
  busca en nuestra base de datos. El estado lo decide la llamada servidor → Transbank (`commit`),
  y además se comprueba que `buy_order`, `session_id` y **monto** coincidan con lo guardado.
* Confirmación **idempotente**: el pago se bloquea (`FOR UPDATE`) antes de liquidarlo; recargar la
  página o repetir el retorno no duplica nada.
* Si el cliente paga pero el horario ya fue tomado, se **reembolsa automáticamente** o la reserva
  queda marcada «para revisión» (nunca se pierde un cobro en silencio).
* Conciliación periódica (cron) de pagos que quedaron en estado incierto.
* La URL de pago devuelta por Transbank solo se acepta si su host es `*.transbank.cl`.
* Llave secreta: constante en `wp-config.php` (recomendado) o cifrada en base de datos; nunca se
  devuelve por la API ni se escribe en los registros.

## 2. Datos sensibles y secretos

* Secretos (llaves de pasarela, tokens OAuth de Google, token de WhatsApp) cifrados con
  **libsodium `secretbox`**, con una clave derivada de las sales de WordPress. Si rotas las sales,
  los secretos guardados dejan de poder leerse y hay que volver a ingresarlos.
* Cualquier ajuste puede fijarse por constante `BKP_…` (tiene prioridad y bloquea la edición en la UI).
* Los registros pasan por un enmascarador de campos sensibles (tokens, llaves, número de tarjeta).
* Solo se guardan los **últimos 4 dígitos** de la tarjeta y el código de autorización; nunca el PAN.

## 3. Autenticación y autorización

* REST `bkp/v1`: acceso del panel por cookie de WordPress **con nonce** `X-WP-Nonce` obligatorio;
  cada ruta exige una capacidad `bkp_*` concreta (roles Gerente, Recepción, Profesional y roles
  personalizados). Los profesionales solo ven lo suyo (filtro de alcance en servidor).
* Rutas públicas bajo `/public/*`: sin cookie (`credentials: omit`), con **límite de tasa por IP**
  (disponibilidad 240/h, cotización 60/h, creación de reserva 8 por 10 min, consulta de reserva
  60/h, recuperación por correo+código 8 por 10 min, lista de espera 5 por 10 min).
* Acceso del cliente a su reserva y comprobante mediante **tokens HMAC sin estado**, comparados
  con `hash_equals`; no se pueden adivinar ni derivar del código de reserva.
* «Recuperar mi reserva» exige correo **y** código y responde igual si el correo no existe
  (no permite enumerar clientes).
* OAuth de Google con `state` firmado y con vencimiento.
* Exportaciones CSV protegidas por nonce + capacidad, con neutralización de **inyección de
  fórmulas** (`= + - @`) y BOM UTF-8.

## 4. Entrada/salida

* Consultas con `$wpdb->prepare` o ids/enumeraciones validados; repositorios con listas blancas de
  columnas y de ordenamiento.
* Validación y saneamiento por esquema en cada endpoint (`Rest\Input`): tipos, rangos, enumeraciones,
  correo, RUT con dígito verificador, fechas.
* Salida escapada en PHP (`esc_*`); en React no se usa `dangerouslySetInnerHTML` con datos del
  usuario. Las plantillas de correo se renderizan con variables escapadas por contexto.
* El comprobante de pago se sirve con `Content-Security-Policy` restrictiva (script solo con nonce),
  `noindex` y sin caché.

## 5. Antiabuso del formulario público

* Honeypot, tiempo mínimo de llenado medido **desde que se abre el formulario**, límites de tasa por IP.
* Bloqueo transaccional (`SELECT … FOR UPDATE` sobre el profesional) que impide la doble reserva
  incluso con solicitudes simultáneas (probado con 8 procesos en paralelo).
* Las reservas con pago pendiente retienen el cupo por un tiempo acotado (`general.hold_minutes`,
  15 min por defecto) y luego se liberan solas.
* Un cliente se identifica **solo por correo** en el formulario público: un RUT ajeno no vincula la
  reserva a otra persona ni redirige avisos a su correo.

## 6. Privacidad (Chile)

* Consentimiento explícito con versión y fecha en cada cliente; consentimiento de marketing
  separado y opcional; WhatsApp solo con opt-in.
* Exportación de los datos de un cliente y **anonimización** (derecho de supresión) conservando
  reservas y pagos sin datos que identifiquen a la persona (obligaciones contables).
* Al desinstalar se **conservan** los datos salvo que se desmarque «Conservar los datos al
  desinstalar el plugin» (Configuración → Sistema y privacidad); las tareas programadas y los transients siempre se eliminan.

> Esto es una base técnica, **no asesoría legal**. Antes de operar, revisa con tu abogado el
> cumplimiento de la Ley 19.628 y de la Ley 21.719 (vigencia gradual) y redacta tu política de
> privacidad y los textos de consentimiento.

## 7. Límites conocidos / fuera de alcance de la versión 1.0

* No se probó contra Transbank, Google ni Meta reales (ver `docs/INTEGRATIONS.md`).
* No hay recepción de webhooks de estado de WhatsApp ni push de Google (`events.watch`); la
  sincronización entrante de Google es por consulta periódica.
* Las cadenas de la interfaz React están en español (es_CL) sin pasar por gettext; el PHP sí es
  traducible (`languages/booking-pro.pot`).
* El límite de tasa usa transients: con caché de objetos persistente funciona por servidor/cluster
  compartido; detrás de un proxy asegúrate de que `REMOTE_ADDR` sea la IP real del visitante.
* Sin auditoría de seguridad externa ni pruebas de penetración: se recomienda una antes de
  comercializar a escala.

## 8. Reporte de vulnerabilidades

Escribe de forma privada al mantenedor del plugin (no abras un issue público) con pasos para
reproducir; se acusa recibo en 72 h.
