# Registro Histórico de Decisiones y Acuerdos — JC Autopartes

Bitácora cronológica de preguntas resueltas, decisiones de arquitectura, reglas de negocio y acuerdos operativos del proyecto.

> **Regla:** Toda nueva decisión o aclaración de negocio tomada en conversación debe agregarse aquí con fecha/hora, contexto y motivo técnico u operativo.

---

### `2026-12-31 19:33` — Cierre QA Aprobado de Bloque F: Pre-vuelo Slice 3 (Meta Cloud API) y Slice 4 (Push Web VAPID/PWA, Contador, Sonido y Sync en Vivo)
- **Decisiones de negocio y UX acordadas:**
  - Ejecutar primero **Entrega A (Pre-vuelo Slice 3)** y **Entrega B (Slice 4 Push Web)** para probar alertas en vivo antes de generar credenciales de Meta Cloud API.
  - **Sonido CRM activado por defecto** (`jc_crm_sound_enabled` en `localStorage`, con botón **Sonido ON / Silencio** para que cada asesor lo desactive si lo desea durante su operación).
  - Enviar Push también al **reasignar** una conversación (sin auto-notificar si el propio actor se la asigna a sí mismo).
  - **`VAPID_SUBJECT` editable** al correo real del negocio (sin enviar correos ni romper suscripciones existentes al cambiarlo; solo mantener fijas `VAPID_PUBLIC_KEY` / `VAPID_PRIVATE_KEY`).
  - **Errores Push controlados en español:** ocultar jerga técnica del navegador/FCM y mostrar mensajes amigables (*«El navegador está actualizando el servicio de notificaciones. Por favor intenta nuevamente en 1 minuto.»*, conservando el detalle solo en `console.error`).
- **Alcance implementado:**
  - **Entrega A (Pre-vuelo Meta Cloud API):** `WhatsAppCrmService::openOrCreateConversationForCustomer()` respeta el modo activo (`simulated` vs. `meta_cloud`), `getAvailableTemplates()` incluye `language` (`en_US` para `hello_world` y `es_MX` para el resto), `WhatsAppCrmController::sendMessage()` diferencia flashes (nota, simulado, Meta real y error Graph API), `MetaWhatsAppCloudChannel::testConnection()` + `POST /admin/ajustes/whatsapp/probar-conexion` (`SettingController`) y etiqueta `App Secret HMAC (.env): Pendiente (requerido — SEG-05)` en `Settings/Index.vue`.
  - **Entrega B (Slice 4 Push Web VAPID/PWA):** `minishlink/web-push v11.0.1` en PHP 8.5 (0 alertas), `config/services.php` (`webpush`), `.env.example`, comando `push:generate-vapid-keys`, migración `2026_12_29_000001_create_push_subscriptions_table`, modelo `PushSubscription` + relación en `User`, contrato `WebPushChannel` + `VapidWebPushChannel` (`AppServiceProvider`), `WebPushNotificationService` (anti-SSRF, visibilidad `SEG-16`, limpieza automática `404`/`410`), `SendCrmPushNotificationJob`, `PushSubscriptionController`, rutas `/admin/crm/estado-notificaciones` y `/admin/crm/push/*`, `HandleInertiaRequests` (`crmNotifications` solo con `vapid_public_key`), PWA mínima (`manifest.webmanifest`, `sw.js` sin `fetch`, `pwa-icon-192.png`, `pwa-icon-512.png`, meta tags en `app.blade.php`), composable singleton `useCrmNotifications.js`, badge + controles en `AdminLayout.vue` y barra Push en `Admin/WhatsApp/Index.vue`.
- **Hallazgos resueltos durante QA manual:**
  - **Chrome Android (`enablePush`):** esperar `navigator.serviceWorker.ready`, recuperación de `InvalidStateError` y respaldo con `getKey()` desbloqueó la suscripción en el móvil (`Chrome en Android` + `Firefox en Windows`).
  - **Wrap móvil en `WhatsApp/Index.vue`:** reemplazado `flex-shrink-0` por `min-w-0 max-w-full` en la barra de botones Push.
  - **Sincronización en vivo entre dispositivos (incluso con `unread_count = 0`):** `getUnreadNotificationState()` devuelve ahora `latest_message_id`, `latest_activity_at` y `latest_inbound_at` sobre todas las conversaciones visibles (`SEG-16`), con polling cada **`5 s`** dentro de `/admin/crm` (`15 s` en el resto de `/admin`), auto-scroll al último mensaje y preservación del borrador en curso.
  - **Zona horaria México:** formateo de fechas en `WhatsAppCrmService` convertido a `America/Mexico_City` (corrige desfase UTC `+6 h`).
- **Verificación:** `npm run build` OK (`8.33s`), migración aplicada en MariaDB (`58.23ms`), entregas Push en vivo confirmadas en `Firefox en Windows` y `Chrome en Android` (incluida prueba real de simulación `11:57:21` MX y aislamiento con `Operador1`), PHPUnit completo **`355 passed (2584 assertions)`** en `20.71s`, `php artisan optimize` y `queue:restart`.
- **Estado:** QA Aprobado (`2026-12-31`); commit y push en `feat/meli-sync-real`.

---

### `2026-12-29 17:05` — Auditoría de Rendimiento (Solo Lectura) y Plan de Adopción de Redis desde Pruebas
- **Alcance:** perfilado en vivo de solo lectura sobre la BD real (`10,202` productos, `34,656` fotos, `10,203` `marketplace_raw_items` = `90.64 MB`, `206` órdenes ML, `202` clientes, `18` órdenes web, `2` conversaciones CRM), inspección de índices, drivers (`cache`/`session`/`queue` = `database`), `Dockerfile` (`pm.max_children = 5`, sin `phpredis`), `composer.json` (sin `predis/predis`) y `nginx.conf` (`gzip_types` comentado).
- **Documentación generada:** [auditoria_rendimiento.md](auditoria_rendimiento.md) con hallazgos **`REND-01`–`REND-08`** y plan en 3 bloques (sin cambios de código aún).
- **Principales hallazgos medidos:**
  - `REND-01`: `PriceService` y `CompanySettingService` lanzan `SELECT * FROM cache` repetidos por tarjeta (**24 de 27 queries** en `/refacciones`, **10 de 14** en ficha).
  - `REND-02`: `LIKE '%...%'` ignora `products_search_fulltext` (`55.7 ms` vs `26.5 ms` en `FULLTEXT` para `"faro nissan"` / `85` resultados).
  - `REND-03`: `ChannelAnalyticsService` ejecuta `SELECT *` cargando `raw_payload` JSON completo de `mercadolibre_orders`.
  - `REND-04`/`REND-05`: doble *full scan* en auditoría de medidas (`110.2 ms`), 5 queries stats + `items.product` innecesario en `/admin/pedidos`, 7 queries stats + recarga duplicada en `/admin/crm`, índices compuestos faltantes en `orders`, `mercadolibre_orders` y `product_photos`.
- **Decisión/recomendación sobre Redis (`REND-07`):** **implementar y probar Redis desde el entorno de pruebas (staging)** antes de producción (`phpredis` en `Dockerfile`, `redis:7-alpine` con `appendonly yes` y `--maxmemory-policy noeviction`, DB `0` colas/sesiones separada de DB `1` caché/`throttle`, y `phpunit.xml` en `array`/`sync`). Redis **complementa** a `REND-01`, no lo sustituye.
- **Estado:** Solo documentación (pendiente aprobación de ejecución por bloques y `git commit`).

---

