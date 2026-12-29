# Auditoría de Ciberseguridad y Plan de Remediación — JC Autopartes

**Fecha:** 28 de diciembre de 2026 (`22:53` America/Mexico_City)  
**Rama auditada:** `feat/meli-sync-real` (commit base `f394bc7`)  
**Stack:** `PHP 8.5.14`, Laravel 13, Vue 3 + Inertia.js 2, Blade + Alpine.js, Nginx / Docker  
**Modalidad:** Auditoría de solo lectura (ningún archivo de código, `nginx.conf`, `Dockerfile` ni `.env` fue modificado).

---

## 1. Resumen Ejecutivo

Se revisaron rutas (`web.php`, `api.php`, `auth.php`), middlewares, controladores públicos/admin/webhooks, `FormRequest`, servicios de pago/envíos/ML/CRM, vistas Blade/Vue, configuración (`app.php`, `session.php`, `mercadopago.php`, `mercadolibre.php`, `.env.example`), `nginx.conf` y `Dockerfile`.

| Severidad | Cantidad | Alcance principal |
| :--- | :---: | :--- |
| **Crítico** | **2** | Sustitución de pago entre pedidos + IDOR de PII/datos fiscales en `/checkout/exito` (`SEG-01`, `SEG-02`) |
| **Alto** | **7** | `throttle` en checkout/cupón/cotizador, bypass OAuth `state`, webhooks *fail-open*/bypass, XSS en JSON-LD, RBAC *fail-open*, reembolsos/efectivo abiertos a roles no-admin y Path Traversal en fotos → ML (`SEG-03`–`SEG-09`) |
| **Medio** | **10** | Fuerza bruta `/rastreo`, URLs/`<iframe>` sin esquema, login de desactivados, auto-borrado `/profile`, `$categoryId` sin regex, CSV Formula Injection, IDOR/simulador CRM, `.svg` en mismo origen, hardening `nginx.conf` y checklist de `.env`/host de producción (`SEG-10`–`SEG-19`) |
| **Bajo** | **4** | Política de contraseñas, controladores huérfanos, cupón `%` sin `max:100` y saneamiento de `filename` PDF / headers en logs de webhook MP (`SEG-20`–`SEG-23`) |
| **Total** | **23** | *(Desglose individual de todos los sub-puntos para seguimiento exacto; en el resumen breve de chat algunos aparecían agrupados)* |

### Fortalezas verificadas
- **Dependencias y runtime al día:** `PHP 8.5.14`, **0 alertas** en `composer audit` y **0 alertas** en `npm audit --omit=dev`.
- **Sin inyección SQL ni RCE:** `0` usos de `eval`, `exec`, `shell_exec`, `system`, `passthru`, `proc_open`, `popen` o `unserialize`; todos los `whereRaw` / `selectRaw` / `orderByRaw` usan *bindings* parametrizados o literales fijos.
- **Secretos protegidos:** `MarketplaceToken` cifra `access_token` y `refresh_token` con cast `encrypted` en BD; ni `HandleInertiaRequests` ni `SettingController` filtran llaves privadas al frontend.
- **Precios y stock en servidor:** `OrderService` recalcula subtotales, cupones, IVA y envío exclusivamente en backend con `lockForUpdate()`.
- **Registro público cerrado y `/storage/` aislado:** `routes/auth.php` no expone `/register`, y `nginx.conf` bloquea ejecución `.php` dentro de `/storage/` mediante `location ^~ /storage/`.
- **YouTube embed y `/rastreo` con controles base:** `CompanySettingService::extractYoutubeVideoId()` valida contra lista blanca de hosts y `OrderTrackingController` valida `hasValidSignature()` y omite `CRT`/PII.
- **Protección de llaves de archivos en Ajustes:** `CompanySettingService::updateMany()` solo actualiza llaves existentes (`WHERE key = ? UPDATE`) y `SettingController::update()` descarta llaves de archivos (`company_logo_path`, `warranty_policy_pdf_path`, `privacy_policy_pdf_path`).

---

## 2. Hallazgos Detallados por Módulo

### Módulo 1 — Checkout Público, Carrito y Pagos

