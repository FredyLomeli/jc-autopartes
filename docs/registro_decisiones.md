# Registro Histórico de Decisiones y Acuerdos — JC Autopartes

Bitácora cronológica de preguntas resueltas, decisiones de arquitectura, reglas de negocio y acuerdos operativos del proyecto.

> **Regla:** Toda nueva decisión o aclaración de negocio tomada en conversación debe agregarse aquí con fecha/hora, contexto y motivo técnico u operativo.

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
