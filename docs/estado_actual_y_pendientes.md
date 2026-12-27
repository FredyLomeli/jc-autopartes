# Estado Actual del Proyecto y Pendientes — JC Autopartes

**Última actualización:** 27 de diciembre de 2026 (Bloque D — Slice D1 Paquetexpress QA Aprobado y publicado; pruebas en vivo de WhatsApp en pausa temporal)  
**Rama activa:** `feat/meli-sync-real`  
**Bitácora de acuerdos:** ver [registro_decisiones.md](registro_decisiones.md) para el detalle cronológico con fecha y motivo de cada decisión.

---

## 1. Avance Real Construido (~75%–80% del alcance total del proyecto)

### Módulos operativos en código y probados con datos reales
1. **Sitio público SSR (Blade + Tailwind + Alpine.js):**
   - Portada con carrusel de banners administrables, marcas, filosofía empresarial, contacto y WhatsApp compacto en 2 líneas.
   - Encabezado superior oscuro compacto (`bg-dark`) con logotipo ampliado y editable desde `/admin/ajustes`, manteniendo intacta la barra roja de navegación (`bg-primary`).
   - Portada con carrusel de banners a ancho completo proporcional (`w-full h-auto block`) sin recorte, CTA móvil debajo de la imagen y CTA en escritorio alineado a la derecha al 65% vertical.
   - Imágenes completas de productos (`object-contain` sobre fondo blanco) en tarjetas, galería, carrito y checkout; ficha de producto (`/refacciones/{slug}`) con botón WhatsApp simplificado leyendo `contact_whatsapp_1` de `/admin/ajustes` y módulo de **Compartir / Copiar enlace + WhatsApp** para PWA/móvil.
   - Catálogo (`/refacciones`) con **10,027** publicaciones reales sincronizadas desde Mercado Libre (`34,059` fotos), paginación inicial SSR (12 tarjetas) y **Lazy Load** (`GET /refacciones/lote` con `simplePaginate` + `IntersectionObserver` + botón manual + fallback `<noscript>`).
   - Filtros cacheados (`CatalogService::getFilterOptions()`, 15 min) e índices compuestos + `FULLTEXT` en `products` (`2026_11_26_000001_add_performance_indexes_to_products_table`).
   - Buscador combinado por palabras, abreviaturas automotrices y años (`CatalogService::applySearchFilter()`), compartido con `/admin/articulos`.
   - Ficha de producto (`/refacciones/{slug}`) con galería, JSON-LD y **Subcategoría oficial de Mercado Libre** (`products.subcategory`) sin exponerla como filtro en el catálogo general.
2. **Catálogo unificado en 10 categorías (`config/catalog.php`):**
   - `Carrocería y Colisión` (7d), `Iluminación` (7d), `Interior y Seguridad` (7d), `Suspensión y Dirección` (7d), `Frenos` (7d), `Eléctrico y Sensores` (7d), `Enfriamiento y Clima (A/C)` (7d), `Motores` (30d), `Transmisiones` (30d), `Partes de Motor e Inyección` (15d).
   - Clasificación mediante `MercadoLibreCategoryResolver` + árbol oficial en español de los `465` `category_id` (`storage/app/meli_categories_tree.json` generado por `php artisan meli:fetch-categories`).
3. **Limpieza y mapeo real de Mercado Libre (`--from-raw`):**
   - `MercadoLibreProductMapper` soporta años de 2 dígitos (`10-14`, `96-99`, `01-07`), medidas/pesos desde `SELLER_PACKAGE_*`, `SELLER_SKU`, `OEM`, `SIDE_POSITION` y limpieza de marcas/modelos frente a atributos contaminados.
   - `MercadoLibreCatalogSyncService::syncFromRawChunked()` procesa `marketplace_raw_items` en bloques de 250.
   - Comando `php artisan catalog:purge-seeded` (`--dry-run` / `--force`) para retirar artículos semilla sin `mercadolibre_id`, protegiendo los referenciados en `order_items`.