#### `SEG-01` — **[CRÍTICO]** Sustitución de pago entre pedidos y sobreescritura por GET
- **Ubicación:** `app/Http/Controllers/Public/CheckoutController.php` (método `success()`, líneas `305–355`).
- **Descripción:** `$mpOrderId` prioriza el query param `order_id` por encima de `$order->mercadopago_merchant_order_id`, sobrescribe columnas MP del pedido vía petición `GET` y consulta `getOrderDetails($mpOrderId)` **sin verificar** que `$mpOrder['external_reference'] === $order->order_number` ni que el monto acreditado cubra `$order->total`.
- **Impacto:** Un atacante que pague una pieza económica podría reutilizar ese `order_id` acreditado en `/checkout/exito` de un pedido más caro y marcarlo como **Pagado** (descontando inventario y pausando publicaciones reales en Mercado Libre).
- **Remediación:** Usar únicamente el `$order->mercadopago_merchant_order_id` persistido al crear la orden (nunca guardar ni confiar en IDs venidos por `GET`), y exigir `$mpOrder['external_reference'] === $order->order_number` más validación de monto acreditado (`>= $order->total`) y moneda antes de llamar `markOrderAsPaid()`.

#### `SEG-02` — **[CRÍTICO]** Exposición pública de PII y datos fiscales por IDOR
- **Ubicación:** `app/Http/Controllers/Public/CheckoutController.php` (`success()`, `failure()`, `pending()`, líneas `295–385`) y `resources/views/public/checkout/success.blade.php` (líneas `56–175`).
- **Descripción:** `/checkout/exito`, `/checkout/pendiente` y `/checkout/fallo` cargan cualquier pedido con `?external_reference=JC-2026-XXXXX` (folios secuenciales) sin comprobar propiedad de sesión ni firma criptográfica. `success.blade.php` muestra nombre completo, correo, teléfono, domicilio de entrega, notas, partidas y **datos fiscales completos (RFC, razón social, régimen fiscal, uso de CFDI y C.P. fiscal)**.
- **Impacto:** Cualquier tercero puede enumerar folios y descargar datos personales y fiscales de compradores.
- **Remediación:** Exigir coincidencia con sesión (`session('checkout.last_order_number') === $order->order_number`) **o** URL firmada temporal (`URL::temporarySignedRoute`) en las `back_urls` enviadas a Mercado Pago. Si no se cumple, mostrar solo una confirmación genérica sin PII o redirigir a `/rastreo`.

#### `SEG-03` — **[ALTO]** Sin `throttle` en checkout, cotizador y cupones
- **Ubicación:** `routes/web.php` (líneas `36–49`).
- **Descripción:** `POST /checkout`, `POST /checkout/cotizar-envio` y `POST /carrito/cupon` carecen de limitación de tasa.
- **Impacto:** Con `cash_on_pickup` sin límite, bots pueden apartar inventario y pausar publicaciones reales en Mercado Libre masivamente; `/checkout/cotizar-envio` permite agotar cuota/API real de Paquetexpress; `/carrito/cupon` facilita enumerar códigos privados.
- **Remediación:** Agregar `throttle` diferenciado (`checkout.store` `5,1`, `checkout.quote-shipping` `15,1`, `cart.coupon.apply` `10,1`), además de tope de pedidos `cash_on_pickup` pendientes por teléfono/IP o campo *honeypot* anti-bots.

---

### Módulo 2 — Webhooks y OAuth (Mercado Pago, Mercado Libre y WhatsApp)

#### `SEG-04` — **[ALTO]** Bypass de CSRF `state` en OAuth de Mercado Pago y Mercado Libre
- **Ubicación:** `app/Http/Controllers/Admin/MercadoPagoAuthController.php` (líneas `42–50`) y `app/Http/Controllers/Admin/MercadoLibreAuthController.php` (líneas `49–56`).
- **Descripción:** Ambos callbacks evalúan `if ($expectedState && $expectedState !== $receivedState)`. Si no existe `state` en la sesión (`null`), la validación se omite y el `code` se acepta.
- **Impacto:** Riesgo de *OAuth Login CSRF* (vincular una cuenta externa de Mercado Pago o Mercado Libre ajena al comercio).
- **Remediación:** Exigir de forma estricta `is_string($expectedState) && $expectedState !== '' && is_string($receivedState) && hash_equals($expectedState, $receivedState)` (rechazar siempre si falta cualquiera).

