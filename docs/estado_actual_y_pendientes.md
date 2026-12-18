# Estado Actual del Proyecto y Pendientes — JC Autopartes

**Última actualización:** 17 de diciembre de 2026 (cierre Bloque E completo — Web → ML Etapas 1, 2 y 3; Bloque G mapeado)  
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
1. **Cotización universal (sin excepciones, incluye motores):** se elimina la excepción previa de ocultar motores/cofres/defensas bajo *«Cotizar por WhatsApp»*; **todos** los artículos cotizan por medidas y peso desde origen **C.P. `47600`** (convenio corporativo Paquetexpress en trámite de accesos Sandbox/Producción). Validar soporte **LTL / tarima (>70 kg)** en la API contratada y definir si se automatiza emisión de guías PDF.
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
- **Analítica multicanal y 10 categorías (`/admin/reportes` + tarjeta en `/admin`):** tablas `mercadolibre_orders` / `mercadolibre_order_items`, `ChannelAnalyticsService` y vista comparativa entre **Mercado Libre** (ventas brutas, `sale_fee` reales y neto) y **Tienda Web**, desglosada en las **10 categorías oficiales** con filtro por periodo y botón **Actualizar Ventas de ML**.

### Bloque F — Clientes y WhatsApp Cloud API CRM (Fase F — Confirmado Activo)
- `/admin/clientes` sigue como vista *«Próximamente»* (`PlaceholderModuleController`).
- `WhatsAppChannel` es solo interfaz; este módulo **no se pospone** y queda activo en el roadmap para implementar Meta Cloud API oficial, bandeja/mini CRM de conversaciones, reparto configurable y roles/áreas.
- **Pendiente inmediato del cliente:** confirmar el número único definitivo para el CRM (tentativamente WhatsApp Línea 1) e iniciar la verificación de Meta Business + aprobación de plantillas.

### Bloque G — Ajustes Visuales en Portada y Video YouTube Institucional *(Alineado con cliente — Pendiente de programar)*
1. **Video de YouTube en portada (`home.blade.php`) + liga editable en `/admin/ajustes`:**
   - Agregar un campo simple (1 sola liga opcional de YouTube, p. ej. `company_youtube_url`) en Datos de la Empresa (`/admin/ajustes`, `CompanySettingService` / `SettingController`), sin programación por fechas.
   - En la portada (`home.blade.php`, sección `#nosotros`), si hay una liga configurada, renderizar el reproductor embebido **justo entre el distintivo `IDENTIDAD Y RESPALDO` y el título `Nuestra Filosofía Empresarial`**. Si el campo está vacío, no se muestra bloque de video.
2. **Misión y Visión sin iconos, títulos centrados y texto justificado (`home.blade.php`):**
   - Eliminar los iconos (`🎯` y `🚀`) de las tarjetas de **Nuestra Misión** y **Nuestra Visión**.
   - Centrar los títulos (`Nuestra Misión` y `Nuestra Visión` con `text-center`) y aplicar alineación justificada (`text-justify`) a los párrafos descriptivos de ambas tarjetas.
3. **Valores Institucionales sin numeración (`home.blade.php`):**
   - Eliminar en la vista pública el `<span>` que renderiza `$val['num']` (`01`–`05` / `•` de respaldo) encima de cada valor, dejando únicamente el título y la descripción.
   - El campo `company_values` (JSON con llaves `num`, `title`, `desc` editable desde `/admin/ajustes` → *Filosofía 2026*) se mantiene compatible sin requerir migración de datos.