4. **Panel Administrativo (`/admin`, Vue 3 + Inertia.js):**
   - Artículos (`/admin/articulos`), **Auditoría de Pesos y Medidas (`/admin/articulos/auditoria-medidas`)** con edición inline, exportación CSV UTF-8, detección de incompletos (`19`) / motores (`<50 kg`) / transmisiones (`<20 kg`) y protección `dimensions_locked` ante futuras sincronizaciones ML (`php artisan catalog:audit-dimensions`), **Logotipos de Marcas (`/admin/marcas`)** administrables con selector de marcas del catálogo y escritura libre, Pedidos (`/admin/pedidos`) con flujo de estados diferenciado por modalidad + seguimiento de guía + reembolsos totales/parciales, Banners (`/admin/banners`), FAQs (`/admin/faqs`), Promociones y Cupones (`/admin/promociones`), Ajustes de Empresa (`/admin/ajustes` con subida de PDFs legales, logotipo y configuración Mercado Pago + MSI).
5. **Carrito, Promociones, Checkout, Pagos y Correos Transaccionales (Fase C):**
   - `StockService` (`lockForUpdate`), `PriceService` (campañas + cupones + regla `-10%` vs ML sin IVA), checkout en 3 pasos con facturación +16% IVA opcional y **pago en efectivo contra entrega en tienda (`cash_on_pickup`)**.
   - Pasarela `MercadoPagoPaymentGateway` sobre **Orders API v1 (`POST /v1/orders`, `GET /v1/orders/{id}`, `POST /v1/orders/{id}/refund`)**, soporte OAuth Marketplace (`MercadoPagoOAuthService`), toggle de **3–6 MSI** en `/admin/ajustes` y Webhook HMAC-SHA256 validado en Sandbox (`ORDTST...`).
   - Correos transaccionales activos vía **Gmail SMTP (`smtp.gmail.com:587`)**: confirmación de compra/apartado (`OrderConfirmedCustomerMail`), alerta al almacén (`OrderNotificationAdminMail`), notificación de reembolso (`OrderRefundedCustomerMail`) y avisos logísticos por cambio de estado (`OrderStatusUpdatedCustomerMail`: alistando en almacén, listo para recoger en Matriz, enviado a paquetería con guía, entregado y cancelado).

---

## 2. Seguridad de Pruebas (PHPUnit vs. Base de Datos Productiva)
- En `phpunit.xml` se definieron `APP_CONFIG_CACHE`, `APP_ROUTES_CACHE` y `APP_EVENTS_CACHE` con `force="true"` apuntando a rutas en `/tmp` para que PHPUnit ignore `bootstrap/cache/config.php` aunque `php artisan optimize` esté activo en el contenedor.
- En `tests/TestCase.php`, `setUp()` aborta con `RuntimeException` si la configuración estuviera cacheada o si el driver efectivo no es `sqlite :memory:`.

---

## 3. Qué Falta por Desarrollar (Pendientes Clave y Acuerdos Cerrados con el Cliente)

### Bloque A — Ajustes de UI/UX Público y Ficha de Producto *(Completado — QA Aprobado)*
- Encabezado oscuro compacto (`layouts/public.blade.php`), banners proporcionales a ancho completo (`w-full h-auto block`) con CTA reubicado en móvil y al 65% derecho en escritorio (`home.blade.php`), fotos `object-contain`, botón de compartir enlace y botón WhatsApp editable (`CompanySettingService` -> `contact_whatsapp_1`) ya implementados y validados.

### Bloque B — Precios (`-10%` vs. ML sin IVA), Facturación, Mercado Pago OAuth, MSI y Reembolsos
1. **Regla de precios públicos (`PriceService` + `mercadolibre_price`) *(Completado — QA Aprobado)*:**
   - Columna `mercadolibre_price` en `products`, fórmula `(Precio ML / 1.16) * (1 - descuento_ML)` (`10%` configurable en `/admin/ajustes` con botón **Recalcular Precios Web**), comando `catalog:recalculate-web-prices` y etiquetas **«Precio sin IVA / + IVA»** en catálogo, ficha, carrito y checkout.
   - *(Nota: validar ante contador el esquema de mostrar precios sin IVA y cobrar +IVA bajo demanda por reglas SAT/PROFECO).*