#### `SEG-05` — **[ALTO]** Validación de webhooks en modo *fail-open*/omisible y sin `throttle`
- **Ubicación:**
  - `routes/api.php` (líneas `17–27`).
  - `app/Http/Controllers/Webhooks/MercadoLibreWebhookController.php` (línea `23`) y `app/Jobs/ProcessMercadoLibreWebhookJob.php` (líneas `150–162`).
  - `app/Http/Controllers/Webhooks/WhatsAppWebhookController.php` (líneas `51–65`).
  - `app/Services/Payments/MercadoPagoPaymentGateway.php` (líneas `203–239`) y `app/Http/Controllers/Webhooks/MercadoPagoWebhookController.php` (línea `31`).
- **Descripción:**
  1. **Mercado Libre:** la condición `if ($configuredAppId !== '' && $payloadAppId !== '' && ! hash_equals(...))` se salta si el payload omite `application_id`, permitiendo encolar `ProcessMercadoLibreWebhookJob` arbitrarios.
  2. **WhatsApp:** si `WHATSAPP_APP_SECRET` está vacío, procesa el `POST` sin validar `X-Hub-Signature-256`, creando clientes/conversaciones y disparando auto-respuestas.
  3. **Mercado Pago:** si `MERCADOPAGO_WEBHOOK_SECRET` está vacío en producción, `verifyWebhookSignature()` devuelve `true` (*fail-open*); tampoco valida antigüedad máxima de `ts` (ej. 5 min) ni fallback a `data.id` en query string.
  4. **Rate limiting:** `/api/webhooks/*` no tiene `throttle`.
- **Remediación:**
  - **ML:** exigir `$payloadAppId !== '' && hash_equals($configuredAppId, $payloadAppId)` y validar formato de `$resourceId` (`/^ML[A-Z]\d+$/i` para `items`, `/^\d+$/` para `orders`).
  - **WhatsApp:** fallar cerrado (`401`/`503`) si `mode === meta_cloud` o `app()->isProduction()` y falta `app_secret`.
  - **MP:** fallar cerrado en producción si falta `webhook_secret`, validar ventana temporal de `ts` (ej. `±300 s`) y contemplar `data.id` de query string según especificación MP.
  - **Rutas:** aplicar `throttle:120,1` en `/api/webhooks/*`.

---

### Módulo 3 — Catálogo Público, Rastreo y Vistas Blade

#### `SEG-06` — **[ALTO]** XSS potencial en bloque JSON-LD de ficha de producto
- **Ubicación:** `resources/views/public/catalog/show.blade.php` (línea `19`).
- **Descripción:** `{!! json_encode($jsonLd, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) !!}` no incluye `JSON_HEX_TAG`. Si un título o descripción sincronizado desde ML contuviera `</script>`, rompería el bloque `<script type="application/ld+json">` e inyectaría HTML/JS.
- **Remediación:** Añadir `JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT` (o usar la directiva `@json($jsonLd, ...)`).

#### `SEG-10` — **[MEDIO]** Fuerza bruta sobre verificación de 4 dígitos en `/rastreo`
- **Ubicación:** `app/Http/Controllers/Public/OrderTrackingController.php` (líneas `44–89`) y `routes/web.php` (líneas `52–53`).
- **Descripción:** `throttle:20,1` limita por IP pero no por `order_number`. Con folios secuenciales y 4 dígitos telefónicos (10,000 combinaciones), múltiples IPs pueden adivinar el acceso al estado/guía de un pedido.
- **Remediación:** Añadir `RateLimiter` por folio (`tracking-order:{$orderNumber}`, máx. 5 fallos cada 15 min) adicional al `throttle` por IP.

#### `SEG-11` — **[MEDIO]** Enlaces e `<iframe>` sin validación de esquema
- **Ubicación:** `resources/views/public/home.blade.php` (líneas `95`, `164`), `resources/views/public/catalog/show.blade.php` (línea `368`), `resources/views/layouts/public.blade.php` (líneas `299`, `338`), `BannerController.php`, `SaveProductRequest.php` y `SettingController.php`.
- **Descripción:** `button_url`, `mercadolibre_permalink`, `contact_maps_url` y `contact_maps_embed` aceptan texto libre sin restringir esquema `https://` o ruta relativa `/`.
- **Remediación:** Validar prefijo `https://` o `/` en URLs de banners, permalinks y mapas, y restringir `contact_maps_embed` a hosts oficiales de Google Maps (`maps.google.com`, `www.google.com/maps/embed`), igual que `extractYoutubeVideoId()`.

