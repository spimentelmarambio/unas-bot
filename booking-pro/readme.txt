=== Booking Pro ===
Contributors: bookingpro
Tags: reservas, citas, agenda, webpay, google calendar
Requires at least: 6.0
Tested up to: 6.4
Requires PHP: 8.0
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Reservas y agendamiento profesional con pagos Webpay Plus (Chile), Google Calendar/Meet, CRM y automatizaciones.

== Description ==

Booking Pro permite a clínicas, centros de estética, barberías y cualquier negocio con citas recibir
reservas en línea, cobrar y administrar su agenda desde un panel moderno.

**Reservas**
* Sucursales, servicios (duración, precio, buffers, capacidad grupal, online), profesionales con horarios propios, feriados y bloqueos.
* Disponibilidad calculada en el servidor (zonas horarias y horario de verano correctos) y bloqueo transaccional contra la doble reserva.
* Anticipación mínima y máxima, reprogramar y cancelar con política configurable, lista de espera.
* Cupones de descuento, abono o pago total, comprobante de pago, archivo `.ics`.

**Pagos**
* Webpay Plus (Transbank Chile): pago total o abono, opcional u obligatorio, rechazos, reintento, reembolsos total y parcial. La confirmación se valida siempre servidor a servidor.
* Arquitectura de pasarelas intercambiable para sumar Mercado Pago, Flow o Stripe.

**Integraciones (con credenciales oficiales)**
* Google Calendar (sincronización en ambos sentidos), Google Meet, Maps, Google Analytics 4 y Google Tag Manager.
* Correo transaccional con plantillas editables y recordatorios; WhatsApp Business Cloud API con plantillas aprobadas.

**Panel**
* Dashboard con KPI y gráficos interactivos, calendario día/semana/mes, CRM con RUT chileno, reportes en CSV, roles y permisos, auditoría, modo claro/oscuro, asistente de configuración.

**Para tu sitio**
* Shortcodes `[booking_pro]` y `[booking_pro_manage]`, bloque de Gutenberg y widget de Elementor.

== Installation ==

1. Sube la carpeta `booking-pro` a `/wp-content/plugins/` y activa el plugin.
2. Sigue el asistente de configuración (negocio, sucursal, servicios, profesionales, pagos).
3. Inserta el shortcode `[booking_pro]` en una página (el asistente puede crearla) y elígela en Configuración.
4. Para cobrar con Webpay en producción, ingresa tus credenciales en Integraciones. Las pruebas funcionan con las credenciales públicas de integración de Transbank.

Requiere HTTPS en producción y que WP-Cron funcione (o un cron del servidor que llame a `wp-cron.php` cada 5 minutos).

== Frequently Asked Questions ==

= ¿Se conservan mis datos si desinstalo el plugin? =
Sí, por defecto. Solo se borran si desmarcas «Conservar los datos al desinstalar el plugin» en Configuración → Sistema y privacidad.

= ¿Funciona con Elementor o cualquier tema? =
El formulario se renderiza aislado bajo `.bkp-root`, de modo que convive con cualquier tema. El widget de Elementor está incluido pero su prueba en el editor de Elementor está pendiente.

= ¿Cumple con la normativa chilena de datos personales? =
Incluye consentimiento versionado, exportación y anonimización de datos. Es una base técnica, no asesoría legal: consulta a tu abogado.

== Changelog ==

= 1.0.0 =
* Primera versión: motor de reservas, Webpay Plus, Google Calendar/Meet/Maps/GA4/GTM, correo, WhatsApp (plantillas), CRM, cupones, reportes, formulario público, bloque y widget.

== Upgrade Notice ==

= 1.0.0 =
Primera versión.