2. **Facturación opcional con +16% IVA en Checkout (`OrderService`, `checkout/index.blade.php`) *(Completado — QA Aprobado)*:** checkbox *«Requiero factura (+16% IVA)»* con captura de datos fiscales (**RFC, Razón Social, Régimen Fiscal, Uso de CFDI, C.P. fiscal**), cálculo de **+16% IVA sobre productos (tras descuento) + envío**, partida `'IVA 16% (Facturación)'` en Mercado Pago, visualización en correos y `/admin/pedidos`.
3. **Pago en efectivo contra entrega en tienda *(Completado — QA Aprobado)*:** cuando el cliente selecciona recolección en mostrador (`pickup`), puede elegir entre **Mercado Pago** o **Pago en efectivo en tienda (`cash_on_pickup`)** con apartado atómico de inventario y confirmación de cobro en `/admin/pedidos`.
4. **Mercado Pago Orders API v1 + OAuth + Control de MSI *(Completado — QA Sandbox Aprobado)*:**
   - Migrado a **Orders API (`POST /v1/orders`, `checkout_url`)** con HMAC-SHA256 verificado en Sandbox.
   - Flujo OAuth 2.0 (`MercadoPagoOAuthService`) listo para conectar cuenta cobradora desde `/admin/ajustes` una vez configuradas credenciales de app Marketplace en producción, además de toggle para **habilitar/deshabilitar 3–6 Meses Sin Intereses (MSI)**.
5. **Devoluciones, Reembolsos y Correos Transaccionales *(Completado — QA Sandbox Aprobado)*:**
   - Reembolsos totales y parciales desde `/admin/pedidos/{id}` vía `POST /v1/orders/{id}/refund` (y en efectivo en tienda), historial en `order_refunds`, checkbox explícito para reingreso de inventario sin duplicación y correos automáticos vía **Gmail SMTP** (compra/apartado, reembolsos y cambios de estado logístico: `preparing`, `ready_for_pickup`, `shipped` con guía, `delivered` y `cancelled`).

### Bloque C — Infraestructura de Salida a Producción
1. **Dominio definitivo:** `https://jc-autopartes-tepa.com` (DNS, SSL/HTTPS, `APP_URL`, callbacks OAuth y URLs finales de webhooks en producción: Mercado Pago `.../api/webhooks/mercadopago` y Mercado Libre `.../api/webhooks/mercadolibre`).
2. **Workers y Scheduler continuos (`supervisord` / Cron):** en entorno Docker ya corren `laravel-queue` (`queue:work`) y `laravel-schedule` (`schedule:work`) dentro de `Dockerfile`; si se despliega en hosting compartido sin procesos permanentes, configurar `* * * * *` ejecutando `php artisan schedule:run` en `routes/console.php`.
3. **Correo transaccional vía Gmail SMTP *(Configurado y probado en desarrollo)*:** `MAIL_MAILER=smtp` activo con Contraseña de Aplicación (2FA) enviando correos de pedidos, reembolsos y actualizaciones logísticas. *(Pendiente revisar volumen en producción si excede ~500 envíos diarios).*