### `2026-12-29 10:54` — Implementación y Aprobación QA de Bloque Seguridad 2 (`SEG-10`–`SEG-23` + Hardening `nginx.conf`)
- **Alcance implementado:**
  - `SEG-10`: `RateLimiter` por folio (`tracking-order:{order_number}`, máx. `5` fallos / `15 min`, se limpia al acertar) en `OrderTrackingController::lookup()`.
  - `SEG-11`: helpers `isSafePublicUrl()`, `isSafeGoogleMapsEmbedUrl()`, `sanitizePublicUrl()` y `sanitizeGoogleMapsEmbedUrl()` en `CompanySettingService`; validación en `BannerController`, `SaveProductRequest` y `SettingController` (`contact_maps_url`, `contact_maps_embed`, `contact_whatsapp_1/2_url`, `social_*`); sanitización de defensa en profundidad en `home.blade.php`, `catalog/show.blade.php` y `layouts/public.blade.php`.
  - `SEG-12`: bloqueo de login para `is_active === false` en `LoginRequest::authenticate()`; nuevo middleware `EnsureActiveUser` (alias `active` en `bootstrap/app.php`) aplicado en `/dashboard`, `/admin` y `/profile` (cierra sesión, invalida y responde `403`).
  - `SEG-13`: eliminada ruta `DELETE /profile` (`routes/web.php`), `ProfileController::destroy()` aborta `403`, retirado `DeleteUserForm.vue` y rediseñado `/profile` en español con `AdminLayout` (Opción A acordada en QA manual: enlace **«Mi Perfil y Contraseña»** en el pie del menú lateral para todos los roles, rol/área en solo lectura, mensajes de validación/flash en español y middleware `active` también en `confirm-password` y `PUT /password`).
  - `SEG-14`: restricción `->where('categoryId', 'ML[A-Za-z][0-9]+')` en `routes/web.php` y validación regex (`422` sin invocar servicio remoto) en `ProductController::mercadoLibreCategoryAttributes()`.
  - `SEG-15`: `ProductDimensionsAuditService::escapeCsvCell()` antepone `'` a celdas no numéricas que inician con `=`, `+`, `-`, `@`, `\t` o `\r` en `streamCsvExport()`.
  - `SEG-16` *(Decisión #2)*: `WhatsAppCrmService` y `WhatsAppCrmController` limitan asesores no-admin a sus chats asignados + sin asignar (listado, stats, detalle, `openForCustomer`, `sendMessage`, `markRead`), asignan chats nuevos al asesor creador, ocultan `agents` a no-admin y exponen `crmPermissions` en `Admin/WhatsApp/Index.vue`. Rutas `admin.crm.simulate-inbound` y `admin.crm.update-assignment` restringidas a `role:admin` (además `simulateInbound` exige `is_simulated === true`).
  - `SEG-17` *(Decisión #3)*: logotipos restringidos a `JPG/PNG/WEBP` sin `.svg` en `SettingController::uploadLogo()`, `BrandLogoController::store()`/`update()`, `Admin/Settings/Index.vue` y `Admin/BrandLogos/Index.vue`.
  - `SEG-18`: endurecido `/home/fredy/homelab/apps/jc-autopartes/nginx.conf` (**fuera de `src/.git`**, **`Dockerfile` sin cambios**): `server_tokens off;`, `X-Frame-Options`, `X-Content-Type-Options`, `Referrer-Policy`, `Permissions-Policy`, `Content-Security-Policy` base (compatible con Vite, Alpine, Ziggy, Cloudflare Insights, Google Fonts/Maps, YouTube, `pdf.worker` y Mercado Pago) con `always`, y cabeceras repetidas en `location ^~ /storage/` con `Content-Security-Policy "default-src 'none'; sandbox" always;`. **Recordatorio de despliegue:** copiar `nginx.conf` al servidor Docker de producción.
  - `SEG-19`: actualizado `src/.env.example` (`APP_DEBUG=false`, `SESSION_ENCRYPT=true`, `SESSION_SECURE_COOKIE=true`, `SESSION_SAME_SITE=lax`, `# TRUST_PROXIES=127.0.0.1`, `WHATSAPP_APP_SECRET=`, `WHATSAPP_VERIFY_TOKEN=`) sin tocar `.env` real; checklist operativo de despliegue queda en `auditoria_ciberseguridad.md`.
  - `SEG-20`: `Password::defaults()` en `AppServiceProvider` (`min(10)->letters()->mixedCase()->numbers()`) aplicado también en `SaveTeamMemberRequest`.
  - `SEG-21`: eliminados controladores huérfanos `RegisteredUserController.php` y `PlaceholderModuleController.php`.
  - `SEG-22`: validación `max:100` cuando `type === 'percentage'` en `PromotionController::storeCoupon()`.
  - `SEG-23`: `MercadoPagoWebhookController` loguea solo `x_signature_present`, `x_request_id` e `ip` (sin dump de headers) y devuelve mensaje genérico ante excepciones; `PaquetexpressShipmentService::downloadLabelPdf()` y `OrderController::downloadPaquetexpressPdf()` sanean el nombre de archivo PDF (`[^A-Za-z0-9._-]`).
  - **Fix de sesión expirada en Inertia (hallazgo de QA manual `2026-12-29 15:24`):** al expirar la sesión mientras se guardaba con `PUT`, Laravel devolvía `302` hacia `/login` y el navegador reenviaba `PUT /login` (`405`). Se añadió `$exceptions->respond(...)` en `bootstrap/app.php` para que, en peticiones `X-Inertia`, `AuthenticationException` (o `419` sin usuario) responda `Inertia::location(route('login'))` (`409` → `GET /login`), `419` autenticado vuelva atrás con `303` y mensaje flash, y cualquier `302` sobre `PUT`/`PATCH`/`DELETE` se convierta a `303`.
- **Pruebas y verificaciones:**
  - Actualizadas `ProfileTest.php`, `PasswordUpdateTest.php`, `PasswordResetTest.php` y `WhatsAppCrmAndRolesTest.php`; creada `SecurityBlockTwoTest.php` (18 tests incluyendo `PUT` expirado en Inertia y estándar).
  - `npm run build` OK (`vite v7.3.8`, `8.03s`, sin chunk `DeleteUserForm`).
  - `docker compose up -d --build` OK (con caché).
  - `curl -sI` verificado en `http://127.0.0.1/` y `https://jc-autopartes.frexal.net/` (`200`, `404` y `/storage/banners/demo-hero.jpg` con `default-src 'none'; sandbox`), todos sin versión de Nginx y con cabeceras de seguridad completas.
  - PHPUnit completo: **`345 passed (2497 assertions)`** en `19.38s` (`0` fallos, `0` errores, `0` omitidas) + `php artisan optimize` y `queue:restart`.
- **Estado:** QA técnico y en vivo aprobado (`2026-12-29`); commit y push publicados en `feat/meli-sync-real`.

---

### `2026-12-28 23:26` — Cierre de 3 Decisiones de Seguridad e Implementación de Bloque Seguridad 1 (`SEG-01`–`SEG-09`)
- **Decisiones cerradas de la Sección 4 (`auditoria_ciberseguridad.md`):**
  1. **Permisos en `/admin/pedidos` (`SEG-08`, aplicado ahora):** reembolsos MP/efectivo solo `Administrador`; confirmar cobro en efectivo `Administrador` + `Ventas / Mostrador`; emisión/PDF/cancelación/recolección de guías Paquetexpress `Administrador` + `Almacén / Envíos`; rastreo en vivo (`orders.paquetexpress.tracking`) permanece de solo lectura para todos los roles con `module:orders`.
  2. **Visibilidad en CRM WhatsApp (`SEG-16`, registrado para Bloque Seguridad 2):** asesores no-admin solo ven/responden sus chats asignados + sin asignar, y únicamente `Administrador` ve todos y reasigna.
  3. **Subida de logotipos (`SEG-17`, registrado para Bloque Seguridad 2):** restringir a `JPG / PNG / WEBP` sin `.svg`.
- **Remediaciones implementadas (Bloque Seguridad 1):**
  - `SEG-01`: `OrderService::verifyMercadoPagoOrderPayload()` / `verifyMercadoPagoPaymentPayload()` exigen coincidencia de `order_id` persistido, `external_reference`, monto acreditado (`>= total - 0.01`, *fail-closed*) y moneda; `CheckoutController::success()` ignora IDs de pago recibidos por `GET` y no sobrescribe columnas MP.
  - `SEG-02`: `Order::toPaymentPayload()` genera `back_urls` firmadas temporalmente (`24 h`) ligadas a `external_reference`; `CheckoutController::success()`, `pending()` y `failure()` exigen coincidencia de sesión o firma válida (tolerando parámetros extra anexados por Mercado Pago) para evitar IDOR de PII y datos fiscales.
  - `SEG-03`: `throttle` diferenciado con cubetas aisladas (`cart-coupon` `10,1`, `checkout-quote` `15,1`, `checkout-store` `5,1`), campo *honeypot* `website` en `/checkout` (`StoreOrderRequest` + `checkout/index.blade.php`) y tope de `3` pedidos `cash_on_pickup` pendientes por teléfono o IP (`24 h`).
  - `SEG-04`: validación estricta `hash_equals` de `state` en callbacks OAuth de Mercado Pago y Mercado Libre (rechaza si falta en sesión o query).
  - `SEG-05`: `throttle:120,1,webhooks` en `/api/webhooks/*`; webhook ML exige `MELI_APP_ID` configurado (`503`), `application_id` coincidente (`401`) y formato válido de recurso (`422` + guarda en `ProcessMercadoLibreWebhookJob`); webhook WhatsApp falla cerrado sin `WHATSAPP_APP_SECRET` (`503`); webhook MP falla cerrado sin secreto, valida ventana temporal `ts` (`±300 s`), lee `data.id`/`data_id` desde query string y verifica el pago contra la orden local antes de acreditar.
  - `SEG-06`: escape `JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT` en JSON-LD de `resources/views/public/catalog/show.blade.php`.
  - `SEG-07`: RBAC *fail-closed* en `User::isAdmin()`, `User::allowedModules()` (retorna `[]` para rol nulo/desconocido antes de evaluar `available_for_crm`) y `HandleInertiaRequests`.
  - `SEG-08`: nuevo middleware `EnsureRoleAccess` (`role` en `bootstrap/app.php`), helpers `hasRole()` / `canRefundOrders()` / `canConfirmCashPayments()` / `canManagePaquetexpressGuides()` en `User`, restricción en rutas (`routes/web.php`) + defensa en profundidad en `OrderController` y visibilidad condicionada por `orderPermissions` en `Orders/Show.vue`.
  - `SEG-09`: lista blanca de URLs `https://` o rutas relativas `storage/products/` e `imagenes/` sin `..` ni caracteres de control (`AdminProductService::isAllowedPhotoPath()` + `SaveProductRequest`), validación `realpath()` + prefijo de directorio + MIME real de imagen en `MercadoLibreProductPushService::resolveSafeLocalImageFile()` / `resolveLocalPhotoPath()` y `MercadoLibreClient::uploadPicture()`.
- **Archivos principales creados/modificados:** `EnsureRoleAccess.php` (nuevo), `SecurityBlockOneTest.php` (nuevo, 21 tests), `OrderService.php`, `Order.php`, `CheckoutController.php`, `StoreOrderRequest.php`, `checkout/index.blade.php`, `checkout/success.blade.php`, `MercadoPagoAuthController.php`, `MercadoLibreAuthController.php`, `routes/web.php`, `routes/api.php`, `ProcessMercadoLibreWebhookJob.php`, `MercadoLibreWebhookController.php`, `WhatsAppWebhookController.php`, `config/mercadopago.php`, `PaymentGateway.php`, `MercadoPagoPaymentGateway.php`, `MercadoPagoWebhookController.php`, `show.blade.php`, `User.php`, `HandleInertiaRequests.php`, `bootstrap/app.php`, `OrderController.php`, `Orders/Show.vue`, `AdminProductService.php`, `SaveProductRequest.php`, `MercadoLibreProductPushService.php`, `MercadoLibreClient.php` + 6 pruebas existentes ajustadas.
- **Hallazgo adicional de QA manual corregido (`2026-12-29 10:23`):** `resources/views/public/checkout/success.blade.php` mostraba el banner verde *«Pago Acreditado Exitosamente»* y *«Total Pagado»* para cualquier pedido en línea aunque siguiera `pending_payment`. Se añadió el estado `$isOnlinePending` en ámbar (*«Pago Pendiente de Confirmación»* / *«Total del Pedido»* / ícono de reloj y WhatsApp acorde), evitando confusión visual o capturas engañosas.
- **Verificación:** `npm run build` OK (`vite v7.3.8`, `7.95s`); suite completa PHPUnit **`328 passed (2351 assertions)`** en `18.54s` (0 fallos, 0 errores, 0 omitidas) + `php artisan optimize` restaurado. *(Nota: se descubrió durante pruebas que `throttle` sin prefijo compartía contador por IP entre rutas; se corrigió asignando prefijos aislados `cart-coupon`, `checkout-quote`, `checkout-store` y `webhooks`).*
- **Estado:** QA técnico y en vivo aprobado (`2026-12-29 10:34`); commit y push publicados en `feat/meli-sync-real`.

---

### `2026-12-28 22:53` — Auditoría Integral de Ciberseguridad (Solo Lectura) Documentada
- **Alcance:** revisión módulo por módulo de rutas, middlewares, controladores, `FormRequest`, servicios (MP/ML/Paquetexpress/CRM), vistas Blade/Vue, configuración, `nginx.conf` y `Dockerfile`, sin modificar código.
- **Resultado:** creados los 23 hallazgos individualizados (`SEG-01`–`SEG-23`: **`2` Crítico**, **`7` Alto**, **`10` Medio**, **`4` Bajo**) y el plan en **Bloque Seguridad 1** (Crítico + Alto) y **Bloque Seguridad 2** (Medio + Bajo + hardening `nginx.conf`) en [auditoria_ciberseguridad.md](auditoria_ciberseguridad.md). Fortalezas confirmadas: `PHP 8.5.14`, `0` alertas `composer audit`/`npm audit`, sin SQLi/RCE, tokens cifrados en BD, `/register` cerrado y `/storage/` sin PHP.
- **Nota técnica sobre `nginx.conf` y `Dockerfile`:** el hardening de `nginx.conf` **no requiere editar `Dockerfile`** (la línea `34` ya ejecuta `COPY nginx.conf /etc/nginx/sites-available/default`); bastará reconstruir con caché (`docker compose up -d --build`). Ambos archivos viven fuera de `src/.git`.
- **Pendientes:** confirmar 3 reglas de negocio (permisos en `/admin/pedidos`, alcance en `/admin/crm` y política `.svg`) antes de iniciar **Bloque Seguridad 1**. *(Documentación publicada en `feat/meli-sync-real`; remediación pendiente de ejecución).*

---

### `2026-12-28 22:24` — Migración a PHP 8.5 (`8.5.14`) y Arquitectura Producción Docker con Respaldo de Logs
- **Decisión de runtime:** subir de inmediato de PHP 8.4 a **PHP 8.5** porque el soporte activo de PHP 8.4 termina el `31 dic 2026`, mientras PHP 8.5 mantiene soporte activo hasta `31 dic 2027` y de seguridad hasta `31 dic 2029` (y lleva >1 año maduro). Se confirmó que **Neubox** también ofrece PHP 8.5, pero producción correrá en un **contenedor Docker en un equipo exclusivo** y el homelab quedará solo para desarrollo/QA.
- **Acuerdo operativo de respaldos:** además de MariaDB y `storage/app/public`, los respaldos automáticos de producción deberán incluir **`storage/logs`** para poder traer incidencias al entorno de desarrollo, auditar y corregir (registrado como punto **10** del **Bloque C**).
- **Cambios aplicados:** `Dockerfile` (fuera de `src/.git`) a `FROM php:8.5-fpm`, `composer.json` y `composer.lock` a `"php": "^8.5"` (`content-hash` + `platform.php`, sin cambiar ninguno de los 116 paquetes).
- **Resultado de imagen y servicios:** `jc-autopartes-app` corriendo **`PHP 8.5.14 (cli)`** + `Zend OPcache v8.5.14`, extensiones `bcmath`, `exif`, `gd`, `intl`, `mbstring`, `pcntl`, `pdo_mysql`, `zip` verificadas y `supervisord` activo (`php-fpm`, `nginx`, `queue:work`, `schedule:work`).
- **Verificación:** `composer audit` = **`No security vulnerability advisories found`**, `npm run build` OK (`vite v7.3.8`, `8.08s`), PHPUnit completo **`63` archivos / `307 passed (2068 assertions)`** en `17.20s` (0 fallos/advertencias/omitidas), `optimize` + `queue:restart` OK, HTTP `200` en `http://127.0.0.1/`, cero deprecaciones PHP 8.5 o errores en `storage/logs/laravel-2026-12-29.log` (incluso procesó un webhook real de ML `local.INFO` sin errores) y propietario de `composer.lock` preservado (`1000:1000`).
- **Estado:** Commit y push aplicados en `feat/meli-sync-real` (sin cambios en `.env`; `Dockerfile` vive fuera de `src/.git` y ya quedó actualizado en el host).

---

### `2026-12-28 22:06` — Migración a PHP 8.4 (`8.4.29`) y Parches de Seguridad Composer (Sin Upgrades Mayores de App)
- **Alcance acordado:** migrar `Dockerfile` (fuera de `src/.git`) de `php:8.3-fpm` a `php:8.4-fpm` y `src/composer.json` de `"php": "^8.3"` a `"php": "^8.4"`, aplicando solo actualizaciones permitidas por las restricciones semver actuales y posponiendo a post-v1 los cambios mayores (`Inertia 2 → 3`, `Tailwind 3 → 4`, `Vite 7 → 8`, `PHPUnit 11 → 12`) para evitar *breaking changes* antes del lanzamiento.
- **Resultado de imagen y servicios:** reconstruido `jc-autopartes-app` con **`PHP 8.4.29 (cli)`** + `Zend OPcache v8.4.29`, extensiones `bcmath`, `exif`, `gd`, `intl`, `mbstring`, `pcntl`, `pdo_mysql`, `zip` verificadas y `supervisord` activo (`php-fpm`, `nginx`, `queue:work`, `schedule:work`).
- **Seguridad y dependencias (`composer update --with-all-dependencies`):**
  - Resueltas las **6 alertas de `composer audit`** en 4 paquetes: `egulias/email-validator` (`4.0.5 → 4.0.7`, 2 High), `league/commonmark` (`2.11.1 → 2.12.0`, Medium), `nesbot/carbon` (`3.16.1 → 3.17.0`, Medium + Low) y `nette/utils` (`v4.1.6 → v4.1.7`, Low). Estado final: **`No security vulnerability advisories found`**.
  - Al habilitar PHP `^8.4`, `laravel/framework ^13.0` actualizó sus paquetes transitivos `symfony/*` (`v7.4.x → v8.2.x`, permitidos por `^7.4 || ^8.0`) y retiró `symfony/polyfill-php83` y `symfony/polyfill-uuid`.
- **Verificación:** `npm run build` OK (`vite v7.3.8`, `7.80s`), suite completa PHPUnit **`307 passed (2068 assertions)`** en `17.56s`, `php artisan optimize` + `queue:restart` OK, HTTP `200` en `http://127.0.0.1/`, cero deprecaciones PHP 8.4 o errores en `storage/logs/laravel-2026-12-29.log`, y permisos de `composer.lock` preservados (`1000:1000`).
- **Estado:** Commit y push aplicados en `feat/meli-sync-real` (sin cambios en `.env`; `Dockerfile` vive fuera de `src/.git` y ya quedó actualizado en el host).

---

### `2026-12-28 21:18` — Optimización Aplicada al Dashboard `/admin` (`12,957.5 ms → 100.9 ms`, ~128× más rápido)
- **Problema medido en homelab (`10,202` productos reales):** `AdminDashboardService::buildAdminDashboard()` tardaba **`12,957.5 ms`** al hidratar todos los productos + `primaryPhoto` en memoria y ejecutar `PriceService::getUnitPrice()` (hidratando promociones desde caché) `10,202` veces en un ciclo PHP.
- **Cambios en `app/Services/AdminDashboardService.php`:**
  - Agregación SQL portable (MariaDB + SQLite) para `catalogStats` y `orderStats` en una sola consulta cada una.
  - `recentProducts` con `select()` mínimo + `limit(5)` + `with('primaryPhoto')`.
  - `collectOperationalOrderCounts()` consolidado en un único `GROUP BY order_status`.
  - `buildWarehouseKpis()` con `COUNT(*)` directo y `fetchLowStockProducts()` con `select()` mínimo (evitando `raw_attributes`/`description`).
- **Resultado medido con datos reales:** **`100.9 ms`** con totales exactos (`10,202` productos, `10,079` publicados, `123` borradores, `22,181` unidades, `$26,141,509.76 MXN`).
- **Validación:** `AdminAccessAndDashboardTest` + `WhatsAppCrmAndRolesTest` (`9 passed, 196 assertions`) y `php artisan optimize`. Quedan pendientes (post-v1) las demás pantallas de `/admin`. *(Sin `git commit` aún).*

---

### `2026-12-28 21:10` — Pendiente #5 Recordado: Optimización de Rendimiento y Consultas en `/admin` (Post-Lanzamiento v1)
- El usuario recordó el 5.º punto pendiente: optimizar consultas lentas en el panel `/admin` (en especial el **Dashboard**, que tarda ~2–3 s en cargar). Se documenta como punto **9** del **Bloque C** (post-lanzamiento v1) en [estado_actual_y_pendientes.md](estado_actual_y_pendientes.md).
- **Causa principal ya localizada:** en `app/Services/AdminDashboardService.php` (`buildAdminDashboard()`, línea 55), se ejecuta `Product::query()->with('primaryPhoto')->orderByDesc('id')->get()`, hidratando todos los `10,000+` productos y su relación `primaryPhoto` en memoria PHP únicamente para calcular totales y tomar los 5 más recientes. Cambiarlo a agregación SQL (`COUNT`/`SUM`) + `limit(5)` (y caché corta) bajará el tiempo de ~2–3 s a `<100 ms` (además se revisarán `/admin/articulos`, `/admin/reportes`, `/admin/clientes` y `/admin/pedidos`).

---

### `2026-12-28 20:01` — Definición de Clave SAT (`productIdSAT`) y Guía de Reunión con Cliente para Producción
- Se agrega el punto **8** al **Bloque C** en [estado_actual_y_pendientes.md](estado_actual_y_pendientes.md) para definir con el cliente/contador la clave SAT `c_ClaveProdServCP` / `productIdSAT` de Carta Porte (evitando `01010101` y `25170000` genérico de grupo; recomendando asignación automática por las 10 categorías de `config/catalog.php`).
- Se crea [guia_reunion_cliente_produccion.md](guia_reunion_cliente_produccion.md) con: (1) recomendación de claves SAT de 8 dígitos por categoría, (2) cuestionario completo agrupado en 6 bloques para la reunión con el cliente y (3) pasos detallados para activar WhatsApp Cloud API en Meta (diferenciando insignia *Meta Verified* vs. Cloud API, usuario del sistema y token permanente).

---

### `2026-12-28 19:47` — Nuevos Requisitos Agregados al Bloque C (Salida a Producción)
- Se incorporan 4 nuevos puntos de control en [estado_actual_y_pendientes.md](estado_actual_y_pendientes.md) antes del lanzamiento:
  1. **Horario límite de corte Paquetexpress (RAD):** confirmar hora real de corte con ejecutivo (ej. `16:00–17:00 hrs`) y dejarla configurable en `/admin/ajustes` (recomendado: emitir guía 24/7 y restringir solo recolección *del mismo día* tras el corte).
  2. **Limpieza UX/UI de elementos de prueba:** auditoría formulario por formulario y vista por vista para ocultar/retirar en producción probadores, selectores Simulado/QA, simulador CRM, badges de prueba, textos de `.env` y pedidos de QA.
  3. **Auditoría integral de ciberseguridad:** revisión módulo por módulo de rutas, middlewares (`auth`, `module:*`, `throttle`, CSRF, HMAC, URLs firmadas), RBAC/IDOR, uploads, headers en `nginx.conf`, `APP_DEBUG=false`, secretos y `composer audit` / `npm audit`.
  4. **Actualización a PHP 8.4 y parches:** migrar `Dockerfile` de `php:8.3-fpm` a `php:8.4-fpm` (stack actual `laravel/framework ^13.0` compatible) + revisión controlada de actualizaciones menores/seguridad con PHPUnit completo.
  5. *(Pendiente: 5.º punto que el usuario agregará cuando lo recuerde).*

---

### `2026-12-28 19:20` — Cierre de Bloque D (Slice D4 Tracking v3) + Fixes de Recolección Mismo Día y Pausa ML Stock 0: QA Aprobado y Publicación
- **Evidencia real auditada en BD (`JC-2026-00018`, pieza `MA216-988` / `MLM6484572040`, `0` errores en `failed_jobs`):**
  - Pago Sandbox acreditado → `SyncProductStockToMercadoLibreJob` pausó automáticamente `MLM6484572040` (`0 u.`, `paused` a las `16:55:57` MX) → webhook eco `paused` procesado sin pisar stock (`16:56:01` MX) → guía `11168706435` / `TPT01WE0000011` (`17:01` MX) → recolección **mismo día** `OR113739920` (`2026-12-28`, `17:03–18:00` MX, confirmando ajuste `now + 2 min`) → Tracking v3 `SWB` (`17:01` MX) → reembolso total con reingreso de stock (`17:02:39` MX) → reactivación automática en Mercado Libre a `active` / `1 u.` (`17:02:44` MX) → cancelación de guía en historial (`17:02:49` MX).
  - Confirmado que Tracking v3 funciona directo con el JWT de login RAD (`PAQUETEXPRESS_TRACKING_TOKEN` queda opcional).
- **Cierre:** commit y push en `feat/meli-sync-real`; **Bloque D (Slices D1, D3 y D4)** 100% aprobado en staging. *(Pendiente operativo: cancelar/reembolsar `JC-2026-00015` para reactivar `CHCRU11-2124` / `MLM3998736579`).*

---

### `2026-12-28 15:46` — Fix de Pausa en Mercado Libre con Stock `0`, Eco de Webhook `paused` y Limpieza de Pedidos de Prueba
- **Hallazgo real en prueba del cliente (`JC-2026-00015`, pieza `CHCRU11-2124` / `MLM3998736579`):**
  - El pago Sandbox SÍ pasó (`PAY01MAYSNVG306NRWFSQ59N6PRKQ`) y el stock web bajó de `1 → 0`, pero `SyncProductStockToMercadoLibreJob` falló 3 veces (`failed_jobs` #10) porque `MercadoLibreClient::updateAvailableStock()` envió `{"available_quantity": 0, "status": "paused"}` y ML México respondió `HTTP 400: Validation error — Stock of item should be more than 0.`.
- **Correcciones aplicadas:**
  - `MercadoLibreClient::updateAvailableStock()`: fallback automático a `{"status": "paused"}` cuando ML rechaza `available_quantity: 0` al pausar.
  - `SyncProductStockToMercadoLibreJob`: considera sincronizado `targetStock <= 0 && remoteStatus === 'paused'` (ML conserva `1` internamente al pausar) y reactiva localmente `draft → published` al pasar a `active` tras restitución/cancelación.
  - `MercadoLibreCatalogSyncService::persistMappedPayload()`: conserva `stock = 0` local si un webhook `paused` de ML llega con `available_quantity > 0`.
- **Limpieza operativa de QA:** cancelados en BD todos los pedidos de prueba anteriores (`1..14`, sin enviar correos ni alterar stock real de `3`/`6`, limpiando metadatos temporales de `11`/`12`); único pedido activo **`JC-2026-00015`** con `MLM3998736579` pausado en vivo en Mercado Libre para probar reactivación al cancelar.
- **Estado:** Pendiente de confirmación final para commit/push junto con **Slice D4** y fix `planCollDate`.

---

### `2026-12-28 15:26` — Fix de Recolección RAD Mismo Día (`planCollDate`) y Fechas en Hora México
- **Hallazgo reportado en prueba real del cliente en homelab (`JC-2026-00015` / `TPT01WE0000010` / `OR113739915`):**
  - Al intentar programar recolección el mismo día (`28/12/2026`, `12:00–17:00 hrs`), Paquetexpress rechazó con `La Fecha de la orden (planCollDate) no puede ser menor a la actual.` porque se enviaba `startOfDay()` (`00:00:00` en `America/Mexico_City`).
  - *Extra positivo:* el cliente validó en vivo emisión, pago, PDF y Tracking v3 (`SWB`, `Zapotlanejo/TPT01 → Guadalajara`).
- **Correcciones aplicadas:**
  - `PaquetexpressShipmentService::schedulePickup()`: ahora envía `planCollDate` con fecha + hora real (`pickupDate + hourFrom` en `America/Mexico_City`), ajusta a `now + 2 min` si la ventana del día ya inició y rechaza localmente ventanas vencidas (`PAST_PICKUP_WINDOW`).
  - `AdminOrderService`: `paid_at_formatted`, `created_at_formatted`, `cancelled_at_formatted` y `refund.created_at_formatted` formateados en `America/Mexico_City` (corrige el desfase UTC `+6h` visible en el panel).
  - `Orders/Show.vue`: agregado `:min="defaultPickupDate()"` al selector de fecha de recolección.
- **Estado:** Aplicado en homelab y pendiente de confirmación QA final junto con **Slice D4** (sin `git commit` aún).

---

### `2026-12-28 00:15` — Slice D4 Implementado: Trazabilidad / Tracking v3, Sync Cada 2 h, Toggle Auto-Entregado y Rastreo Público `/rastreo`
- **Alcance implementado (sin migraciones nuevas):**
  - **Configuración y autenticación:** `PAQUETEXPRESS_TRACKING_TOKEN` (JWT estático separado en `.env`) y `PAQUETEXPRESS_TRACKING_CACHE_TTL` (`300 s`) en `config/services.php`, con fallback automático al JWT de login RAD si no se define token dedicado. Ningún URL ni token se escribe en logs.
  - **Catálogo oficial de los 30 estatus (`app/Services/Shipping/PaquetexpressTrackingCatalog.php`):** ciclo normal `SWB → HCP → HCM → HCA → TRN → WHU → OTN → HTC → HDC/BDL`, alerta tarifaria interna `CRT`, excepciones (`HNR`, `HDR`, `EXL`, `BSR`, `NRC`, `RGR`, `RGS`) y cancelaciones/reversiones (`CWB`, `CBK`, `HCC`, `CBD`, `HCE`, `CDG`, `CGS`, `CLS`, `DEC`, `EOP`, `ERS`, `SIN`).
  - **Cliente, persistencia y job:** `ShippingLabelProvider::fetchTrackingHistory()`, `PaquetexpressShipmentService::fetchTrackingHistory()`, `AdminOrderService::resolveTrackablePaquetexpressNumber()` + `refreshPaquetexpressTracking()`, `POST /admin/pedidos/{order}/paquetexpress/rastreo`, `SyncPaquetexpressTrackingJob` programado cada 2 horas en `routes/console.php` y toggle `paquetexpress_auto_mark_delivered` (**apagado por defecto** en `/admin/ajustes`).
  - **Panel `/admin/pedidos/{id}` (`Orders/Show.vue`):** línea de tiempo, fecha estimada (`promesa`), alerta ámbar `CRT`, alerta roja de incidencias y botón **«Confirmar como Entregado»** al detectar `HDC`/`BDL`.
  - **Rastreo público (`/rastreo`):** `OrderTrackingController` + `resources/views/public/tracking/index.blade.php` con verificación por correo o últimos 4 dígitos del teléfono (y throttle `20/min`), botón firmado **«Rastrear mi Envío en Línea»** en `customer_status_updated.blade.php` y enlaces en menú móvil y pie de página (`layouts/public.blade.php`). Filtra `CRT`/códigos internos y no expone calle, teléfono ni correo.
- **Estado:** En pausa para QA manual (sin `git commit` aún).

---

### `2026-12-27 23:58` — Cierre de Slice D3 (Paquetexpress Guías / Carta Porte, PDF Carta, Recolección RAD y Cancelación): QA Aprobado y Publicación
- **Ajustes finales de móvil en `resources/js/Pages/Admin/Orders/Show.vue`:**
  - Corregido el desborde horizontal en móvil agregando `min-w-0` a las columnas principales (`lg:col-span-8` / `lg:col-span-4`), `w-full` + `break-words` en el título de la refacción (retirando `truncate`), `break-all` en el ID de Mercado Pago y `sm:text-right` en fecha/hora de la orden de recolección RAD.
- **Validación QA en vivo confirmada (`qaglp`):**
  - `JC-2026-00011`: emisión `TPT01WE0000008` / rastreo `11168706327`, PDF hoja carta, recolección RAD `OR113739913` (`2026-12-28`, `09:00–14:00 hrs`) y cancelación enviada al historial.
  - `JC-2026-00012`: verificado candado de pago + botón **«Marcar como Listo para Embarcar»** (`ready_to_ship`), diseño móvil limpio sin recorte, emisión `TPT01WE0000009` / rastreo `11168706336`, recolección RAD `OR113739914` y cancelación al historial. *(Estado temporal `payment_status = paid` revertido a `pending_payment` al finalizar QA).*
  - Confirmado que `/rad/v1/order` acepta `hourFrom`/`hourTo` en ms desde medianoche en hora de México (`America/Mexico_City`), tal como especifica el PDF oficial.
- **Cierre:** commit y push en `feat/meli-sync-real`; siguiente paso **Slice D4 (Trazabilidad / Tracking v3)**.

---

### `2026-12-27 12:48` — Auditoría PDF QA (`TPT01WE0000008`), Estado Obligatorio «Listo para Embarcar» y Corrección Mobile (Slice D3)
- **Auditoría del primer PDF QA real (`TPT01WE0000008`, rastreo `11168706327`, pedido `JC-2026-00011`):**
  - Guía 100% de prueba emitida correctamente en `qaglp` (sin cargo ni recolección real; pendiente probar **Programar Recolección** `OR...` y **Cancelar Guía**).
  - **Hallazgos de cláusulas legales en Carta Porte / Solicitud de Servicio:**
    - **Seguro sí cubre piezas usadas:** Cláusula Séptima indemniza *«bienes usados a valor comercial»*, con **0% de deducible en daño/avería** y **20% en robo con violencia** (Zurich Póliza No. `1195467`; `$15.00 + IVA` en este ejemplo para valor declarado de `$930.26`).
    - **Motores y piezas mecánicas:** Cláusula Cuarta excluye/prohíbe *«motores o vehículos con combustible, motores y piezas mecánicas sin huacal de madera»* → drenar fluidos y seleccionar embalaje `HUACAL` para motores/transmisiones.
    - Detalles menores de QA: la sucursal `TEPATITLAN` en QA muestra domicilio de Guadalajara (`Calzada González Gallo 535, C.P. 44460`, verificar en producción) y la etiqueta de pág. 3 trunca `2018-2024` del contenido.
  - Confirmado que la programación de recolección (`RAD` / `/rad/v1/order`) siempre se realiza **después** de emitir la guía porque requiere el `guiaNo`.
- **Refinamientos implementados en Slice D3:**
  - Nuevo estado logístico **`ready_to_ship` («Listo para Embarcar»)** exclusivo para envíos (`Order`, `OrderService`, `AdminDashboardService`, `OrderStatusUpdatedCustomerMail`, `customer_status_updated.blade.php`, `Orders/Index.vue`, `Customers/Show.vue` y `Orders/Show.vue`).
  - Candado obligatorio en UI y backend (`AdminOrderService::getOrderDetails` y `generatePaquetexpressShipment`): exige pedido **`paid`** y **`ready_to_ship`** para emitir guía Paquetexpress, con botón rápido **«Marcar como Listo para Embarcar»** (`notify_customer: false` por defecto).
  - Corrección responsive en el formulario de emisión de guía de `Orders/Show.vue`: rejilla de destino sin huérfanos en móvil (`order-*` en `grid-cols-2 sm:grid-cols-6`), bulto dividido en 3 filas explícitas (Embalaje/SAT/Cant., Peso/Largo/Ancho/Alto y Contenido a ancho completo) y botones apilados a ancho completo en móvil.
- **Estado:** En espera de pruebas QA manuales (sin commit aún).

---

### `2026-12-27 10:43` — Slice D3 Implementado: Emisión de Guías / Carta Porte, PDF Hoja Carta, Cancelación y Orden de Recolección
- **Acuerdos cerrados antes de codificar:**
  - **Impresión únicamente en PDF Hoja Carta** (`GenCartaPorte?trackingNoGen=...`, omitiendo `4×6"` y ZPL en UI porque almacén aún no cuenta con impresora térmica).
  - **Clave SAT (`productIdSAT`):** configurable en `/admin/ajustes` (`01010101` por defecto en QA, editable a clave de autopartes en producción) y editable por bulto antes de emitir.
  - **Flujo operativo manual de almacén:** no emitir guías automáticamente al pagar; al emitir guía desde `/admin/pedidos/{id}` la casilla «Marcar como Enviado y notificar al cliente» inicia **desmarcada por defecto**, dejando el pedido en preparación hasta entregar al chofer.
  - **Modalidad respetada en Carta Porte:** Domicilio (`RAD + EAD`) y Ocurre (solo `RAD`, sin `EAD`).
- **Cambios principales:**
  - Nuevo contrato `app/Contracts/ShippingLabelProvider.php` y servicio `app/Services/Shipping/PaquetexpressShipmentService.php` (enlazado en `AppServiceProvider`): login Base64 con JWT fresco de 30 s, `splitStreetAndNumber()`, emisión, PDF carta proxy, cancelación e historial, y programación de recolección (`OR...`).
  - `CompanySettingService`, `SettingController`, `routes/web.php` y `Settings/Index.vue`: campos de origen estructurados (`street`, `ext_number`, `city`, `state`), `default_sat_key`, `default_packaging` y botón **Probar Login RAD**.
  - `AdminOrderService`, `Admin/OrderController` y `Orders/Show.vue`: bloque **Guía Paquetexpress** (emisión manual, PDF carta, recolección `OR...`, cancelación con `ConfirmModal` e historial de guías canceladas).
- **Validación:** `npm run build` (`7.57s`), PHPUnit (`27 passed, 183 assertions` en `PaquetexpressShipmentServiceTest`, `PaquetexpressQuoteProviderTest`, `AdminOrderWorkflowTest`, `AdminOrderServiceTest`, `CompanySettingServiceTest`) y `php artisan optimize`. En pausa para QA manual (sin commit aún).

---

### `2026-12-27 10:26` — Cierre de Bloque D (Slice D1): QA Aprobado y Publicación
- **Validación final confirmada por el usuario:**
  - Persistencia en recarga, recálculo automático al agregar un segundo motor al carrito (regreso a Paso 2 con nuevo costo), desglose de envío en resumen colapsable y pruebas en vivo QA (`qaglp`) aprobadas.
  - Texto del modal de salida simplificado en `resources/views/public/checkout/index.blade.php` (`Algunas refacciones son piezas únicas en inventario. ¿Seguro que deseas salir de tu compra?`).
  - Confirmado que **Slice D2** (colonia exacta para cotizar) no es necesario porque QA cotiza correctamente con solo C.P.; la separación calle/número exterior se integrará en **Slice D3** (Carta Porte/Guías, PDF `4×6"`/carta, ZPL, cancelación y orden de recolección).
- **Cierre:** `ShippingQuoteCheckoutTest` (`5 passed, 43 assertions`), `php artisan optimize` completado y commit/push en `feat/meli-sync-real`.

---

### `2026-12-27 10:10` — Persistencia de Cotización/Borrador al Recargar y Modal de Retención en Checkout (Cierre Slice D1)
- **Contexto:** Durante el QA manual de Slice D1 se detectaron dos mejoras clave de UX en `/checkout`: al recargar la página se perdía el total de envío/datos capturados y un clic accidental en el logo JC sacaba de la compra sin confirmar.
- **Cambios implementados:**
  - `app/Http/Controllers/Public/CheckoutController.php` y `app/Services/CartService.php`: persistencia de `checkout.shipping_state` en sesión vinculada a una huella determinista del carrito + configuración activa de Paquetexpress (`mode`, `env`, `insurance_enabled`); si recarga con el mismo carrito restaura el envío sin re-cotizar, y si cambia el carrito o se concreta la venta lo invalida/limpia automáticamente.
  - `resources/views/public/checkout/index.blade.php` y `success.blade.php`: borrador temporal en `sessionStorage` (`jc_checkout_draft_v1`) con restauración de paso y campos (y auto-recalculo / regreso a Paso 1 si falta cotización vigente), más modal propio **«¡Espera! Tu pedido está casi listo»** que intercepta clics accidentales en enlaces/logo/menú o búsquedas externas una vez cotizado el envío o iniciada la captura de datos (sin interferir con cupones, WhatsApp `_blank` ni envío de orden).
  - `tests/Feature/ShippingQuoteCheckoutTest.php`: prueba de persistencia e invalidación de cotización al cambiar carrito y presencia del modal de retención.

---

### `2026-12-27 09:53` — Pruebas QA en Vivo Paquetexpress (Slice D1) y Desglose de Envío en Resumen Colapsable de Checkout
- **Validación en vivo reportada por el usuario (ambiente QA `qaglp`):**
  - Probador en `/admin/ajustes` → **Envíos y Paquetexpress**: cotizó correctamente con y sin seguro (diferencia aproximada de `$130 MXN` en el caso probado).
  - Checkout (`/checkout`) con carrito multi-bulto (motor + pieza pequeña) hacia C.P. `06600`: cotizó correctamente el costo real en QA sin requerir captura previa de colonia exacta. *(El usuario evitó cerrar la venta para no descontar stock ni disparar empuje real a Mercado Libre).*
- **Refinamiento UX aplicado:** en `resources/views/public/checkout/index.blade.php`, el resumen colapsable superior (visible en los pasos 1, 2 y 3) ahora muestra la leyenda `Incluye envío: $...` bajo el total y el desglose explícito (**Subtotal refacciones (sin IVA)**, **Cupón**, **Envío** con modalidad y C.P., **IVA 16% sobre refacciones** si aplica y **Total**) dentro del panel desplegable.

---

### `2026-12-26 15:56` — Slice D1 Implementado: Cotizador Real de Paquetexpress, Conmutador en `/admin/ajustes` y Regla de IVA Sin Doble Cobro
- **Acuerdos cerrados antes de codificar:**
  - **Seguro (`invType`):** administrable desde `/admin/ajustes` (pestaña **Envíos y Paquetexpress**) y **desactivado por defecto (`N`)** mientras confirman si Paquetexpress cubre autopartes usadas.
  - **Precio de envío sin doble IVA ni comisión extra:** el envío usa el precio final (`totalAmnt`) tal cual; cuando el cliente solicita factura (`+16% IVA`), el impuesto se calcula **únicamente sobre las refacciones (tras descuento)** sin volver a gravar el envío.
  - **Variables `.env` separadas para Cotizador y RAD:** `PAQUETEXPRESS_QUOTER_USER/PASSWORD/TYPE/TOKEN` y `PAQUETEXPRESS_RAD_USER/PASSWORD_BASE64/CLIENT_ID` (credenciales aún pendientes de cargar en `.env` por el usuario; modo simulado permanece activo por defecto).
- **Cambios principales:**
  - `config/services.php` (bloque `paquetexpress` leyendo solo variables `env()`).
  - `app/Contracts/ShippingQuoteProvider.php`, `app/Services/Shipping/SimulatedPaquetexpressQuoteProvider.php` (origen default `47656` Los Adobes), nuevo `app/Services/Shipping/PaquetexpressQuoteProvider.php` (API REST v2 `getQuotation`, `quoteServices: ["ST"]`, `radType: "1"`, consolidación ≤6 líneas, soporte `T7`, fallback automático código `37`, mapeo códigos `42`/`43`/`44`/`45`/`46`/`23`/`7`/`8`/`5`/`1-2-34-35`, caché 5 min, timeout 12 s), nuevo `app/Services/Shipping/ShippingQuoteManager.php` enlazado en `AppServiceProvider`.
  - `app/Services/OrderService.php`, `app/Http/Controllers/Public/CheckoutController.php` (sin `ReflectionMethod`, bloquea pedido si falla la cotización en lugar de cobrar `$0`, persiste `metadata.shipping_quote`) y `resources/views/public/checkout/index.blade.php` (C.P. `47656`, badge dinámico, indicador `Zona Extendida`, IVA solo sobre refacciones).
  - `app/Services/CompanySettingService.php`, `app/Http/Controllers/Admin/SettingController.php`, `routes/web.php` (`POST /admin/ajustes/paquetexpress/probar-cotizacion`) y `resources/js/Pages/Admin/Settings/Index.vue` (pestaña **Envíos y Paquetexpress** con estado `.env`, toggle de seguro y probador en vivo QA/Producción).
- **Validación:** `npm run build` (`7.82s`), PHPUnit (`30 passed, 253 assertions` en `PaquetexpressQuoteProviderTest`, `ShippingQuoteCheckoutTest`, `CheckoutInvoiceTaxTest`, `CompanySettingServiceTest`, `CartAndCheckoutTest`, `CashOnPickupCheckoutTest` y `CouponOrderIntegrityTest`) y `php artisan optimize` completados. En pausa para QA manual y prueba en vivo contra QA.

---

### `2026-12-26 15:05` — Revisión de `detalles.zip` + Postman QA y Acuerdos de Negocio para Bloque D (Paquetexpress)
- **Contexto:** El usuario respondió las 5 preguntas de negocio, adjuntó la colección Postman QA (`QA WS JUAN CARLOS BARBA HERNANDEZ`) y compartió `detalles.zip` con las 9 especificaciones y catálogos oficiales de Paquetexpress. *(Las credenciales de prueba contenidas en Postman NO fueron copiadas ni versionadas en ningún archivo del repositorio.)*
- **Acuerdos de negocio confirmados:**
  - **Origen oficial actualizado:** `Bertha Padilla Gutiérrez #2020`, Col. **`Los Adobes`**, C.P. **`47656`**, `Tepatitlán de Morelos, Jalisco` (corrige el C.P. `47600` previo del simulador).
  - **Recolección (`RAD`):** Paquetexpress pasa regularmente por los paquetes a JC Autopartes (`radType = "1"`).
  - **Servicio único en checkout:** mostrar únicamente **`Standard (STD-T)`** (`quoteServices: ["ST"]`) para mantener la tarifa conveniada y un checkout simple (Domicilio / Ocurre / Recoger en Tienda).
  - **Precio final del envío:** cobrar el precio final de Paquetexpress (`totalAmnt`) tal cual para asegurar que siempre se cubra el 100% del costo de envío.
- **Hallazgos técnicos clave resueltos (`detalles.zip` + Postman QA):**
  - URL de producción confirmada: `https://cc.paquetexpress.com.mx` (QA: `https://qaglp.paquetexpress.com.mx`).
  - Doble esquema de autenticación: Cotizador (`type: 1` con password + token de contrato) vs servicios RAD/Trazabilidad (login con password en Base64 que emite **JWT con expiración de 30 segundos**).
  - Catálogos completos: `dlvyType` (`0` Ocurre / `1` Domicilio), `radType` (`0`/`1`), `invType` (`N`/`A`), `ackType` (`N`/`C`/`I`/`X`), `shpCode` (incluyendo `2` Caja, `11` Tarima, `14` Palett, `15` Huacal), `srvcId` de embalaje (`PACKETS`, `TARIMA`, `PALLET`, etc.), `productIdSAT`, PDF con `trackingNoGen`, ZPL `getZPL` (`0`–`5`), cancelación (`cancelguia`) y 30 estatus principales de trazabilidad (`StatusList_Tracking v4.9.xlsx`).
  - **Soporte pesado/LTL confirmado:** tarifa **`T7` (`61–9999 kg` / `0.32–99999 m³`)**, cubriendo motores y transmisiones.
  - **Reglas críticas del cotizador:** máximo **6 líneas** de captura (código `15` → consolidar si hay >6 artículos), bloqueo de **`T7` / ≥61 kg** en zona extendida (`42`), aviso de zona extendida (`43`), bloqueo de **Ocurre en zona extendida** (`46`) y restricciones de seguro para operador logístico (`37`).
- **Pendiente de confirmación para iniciar Slice D1:** (1) activar seguro `invType = "A"` por defecto (con toggle en `/admin/ajustes` y validar cobertura de autopartes usadas en convenio) y (2) confirmar ajuste en `OrderService` / `CheckoutController` para no sumar doble `+16% IVA` encima del envío cuando el cliente solicita factura.
- **Documentación actualizada:** [integracion_paquetexpress.md](integracion_paquetexpress.md) (v2 con Plan detallado de Slice D1) y [estado_actual_y_pendientes.md](estado_actual_y_pendientes.md).

---

### `2026-12-26 14:42` — Inicio de Bloque D (Paquetexpress): Pausa Temporal en Pruebas WhatsApp y Revisión Inicial de API QA
- **Contexto:** Se pausan temporalmente las pruebas en vivo de WhatsApp Cloud API (Bloque F — Slice 3 ya codificado y aprobado en modo simulado) para avanzar con la integración real de **Paquetexpress (Bloque D)** a partir del primer documento recibido (*«Integración Webservices Paquetexpress — Ejemplos de consumo de servicios web, en ambiente de prueba»*, 19 págs.).
- **Hallazgos documentados:**
  - Host QA `https://qaglp.paquetexpress.com.mx` con 6 servicios identificados: Cotizador v2 (`getQuotation`), Token JWT (`loginv1/login`), Carta Porte/Guía (`rad/v1/guia` + PDF carta/4×6" + ZPL `infotrack`), Cancelación (`cancelguia`), Orden de Recolección (`rad/v1/order`) y Trazabilidad v3 (`historico`).
  - Desglose fiscal verificado en `STD-T`: `subTotlAmnt` viene **sin IVA**, más `taxAmnt` (16% IVA) menos `taxRetAmnt` (4% retención IVA sobre flete) = `totalAmnt`; clave para evitar duplicar IVA en checkout.
  - Detectados errores de formato en el Word (`guiaNo` sin comillas en recolección, comillas tipográficas y espacio en `"USUARIO "` en ZPL, diferencia de tipos numéricos vs strings) e impactos en checkout/pedidos (`colonyName`, `productIdSAT`, separación calle/número y latencia ~2.5 s).
- **Documentación creada/actualizada:** [integracion_paquetexpress.md](integracion_paquetexpress.md) (documento vivo con inventario técnico, checklist de faltantes para revisar las carpetas adicionales, decisiones de negocio pendientes y roadmap en slices D1–D4) y [estado_actual_y_pendientes.md](estado_actual_y_pendientes.md). No se modifica código aún hasta completar la revisión documental y aprobar el Slice D1.

---

### `2026-12-19 00:48` — Implementación Fase 3 del Plan de Mejora ML: Bitácora Histórica Colapsable (`mercadolibre_sync_events`)
- **Contexto:** Para cerrar el plan de mejora de sincronización Web ↔ Mercado Libre sin saturar visualmente la ficha de producto, se implementó la bitácora histórica colapsable por artículo (`B6`).
- **Cambios principales:**
  - Migración `2026_12_19_000001_create_mercadolibre_sync_events_table`, modelo `MercadoLibreSyncEvent`, relación en `Product` y servicio `MercadoLibreSyncEventService` (`record`, `getRecentForProduct`, `pruneOld`).
  - Instrumentación en `MercadoLibreProductPushService`, `SyncProductStockToMercadoLibreJob`, `MercadoLibreCatalogSyncService` y `AdminProductService::unlinkMercadoLibre()`, más purga diaria automática (`> 90 días`) a las `03:30 AM` MX en `routes/console.php`.
  - Sección colapsable `<details>` cerrada por defecto en `Form.vue` con los últimos 10 eventos (dirección, evento, origen y fecha/hora México).

---

### `2026-12-18 18:10` — Implementación Fases 1 y 2 del Plan de Mejora de Sincronización ML (`B1`–`B5`)
- **Contexto:** Al avanzar en las mejoras del flujo Web ↔ Mercado Libre documentadas en [analisis_y_plan_mejora_sincronizacion_ml.md](analisis_y_plan_mejora_sincronizacion_ml.md), se implementaron las Fases 1 y 2 completas.
- **Cambios principales:**
  - `ProcessMercadoLibreWebhookJob`: `$tries = 5`, `backoff()` `[15, 45, 120, 300]`, `retryUntil()` 20 min y log `warning` para `ConnectionException` transitorios.
  - `SyncMercadoLibreIncrementalJob` + `MercadoLibreCatalogSyncService`: acumulado continuo `active + paused` (`reset_report` / `is_status_transition`) y `reconcileMissingPublishedListings()` al cierre de la corrida nocturna para archivar (`draft`, stock `0`) publicaciones cerradas o eliminadas en ML cuyo webhook se hubiera perdido.
  - `MercadoLibreProductPushService::closeListing()`, `AdminProductService::closeMercadoLibre()`, `ProductController::closeMercadoLibre()` (`POST /admin/articulos/{product}/finalizar-ml`) y botón **"Finalizar en ML y archivar"** en `Form.vue` (con bloqueo de auto-empuje cuando `mercadolibre_sync_status = 'closed'`).
  - `MercadoLibrePublishMetadataService::getRequiredAttributes()` (`conditional_required`, `fixed` + `auto_default`) y fallback automático `EMPTY_GTIN_REASON` en `MercadoLibreProductPushService::createListingWithUserProductFallback()`.
- **Validación:** `npm run build` (`built in 8.41s`) y PHPUnit (`MercadoLibreBidirectionalSyncTest`: 11/11, `MercadoLibreWebMasterPushTest`: 16/16, `ProductDimensionsAuditTest`: 5/5).

---

### `2026-12-18 18:00` — Auditoría de Sincronización ML, Medidas a 3 Decimales, Datos Dinámicos y Plan de Mejora
- **Contexto:** Tras revisar discrepancias reportadas con el cliente en medidas (`BMX319-335` / `MLM2410279369`), datos de contacto en correos (`33 3166 5290`), la conciliación nocturna de las `02:00 AM` MX y los webhooks en tiempo real, se realizaron ajustes inmediatos y se documentó el plan de mejora para consolidar la web como sistema maestro.
- **Cambios técnicos aplicados:**
  - **Precisión de peso a 3 decimales (`gramos exactos`):** migración `2026_12_17_000002_increase_weight_kg_precision_on_products_table` (`decimal(8,3)`), actualización de `Product`, `MercadoLibreProductMapper`, `ProductDimensionsAuditService`, `ProductDimensionsAuditController`, `AdminProductService`, `DimensionsAudit.vue` y `Form.vue` (`step="0.001"`, etiqueta `Largo / Prof. (cm)` y limpieza de `dimensions_source_incomplete` al guardar), más backfill de `2,296` productos desde `marketplace_raw_items`.
  - **Datos comerciales dinámicos desde BD:** nuevo método `CompanySettingService::getBusinessProfile()` consumido por los 4 `Mailable`, `OrderService`, `CatalogService`, `HandleInertiaRequests`, `AppServiceProvider` y todas las vistas públicas/correos, eliminando valores fijos antiguos (`33 3166 5290`, dirección previa) de `config/business.php` y vistas.
- **Documento y plan generado:** [analisis_y_plan_mejora_sincronizacion_ml.md](analisis_y_plan_mejora_sincronizacion_ml.md) con análisis de la corrida `02:00 AM` MX (`206` lotes, `10,128` piezas, `13` pausadas históricas nuevas) y plan priorizado en 3 fases (reconciliación de cierres/ausentes, `backoff` en webhooks, fix de acumulado en `mercadolibre_sync_report.json`, cierre explícito Web → ML con historial, refuerzo de `EMPTY_GTIN_REASON` / `body.required_fields` y bitácora `mercadolibre_sync_events`).

---

### `2026-12-18 16:29` — Avance Bloque F (Slice 3): Meta WhatsApp Cloud API, Webhooks, Pestaña WhatsApp y CRM, y Auto-respuesta Fuera de Horario
- **Contexto:** Se implementó la integración oficial con Meta WhatsApp Cloud API junto con el horario laboral configurable, dejando todo operativo en modo simulado mientras se generan las credenciales de prueba en la app Meta `jc-autopartes` (`1170687595677475`) desde PC.
- **Cambios principales:**
  - Configuración `services.whatsapp` en `config/services.php`, contrato ampliado `WhatsAppChannel::lastDispatchMetadata()`, `MetaWhatsAppCloudChannel` (Graph API `v21.0`) y `WhatsAppChannelManager` alternando dinámicamente entre `SimulatedWhatsAppChannel` y `MetaWhatsAppCloudChannel`.
  - Migración `2026_12_18_000004_add_last_auto_reply_at_to_whatsapp_conversations_table` y candado de 12 h en `WhatsAppCrmService` para auto-respuesta fuera de horario o sin asesores CRM disponibles (incluyendo `{catalog_url}`), además de restricción estricta de ventana 24 h en modo real y actualización de estados vía webhook.
  - Endpoints públicos `GET` (verify token) y `POST` (HMAC `X-Hub-Signature-256`, deduplicación por `wamid`, ingesta de mensajes y `statuses`) en `WhatsAppWebhookController` + `routes/api.php`.
  - Pestaña independiente **WhatsApp y CRM** en `/admin/ajustes` (`Settings/Index.vue`, `SettingController`, `CompanySettingService`), badge dinámico (`Simulado` / `En Vivo`) en `AdminLayout.vue` / `HandleInertiaRequests.php` y soporte de modos en `WhatsApp/Index.vue`.
- **Validación técnica:** `npm run build` (`built in 8.38s`) y PHPUnit (`WhatsAppMetaWebhookTest` y `CompanySettingServiceTest`: `8 passed, 45 assertions` tras la separación de pestaña; corrida completa previa de Slice 3: `41 passed, 330 assertions`).

---

### `2026-12-18 09:56` — Acuerdos de operación WhatsApp Cloud API (Slices 3 y 4)
- **Contexto:** Al revisar los requisitos de Meta Business para conectar WhatsApp Cloud API, se aclaró que una conexión directa propia sin BSP intermediario migra el número fuera de la app móvil tradicional (salvo esquemas con BSP vía *Coexistencia* que cobran intermediación).
- **Acuerdos de producto aprobados para no perder mensajes ni atención:**
  1. **Slice 3 (Meta Cloud API + Horario laboral con auto-respuesta):** construir `MetaWhatsAppCloudChannel`, webhook `GET`/`POST /api/webhooks/whatsapp` (firma HMAC `X-Hub-Signature-256` y actualización de estados por `wamid`), selector Simulado/Real en `/admin/ajustes`, regla de ventana 24 h en modo real y **horario laboral configurable** con respuesta automática de ausencia (máximo 1 vez cada 12 h por conversación, incluyendo enlace directo a `/refacciones`).
  2. **Slice 4 (Notificaciones Push Web por asesor):** agregar suscripción **Web Push (VAPID / PWA)** por usuario para notificar en móvil/escritorio exclusivamente al asesor asignado cuando entra un chat, junto con badge de no leídos en vivo en `AdminLayout.vue`.

---

### `2026-12-18 09:42` — Cierre de Bloque F (Slice 2): Equipo/Roles, Tablero Personalizado y CRM WhatsApp Simulado
- **Contexto:** Se completó y aprobó en QA la segunda fase del módulo CRM y control interno de equipo, incluyendo ajustes operativos solicitados durante las pruebas.
- **Cambios principales:**
  - Migraciones `2026_12_18_000002_add_role_and_crm_fields_to_users_table` y `2026_12_18_000003_create_whatsapp_crm_tables`; modelos `WhatsAppConversation`, `WhatsAppMessage` y actualización de `User` y `Customer`.
  - Gestión de equipo (`/admin/equipo`: `TeamMemberController`, `SaveTeamMemberRequest`, `Team/Index.vue`) con roles (`Administrador`, `Ventas / Mostrador`, `Almacén / Envíos`, `Soporte / Garantías`), middleware `EnsureModuleAccess` y limpieza automática de formulario tras cada envío.
  - **Regla de acceso CRM por usuario (`available_for_crm`):** cualquier integrante activo (sin importar si su puesto es *Almacén / Envíos*, *Ventas* o *Soporte*) que tenga habilitada la casilla de CRM puede entrar a `/admin/crm`, responder mensajes de venta y participar en el reparto *round-robin* y asignación manual; quienes no la tengan marcada solo ven su área operativa (los administradores conservan supervisión de la bandeja).
  - Bandeja CRM (`/admin/crm`: `WhatsAppCrmController`, `WhatsAppCrmService`, `SimulatedWhatsAppChannel`, `WhatsApp/Index.vue`) con simulación de mensajes entrantes, alta automática de cliente en `customers`, ventana de 24 h, plantillas simuladas, notas internas y acceso desde `/admin/clientes/{id}`.
  - Tablero `/admin` segmentado (`AdminDashboardService`, `Dashboard.vue`) ocultando totales globales de ventas e inventario a roles no administradores (mostrando KPIs operativos/CRM propios), ocultación de `Total Recaudado` en `/admin/pedidos` a no administradores, y traducción al español de estados de órdenes/mensajes en `CustomerDirectoryService`, `MercadoLibreOrder`, `Customers/Show.vue` y `WhatsAppCrmService`.
- **Validación técnica:** `npm run build` (`built in 8.39s`) y PHPUnit (`37 passed, 305 assertions` en `WhatsAppCrmAndRolesTest`, `AdminCustomersDirectoryTest`, `AdminOrderWorkflowTest`, `MercadoLibreBidirectionalSyncTest`, `OrderServiceTest`, `CartAndCheckoutTest` y `CompanySettingServiceTest`), `php artisan optimize` y `php artisan queue:restart` ejecutados en `jc-autopartes-app`.

---

### `2026-12-18 09:19` — Requerimiento futuro anotado: Ventas individuales y comisiones por usuario en Dashboard
- **Contexto:** Al revisar el tablero personalizado por rol en Bloque F — Slice 2, se acordó que en una etapa posterior cada integrante sí podrá visualizar montos totales cuando correspondan exclusivamente a **sus propias ventas realizadas** y a **las comisiones ganadas por venta**.
- **Alcance futuro:** Requerirá vincular ventas/pedidos a un asesor responsable (`seller_user_id` o atribución desde CRM/mostrador) y definir reglas/porcentajes de comisión por usuario o categoría, manteniendo ocultos los totales globales de inventario y facturación general de la tienda.

---

### `2026-12-18 07:38` — Requerimiento futuro anotado: Eliminación condicional de clientes manuales sin ventas
- **Contexto:** Durante la revisión de Bloque F — Slice 1, el cliente solicitó contemplar a futuro un botón para eliminar registros de clientes creados manualmente que no tengan ninguna venta asociada.
- **Regla acordada para programación futura:** Solo se permitirá eliminar clientes cuyo canal de origen sea manual y que tengan `0` pedidos web y `0` pedidos de Mercado Libre asociados (y sin conversaciones CRM activas una vez habilitado Slice 2/3), manteniendo protegidos todos los registros vinculados a ventas o canales externos.

---

### `2026-12-18 07:34` — Cierre de Bloque F (Slice 1): Directorio Unificado de Clientes (`/admin/clientes`)
- **Contexto:** Se implementó y aprobó en QA la primera fase del módulo de Clientes, sustituyendo la vista *«Próximamente»* en `/admin/clientes` por un directorio unificado para pedidos web, pedidos de Mercado Libre y altas manuales.
- **Cambios principales:**
  - Migración `2026_12_18_000001_create_customers_table.php` (`customers` + `customer_id` con `nullOnDelete()` en `orders` y `mercadolibre_orders`), modelo `Customer` y actualización de `Order` y `MercadoLibreOrder`.
  - `CustomerDirectoryService` (`normalizePhone`, consolidación automática en `OrderService` y `MercadoLibreOrdersSyncService`, historial unificado y CRUD manual sin borrado).
  - Comando `customers:backfill` ejecutado con respaldo real de `10` pedidos web y `185` pedidos ML vinculados en `180` clientes totales.
  - Vistas Inertia `resources/js/Pages/Admin/Customers/Index.vue` y `Show.vue`, controlador `CustomerController`, validación `SaveCustomerRequest`, rutas `customers.index|store|show|update` en `routes/web.php` y suite `tests/Feature/AdminCustomersDirectoryTest.php`.
- **Reglas de negocio aclaradas en QA:**
  - **Sin eliminación de clientes (`destroy` omitido):** no se expone borrado de clientes porque cada ficha está vinculada al historial contable y de recurrencia (`orders` y `mercadolibre_orders`), y eliminar un cliente asociado a pedidos sincronizados provocaría su re-creación automática en una nueva sincronización o `customers:backfill`. (Si se requiriera a futuro, se evaluaría solo para clientes manuales con `0` pedidos.)
  - **Privacidad de compradores de Mercado Libre:** el endpoint `/orders/search` de ML entrega `buyer.id` y `buyer.nickname` (p. ej. `MEZAYIREM`) sin `first_name`/`last_name`, teléfono ni correo por políticas de privacidad del marketplace; el sistema muestra el `nickname` (o `"Comprador ML #<id>"`) y marca contacto directo vacío hasta que exista interacción directa o edición manual.
- **Validación técnica:** `npm run build` (`built in 8.14s`) y PHPUnit (`AdminCustomersDirectoryTest`, `AdminOrderWorkflowTest`, `MercadoLibreBidirectionalSyncTest`, `OrderServiceTest`, `CartAndCheckoutTest`) con `27 passed (152 assertions)`, `php artisan optimize` y `php artisan queue:restart` ejecutados en `jc-autopartes-app`.

---

### `2026-12-17 23:01` — Cierre de Bloque G: Video institucional de YouTube y ajustes visuales en portada
- **Decisión:** Implementar y aprobar en QA el **Bloque G**:
  1. Campo opcional `company_youtube_url` en `/admin/ajustes` (pestaña *Filosofía 2026*) con validación de dominio YouTube y conversión automática a URL `embed` (`watch?v=`, `youtu.be/`, `shorts/`, `live/`, `embed/`).
  2. Reproductor responsivo `aspect-video` en `resources/views/public/home.blade.php` ubicado **entre «Identidad y Respaldo» y «Nuestra Filosofía Empresarial»** (oculto cuando no hay liga).
  3. Retiro de iconos (`🎯` y `🚀`) en Misión y Visión con títulos centrados (`text-center`) y párrafos justificados (`text-justify`), más retiro de la numeración `01`–`05` en Valores Institucionales manteniendo compatible el JSON `company_values`.
- **Por qué:** Cumplir con la retroalimentación visual del cliente validada mediante captura anotada sin alterar datos históricos en `site_settings`.
- **Archivos clave:** `app/Services/CompanySettingService.php`, `app/Http/Controllers/Admin/SettingController.php`, `app/Http/Controllers/Public/HomeController.php`, `database/seeders/SiteSettingsSeeder.php`, `resources/js/Pages/Admin/Settings/Index.vue`, `resources/views/public/home.blade.php`, `tests/Feature/CompanySettingServiceTest.php`, `tests/Feature/PublicUiRefinementsTest.php`, `docs/estado_actual_y_pendientes.md`.

---

### `2026-12-17 22:30` — Cierre de Web → Mercado Libre Etapas 2 y 3 (Fotos, Alta User Products y Reglas de Integridad)
- **Decisión:**
  1. **Etapa 2 (Fotos Web → ML):** subir fotos locales nuevas vía `POST /pictures/items/upload` guardando `mercadolibre_picture_id` en `product_photos`, omitir re-subidas si no hubo cambios y agregar miniaturas + controles de reordenamiento (`↑`/`↓`) en `Form.vue`.
  2. **Etapa 3 (Publicación desde cero Web → ML):** agregar en `/admin/ajustes` los parámetros globales `ml_auto_publish_new_products` (activo por defecto) y `ml_default_listing_type` (`gold_special` Clásica por defecto / `gold_pro` Premium), predictor de categorías + atributos obligatorios (`PART_NUMBER`, etc.) en `Form.vue`, soporte automático para **User Products** (`user_product_seller` → `family_name` sin `title`), pausa automática en 2 pasos (`POST /items` + `PUT status: 'paused'`) para borradores marcados, y detalle completo de errores `cause` de ML.
  3. **Integridad y limpieza UX:** retirar el botón manual redundante en `Form.vue` (reemplazar textos extensos por tooltips `?`), impedir eliminar artículos con `mercadolibre_id` desde `/admin/articulos`, hacer `mercadolibre_id`/`mercadolibre_permalink` inmutables una vez vinculados, agregar **«Desvincular de ML»** (`mercadolibre_sync_status = 'unlinked'` sin auto-republicar al guardar), agregar fallback si ML rechaza `available_quantity: 0` al pausar, e ignorar webhooks `items` con estado `closed`/`deleted` cuando no existan localmente.
- **Por qué:** Garantiza que la tienda web opere como catálogo maestro completo sin riesgo de sobreventa, desincronizaciones por borrado accidental, reimportación fantasma de publicaciones finalizadas o rechazos silenciosos del modelo User Products de Mercado Libre México.
- **Archivos clave:** `app/Contracts/MarketplaceClient.php`, `app/Services/MercadoLibre/MercadoLibreClient.php`, `app/Services/MercadoLibre/MercadoLibreProductPushService.php`, `app/Services/MercadoLibre/MercadoLibrePublishMetadataService.php`, `app/Services/MercadoLibre/MercadoLibreCategoryResolver.php`, `app/Services/MercadoLibre/MercadoLibreCatalogSyncService.php`, `app/Services/AdminProductService.php`, `app/Services/CompanySettingService.php`, `app/Http/Controllers/Admin/ProductController.php`, `app/Http/Controllers/Admin/SettingController.php`, `app/Http/Requests/Admin/SaveProductRequest.php`, `app/Jobs/SyncProductToMercadoLibreJob.php`, `app/Models/Product.php`, `app/Models/ProductPhoto.php`, `resources/js/Pages/Admin/Products/Form.vue`, `resources/js/Pages/Admin/Products/Index.vue`, `resources/js/Pages/Admin/Settings/Index.vue`, `routes/web.php`, migraciones `2026_12_17_000001` y `2026_12_17_000002`, y suites `MercadoLibrePublishCategoryTest`, `MercadoLibrePublishNewListingTest`, `MercadoLibreWebMasterPushTest`, `MercadoLibreBidirectionalSyncTest`, `MercadoLibreServiceTest`.

---

### `2026-12-17 16:32` — Definición cerrada para ajustes visuales de portada y video YouTube institucional (Bloque G)
- **Decisión:** Dejar definidos y mapeados en `Bloque G` de `docs/estado_actual_y_pendientes.md` los cuatro ajustes solicitados por el cliente para `resources/views/public/home.blade.php` y `/admin/ajustes` (pendientes de programar):
  1. **Video de YouTube:** un único campo simple con una liga opcional de YouTube en Datos de la Empresa (`/admin/ajustes`), sin programación por fechas; en portada se mostrará **entre el distintivo «IDENTIDAD Y RESPALDO» y el título «Nuestra Filosofía Empresarial»** (oculto si el campo está vacío).
  2. **Misión y Visión:** eliminar los iconos (`🎯` y `🚀`), centrar los títulos **Nuestra Misión** y **Nuestra Visión**, y justificar (`text-justify`) el texto descriptivo de ambas tarjetas.
  3. **Valores Institucionales:** retirar de la vista pública el `<span>` de numeración (`$val['num']`: `01`, `02`, `03`...) sin alterar el esquema JSON editable en `/admin/ajustes` (`company_values` mantiene `num`, `title`, `desc` por compatibilidad, aunque `num` deje de renderizarse).
- **Por qué:** El cliente confirmó mediante captura anotada la posición exacta del video y el estilo tipográfico; mantener un solo enlace simple evita complejidad innecesaria de programación por fechas y omitir `$val['num']` solo en Blade limpia la vista sin romper datos guardados en `site_settings`.
- **Archivos clave previstos:** `resources/views/public/home.blade.php`, `resources/js/Pages/Admin/Settings/Index.vue`, `app/Http/Controllers/Admin/SettingController.php`, `app/Services/CompanySettingService.php`, `database/seeders/SiteSettingsSeeder.php` (o migración para la nueva llave en `site_settings`), `docs/estado_actual_y_pendientes.md`.

---

### `2026-12-17 15:53` — Cambio de conciliación completa ML a 1 vez al día (`02:00 AM` hora México)
- **Decisión:** Cambiar la frecuencia de `SyncMercadoLibreIncrementalJob` (`active` + `paused`) de `everyTwoHours()` (12 barridos/día) a `dailyAt('02:00')->timezone('America/Mexico_City')`, manteniendo los webhooks (`items`, `orders_v2`) en tiempo real y `SyncMercadoLibreOrdersJob` cada 1 hora.
- **Por qué:** Un barrido de `10,115` publicaciones consume ~700–800 peticiones `GET` cada vez (~9,000+/día cada 2h), compitiendo con la operación diurna del cliente. Con **54 webhooks reales** ya comprobados en el arranque (`47 items` + `7 orders_v2`), el tiempo real cubre la operación del día y la conciliación a las `02:00 AM` (`America/Mexico_City`, considerando que el contenedor usa `UTC`) garantiza que toda actualización pendiente quede lista antes del respaldo diario de las `03:00 AM`. Se monitoreará la cantidad de webhooks diarios y los hallazgos de las `02:00 AM` para validar que la cobertura sea completa.
- **Archivos clave:** `routes/console.php`, `docs/estado_actual_y_pendientes.md`.

---

### `2026-12-17 15:08` — Retiro del botón masivo en Artículos, candado mutuo y workers continuos en Docker
- **Decisión:**
  1. Retirar el botón **«Sincronizar Lotes ML»** de `/admin/articulos` y sustituirlo por el badge **«ML Automático»**.
  2. Reubicar el sincronizador masivo como herramienta de respaldo en `/admin/ajustes` (pestaña Mercado Libre), **inhabilitado** bajo la etiqueta **«Sincronizado automáticamente»** mientras exista cuenta ML vinculada y sincronización automática activa.
  3. Proteger backend con llave compartida (`FULL_SYNC_ACTIVE_CACHE_KEY`, HTTP `409 AUTO_SYNC_IN_PROGRESS`) para impedir colisiones entre el barrido manual y `SyncMercadoLibreIncrementalJob`.
  4. Activar `[program:laravel-queue]` (`queue:work`) y `[program:laravel-schedule]` (`schedule:work`) en `supervisord` (`Dockerfile`).
- **Por qué:** Tras completar la carga inicial de `10,115` publicaciones (`157` nuevas y `9,958` actualizadas con `0` errores), mantener un botón masivo en la pantalla operativa diaria invitaba a disparar dobles barridos simultáneos contra el cron de 2 horas, duplicando peticiones a ML y pisando `mercadolibre_sync_report.json`. Encender Supervisor permite que el cliente vea cambios en tiempo real sin comandos manuales.
- **Archivos clave:** `Dockerfile`, `resources/js/Pages/Admin/Products/Index.vue`, `resources/js/Pages/Admin/Settings/Index.vue`, `app/Http/Controllers/Admin/SettingController.php`, `app/Http/Controllers/Admin/MercadoLibreSyncController.php`, `app/Jobs/SyncMercadoLibreIncrementalJob.php`, `routes/console.php`.

---

### `2026-12-17 07:24` — Manejo tolerante de publicaciones eliminadas (`HTTP 404`) en Webhooks ML
- **Decisión:** Capturar `HTTP 404` mediante `MercadoLibreNotFoundException` dentro de `MercadoLibreClient`, `MercadoLibreCatalogSyncService::syncSingleItem()` y `ProcessMercadoLibreWebhookJob`. Si el artículo existía localmente pasa a `draft` con `stock = 0`; si no existía, la notificación se descarta limpiamente como `DONE` sin reintentos.
- **Por qué:** Al drenar la cola real de webhooks de Mercado Libre (`user_id: 546980216`), 7 publicaciones o borradores eliminados previamente en ML devolvieron `404 Item not found` y fallaban 3 veces llenando `failed_jobs`, aunque ni siquiera pertenecían al catálogo activo.
- **Archivos clave:** `app/Exceptions/MercadoLibreNotFoundException.php`, `app/Services/MercadoLibre/MercadoLibreClient.php`, `app/Services/MercadoLibre/MercadoLibreCatalogSyncService.php`, `app/Jobs/ProcessMercadoLibreWebhookJob.php`.

---

### `2026-12-16 22:13` — Consolidación (*debounce*), límite por minuto y enfriamiento de botones para operación diaria
- **Decisión:**
  1. Configurar `SyncProductToMercadoLibreJob` con `ShouldBeUniqueUntilProcessing` y retardo de `15 segundos` en guardados desde `/admin/articulos` y `/admin/articulos/auditoria-medidas`.
  2. Limitar la cola saliente a `25 envíos/minuto` (`RateLimiter::for('mercadolibre-push')`), detectar `HTTP 429` (`MercadoLibreRateLimitException`) para reencolar respetando `Retry-After` y filtrar campos/atributos sin cambios antes de enviar `PUT /items/{id}`.
  3. Bloquear temporalmente botones manuales: `20s` por pieza en **«Enviar cambios ahora a ML»** (con cuenta regresiva en UI) y `30s` en **«Actualizar Ventas de ML»**.
- **Por qué:** El cliente capturará masivamente pesos y medidas desde `/admin/articulos/auditoria-medidas`. Sin consolidación ni ritmo máximo, corregir dos veces una misma pieza o avanzar rápido entre filas dispararía peticiones repetidas o ráfagas innecesarias ante Mercado Libre.
- **Archivos clave:** `app/Jobs/SyncProductToMercadoLibreJob.php`, `app/Providers/AppServiceProvider.php`, `app/Exceptions/MercadoLibreRateLimitException.php`, `app/Services/MercadoLibre/MercadoLibreProductPushService.php`, `app/Http/Controllers/Admin/ProductController.php`, `app/Http/Controllers/Admin/ChannelAnalyticsController.php`, `resources/js/Pages/Admin/Products/Form.vue`, `resources/js/Pages/Admin/Products/DimensionsAudit.vue`.

---

### `2026-12-16 21:57` — Pivote a Tienda Web como Maestro (Etapa 1) y Comisión Editable ML
- **Decisión:**
  1. Iniciar la transición para que el panel web actúe como plataforma maestra administrativa: al editar en `/admin/articulos/auditoria-medidas` o `/admin/articulos/{id}/editar` se empujan hacia ML pesos y medidas (`SELLER_PACKAGE_WEIGHT` en gramos y `HEIGHT/WIDTH/LENGTH` en cm), precio ML, stock, estado (`active`/`paused`), `PART_NUMBER`, `SELLER_SKU`, `OEM_NUMBER`, descripción y título (con reintento automático sin título si ML lo bloquea por historial de ventas).
  2. Mantener activa la entrada automática desde ML para altas nuevas mientras el cliente migra completamente su flujo a la web (respetando `dimensions_locked`).
  3. Agregar `ml_commission_percentage` (`10%` por defecto, editable `0%–90%` en `/admin/ajustes`) para calcular precios Web → ML con la fórmula `(Precio Web sin IVA × 1.16) ÷ (1 - % comisión)`.
  4. Dejar pendientes para etapas posteriores (Etapas 2 y 3) la subida de fotografías nuevas Web → ML y la creación desde cero en ML (`POST /items`).
- **Por qué:** Mercado Libre solo fue el origen maestro inicial porque el cliente no tenía plataforma propia, pero el objetivo del negocio es operar desde JC Autopartes Web (especialmente corrección masiva de pesos/medidas y control de comisiones ajustables si ML cambia sus tarifas).
- **Archivos clave:** `app/Services/PriceService.php`, `app/Services/MercadoLibre/MercadoLibreProductPushService.php`, `app/Services/AdminProductService.php`, `app/Services/ProductDimensionsAuditService.php`, `app/Http/Controllers/Admin/SettingController.php`, `database/migrations/2026_12_16_000002_add_ml_push_tracking_to_products_table.php`.

---

### `2026-12-16 21:38` — Webhooks ML, Cron cada 1 min y Analítica Multicanal (Bloque E)
- **Decisión:**
  1. Registrar el webhook oficial de Mercado Libre en `https://jc-autopartes.frexal.net/api/webhooks/mercadolibre` para staging (y `https://jc-autopartes-tepa.com/api/webhooks/mercadolibre` en producción) con tópicos `items` y `orders_v2`.
  2. Programar `schedule:run` cada `1 minuto` en `routes/console.php` para procesar colas, barrido incremental `active` + `paused` cada 2 horas y órdenes pagadas ML cada 1 hora.
  3. Persistir órdenes cerradas ML (`mercadolibre_orders` / `mercadolibre_order_items`) con sus comisiones reales `sale_fee` para comparar Tienda Web vs. Mercado Libre en `/admin/reportes` desglosado en las 10 categorías oficiales.
- **Por qué:** Permite descontar/restituir existencias bidireccionalmente sin bloquear el checkout web y da visibilidad real de ingresos netos post-comisión por canal y categoría.
- **Archivos clave:** `app/Http/Controllers/Webhooks/MercadoLibreWebhookController.php`, `app/Jobs/ProcessMercadoLibreWebhookJob.php`, `app/Jobs/SyncProductStockToMercadoLibreJob.php`, `app/Services/MercadoLibre/MercadoLibreOrdersSyncService.php`, `app/Services/ChannelAnalyticsService.php`, `resources/js/Pages/Admin/Reports/Index.vue`.

---

### Decisiones Previas Consolidadas en Sesiones Recientes (`2026-12-14` – `2026-12-16`)
- **Regla de precios públicos sin IVA (`-10%` vs. ML) + Facturación opcional (+16% IVA):** mostrar precios netos competitivos en catálogo/ficha y sumar `16% IVA` solo cuando el cliente marca *«Requiero factura»* capturando datos fiscales CFDI.
- **Mercado Pago sobre Orders API v1 (`POST /v1/orders`) en lugar de Preferences Legacy + OAuth Marketplace + toggle 3/6 MSI:** elegido para evitar API próxima a descontinuarse y mantener control desde `/admin/ajustes`, incluyendo reembolsos totales/parciales con reingreso opcional de stock y firma HMAC-SHA256 en minúsculas (`strtolower($dataId)`).
- **Pago en efectivo contra entrega (`cash_on_pickup`):** habilitado únicamente al seleccionar recolección en tienda, apartando inventario de inmediato y notificando por correo con asunto diferenciado de *«Pedido apartado»*.
- **Flujo logístico por modalidad + `ConfirmModal` reusable:** estados diferenciados (`ready_for_pickup` vs. `shipped` con número de guía) + correos transaccionales vía Gmail SMTP (`smtp.gmail.com:587`) + reemplazo de `confirm()` nativo por modal Vue reusable.
- **Módulo administrable de Logotipos de Marcas (`/admin/marcas`):** selector con marcas reales del inventario más captura libre para búsquedas personalizadas desde portada.
