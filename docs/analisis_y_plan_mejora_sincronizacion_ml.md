# Análisis y Plan de Mejora — Sincronización Maestra Web ↔ Mercado Libre

**Fecha de elaboración:** 18 de diciembre de 2026  
**Rama de referencia:** `feat/meli-sync-real`  
**Objetivo:** Consolidar la tienda web como **sistema maestro único** (altas, ediciones, precios, existencias, medidas y bajas hacia Mercado Libre) manteniendo integridad histórica en base de datos y cero brechas frente a webhooks perdidos o rechazos de API.

---

## 1. Diagnóstico y Hallazgos Verificados en Auditoría (17–18 dic 2026)

### A. Medidas y pesos (`SELLER_PACKAGE_*` vs cálculo interno de ML)
- **Hallazgo:** En 19 de 10,187 publicaciones (ej. `BMX319-335` / `MLM2410279369`), Mercado Libre muestra en su panel de vendedor *"Medidas y peso calculados por Mercado Libre"* (`33 x 24 x 9 cm y 1.235 kg`), pero **no expone esos valores en la API** (`/items/{id}`, `shipping.dimensions`, `user-products`, `products`, `include_attributes=all`) mientras el vendedor no guarde `SELLER_PACKAGE_*`.
- **Corrección ya aplicada:**
  - Precisión de `products.weight_kg` ampliada a `decimal(8,3)` (`2026_12_17_000002_increase_weight_kg_precision_on_products_table`) para coincidir al gramo (`1.235 kg` ↔ `1235 g`), recalculando `2,296` artículos desde `marketplace_raw_items`.
  - Aclaración en `ProductDimensionsAuditService` / `DimensionsAudit.vue` (`Largo / Prof. (cm)`, limpieza de `dimensions_source_incomplete = false` al guardar y proteger).

### B. Datos comerciales y correos dinámicos
- **Hallazgo:** El teléfono anterior `33 3166 5290` (`523331665290`) y la dirección anterior no estaban en BD, sino hardcodeados en `config/business.php`, `bootstrap/cache/config.php`, los 4 `Mailable`, `HandleInertiaRequests` y vistas Blade públicas.
- **Corrección ya aplicada:** `CompanySettingService::getBusinessProfile()` centraliza todos los datos comerciales desde `site_settings` para correos, `OrderService`, Inertia, JSON-LD y vistas públicas (manteniendo únicamente las credenciales SMTP técnicas en `.env`).

### C. Ejecución programada de las 02:00 AM (hora México) y webhooks en tiempo real
- **Verificación del 18 de diciembre de 2026:**
  - `SyncMercadoLibreIncrementalJob` corrió puntualmente a las `08:00:02 UTC` (**02:00:02 AM** `America/Mexico_City`) y terminó a las `08:39:28 UTC` (**02:39:28 AM**).
  - Procesó **206 lotes** (`10,128` publicaciones: `13` nuevas y `10,115` actualizadas, **0 errores**).
  - Las `13` piezas nuevas correspondían a publicaciones **`paused` históricas** (creadas en ML entre marzo 2025 y junio 2026, sin actividad reciente para disparar webhooks) que no habían bajado en la carga inicial de noviembre (`active`). Quedaron como `draft` en la web.
  - Webhooks `ProcessMercadoLibreWebhookJob` y `SyncMercadoLibreOrdersJob` activos y sin jobs fallidos (`failed_jobs = 0`).

---

## 2. Cobertura Actual vs. Brechas Detectadas

