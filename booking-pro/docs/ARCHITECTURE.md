# Booking Pro — Arquitectura

> Documento vivo. Describe **qué se construye, cómo y en qué orden**. El código del
> repositorio es la fuente de verdad; cuando algo difiera, el código manda y este
> documento se corrige.

- Idioma base del producto: **español de Chile (`es_CL`)**. Todas las cadenas pasan por
  funciones de i18n (`__()`, `esc_html__()`, `wp.i18n.__()`) con el text domain `booking-pro`,
  de modo que se pueden traducir a otros idiomas generando el `.pot`.
- Requisitos: WordPress ≥ 6.0, PHP ≥ 8.0, MySQL ≥ 5.7 / MariaDB ≥ 10.3 (InnoDB).
- Namespace PHP: `BookingPro\`. Prefijo de tablas: `{$wpdb->prefix}bkp_`. Prefijo de
  opciones, hooks y capacidades: `bkp_`.

---

## 1. Arquitectura general

### 1.1 Principios

1. **El servidor es la única fuente de verdad.** La disponibilidad, el precio, el descuento
   y el resultado de un pago se calculan y validan siempre en PHP. El navegador solo muestra
   y solicita.
2. **Dominio puro separado de WordPress.** El motor de disponibilidad (`Booking\AvailabilityEngine`)
   trabaja con *timestamps* e intervalos y no llama a `$wpdb` ni a funciones de WP: se prueba
   con tests unitarios rápidos. La capa de datos le entrega los insumos.
3. **Módulos desacoplados por contratos.** Pasarelas de pago, canales de notificación y
   proveedores de calendario implementan interfaces; añadir Mercado Pago, Flow, Stripe o SMS
   es registrar una clase, no tocar el flujo de reservas.
4. **Cero doble reserva.** Toda creación/reprogramación ocurre dentro de una transacción
   InnoDB que bloquea (`SELECT … FOR UPDATE`) la fila del profesional, revalida el conflicto y
   recién entonces inserta.
5. **Secretos cifrados en reposo** (libsodium, clave derivada de las *salts* de WordPress) y
   nunca devueltos a la UI en claro.
6. **Seguridad por defecto:** `$wpdb->prepare` en toda consulta, escape en toda salida,
   nonces REST (`X-WP-Nonce`) para todo lo administrativo, `permission_callback` con
   capacidades granulares, límites de tasa en endpoints públicos.

### 1.2 Capas

```
┌──────────────────────────────────────────────────────────────────────────┐
│ UI                                                                        │
│  Admin SPA (React/wp.element)     Widget público (Preact)   Emails HTML   │
├──────────────────────────────────────────────────────────────────────────┤
│ Transporte                                                                │
│  REST  bkp/v1/admin/*  (cookie+nonce+capability)                          │
│  REST  bkp/v1/public/* (validación + rate-limit + honeypot)               │
│  Endpoints de navegador: /?bkp_endpoint=webpay_return | receipt | ics     │
├──────────────────────────────────────────────────────────────────────────┤
│ Aplicación (servicios)                                                    │
│  BookingService · PaymentService · NotificationService · CouponService    │
│  CustomerService · ReportService · DashboardService · SetupService        │
├──────────────────────────────────────────────────────────────────────────┤
│ Dominio puro                  │ Integraciones (adaptadores)               │
│  AvailabilityEngine           │  Payments\Gateway (Webpay Plus)           │
│  IntervalSet · Slot           │  Google\{OAuth,Calendar,Meet,Maps,GA4,GTM}│
│  Policy (cancelación)         │  Notifications\{Email,WhatsApp}           │
│  Rut · Money · Tz             │                                           │
├──────────────────────────────────────────────────────────────────────────┤
│ Persistencia                                                              │
│  Repositories ($wpdb preparado) · Schema/Migrator · Settings · Logger     │
└──────────────────────────────────────────────────────────────────────────┘
```

### 1.3 Decisiones técnicas clave

| Tema | Decisión | Motivo |
|---|---|---|
| Fechas | Todo en **UTC** en BD; cada sucursal tiene su zona horaria IANA; los horarios semanales se guardan en hora local de la sucursal y se convierten con `DateTimeZone` (soporta cambios de horario de verano chileno). | Evita bugs de DST y permite sucursales en otras zonas. |
| Buffers | `buffer_before`/`buffer_after` por servicio. Dos reservas chocan si el *núcleo* de una pisa el *bloqueo ampliado* de la otra. El hueco requerido es `max(after₁, before₂)`, no la suma. | No se pierde disponibilidad por doble conteo. |
| Reservas grupales | `capacity` por servicio. Reservas del mismo servicio con el mismo inicio exacto y mismo profesional comparten cupo; cualquier otro solape bloquea. | Clases/talleres sin crear lógica aparte. |
| Retención de cupo | Reserva `pending_payment` bloquea el horario hasta `hold_expires_at` (por defecto 15 min). WP-Cron la expira y libera. | Evita que dos personas paguen el mismo horario. |
| Pagos | `GatewayInterface` + `GatewayRegistry`. Webpay Plus REST (Transbank) como primera pasarela. El resultado se confirma **solo** con el `commit` servidor→Transbank; el navegador aporta únicamente el `token_ws`, que se busca en nuestra BD. | Nunca confiar en parámetros del navegador. |
| Cola de correos | Tabla `bkp_notifications` (pendiente → enviado/fallido, con reintentos y backoff). Se procesa al `shutdown` y por cron. Idempotente por `(booking_id, event_key)`. | Un fallo SMTP no rompe una reserva; no hay duplicados. |
| Cron | WP-Cron con *heartbeat*; si no corre en >15 min, el dashboard muestra alerta y recomienda cron de sistema. | WP-Cron depende de tráfico; hay que avisarlo. |
| Secretos | `Crypto::encrypt()` con `sodium_crypto_secretbox`; permite además definir credenciales por constantes en `wp-config.php`. | Un volcado de BD no filtra credenciales. |
| Admin UI | React vía `wp.element` (sin duplicar React), compilado con esbuild a `assets/build/`. Gráficos propios en SVG (sin dependencias). | Bundle liviano, estilo coherente, sin dependencias de runtime. |
| Widget público | Preact (~4 KB) compilado en un solo JS; se carga solo en páginas con el shortcode/bloque. | Rapidez de carga para el cliente final. |
| Permisos | Capacidades `bkp_*` granulares + roles `bkp_manager`, `bkp_receptionist`, `bkp_professional`; UI para crear roles personalizados. | Requisito de roles/permisos. |
| Privacidad | Consentimiento registrado (fecha + versión), integración con exportador/eliminador de datos personales de WordPress, minimización (el RUT es opcional/configurable). | Ley 19.628 y Ley 21.719 (vigencia 1-dic-2026). **Debe revisarlo un abogado.** |

---

## 2. Estructura de carpetas

```
booking-pro/
├── booking-pro.php              Bootstrap (cabecera del plugin, constantes, hooks de ciclo de vida)
├── uninstall.php                Desinstalación (respeta "conservar datos")
├── readme.txt                   Formato WordPress.org
├── composer.json                Solo dev (phpunit, phpcs)
├── package.json                 Solo dev (esbuild, preact)
├── build.mjs                    Compilación de assets
├── includes/
│   ├── Autoloader.php           PSR-4 propio (sin Composer en producción)
│   ├── Plugin.php               Orquestador de módulos
│   ├── Core/                    Settings, Crypto, Logger, Audit, Capabilities, Cron, Request, RateLimiter, Assets
│   ├── Database/                Schema (dbDelta), Migrator, Repository base, repos por entidad, Query
│   ├── Support/                 Rut, Money, Tz, Csv, IntervalSet, Arr
│   ├── Booking/                 AvailabilityEngine, DataSource, BookingService, Policy, Statuses, SlotLock
│   ├── Customers/               CustomerService, Privacy (exportar/borrar datos)
│   ├── Coupons/                 CouponService
│   ├── Payments/                GatewayInterface, GatewayRegistry, PaymentService, Receipt, Webpay/*
│   ├── Notifications/           NotificationService, Queue, TemplateRenderer, Templates, Channels/{Email,WhatsApp}
│   ├── Integrations/Google/     OAuth, Http, Calendar, CalendarSync, Meet, Maps, Analytics (GA4/GTM)
│   ├── Rest/                    Controllers admin y públicos
│   ├── Admin/                   Menu, Pages (monta la SPA), SetupRedirect
│   ├── Frontend/                Shortcodes, Block, Endpoints (retornos), Assets, Elementor
│   └── Reports/                 DashboardService, ReportService
├── assets/
│   ├── src/admin/               SPA React (ui/, pages/, charts/, styles)
│   ├── src/public/              Widget Preact + CSS
│   └── build/                   Salida compilada (versionada para que el plugin funcione sin Node)
├── blocks/booking-form/         block.json + editor.js (Gutenberg)
├── templates/emails/            Layout HTML de correos
├── languages/                   booking-pro.pot
├── tests/
│   ├── unit/                    Dominio puro (motor, RUT, Webpay con HTTP simulado)
│   └── integration/             Corren dentro de WordPress real (wp eval-file)
└── docs/                        ARCHITECTURE.md, INTEGRATIONS.md, SECURITY.md
```

---

## 3. Diseño visual del dashboard

**Lenguaje visual.** Inspirado en Stripe/Linear/Calendly/HubSpot: mucho aire, tarjetas con
borde de 1 px y sombra casi imperceptible, números grandes con tipografía tabular, color
solo donde significa algo.

| Token | Claro | Oscuro |
|---|---|---|
| Fondo app | `#F6F8FB` | `#0A1020` |
| Superficie (tarjetas) | `#FFFFFF` | `#111A2E` |
| Borde | `#E6EAF1` | `#1F2A44` |
| Texto | `#0B1B3A` | `#E8EEFB` |
| Texto secundario | `#5B6B8C` | `#93A1C1` |
| Primario (azul profundo) | `#0B2A5B` / hover `#103A7D` | `#4C7DFF` |
| Acento (turquesa) | `#14B8A6` | `#2DD4BF` |
| Éxito / Aviso / Error | `#16A34A` / `#D97706` / `#DC2626` | ajustados para contraste AA |

Tipografía: pila del sistema `Inter, ui-sans-serif, system-ui` (sin cargar fuentes externas →
rendimiento y RGPD), cifras tabulares. Radio base 12 px. Transiciones 150–200 ms con
`prefers-reduced-motion` respetado. Iconos: set SVG propio, trazo 1.75 px, coherente.

**Estructura del shell (escritorio ≥ 1100 px):**

```
┌───────────────┬───────────────────────────────────────────────────────────────┐
│ ◈ Booking Pro │  Buenos días, Ana            🔍 Buscar…   ☀/🌙   ⚑ 3   (AM)  │
│               ├───────────────────────────────────────────────────────────────┤
│ ▣ Dashboard   │  [Hoy][7 d][30 d][Este mes]  Sucursal ▾ Profesional ▾ Servicio▾│
│ ▤ Reservas    │                                                               │
│ ▦ Calendario  │  ┌ Reservas ┐ ┌ Confirmadas┐ ┌ Pendientes ┐ ┌ Canceladas ┐   │
│ ✦ Servicios   │  │  128 ↑12%│ │   96  ↑8%  │ │   21  ↓3%  │ │    11      │   │
│ ☺ Profesion.  │  └──────────┘ └────────────┘ └────────────┘ └────────────┘   │
│ ⌖ Sucursales  │  ┌ Ingresos ┐ ┌ Ocupación ─┐                                  │
│ ☰ Clientes    │  │ $4.2M ↑  │ │ 72% ◔      │                                  │
│ $ Pagos       │  └──────────┘ └────────────┘                                  │
│ % Cupones     │  ┌ Reservas por día/semana/mes ──────────┐ ┌ Ingresos vs ant.┐│
│ ⚡ Automatiz. │  │   ▁▃▅▇▅▆▇█▆▅  (área interactiva)       │ │  ▂▄▅▇  ▂▃▄▅    ││
│ ⛓ Integracio.│  └────────────────────────────────────────┘ └─────────────────┘│
│ ▥ Reportes    │  ┌ Próximas reservas ────────┐ ┌ Rendimiento por profesional ─┐│
│ ⚙ Config.     │  │ 10:30 Ana P. · Limpieza   │ │ Dra. Rojas  ████████ 42  $1M ││
│               │  │ 11:15 Luis M. · Consulta  │ │ Dr. Soto    █████    28  $0.7M│
│ ─────────────│  └───────────────────────────┘ └──────────────────────────────┘│
│ Asistente 5/8 │  ┌ Alertas ──────────────────┐ ┌ Calendario de actividad ─────┐│
│ ▓▓▓▓▓░░░      │  │ ⚠ Webpay sin credenciales │ │ mapa de calor mensual        ││
└───────────────┴───────────────────────────────────────────────────────────────┘
```

- **Tablet (600–1100 px):** el sidebar se contrae a iconos (con *tooltip*); la grilla pasa a 2 columnas.
- **Móvil (< 600 px):** sidebar como *drawer*, tarjetas de 1 columna, tablas se convierten en listas de tarjetas.
- **Modo oscuro:** conmutador manual + respeta `prefers-color-scheme`; se recuerda por usuario.
- **Microinteracciones:** *skeletons* al cargar, conteo animado en KPIs, *tooltips* en gráficos, toasts, drawers laterales para editar sin perder contexto.

El diseño real implementado se documenta con capturas en `docs/screenshots/` (generadas con
Playwright sobre una instalación real de WordPress).

---

## 4. Modelo de base de datos

Todas las tablas son InnoDB, `utf8mb4`, con prefijo `{$wpdb->prefix}bkp_`. Fechas en UTC.
Las claves foráneas se validan en código (dbDelta no gestiona FK de forma fiable).

```mermaid
erDiagram
  branches ||--o{ service_branches : ofrece
  services ||--o{ service_branches : "se da en"
  services ||--o{ professional_services : ""
  professionals ||--o{ professional_services : ""
  professionals ||--o{ professional_branches : ""
  branches ||--o{ professional_branches : ""
  professionals ||--o{ schedules : "horario semanal"
  professionals ||--o{ time_off : "bloqueos"
  customers ||--o{ bookings : reserva
  services ||--o{ bookings : ""
  professionals ||--o{ bookings : atiende
  branches ||--o{ bookings : ""
  bookings ||--o{ payments : "cobros/reembolsos"
  bookings ||--o{ notifications : genera
  coupons ||--o{ coupon_redemptions : ""
  bookings ||--o| coupon_redemptions : ""
  professionals ||--o| google_accounts : conecta
  service_categories ||--o{ services : agrupa
```

| Tabla | Propósito y columnas relevantes |
|---|---|
| `branches` | Sucursales: `name, slug, address, city, region, country, lat, lng, phone, email, timezone, place_id, status, sort_order`. |
| `service_categories` | `name, slug, sort_order`. |
| `services` | `name, slug, description, category_id, duration_min, buffer_before_min, buffer_after_min, price, currency, capacity (1 = individual), is_online, payment_mode (inherit/none/optional/required), deposit_type (none/percent/fixed), deposit_value, min_notice_min, max_advance_days, color, image_id, status`. |
| `service_branches` | Pivote servicio ↔ sucursal. |
| `professionals` | `wp_user_id?, name, email, phone, title, bio, photo_id, color, status, sort_order`. |
| `professional_services` | Pivote con `price_override`, `duration_override_min`. |
| `professional_branches` | Pivote profesional ↔ sucursal. |
| `schedules` | Tramos laborales semanales: `professional_id, branch_id, weekday (ISO 1–7), start_time, end_time` (hora local). Varios tramos por día = descansos. |
| `time_off` | Feriados, vacaciones y bloqueos manuales: `professional_id?, branch_id?, start_at, end_at (UTC), kind (holiday/vacation/block), reason, yearly`. `NULL` = aplica a todos. |
| `customers` | `first_name, last_name, rut (normalizado), email, phone, notes, tags (JSON), comm_email, comm_whatsapp, marketing_consent, consent_at, consent_version, visits, last_booking_at, total_spent, wp_user_id?`. |
| `bookings` | `code (único), customer_id, service_id, professional_id, branch_id, start_at, end_at, blocked_start_at, blocked_end_at, timezone, status, participants, price, discount, total, deposit_due, paid, refunded, currency, payment_status, coupon_id, coupon_code, source, notes, internal_notes, meeting_url, google_event_id, google_account_id, attribution (JSON), ga_client_id, series_id, cancel_reason, cancelled_by, cancelled_at, hold_expires_at, needs_review`. Índices por `(professional_id, start_at)`, `(status, start_at)`, `(customer_id)`, `(status, hold_expires_at)`. El acceso del cliente a su reserva usa un **token HMAC sin estado** (derivado de las sales de WordPress y del código), por eso no se guarda ningún hash en la tabla. |
| `payments` | `booking_id, gateway, kind (charge/refund), status, amount, currency, buy_order, session_id, token, authorization_code, card_last4, payment_type, installments, response_code, parent_id, failure_reason, environment, raw (JSON), paid_at`. Único `(gateway, buy_order)`. El enlace al comprobante también es un token HMAC sin estado (no hay columna `receipt_token`). |
| `coupons` / `coupon_redemptions` | Código, tipo (porcentaje/monto), tope, mínimo, límites global y por cliente, vigencia, servicios aplicables, estado; y el registro de cada uso. |
| `notifications` | Cola y bitácora: `booking_id, event_key, channel, recipient, subject, body, status, attempts, scheduled_at, sent_at, last_error`. Único `(booking_id, event_key, channel, recipient)`. |
| `google_accounts` | Cuentas OAuth: `professional_id?, email, access_token*, refresh_token*, expires_at, calendar_id, sync_token, status, last_sync_at` (* cifrados). |
| `waitlist` | Lista de espera: `service_id, professional_id?, branch_id, desired_date, customer data, status, notified_at`. |
| `audit_log` | `user_id, action, object_type, object_id, before (JSON), after (JSON), ip_hash, created_at`. |
| `logs` | Registro de errores/eventos del sistema con nivel y contexto. |

**Anti-doble-reserva (resumen):**
```sql
START TRANSACTION;
SELECT id FROM bkp_professionals WHERE id = :pro FOR UPDATE;        -- serializa por profesional
SELECT COUNT(*) FROM bkp_bookings                                    -- revalida dentro del lock
 WHERE professional_id = :pro AND status IN (activos)
   AND ( (start_at < :new_blocked_end AND end_at > :new_blocked_start)
      OR (blocked_start_at < :new_end AND blocked_end_at > :new_start) );
INSERT INTO bkp_bookings …;
COMMIT;
```

---

## 5. Flujo completo de reservas

```mermaid
sequenceDiagram
  autonumber
  participant C as Cliente (widget)
  participant R as REST público
  participant E as AvailabilityEngine
  participant B as BookingService
  participant P as PaymentService/Webpay
  participant T as Transbank
  participant N as Notificaciones
  participant G as Google Calendar

  C->>R: GET /public/config (sucursales, servicios, textos)
  C->>R: GET /public/availability (servicio, sucursal, profesional|any, rango)
  R->>E: calcular (turnos − bloqueos − reservas − Google busy − anticipación)
  E-->>C: días y horarios libres (en tiempo real)
  C->>R: POST /public/coupon (opcional) → descuento calculado en servidor
  C->>R: POST /public/bookings (datos, consentimiento, honeypot)
  R->>B: crear
  B->>B: TX: lock profesional → revalidar → insertar (pending_payment | confirmed)
  alt pago requerido u opcional elegido
    B->>P: crear cobro (monto = total o abono, calculado en servidor)
    P->>T: POST /transactions (buy_order, session_id, amount, return_url)
    T-->>P: token + url
    P-->>C: redirección POST token_ws → Webpay
    C->>T: paga
    T-->>C: redirige a /?bkp_endpoint=webpay_return (token_ws | TBK_*)
    C->>P: retorno (solo token)
    P->>T: PUT /transactions/{token} (commit, servidor→servidor)
    T-->>P: status AUTHORIZED + response_code 0 (o rechazo)
    P->>P: verifica monto/orden contra BD → pagada | fallida
    P->>B: confirmar reserva | liberar cupo
  else sin pago
    B->>B: confirmed (o pending si requiere aprobación manual)
  end
  B->>N: encola confirmación (cliente, admin, profesional) + agenda recordatorios
  B->>G: crea evento (+ Meet si es online) y guarda google_event_id
  B-->>C: página de confirmación (mapa, Meet, .ics, enlace de gestión)
  Note over C,B: Gestión: enlace firmado → reprogramar/cancelar según política (ventana en horas, reembolso)
  Note over B: Cron: expira retenciones, envía recordatorios, reintenta correos, sincroniza Google
```

**Estados de reserva:** `pending` (espera aprobación) · `pending_payment` (cupo retenido) ·
`confirmed` · `completed` · `cancelled` · `no_show` · `expired`.
**Estados de pago:** `initiated` → `pending` → `paid` | `failed` | `cancelled`; reembolsos como
filas `kind = refund`. El estado de pago de la reserva (`unpaid`, `partial`, `paid`,
`refunded`, `partially_refunded`, `not_required`) se deriva siempre de la suma de pagos.

**Casos de borde cubiertos por diseño:** usuario abandona en Webpay (`TBK_TOKEN` sin `token_ws`),
timeout del formulario de Transbank, doble clic/retorno repetido (el *commit* es idempotente:
si el pago ya está `paid` no se vuelve a ejecutar), manipulación del monto (se compara el
monto devuelto por Transbank con el de nuestra BD), cupo ya tomado al volver (se reembolsa
automáticamente o se marca para revisión), cambio de horario de verano.

---

## 6. Plan de implementación por etapas

| Etapa | Alcance | Estado |
|---|---|---|
| **1 · MVP funcional (esta entrega)** | Núcleo (BD, migraciones, ajustes cifrados, roles/capacidades, auditoría, logs, cron). CRUD de sucursales, servicios, profesionales (horarios, bloqueos), clientes (RUT, etiquetas, CSV), cupones. Motor de disponibilidad + reservas con bloqueo transaccional, grupales, buffers, anticipación, reprogramar/cancelar con política. Webpay Plus real (pago total/abono, obligatorio/voluntario, rechazos, reembolso, comprobante). Correos transaccionales + recordatorios + plantillas con variables. Google: OAuth 2.0, Calendar (crear/actualizar/borrar + lectura de ocupado + sincronización entrante), Meet, Maps, GA4, GTM. Dashboard, calendario (día/semana/mes), reservas, pagos, reportes CSV. Widget público + shortcode + bloque Gutenberg + widget Elementor. Setup Wizard. Modo claro/oscuro. | **Completada y verificada** (ver «Estado de verificación») |
| **2 · Comercial** | Reservas recurrentes, packs de servicios, lista de espera con avisos automáticos, comprobantes PDF, WhatsApp Cloud API con plantillas aprobadas y recepción de estados (webhook), canal push de Google (`events.watch`), reportes programados por correo, importador/exportador de configuración. | Planificado |
| **3 · Pasarelas y ecosistema** | Mercado Pago, Flow y Stripe como gateways adicionales; Google Business Profile (enlace de reserva con UTM, reseñas, métricas vía API cuando el acceso esté aprobado); webhooks salientes y API pública con llaves; multi-idioma y moneda; reglas de precio dinámico. | Planificado |
| **4 · Producto** | Suite E2E ampliada, pruebas de carga, revisión de accesibilidad WCAG 2.2 AA, sistema de licencias y actualizaciones, empaquetado y documentación de usuario. | Planificado |

**Criterio de "hecho" por módulo:** código con tests (unitarios o de integración en WP real),
sin avisos PHP con `WP_DEBUG`, validación/escape/permisos revisados, y verificado en
navegador (escritorio y móvil) cuando tiene UI.

### Qué NO se puede verificar sin credenciales reales

Webpay (entorno de integración y producción), Google (OAuth, Calendar, Maps, GA4), Meta
WhatsApp requieren credenciales/redes que dependen de ti. El código usa los endpoints y
contratos oficiales; las pruebas automáticas validan la construcción de las peticiones, el
manejo de respuestas (éxito/rechazo/errores) y la seguridad, usando respuestas simuladas con el
formato documentado. La verificación contra los servicios reales se hace con
`docs/INTEGRATIONS.md` (checklist de pruebas manuales con tus credenciales).

### Estado de verificación (entrega 1.0.0)

| Qué | Cómo se verificó | Resultado |
|---|---|---|
| Dominio (disponibilidad, buffers, capacidad, RUT, dinero, zonas horarias) | `tests/unit/run.php` | 26 pruebas / 63 aserciones |
| Reservas, pagos, cupones, CRM, reportes, notificaciones, Google, REST, seguridad, ciclo de vida | `tests/integration/run.php` sobre WordPress real (MariaDB) con `pre_http_request` simulando Transbank y Google en el formato documentado | 343 comprobaciones |
| Doble reserva | 8 procesos PHP en paralelo contra el mismo horario | Una sola reserva creada |
| Formulario público (navegador real, Chromium) | Reserva con cupón y abono vía Webpay simulado, retorno, comprobante, `.ics`, pago rechazado + reintento, búsqueda por correo+código, reprogramar, cancelar con reembolso; escritorio, móvil y modo oscuro | Sin fallos ni errores de consola |
| Panel de administración | Recorrido de las 14 pantallas en navegador: sin errores de consola ni respuestas HTTP ≥ 400 | OK |
| Desinstalación | `uninstall.php` en modo «conservar datos» y «borrar todo» | OK |
| Bloque Gutenberg y shortcodes | Renderizado en servidor (`do_blocks`, `do_shortcode`) en WordPress real | OK |
| **No verificado** | Edición del bloque dentro del editor de Gutenberg, widget de Elementor (Elementor no está instalado en el entorno de pruebas), Webpay/Google/WhatsApp contra los servicios reales (ver abajo) | Pendiente: `docs/INTEGRATIONS.md` |