### Bloque D — Paquetexpress Real + Auditoría de Medidas/Pesos (Fase D)
- **Slice D1 — Cotizador Real + Pestaña en `/admin/ajustes` + UX de Checkout *(Completado — QA Aprobado — 27 dic 2026)*:** `PaquetexpressQuoteProvider`, `ShippingQuoteManager`, conmutador Simulado/Real + ambiente QA/Producción + toggle de seguro (desactivado por defecto) + probador en vivo (`POST /admin/ajustes/paquetexpress/probar-cotizacion`), regla de IVA sin doble cobro sobre el envío, origen actualizado a **`47656` (Col. Los Adobes)**, desglose de envío en resumen colapsable de `/checkout`, persistencia de cotización en sesión + borrador en `sessionStorage` con recálculo automático si cambia el carrito, y modal de retención simplificado. Ver detalle en [integracion_paquetexpress.md](integracion_paquetexpress.md). **Siguiente paso:** **Slice D3** (emisión de Carta Porte/Guía, PDF `4×6"`/carta, ZPL, cancelación y orden de recolección — **Slice D2** no requerido para cotización).
1. **Cotización universal (sin excepciones, incluye motores):** se elimina la excepción previa de ocultar motores/cofres/defensas bajo *«Cotizar por WhatsApp»*; **todos** los artículos cotizan por medidas y peso desde origen **C.P. `47656`** (Bertha Padilla Gutiérrez #2020, Col. Los Adobes, Tepatitlán de Morelos, Jalisco). Soporte pesado **`T7` (`61–9999 kg` / `0.32–99999 m³`)** confirmado en catálogo oficial; pendiente validar restricciones de zona extendida (código `42`) y emisión de guías PDF/ZPL en Slice D3.
2. **Auditoría de medidas/pesos en `/admin` *(Completado)*:** implementado en `/admin/articulos/auditoria-medidas` (`ProductDimensionsAuditService`, `DimensionsAudit.vue`, CSV UTF-8 y `dimensions_locked` en `MercadoLibreCatalogSyncService`). **Pendiente operativo del cliente:** revisar y corregir pesos reales sobre los artículos detectados (`19` sin `SELLER_PACKAGE_*` y motores/cajas con pesos bajos en `not_specified`) antes de conectar Paquetexpress en vivo.

### Bloque E — Sincronización Bidireccional Continua ML ↔ e-Commerce, Analítica Multicanal y Web como Maestro Completo (Etapas 1, 2 y 3) *(Completado — QA Aprobado)*
- **Workers y Cron en vivo (`Dockerfile` + `routes/console.php`):** `supervisord` ejecuta `laravel-queue` (`queue:work --sleep=3 --tries=3 --max-time=3600`) y `laravel-schedule` (`schedule:work`) de forma permanente. `routes/console.php` mantiene latido cada minuto, `SyncMercadoLibreIncrementalJob` **1 vez al día a las `02:00 AM` (`America/Mexico_City`)** antes del respaldo diario de las `03:00 AM` (`autoContinue: true`, `active` + `paused`) y `SyncMercadoLibreOrdersJob` cada 1 hora.
- **Carga masiva y control anti-colisión:** catálogo inicial actualizado al 100% (`10,115` publicaciones ML: `157` nuevas y `9,958` actualizadas, `0` errores). Se retiró el botón masivo de `/admin/articulos` (reemplazado por badge **«ML Automático»**) y se movió como respaldo bloqueado a `/admin/ajustes` con candado compartido (`FULL_SYNC_ACTIVE_CACHE_KEY` → `409 AUTO_SYNC_IN_PROGRESS`).
- **Webhooks oficiales de Mercado Libre (`POST /api/webhooks/mercadolibre`):**
  - URL registrada en pruebas/staging: `https://jc-autopartes.frexal.net/api/webhooks/mercadolibre` *(al pasar a producción cambiar a `https://jc-autopartes-tepa.com/api/webhooks/mercadolibre`)*.
  - Tópicos activos: `items` y `orders_v2` (`ProcessMercadoLibreWebhookJob`), con manejo tolerante de `HTTP 404` (`MercadoLibreNotFoundException`), omisión de creación de registros locales cuando ML reporta `closed` / `deleted` sin existir localmente, y reintento ante `HTTP 429` (`MercadoLibreRateLimitException`).
- **Empuje Web → ML (Maestro Web Etapas 1, 2 y 3):**
  - **Etapa 1 (edición y existencias):** `SyncProductStockToMercadoLibreJob` + `MercadoLibreProductPushService` (`MODE_FULL`, `MODE_DIMENSIONS`, `MODE_STOCK`), consolidado `15s`, tope `25/min`, comisión editable (`ml_commission_percentage`), omisión de `PUT` sin cambios y fallback automático si ML rechaza `title`, `pictures` o `available_quantity: 0` al pausar (`status: 'paused'`).
  - **Etapa 2 (fotografías Web → ML):** subida de fotos locales vía `POST /pictures/items/upload`, persistencia de `mercadolibre_picture_id` en `product_photos` para evitar re-subidas, miniaturas + botones `↑`/`↓` en `Form.vue` y envío de `pictures` en `PUT /items/{id}` solo ante cambios/reordenamientos.
  - **Etapa 3 (publicación desde cero `POST /items`):** predictor de categorías ML (`GET /sites/MLM/domain_discovery/search` + árbol local), atributos obligatorios dinámicos (`GET /categories/{id}/attributes`, incluyendo `PART_NUMBER`), soporte automático para cuentas **User Products** (`user_product_seller` → `family_name` en lugar de `title`), pausa inmediata en 2 pasos (`POST /items` + `PUT status: 'paused'`) para borradores marcados, `sale_terms` de garantía + `shipping.mode = 'me2'`, toggles globales en `/admin/ajustes` (`ml_auto_publish_new_products` activo y `ml_default_listing_type = gold_special` por defecto) y reporte detallado de errores `cause` en `/admin/articulos` y `Form.vue`.
  - **Reglas de integridad Web como Maestro:** bloqueo de eliminación en `/admin/articulos` y `ProductController::destroy()` mientras exista `mercadolibre_id`, flujo explícito de **«Desvincular de ML»** (`mercadolibre_sync_status = 'unlinked'` sin auto-republicar al guardar), e inmutabilidad de `mercadolibre_id`/`mercadolibre_permalink` en `Form.vue` y `AdminProductService::updateProduct()` una vez vinculado.
  - **Blindaje de sincronización ML (Fases 1, 2 y 3 implementadas — 18–19 dic 2026):** ver [analisis_y_plan_mejora_sincronizacion_ml.md](analisis_y_plan_mejora_sincronizacion_ml.md). Implementado: reconciliación nocturna de `published` ausentes/cerrados (`reconcileMissingPublishedListings`), `backoff` progresivo (`[15, 45, 120, 300]`) y 5 reintentos en `ProcessMercadoLibreWebhookJob`, acumulado real `active + paused` en `mercadolibre_sync_report.json`, acción **"Finalizar en ML y archivar"** (`closeListing` → `status = 'closed'` en ML + historial local en `draft`), autoresolución de atributos `fixed` + fallback `EMPTY_GTIN_REASON` al publicar, y bitácora histórica colapsable (`mercadolibre_sync_events`, retención 90 días) dentro de `Form.vue`.
- **Analítica multicanal y 10 categorías (`/admin/reportes` + tarjeta en `/admin`):** tablas `mercadolibre_orders` / `mercadolibre_order_items`, `ChannelAnalyticsService` y vista comparativa entre **Mercado Libre** (ventas brutas, `sale_fee` reales y neto) y **Tienda Web**, desglosada en las **10 categorías oficiales** con filtro por periodo y botón **Actualizar Ventas de ML**.

### Bloque F — Clientes y WhatsApp Cloud API CRM (Fase F — En Progreso)
- **Slice 1 — Directorio Unificado de Clientes (`/admin/clientes`) (Completado — QA Aprobado):**
  - Tabla `customers` y relación `customer_id` (`nullOnDelete()`) en `orders` y `mercadolibre_orders`.
  - `CustomerDirectoryService` normaliza teléfonos, consolida clientes web y compradores de Mercado Libre (`buyer.id`, `buyer.nickname`, `first_name`/`last_name` si ML los entrega; cuando ML restringe datos personales por privacidad, conserva el `nickname` y marca contacto directo vacío) y registra clientes manuales desde `OrderService`, `MercadoLibreOrdersSyncService` y `/admin/clientes`.
  - Comando `customers:backfill` ejecutado sobre datos reales (`10` pedidos web + `185` pedidos ML -> `180` clientes consolidados).
  - Interfaz Inertia (`Index.vue` / `Show.vue`) con alta manual, edición, filtros por canal, métricas de recurrencia e historial combinado de pedidos web y ML (sin borrado de registros por ahora para preservar integridad histórica y evitar re-creación automática en resync/backfill).
- **Slice 2 — Roles/Áreas Internas, Tablero por Rol y Bandeja CRM WhatsApp en Modo Simulado (Completado — QA Aprobado):**
  - Migraciones `2026_12_18_000002_add_role_and_crm_fields_to_users_table` (`role`, `area`, `is_active`, `available_for_crm`, `last_assigned_crm_at`) y `2026_12_18_000003_create_whatsapp_crm_tables` (`whatsapp_conversations`, `whatsapp_messages`).
  - Módulo `/admin/equipo` (`TeamMemberController`, `SaveTeamMemberRequest`, `Team/Index.vue`) con roles (`Administrador`, `Ventas / Mostrador`, `Almacén / Envíos`, `Soporte / Garantías`), middleware `EnsureModuleAccess` y regla operativa acordada: cualquier integrante activo (incluyendo Almacén/Envíos) con `available_for_crm = true` tiene acceso al CRM WhatsApp y reparto de ventas.
  - Bandeja CRM `/admin/crm` (`WhatsAppCrmController`, `WhatsAppCrmService`, `SimulatedWhatsAppChannel` sobre `WhatsAppChannel`, `WhatsApp/Index.vue`) con simulación de mensajes entrantes, alta/vinculación automática de clientes, ventana de 24 h, plantillas simuladas, notas internas y reparto *round-robin*.
  - Tablero `/admin` segmentado (`AdminDashboardService`, `Dashboard.vue`) y `/admin/pedidos` (`OrderController`, `Orders/Index.vue`) ocultando totales globales de ventas e inventario para roles no administradores, más etiquetas de estado en español en ficha de clientes (`Customers/Show.vue`) y CRM.
- **Mejora futura anotada para Slice 1 / Clientes (Backlog):** habilitar botón de eliminar cliente **únicamente** cuando el registro haya sido creado manualmente (`source_channel = manual`) y tenga `0` ventas/pedidos asociados (`orders_count === 0 && ml_orders_count === 0`).
- **Mejora futura anotada para Dashboard / Equipo (Backlog):** agregar atribución individual de ventas por asesor y cálculo de comisiones por venta para mostrar a cada integrante sus totales individuales de venta y comisiones ganadas en sus KPIs personales (manteniendo ocultos los totales generales de la empresa).
- **Slice 3 — Meta WhatsApp Cloud API Real + Webhooks + Auto-Respuesta Fuera de Horario *(Código Completo — QA Simulado Aprobado; QA en Vivo Pausado Temporalmente)*:**
  - Conmutador **Simulado / Meta Cloud API Real** en pestaña independiente **WhatsApp y CRM** de `/admin/ajustes` (`Settings/Index.vue`, `CompanySettingService`, `SettingController`), adaptador `MetaWhatsAppCloudChannel` + `WhatsAppChannelManager` (`config/services.php`), webhook oficial `GET`/`POST /api/webhooks/whatsapp` (`WhatsAppWebhookController` con firma `X-Hub-Signature-256`, deduplicación por `wamid` y actualización `sent` → `delivered` → `read`/`failed`), regla estricta de ventana 24 h en modo real y **horario laboral configurable con auto-respuesta de ausencia** (`last_auto_reply_at`, candado de 12 h por conversación + `{catalog_url}`).
  - *Nota operativa acordada:* al conectar el número directo en Cloud API propia deja de abrirse en la app móvil tradicional (a menos que en el futuro se contrate un BSP oficial con *Coexistencia*); por ello la operación se apoya en el CRM web, auto-respuesta de horario y alertas push en Slice 4.
- **Slice 4 — Pendiente:** **Notificaciones Push Web personalizadas por usuario (PWA / VAPID)** al asignar conversación + contador en vivo y aviso sonoro opcional en el menú lateral del panel `/admin`.
- **Pendiente inmediato del usuario/cliente:** completar configuración de WhatsApp en la app de prueba `jc-autopartes` (`1170687595677475`) desde PC (`WHATSAPP_ACCESS_TOKEN`, `WHATSAPP_PHONE_NUMBER_ID`, `WHATSAPP_BUSINESS_ACCOUNT_ID`, `WHATSAPP_APP_SECRET`, `WHATSAPP_VERIFY_TOKEN`) para QA en vivo del webhook y mensajes reales; luego definir número único definitivo y verificación Meta Business del cliente.

### Bloque G — Ajustes Visuales en Portada y Video YouTube Institucional *(Completado — QA Aprobado)*
1. **Video de YouTube en portada (`home.blade.php`) + liga editable en `/admin/ajustes`:**
   - Agregado campo `company_youtube_url` en `/admin/ajustes` (pestaña *Filosofía 2026*, `CompanySettingService::getYoutubeEmbedUrl()`, `SettingController`, `SiteSettingsSeeder`).
   - En portada (`home.blade.php`, sección `#nosotros`), si hay liga configurada se renderiza reproductor responsivo `aspect-video` **entre el distintivo `Identidad y Respaldo` y el título `Nuestra Filosofía Empresarial`** (oculto si está vacío).
2. **Misión y Visión sin iconos, títulos centrados y texto justificado (`home.blade.php`):**
   - Eliminados los iconos (`🎯` y `🚀`), títulos centrados (`text-center`) y párrafos descriptivos justificados (`text-justify`).
3. **Valores Institucionales sin numeración (`home.blade.php`):**
   - Eliminado el `<span>` de numeración (`01`–`05`) en la vista pública manteniendo compatibilidad con el JSON editable `company_values`.