### Lo que ya está cubierto
- **Webhooks `items` y `orders_v2`:** procesan cambios en tiempo real; si ML reporta `closed`, `deleted` o `404` sobre un producto existente, [`MercadoLibreCatalogSyncService::handleUnavailableRemoteListing`](../app/Services/MercadoLibre/MercadoLibreCatalogSyncService.php) lo conserva como historial (`status = 'draft'`, `stock = 0`, error registrado) y si no existe en BD no crea basura.
- **Empuje Web → ML:** `SyncProductToMercadoLibreJob` + `SyncProductStockToMercadoLibreJob` (`15s` debounce, `25/min`, `backoff` `[15, 45, 90]`, subida de fotos con `mercadolibre_picture_id`, publicación nueva `POST /items` con soporte `user_product_seller`).
- **Errores detallados y atributos de categoría:** `MercadoLibreClient::handleApiError()` ya concatena el detalle de `cause`, y `MercadoLibrePublishMetadataService` consulta atributos `required` / `catalog_required` de la categoría hoja.
- **Protección contra borrado accidental:** `ProductController::destroy()` bloquea eliminar registros vinculados a `mercadolibre_id`.

### Brechas reales detectadas (a resolver)

| # | Brecha detectada | Evidencia / Riesgo | Impacto en operación |
|---|---|---|---|
| **B1** | **Webhooks perdidos en publicaciones que pasan a `closed` / `404`** | La conciliación de las 2:00 AM solo barre `active` y `paused` en ML. Si un webhook de cierre falla (ej. `cURL error 6` DNS como el observado hoy a las `04:50` y `20:16 UTC`), el artículo seguiría `published` en la web. | Riesgo de vender en web una pieza ya finalizada/eliminada en ML. |
| **B2** | **Sin `backoff()` en `ProcessMercadoLibreWebhookJob`** | Tiene `$tries = 3`, pero sin espera entre reintentos. Ante un corte DNS breve (`ConnectionException`), los 3 intentos se consumen en segundos. | Pérdida innecesaria de notificaciones de stock o ventas ML. |
| **B3** | **Sin baja/cierre definitivo desde Web → ML conservando historial** | Para dar de baja un producto definitivamente hoy hay que dejarlo en `draft` (`paused` en ML) o desvincularlo (`unlinkMercadoLibre`) y borrarlo en BD (perdiendo historial y dejando viva la publicación en ML). | No hay ciclo de vida completo "Web como maestro" para bajas definitivas con historial. |
| **B4** | **Fallas `body.required_fields` al crear publicaciones nuevas (`POST /items`)** | Caso registrado hoy (`03:30:59 UTC`, `product_id: 10224`, `MLM158318`): ML rechaza cuando faltan atributos condicionales (`conditional_required`) o `EMPTY_GTIN_REASON` en categorías que exigen GTIN o motivo de ausencia. | Publicaciones nuevas quedan en web con `ML error` hasta intervención manual. |
| **B5** | **Reporte `mercadolibre_sync_report.json` reiniciado al cambiar de `active` a `paused`** | Al encadenar `remainingStatuses: ['paused']` con `scroll_id = null`, `generateDiagnosticReport()` interpreta el inicio de `paused` como corrida nueva y sobrescribe el acumulado de las `10,114` activas con `14`. | El reporte JSON visible en `/admin/ajustes` no refleja el total real de la corrida nocturna. |
| **B6** | **Sin bitácora histórica de eventos ML por producto** | `mercadolibre_sync_error` solo guarda el último mensaje. Para auditar cuándo se pausó, cerró o falló una pieza hay que revisar `laravel.log`. | Diagnóstico lento ante dudas del cliente. |

---

## 3. Plan de Mejora Priorizado

### Fase 1 — Blindaje de Sincronización y Cero Webhooks Perdidos *(Implementado y Probado — 18 dic 2026)*

1. **Reconciliación nocturna de ausentes / cerrados (`B1`) *(Completado)*:**
   - Implementado `MercadoLibreCatalogSyncService::reconcileMissingPublishedListings()` invocado al finalizar la cadena `autoContinue` de `SyncMercadoLibreIncrementalJob`.
   - Guarda de seguridad: solo ejecuta si `total_procesados_acumulados > 0` para proteger frente a caídas totales de API.
   - Consulta en lotes de 20 los `mercadolibre_id` locales con `status = 'published'` y `last_synced_at` previo a la corrida; si en ML están `closed`, `deleted` o `404`, ejecuta `handleUnavailableRemoteListing()` (`status = 'draft'`, `stock = 0`, preservando el historial).