---

### Módulo 4 — Autenticación, Roles (RBAC), Equipo y `/profile`

#### `SEG-07` — **[ALTO]** RBAC *fail-open* hacia `ROLE_ADMIN`
- **Ubicación:** `app/Models/User.php` (líneas `116–133`) y `app/Http/Middleware/HandleInertiaRequests.php` (líneas `40–44`).
- **Descripción:** `isAdmin()` evalúa `($this->role ?: self::ROLE_ADMIN) === self::ROLE_ADMIN` y `allowedModules()` cae a `ROLE_MODULES[ROLE_ADMIN]` si `role` es `null`, vacío o desconocido.
- **Impacto:** Cualquier registro de usuario sin rol o con valor inválido obtendría privilegios totales de Administrador.
- **Remediación:** Cambiar a *fail-closed*: `isAdmin()` debe exigir `$this->role === self::ROLE_ADMIN`, y un rol nulo/desconocido debe retornar `[]` en `allowedModules()` (y ajustar `HandleInertiaRequests` para no asumir `ROLE_ADMIN` por defecto).

#### `SEG-12` — **[MEDIO]** Usuarios desactivados pueden iniciar sesión y operar `/profile`
- **Ubicación:** `app/Http/Requests/Auth/LoginRequest.php` (líneas `41–55`) y `routes/web.php` (líneas `67–69`, `207–211`).
- **Descripción:** `LoginRequest::authenticate()` no valida `is_active === true`. Aunque `EnsureModuleAccess` bloquea `/admin/*`, un ex-empleado desactivado aún puede iniciar sesión y acceder a `/profile` para cambiar su correo/contraseña o eliminar su usuario.
- **Remediación:** Verificar `is_active` dentro de `LoginRequest::authenticate()` (cerrando sesión y lanzando `ValidationException`) y exigir usuario activo en `/profile` y `/dashboard`.

#### `SEG-13` — **[MEDIO]** Auto-eliminación de cuentas en `DELETE /profile`
- **Ubicación:** `app/Http/Controllers/ProfileController.php` (líneas `46–62`) y `routes/web.php` (línea `210`).
- **Descripción:** Cualquier usuario (incluido el único Administrador o un asesor con historial CRM) puede borrar su propia cuenta vía `DELETE /profile`.
- **Remediación:** Deshabilitar `profile.destroy` (las bajas se gestionan desactivando en `/admin/equipo` por Admin) o impedir borrar cuentas de asesores y del último Admin activo.

#### `SEG-20` — **[BAJO]** Política de contraseñas básica
- **Ubicación:** `app/Http/Requests/Admin/SaveTeamMemberRequest.php` (línea `39`).
- **Descripción:** Solo exige `min:8` sin complejidad mínima.
- **Remediación:** Aplicar `Password::min(10)->letters()->mixedCase()->numbers()` en creación y cambio de contraseñas.

#### `SEG-21` — **[BAJO]** Controladores huérfanos sin ruta
- **Ubicación:** `app/Http/Controllers/Auth/RegisteredUserController.php` y `app/Http/Controllers/Admin/PlaceholderModuleController.php`.
- **Descripción:** Permanecen en el repositorio aunque no están registrados en `routes/`.
- **Remediación:** Eliminarlos para reducir superficie muerta y confusión en auditorías futuras.

---

### Módulo 5 — Administración de Pedidos y Paquetexpress (`/admin/pedidos`)