2. **Reintentos progresivos en `ProcessMercadoLibreWebhookJob` (`B2`) *(Completado)*:**
   - Configurado `$tries = 5`, `backoff(): [15, 45, 120, 300]`, `retryUntil()` de 20 minutos y registro `warning` para `ConnectionException` antes del último intento.
3. **Acumulado real del reporte nocturno `active + paused` (`B5`) *(Completado)*:**
   - Agregadas opciones `reset_report` e `is_status_transition` en `SyncMercadoLibreIncrementalJob` y `MercadoLibreCatalogSyncService::generateDiagnosticReport()`, preservando el acumulado al pasar de `active` a `paused`.

---

### Fase 2 — Ciclo de Vida Completo Web como Maestro *(Implementado y Probado — 18 dic 2026)*

4. **Baja definitiva controlada Web → ML con preservación de historial (`B3`) *(Completado)*:**
   - Implementado `MercadoLibreProductPushService::closeListing()`, `AdminProductService::closeMercadoLibre()`, ruta `POST /admin/articulos/{product}/finalizar-ml` (`ProductController::closeMercadoLibre`) y botón **"Finalizar en ML y archivar"** en `Form.vue` con `ConfirmModal`.
   - Envía `status: 'closed'` a ML, pasa el artículo a `draft` con `stock = 0` y `mercadolibre_sync_status = 'closed'`, bloqueando auto-empujes posteriores en `dispatchOutboundMercadoLibreSync()`.
5. **Atributos requeridos / `EMPTY_GTIN_REASON` al publicar Web → ML (`B4`) *(Completado)*:**
   - `MercadoLibrePublishMetadataService::getRequiredAttributes()` ahora incluye `conditional_required` y devuelve `fixed` + `auto_default` cuando un atributo fijo tiene un único valor permitido (autoseleccionado en `Form.vue` y aplicado en `MercadoLibreProductPushService::publishNewProduct()`).
   - `MercadoLibreProductPushService::createListingWithUserProductFallback()` reintenta automáticamente agregando `EMPTY_GTIN_REASON = "El producto no tiene código registrado"` ante rechazos `gtin` / `empty_gtin_reason` / `body.required_fields`.

---

### Fase 3 — Observabilidad y Bitácora Histórica por Artículo *(Implementado y Probado — 19 dic 2026)*

6. **Tabla ligera `mercadolibre_sync_events` (`B6`) *(Completado)*:**
   - Migración `2026_12_19_000001_create_mercadolibre_sync_events_table`, modelo `MercadoLibreSyncEvent`, relación `Product::mercadolibreSyncEvents()` y servicio `MercadoLibreSyncEventService`.
   - Instrumentación en `MercadoLibreProductPushService`, `SyncProductStockToMercadoLibreJob`, `MercadoLibreCatalogSyncService` (webhooks, altas en lote y conciliación nocturna de ausentes) y `AdminProductService::unlinkMercadoLibre()`.
   - UI colapsable (`<details>` cerrado por defecto) en `Form.vue` mostrando los últimos 10 eventos con dirección, tipo, origen y fecha/hora México, más purga diaria automática (> 90 días) programada a las `03:30 AM` (`America/Mexico_City`) en `routes/console.php`.

---

## 4. Orden Recomendado de Implementación

1. **Sprint corto 1 (Riesgo operativo cero):** Puntos **1, 2 y 3** (reconciliación nocturna de `published` ausentes, `backoff` en webhooks y fix del acumulado en `mercadolibre_sync_report.json`).
2. **Sprint corto 2 (Control Web como Maestro):** Puntos **4 y 5** (baja/cierre `closed` Web → ML con historial + mejora de `EMPTY_GTIN_REASON` / validación de atributos al crear en ML).
3. **Sprint corto 3 (Auditoría visual):** Punto **6** (bitácora `mercadolibre_sync_events` en la ficha de producto).