#### `SEG-08` — **[ALTO]** Escalación de acciones financieras (reembolsos MP y efectivo) a todos los roles con `module:orders`
- **Ubicación:** `routes/web.php` (líneas `145–157`) y `app/Http/Controllers/Admin/OrderController.php` (líneas `90–127`).
- **Descripción:** `ROLE_SALES`, `ROLE_WAREHOUSE` y `ROLE_SUPPORT` tienen acceso a `module:orders`, por lo que cualquiera puede invocar `POST /admin/pedidos/{order}/reembolsar` (emite reembolsos reales de dinero en Mercado Pago) y `POST /admin/pedidos/{order}/confirmar-efectivo`.
- **Remediación:** Restringir `orders.refund` estrictamente a `isAdmin()`, y aplicar matriz de permisos acordada para `orders.confirm-cash-payment` y emisión/cancelación de guías Paquetexpress. *(Ver Sección 4: Decisiones Pendientes #1).*

---

### Módulo 6 — Productos, Auditoría de Medidas y Push a Mercado Libre (`/admin/articulos`)

#### `SEG-09` — **[ALTO]** Path Traversal / lectura local arbitraria en subida de fotos a Mercado Libre
- **Ubicación:** `app/Services/MercadoLibre/MercadoLibreProductPushService.php` (`resolveLocalPhotoPath()`, líneas `875–895`), `app/Http/Requests/Admin/SaveProductRequest.php` (línea `73`), `app/Services/AdminProductService.php` (líneas `435–445`) y `app/Services/MercadoLibre/MercadoLibreClient.php` (línea `318`).
- **Descripción:** `photo_urls.*` acepta cualquier `string` (accesible a roles Ventas y Almacén), y `resolveLocalPhotoPath()` concatena ese valor sobre `Storage::disk('public')->path()` y `public_path()` sin validar que el `realpath()` permanezca dentro de `storage/app/public/products` o `public/imagenes`, enviando el archivo leído con `file_get_contents()` hacia ML.
- **Remediación:** En `SaveProductRequest`, aceptar solo URLs `https://` o rutas relativas seguras sin `..` (`^(storage/products/|imagenes/)`); en `resolveLocalPhotoPath()`, validar `realpath()` con `str_starts_with($real, $baseDir . DIRECTORY_SEPARATOR)` y confirmar MIME real de imagen.

#### `SEG-14` — **[MEDIO]** Parámetro `$categoryId` sin validación de formato hacia API ML
- **Ubicación:** `app/Http/Controllers/Admin/ProductController.php` (líneas `129–146`) y `routes/web.php` (línea `84`).
- **Descripción:** `mercadoLibreCategoryAttributes()` envía `$categoryId` al servicio sin validar formato `/^ML[A-Z]\d+$/i` (a diferencia de `SaveProductRequest`).
- **Remediación:** Añadir restricción de ruta `->where('categoryId', 'ML[A-Za-z][0-9]+')` y validación en el controlador.

#### `SEG-15` — **[MEDIO]** CSV Formula Injection en exportación de auditoría de medidas
- **Ubicación:** `app/Services/ProductDimensionsAuditService.php` (líneas `158–174`).
- **Descripción:** `fputcsv()` exporta `sku`, `title` y demás campos sin neutralizar prefijos de fórmula (`=`, `+`, `-`, `@`, `\t`, `\r`).
- **Remediación:** Crear un helper `escapeCsvCell()` que anteponga `'` a cualquier valor string que inicie con esos caracteres.

---

### Módulo 7 — CRM WhatsApp y Clientes (`/admin/crm`, `/admin/clientes`)

#### `SEG-16` — **[MEDIO]** IDOR horizontal en conversaciones CRM y simulador accesible en producción
- **Ubicación:** `app/Http/Controllers/Admin/WhatsAppCrmController.php` (líneas `23–163`) y `app/Services/WhatsApp/WhatsAppCrmService.php` (líneas `497–563`).
- **Descripción:**
  1. Cualquier integrante con `module:crm` puede pasar `?conversation={id}`, marcar como leída, responder (incluso en modo real Meta Cloud API) o reasignar conversaciones asignadas a otros asesores.
  2. `POST /admin/crm/simular-entrante` no comprueba que el modo sea `simulated` ni que el usuario sea Admin.
- **Remediación:** Restringir `simulateInbound` a `isAdmin() && $waConfig['is_simulated']` (y ocultarlo en producción durante la limpieza UX) y aplicar la política de visibilidad/reasignación acordada. *(Ver Sección 4: Decisiones Pendientes #2).*

---

### Módulo 8 — Ajustes, Banners, Marcas y Promociones

#### `SEG-17` — **[MEDIO]** Subida de archivos `.svg` servidos desde el mismo origen
- **Ubicación:** `app/Http/Controllers/Admin/SettingController.php` (línea `532`) y `app/Http/Controllers/Admin/BrandLogoController.php` (línea `50`).
- **Descripción:** Ambos aceptan `mimes:jpg,jpeg,png,webp,svg` y sirven desde `/storage/brand/` y `/storage/brand-logos/`. Un SVG manipulado puede contener `<script>` ejecutable en el dominio si se abre directamente.
- **Remediación:** Restringir a `jpg,jpeg,png,webp` *(recomendado)*, o sanitizar SVG en servidor y añadir `Content-Security-Policy: default-src 'none'; sandbox` en Nginx para `/storage/*.svg`. *(Ver Sección 4: Decisiones Pendientes #3).*

#### `SEG-22` — **[BAJO]** Cupón porcentual sin límite superior `max:100`
- **Ubicación:** `app/Http/Controllers/Admin/PromotionController.php` (línea `129`).
- **Descripción:** `storeCoupon()` no impide registrar un cupón `type = 'percentage'` con `value > 100`.
- **Remediación:** Validar `max:100` cuando `type === 'percentage'`.

---

### Módulo 9 — Infraestructura (Nginx, Docker, Sesiones y Producción)

#### `SEG-18` — **[MEDIO]** Headers HTTP de seguridad incompletos y exposición de versión en `nginx.conf`
- **Ubicación:** `/home/fredy/homelab/apps/jc-autopartes/nginx.conf` (líneas `1–42`, **fuera de `src/.git`**).
- **Descripción:** Falta `server_tokens off;`, `Referrer-Policy`, `Permissions-Policy`, directiva `always` en `X-Frame-Options` / `X-Content-Type-Options` (sin `always` no se emiten en respuestas `4xx`/`5xx`; además recordar que un `add_header` dentro de un `location` sobrescribe los heredados del bloque `server`) y `Content-Security-Policy` base compatible con Vite, Google Maps, YouTube y Mercado Pago.
- **Nota sobre `Dockerfile`:** **`Dockerfile` NO requiere modificarse**, porque la línea `34` ya contiene `COPY nginx.conf /etc/nginx/sites-available/default`. Al actualizar `nginx.conf`, basta ejecutar `docker compose up -d --build` (reutiliza las capas en caché de PHP 8.5 y Node 24; tarda segundos). Importante recordar que `nginx.conf`, `Dockerfile` y `docker-compose.yml` viven fuera de `src/.git` y deben copiarse al servidor Docker de producción.

#### `SEG-19` — **[MEDIO]** Configuración crítica de entorno y backups en el Docker de producción
- **Ubicación:** `src/config/session.php` (líneas `50`, `172`, `185`, `202`), `src/config/app.php` (líneas `29`, `42`, `55`, `67`), `src/.env.example` (líneas `4`, `6`).
- **Descripción:** `.env.example` trae `APP_DEBUG=true`; `session.php` tiene `secure = null` y `encrypt = false` por defecto; `TRUST_PROXIES` no debe quedar en `*` en producción.
- **Remediación (en `.env.example` + checklist de despliegue en servidor dedicado):**
  - `APP_ENV=production` y `APP_DEBUG=false`.
  - `SESSION_SECURE_COOKIE=true`, `SESSION_ENCRYPT=true` y `SESSION_SAME_SITE=lax`.
  - `TRUST_PROXIES=<IP/subred exacta del reverse proxy>` (sin `*`, evitando spoofing de `X-Forwarded-For` sobre `throttle`).
  - Secretos obligatorios cargados: `MERCADOPAGO_WEBHOOK_SECRET`, `WHATSAPP_APP_SECRET`, `MELI_APP_ID`.
  - En reverse proxy TLS de producción: cabecera `Strict-Transport-Security` (HSTS).
  - En host Docker de producción: permisos `640` en `.env`, sin exponer `.git`, y **respaldos diarios (BD + `storage/app/public` + `storage/logs`) cifrados o con acceso restringido** (los logs pueden contener teléfonos/correos de clientes).

#### `SEG-23` — **[BAJO]** Saneamiento adicional en respuesta/logs de webhooks MP y descarga de PDF Paquetexpress
- **Ubicación:** `app/Http/Controllers/Webhooks/MercadoPagoWebhookController.php` (líneas `31–35`, `115`) y `app/Services/Shipping/PaquetexpressShipmentService.php` (línea `413`).
- **Descripción:**
  1. `MercadoPagoWebhookController` registra todos los headers HTTP cuando falla la firma (`L31`) y devuelve `'message' => $e->getMessage()` en excepciones (`L115`), exponiendo detalles internos.
  2. `PaquetexpressShipmentService::downloadLabelPdf()` arma `CartaPorte-{$cleanTracking}.pdf` para `Content-Disposition` sin saneamiento de caracteres no alfanuméricos.
- **Remediación:** Loguear solo `x-signature`/`x-request-id` (sin dump completo de headers), devolver mensaje genérico en errores de webhook y sanear `$cleanTracking` con `preg_replace('/[^A-Za-z0-9._-]/', '', $cleanTracking)`.

---

## 3. Plan de Remediación en 2 Bloques (Con Pruebas PHPUnit)

> **Alcance:** `Bloque Seguridad 1` + `Bloque Seguridad 2` cubren **22 de los 23 hallazgos directamente en código y `nginx.conf`**. El único punto que además requiere acción al desplegar en el servidor Docker de producción es `SEG-19` (variables `.env` reales, HSTS en proxy TLS, permisos `640` y cifrado/resguardo de backups).

### Bloque Seguridad 1 — Crítico + Alto (Bloqueantes de Producción)
| ID | Tarea | Pruebas PHPUnit a agregar/ajustar | Estado |
| :--- | :--- | :--- | :---: |
| `SEG-01` | No sobrescribir columnas MP por `GET`; validar `external_reference` y monto en `CheckoutController::success()` | Test de intento de reutilizar `order_id` ajeno o con monto menor | Completado (QA Aprobado) |
| `SEG-02` | Exigir sesión coincidente o `temporarySignedRoute` en `/checkout/exito`, `/pendiente`, `/fallo` | Test de acceso sin firma/sesión no expone PII ni RFC | Completado (QA Aprobado) |
| `SEG-03` | Agregar `throttle` en `checkout.store` (`5,1`), `quote-shipping` (`15,1`), `cart.coupon.apply` (`10,1`) + límite `cash_on_pickup` | Test de respuestas `429` al exceder límites | Completado (QA Aprobado) |
| `SEG-04` | Validación estricta `hash_equals` de `state` en OAuth MP y ML | Test de callback sin `state` en sesión es rechazado | Completado (QA Aprobado) |
| `SEG-05` | Endurecer webhooks ML (`application_id` obligatorio + regex recurso), WhatsApp y MP (*fail-closed* en prod + ventana `ts`) + `throttle:120,1` en `/api/webhooks/*` | Tests de rechazo sin secreto/firma/app_id y `ts` expirado | Completado (QA Aprobado) |
| `SEG-06` | `JSON_HEX_TAG \| JSON_HEX_AMP \| JSON_HEX_APOS \| JSON_HEX_QUOT` en JSON-LD de `show.blade.php` | Test que verifica escape de `</script>` en título/JSON-LD | Completado (QA Aprobado) |
| `SEG-07` | RBAC *fail-closed* en `User::isAdmin()`, `User::allowedModules()` y `HandleInertiaRequests` | Test de usuario con `role = null` o desconocido recibe `403` | Completado (QA Aprobado) |
| `SEG-08` | Restringir `orders.refund` a Admin (y permisos de efectivo/guías según decisión #1) | Test de rol no-admin bloqueado en `/reembolsar` | Completado (QA Aprobado) |
| `SEG-09` | Restringir `photo_urls.*` + `realpath()` dentro de `storage/app/public/products` o `public/imagenes` + MIME real | Test de rechazo de `../../.env` en `SaveProductRequest` y `resolveLocalPhotoPath` | Completado (QA Aprobado) |

### Bloque Seguridad 2 — Medio + Bajo + Hardening Nginx
| ID | Tarea | Pruebas PHPUnit / Verificación | Estado |
| :--- | :--- | :--- | :---: |
| `SEG-10` | `RateLimiter` por `order_number` en `OrderTrackingController::lookup()` | Test de bloqueo tras 5 intentos fallidos por folio | Completado (QA Aprobado) |
| `SEG-11` | Validar esquemas `https://` o `/` en banners/permalinks/mapas + allowlist de hosts en `contact_maps_embed` | Tests de rechazo de `javascript:` y hosts externos en `iframe` | Completado (QA Aprobado) |
| `SEG-12` | Bloquear login de `is_active = false` + exigir activo en `/profile`, `/dashboard` y `/admin` | Test de login fallido y sesión bloqueada para usuario desactivado | Completado (QA Aprobado) |
| `SEG-13` | Deshabilitar `DELETE /profile` (ruta eliminada, `destroy()` aborta `403`, sin `DeleteUserForm`) | Test de `DELETE /profile` (`405`) y controlador (`403`) | Completado (QA Aprobado) |
| `SEG-14` | Regex `ML[A-Za-z][0-9]+` en `$categoryId` (`web.php` y `ProductController`) | Test de `404`/`422` ante `categoryId` inválido | Completado (QA Aprobado) |
| `SEG-15` | `escapeCsvCell()` en exportación CSV de `ProductDimensionsAuditService` | Test de celda `=CMD`/`=HYPERLINK` prefijada con `'` | Completado (QA Aprobado) |
| `SEG-16` | Restringir `simulateInbound` a `isAdmin() && is_simulated` + alcance CRM según decisión #2 | Tests de bloqueo de simulador y acceso cruzado | Completado (QA Aprobado) |
| `SEG-17` | Restringir logotipos a `JPG/PNG/WEBP` sin `.svg` (`SettingController`, `BrandLogoController`, vistas Vue) | Test de rechazo de `.svg` y aceptación de `.png`/`.webp` | Completado (QA Aprobado) |
| `SEG-18` | Hardening de `nginx.conf` (`server_tokens off`, `Referrer-Policy`, `Permissions-Policy`, `always`, CSP base y `sandbox` en `/storage/`) + `docker compose up -d --build` (sin tocar `Dockerfile`) | `curl -I` verificado en `200`, `404` y `/storage/banners/demo-hero.jpg` | Completado (QA Aprobado) |
| `SEG-19` | Actualizar `.env.example` con defaults seguros (`APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true`, `SESSION_ENCRYPT=true`, `SESSION_SAME_SITE=lax`, `TRUST_PROXIES`, claves WhatsApp) | **Checklist de despliegue en producción Docker:** configurar `.env` real, `TRUST_PROXIES` exacto, HSTS en proxy TLS, permisos `640` y backups cifrados (BD + `storage/app/public` + `storage/logs`) | Completado en `.env.example` (despliegue prod pendiente) |
| `SEG-20` | `Password::min(10)->letters()->mixedCase()->numbers()` vía `Password::defaults()` en `AppServiceProvider` y `SaveTeamMemberRequest` | Test de rechazo de contraseña débil | Completado (QA Aprobado) |
| `SEG-21` | Eliminar `RegisteredUserController.php` y `PlaceholderModuleController.php` | Verificación `php artisan route:list` + PHPUnit | Completado (QA Aprobado) |
| `SEG-22` | Validar `max:100` en cupones `percentage` (`PromotionController::storeCoupon`) | Test de rechazo de cupón `150%` | Completado (QA Aprobado) |
| `SEG-23` | Reducir headers logueados y ocultar `$e->getMessage()` en `MercadoPagoWebhookController` + sanear `filename` PDF Paquetexpress | Tests de respuesta genérica y header `Content-Disposition` limpio | Completado (QA Aprobado) |

---

## 4. Decisiones de Negocio Acordadas (Cerradas el `2026-12-28 23:26`)

1. **Permisos en `/admin/pedidos` (`SEG-08` — Aplicado en Bloque Seguridad 1):**
   - **Reembolsos MP / efectivo:** solo `Administrador`.
   - **Confirmar cobro en efectivo:** `Administrador` + `Ventas / Mostrador`.
   - **Emitir / PDF / cancelar / programar guías Paquetexpress:** `Administrador` + `Almacén / Envíos`.
   - **Rastreo en vivo (solo lectura):** permanece accesible para los roles con `module:orders`.
2. **Visibilidad en CRM WhatsApp (`SEG-16` — Programado para Bloque Seguridad 2):**
   - Asesores no-admin solo ven/responden **sus chats asignados + sin asignar**, y solo `Administrador` ve todos y reasigna.
3. **Subida de `.svg` en logotipos (`SEG-17` — Programado para Bloque Seguridad 2):**
   - Restringir a **`JPG / PNG / WEBP`** (sin `.svg`).
