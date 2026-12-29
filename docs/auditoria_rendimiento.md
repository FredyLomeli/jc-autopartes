# Auditoría de Rendimiento, Escalabilidad y Plan de Redis — JC Autopartes

**Fecha:** 29 de diciembre de 2026 (`17:05` America/Mexico_City)  
**Rama auditada:** `feat/meli-sync-real` (commit base `6102b54`)  
**Stack:** `PHP 8.5.14`, Laravel 13, MariaDB (`mysql-shared`), Nginx / Docker (`supervisord`), Vue 3 + Inertia.js 2, Blade + Alpine.js  
**Modalidad:** Diagnóstico de solo lectura y plan de remediación (ningún archivo de código, migración, `Dockerfile`, `nginx.conf` ni `.env` fue modificado).

---

## 1. Resumen Ejecutivo y Línea Base Medida en Vivo

Se perfilaron las principales consultas de los servicios públicos y administrativos contra la base de datos real en homelab (`jc-autopartes-app`), así como el estado de índices, drivers de caché/sesión/colas, PHP-FPM y Nginx.

### Volumen actual en base de datos
| Tabla | Filas | Datos | Índices | Total |
| :--- | :---: | :---: | :---: | :---: |
| `marketplace_raw_items` | `10,203` | `89.61 MB` | `1.03 MB` | **`90.64 MB`** |
| `products` | `10,202` | `43.58 MB` | `7.36 MB` | **`50.94 MB`** |
| `product_photos` | `34,656` | `8.02 MB` | `3.08 MB` | **`11.09 MB`** |
| `mercadolibre_orders` | `206` | `1.52 MB` | `0.06 MB` | `1.58 MB` |
| `mercadolibre_sync_events` | `1,528` | `0.23 MB` | `0.36 MB` | `0.59 MB` |
| `orders` | `18` | `0.05 MB` | `0.13 MB` | `0.17 MB` |
| `customers` | `202` | `0.05 MB` | `0.09 MB` | `0.14 MB` |
| `mercadolibre_order_items` | `206` | `0.06 MB` | `0.06 MB` | `0.13 MB` |
| `whatsapp_conversations` | `2` | `0.03 MB` | `0.09 MB` | `0.13 MB` |
| `whatsapp_messages` | `7` | `0.02 MB` | `0.09 MB` | `0.11 MB` |

*(Nota: `table_rows` en `information_schema` estima cifras menores en InnoDB; las cantidades de filas arriba provienen de `COUNT(*)` exacto).*

### Tiempos y consultas medidas en vivo
| Pantalla / Servicio | Tiempo total | SQL | Queries | Hallazgo principal |
| :--- | :---: | :---: | :---: | :--- |
| **Portada (`/`)** | `6.5 ms` servicio *(TTFB `166 ms`, `103 KB` / `18.7 KB` gzip)* | `2.9 ms` | 3 | Limpia; margen en memoización de ajustes |
| **Catálogo (`/refacciones`)** | `40.2 ms` tarjetas *(TTFB `187 ms`, `212.8 KB` / `25.6 KB` gzip)* | `27.5 ms` | **27** | **24 de 27 queries** son `SELECT * FROM cache` repetidos; `<select>` pesa `88.9 KB` (`547` `<option>`) |
| **Catálogo búsqueda** (`q=faro nissan`) | `89.0 ms` *(TTFB `237 ms`)* | `82.8 ms` | 3 | `LIKE '%...%'` ignora índice `FULLTEXT` (`55.7 ms` vs `26.5 ms` para los mismos `85` resultados) |
| **Ficha de producto + 4 relacionados** | `23.9 ms` | `17.0 ms` | **14** | **10 de 14 queries** son `SELECT * FROM cache` repetidos |
| **Filtros catálogo en frío** | `~97 ms` SQL | `96.8 ms` | 5 | Cacheados 15 min (`catalog_filter_options_v1`) |
| **`/admin` (Dashboard)** | `88.4 ms` *(optimizado desde `12,957.5 ms`)* | `53.2 ms` | **19** | 5 queries `cache` + `ChannelAnalytics` cargando `raw_payload` |
| **`/admin/articulos`** (sin filtro / búsqueda) | `30.5 ms` / **`100.2 ms`** | `17–82 ms` | **15–18** | **12+ queries `cache`** + mismo `LIKE` sin `FULLTEXT` |
| **`/admin/articulos/auditoria-medidas`** | **`110.2 ms`** (`45.9 + 64.3`) | `100.5 ms` | 3 | 2 *full table scans* sobre `products` (`50.94 MB`) en cada recarga |
| **`/admin/reportes`** (`30d` / `all`) | `27.8 ms` / **`55.7 ms`** | `8.9–16.6 ms` | 7 | `SELECT *` en `mercadolibre_orders` hidrata `raw_payload` JSON completo en PHP |
| **`/admin/crm`** (solo 2 chats) | `56.7 ms` | `30.1 ms` | **20–23** | **7 queries** para `$stats` + recarga duplicada del chat activo + 3 queries `cache` |
| **`/admin/pedidos`** (stats + pág. 1) | `39.1 ms` | `10.7 ms` | **9** | **5 queries** en stats + eager-load `items.product` (`SELECT * FROM products`) sin usarlo |
| **`/admin/clientes`** (stats + pág. 1) | `22.1 ms` | `12.8 ms` | 6 | 4 queries en stats + doble subconsulta correlacionada por fila |

### Configuración de runtime e infraestructura actual verificada
- **Drivers efectivos:** `CACHE_STORE=database`, `SESSION_DRIVER=database`, `QUEUE_CONNECTION=database`.
- **Redis en entorno actual:** **`phpredis` NO está instalado en `Dockerfile`** (`php -m | grep -i redis` vacío) y **`predis/predis` NO está en `composer.json`**.
- **PHP-FPM (`Dockerfile`):** `pm = dynamic`, `pm.max_children = 5`, `pm.start_servers = 2`, `pm.min_spare_servers = 1`, `pm.max_spare_servers = 3`, `pm.max_requests = 500`, `memory_limit = 256M`.
- **Nginx (`/etc/nginx/nginx.conf`):** `gzip on;` activo, pero `gzip_vary`, `gzip_proxied`, `gzip_comp_level` y `gzip_types` están **comentados** (sin Cloudflare solo comprime `text/html`).

---

## 2. Hallazgos Detallados (`REND-01` a `REND-08`)

#### `REND-01` — **[ALTO]** N+1 de consultas a la tabla `cache` en `PriceService` y `CompanySettingService`
- **Ubicación:** `app/Services/PriceService.php` (`getPromotionDetails()`, `getActivePromotionForProduct()`), `app/Services/CompanySettingService.php` (`getAll()`) y `app/Providers/AppServiceProvider.php`.
- **Problema:** Ni `PriceService` ni `CompanySettingService` están registrados como `scoped()` ni memoizan en memoria por petición HTTP. Como `CACHE_STORE=database`, cada artículo de un listado vuelve a consultar `SELECT * FROM cache` por la misma llave (`active_promotions_list_v2`). Además, `PriceService::getPromotionDetails()` llama `getUnitPrice()` y luego `getActivePromotionForProduct()` (**2 consultas a `cache` por tarjeta** = **24 queries inútiles** en `/refacciones`).
- **Remediación:**
  - Registrar `PriceService` y `CompanySettingService` como `$this->app->scoped(...)` en `AppServiceProvider::register()`.
  - Memoizar en propiedad de instancia las promociones activas y `site_settings` (limpiando la propiedad al ejecutar `clearPromotionsCache()`, `set()` o `updateMany()`).
  - En `PriceService::getPromotionDetails()`, resolver la promoción activa una sola vez y calcular `final_price` sobre ella sin re-invocar `getUnitPrice()`.
- **Impacto esperado:** Elimina **60%–85% de las queries SQL** por petición en catálogo, ficha, portada, `/admin`, `/admin/articulos` y `/admin/crm`.

#### `REND-02` — **[ALTO]** `LIKE '%token%'` ignora el índice `FULLTEXT products_search_fulltext`
- **Ubicación:** `app/Services/CatalogService.php` (`applySearchFilter()`).
- **Problema:** `products` ya tiene el índice `FULLTEXT products_search_fulltext (title, sku, part_number, vehicle_brand, vehicle_model)`, pero el buscador genera `OR col LIKE '%...%'` sobre `9` columnas por cada token (provocando 2 full scans: `COUNT(*)` + `SELECT` = **`82–100 ms`**).
- **Evidencia real:** Para `"faro nissan"`, `MATCH(title, sku, part_number, vehicle_brand, vehicle_model) AGAINST('+faro* +nissan*' IN BOOLEAN MODE)` devolvió exactamente los mismos **`85` artículos en `26.5 ms`** frente a **`55.7 ms`** con `LIKE`.
- **Remediación:** Usar pre-filtro híbrido `FULLTEXT` en MySQL/MariaDB para tokens alfanuméricos de `>= 3` caracteres que no correspondan a abreviaturas especiales ni prefijos no indexados, conservando `LIKE` como respaldo para códigos exactos/cortos, `oem_number`, `mercadolibre_id`, `side`, `position` y driver `sqlite` (PHPUnit).

#### `REND-03` — **[ALTO]** `ChannelAnalyticsService` hidrata `raw_payload` JSON completo en PHP
- **Ubicación:** `app/Services/ChannelAnalyticsService.php` (`getComparisonReport()`).
- **Problema:** Carga `SELECT *` sobre `mercadolibre_orders` (incluyendo la columna `raw_payload` de varios KB por orden) y sobre `orders` (incluyendo `metadata`), sumando todo en PHP. Con `206` órdenes hoy tarda `55.7 ms`, pero con `3,000–5,000` ventas anuales el consumo de memoria y tiempo crecerá de forma lineal tanto en `/admin/reportes` como en `/admin` (Dashboard).
- **Remediación:**
  - Proyectar estrictamente las columnas numéricas/fecha/estado necesarias (excluyendo `raw_payload` y `metadata`), o migrar la suma a consultas SQL agregadas.
  - Agregar caché corta (`2–5 min`) por periodo (`7d`, `30d`, `90d`, `month`, `all`) con invalidación explícita al sincronizar órdenes ML o al acreditar/reembolsar pedidos web.

#### `REND-04` — **[MEDIO]** Doble *full table scan* en `/admin/articulos/auditoria-medidas`
- **Ubicación:** `app/Services/ProductDimensionsAuditService.php` (`getSummaryStats()`, `buildFilteredQuery()`).
- **Problema:** Cada vez que el cliente guarda pesos o medidas, la recarga ejecuta `getSummaryStats()` (`45.9 ms`) + `getPaginatedAuditItems('suspect')` (`64.3 ms`) escaneando los `10,202` productos (`50.94 MB`) dos veces seguidas.
- **Remediación:** Cachear `getSummaryStats()` (`5 min`, invalidando al guardar en `updateDimensions()` o al terminar sync ML) y agregar un índice compuesto `(dimensions_locked, dimensions_source_incomplete, category, weight_kg)` en `products`.

#### `REND-05` — **[MEDIO]** Consultas redundantes, eager-loads innecesarios e índices faltantes
- **`/admin/pedidos` (`app/Services/AdminOrderService.php`):**
  - `getOrderStats()` lanza **5 queries** sobre `orders` → consolidar en **1 sola** `SELECT COUNT(*), SUM(CASE WHEN ...)`.
  - `getPaginatedOrders()` ejecuta `->with(['items.product'])` trayendo `SELECT * FROM products` (con `description` y `raw_attributes`) sin usar `$item->product` en `formatOrderListItem()` → cambiar a `->with(['items:id,order_id,product_title,quantity'])`.
- **`/admin/crm` (`app/Services/WhatsApp/WhatsAppCrmService.php`):**
  - `$stats` lanza **7 queries** separadas sobre `whatsapp_conversations` → consolidar en **1 sola** consulta agregada respetando el alcance `visibleQuery` (`SEG-16`).
  - Si `activeConversation` ya está en la colección `$conversations`, reutilizar la relación `customer` y `assignedUser` en vez de volver a consultarlas (baja de `20–23` queries a `~7`).
- **`/admin/clientes` (`app/Services/CustomerDirectoryService.php`):**
  - Consolidar `getDashboardStats()` e incorporar índices compuestos `(customer_id, order_status)` en `orders` y `(customer_id, status)` en `mercadolibre_orders` para acelerar `withCount`/`withSum` y el filtro `recurring`.
- **`/admin/marcas` (`app/Http/Controllers/Admin/BrandLogoController.php`):**
  - Reutilizar `CatalogService::getFilterOptions()['brands']` cacheado cuando aplique en lugar de lanzar `DISTINCT vehicle_brand` directo en cada visita.
- **`product_photos` (`34,656` filas, `app/Models/Product.php`):**
  - `primaryPhoto()` (`hasOne`) trae todas las fotos de los productos de la página (~40 filas por cada 12 productos) y descarta el resto en PHP.
  - Agregar índice compuesto `(product_id, sort_order, id)` en `product_photos` y evaluar `ofMany(['sort_order' => 'min', 'id' => 'min'])` (o relación indexada de 1 sola foto por artículo) para evitar cargar fotos extra.

#### `REND-06` — **[MEDIO]** Compresión Nginx, tamaño DOM de `/refacciones` y respaldo de `marketplace_raw_items`
- **Nginx `gzip_types`:** en `nginx.conf` (o bloque `server`), definir `gzip_vary on;`, `gzip_proxied any;`, `gzip_comp_level 5;` y `gzip_types text/plain text/css application/json application/javascript text/xml application/xml application/xml+rss text/javascript image/svg+xml;` para que JS/CSS/JSON también se compriman cuando no pasen por Cloudflare.
- **Selector de modelos en `/refacciones`:** hoy el HTML entrega `547` `<option>` estáticos (`88.9 KB` de los `212.8 KB` raw; `25.6 KB` gzipped). Poblar los modelos dinámicamente desde `modelsByBrand` con Alpine al elegir marca aligera el DOM inicial en dispositivos móviles.
- **Backups de BD:** `marketplace_raw_items` ocupa **`90.64 MB`** (~60% del peso de la BD). Comprimir los volcados diarios con `gzip` o `zstd` reduce cada respaldo a ~`10–15 MB`.

#### `REND-07` — **[ALTO — Infraestructura]** Adopción de Redis desde Pruebas hacia Producción
- **¿Debe implementarse desde pruebas (staging) antes de producción?:** **Sí, totalmente recomendado.**
  1. Hoy `phpredis` no está compilado en `Dockerfile` ni `predis/predis` está en `composer.json`: activarlo directo el día de lanzamiento en producción arriesga fallas de extensión, permisos, conexión o serialización.
  2. Cambiar `CACHE_STORE`, `SESSION_DRIVER` y `QUEUE_CONNECTION` a Redis modifica el comportamiento de **sesiones**, **`RateLimiter`/`throttle`** (`SEG-03`, `SEG-05`, `SEG-10`), **candados de sincronización ML** (`FULL_SYNC_ACTIVE_CACHE_KEY`), **auto-respuesta de WhatsApp** y **`queue:work`**. Probarlo en staging garantiza paridad real.
  3. **Importante:** Redis **NO sustituye a `REND-01`**. Aunque cada lectura a Redis tarde `<0.5 ms` frente a `~1 ms` en MariaDB, hacer `24` viajes de red por tarjeta sigue siendo desperdicio; la combinación ideal es **`REND-01` (memoización en memoria por request) + Redis (caché compartida, colas, sesiones y `throttle` fuera de MariaDB)**.
- **Arquitectura recomendada (`Dockerfile` + `docker-compose.yml` + `.env`):**
  1. **Extensión PHP (`Dockerfile`):** instalar `phpredis` (`pecl install redis && docker-php-ext-enable redis`), más rápido y con menor consumo de memoria que `predis/predis`.
  2. **Servicio Docker (`docker-compose.yml`):** añadir contenedor `redis:7-alpine` con red privada interna (sin exponer puerto `6379` al host público), `appendonly yes` (persistencia de colas ante reinicios), `--maxmemory 256mb` (ajustable en producción a `512mb–1gb`) y `--maxmemory-policy noeviction` mientras aloje colas (`queue`) y sesiones. *(Si se desea `allkeys-lru` para caché, usar una segunda instancia Redis solo para caché o mantener `noeviction` dimensionada con holgura).*
  3. **Separación lógica en `config/database.php`:**
     - `REDIS_DB=0` (`default`) para **colas y sesiones**.
     - `REDIS_CACHE_DB=1` (`cache`) para **caché y `throttle`/`RateLimiter`** (permite limpiar caché sin borrar sesiones ni jobs en cola).
     - `REDIS_PREFIX` único por aplicación (ej. `jc_autopartes_`).
  4. **Seguridad:** habilitar `--requirepass` / `REDIS_PASSWORD` en producción, sin puerto expuesto a Internet y con `healthcheck` (`redis-cli ping`).
  5. **Variables `.env` en staging/producción (no en `phpunit.xml`):**
     - `REDIS_CLIENT=phpredis`
     - `REDIS_HOST=redis` *(nombre del servicio en Docker Compose)*
     - `CACHE_STORE=redis`
     - `SESSION_DRIVER=redis`
     - `QUEUE_CONNECTION=redis`
     - `QUEUE_RETRY_AFTER` mayor al `--timeout` de `queue:work` (ej. `retry_after=180` si `--timeout=90`).
  6. **Pruebas automatizadas (`phpunit.xml`):** mantener `CACHE_STORE=array`, `SESSION_DRIVER=array` y `QUEUE_CONNECTION=sync` en PHPUnit para que los tests sigan aislados en memoria sin depender de Redis.
  7. **Migración limpia desde `database`:** drenar o esperar que terminen jobs pendientes en la tabla `jobs` antes de cambiar `QUEUE_CONNECTION=redis`, reiniciar `supervisord` (`queue:work`), y confirmar que los usuarios vuelven a iniciar sesión limpiamente si `SESSION_DRIVER` cambia a `redis`.

#### `REND-08` — **[MEDIO — Infraestructura de Producción]** Tuning de PHP-FPM y OPcache
- **Ubicación:** `Dockerfile` (`/usr/local/etc/php-fpm.d/zz-pool-tuning.conf`) y configuración de OPcache para producción.
- **Problema:** `pm.max_children = 5` puede quedarse corto cuando coincidan usuarios navegando el catálogo, webhooks de Mercado Libre / Mercado Pago / WhatsApp y el equipo operando `/admin`.
- **Remediación (según RAM del servidor dedicado de producción):**
  - Ajustar `pm.max_children` a `15–25` (estimando ~`40–60 MB` por worker PHP-FPM) con `pm.start_servers = 4`, `pm.min_spare_servers = 3`, `pm.max_spare_servers = 8` y `pm.max_requests = 500`.
  - Confirmar en producción `opcache.enable=1`, `opcache.memory_consumption=128`, `opcache.max_accelerated_files=20000` y `opcache.validate_timestamps=0` (solo en despliegue inmutable o al reiniciar FPM tras `git pull`).

---

## 3. Plan de Implementación Recomendado (3 Bloques)

| Bloque | Alcance | Riesgo | Dependencias / Notas |
| :--- | :--- | :---: | :--- |
| **Bloque Rendimiento 1** *(Quick Wins de código e índices)* | `REND-01` (`PriceService`/`CompanySettingService` `scoped` + memoización), `REND-03` (`ChannelAnalyticsService` sin `raw_payload` + caché corta), `REND-04` (caché stats auditoría + índice compuesto), `REND-05` (`AdminOrderService`, `WhatsAppCrmService`, `CustomerDirectoryService`, `BrandLogoController`, índice `product_photos`) | Bajo | 100% compatible con `database` actual **y** con Redis después; incluir pruebas PHPUnit y medir antes vs. después |
| **Bloque Rendimiento 2** *(Redis desde pruebas + Nginx/FPM)* | `REND-07` (`phpredis` en `Dockerfile`, `redis:7-alpine` en `docker-compose.yml`, `CACHE_STORE`/`SESSION_DRIVER`/`QUEUE_CONNECTION=redis`), `REND-06` (`gzip_types` + `gzip_vary` en `nginx.conf`) y `REND-08` (tuning PHP-FPM + OPcache) | Medio | Validar primero en homelab (reinicio de contenedor, colas ML, `throttle`, sesiones, webhooks) antes de llevar al servidor Docker de producción. Recordar versionar/copiar `Dockerfile`, `docker-compose.yml` y `nginx.conf` |
| **Bloque Rendimiento 3** *(Buscador y DOM público)* | `REND-02` (búsqueda híbrida `FULLTEXT` + fallback `LIKE`) y `REND-06` (selector reactivo de modelos en `/refacciones`) | Bajo–Medio | Validar equivalencia de resultados de búsqueda con consultas reales (`faro nissan`, SKUs, abreviaturas `izq`/`lh`/`vw`, años `2018`) |

---

## 4. Protocolo de Validación (Antes vs. Después)

Al ejecutar cada bloque se recomienda registrar:
1. **Benchmark SQL/ms reproducible** (mismo script sobre los `10,202` productos): latencia total, SQL ms, cantidad de queries (separando queries a `cache`) y TTFB HTTP local.
2. **Metas de referencia:**
   - Catálogo público (12 tarjetas): **`27` → `3–5` queries** (`0` queries repetidas a `cache`).
   - Ficha de producto + relacionados: **`14` → `4–5` queries**.
   - `/admin/crm` (inbox): **`20–23` → `~7` queries**.
   - `/admin/pedidos` (stats + pág. 1): **`9` → `3–4` queries** (sin `SELECT * FROM products`).
   - `/admin/articulos/auditoria-medidas`: eliminar el doble *full scan* al recargar (`110 ms` → `<55 ms` con caché caliente).
   - Búsqueda `"faro nissan"`: **`55.7 ms` → `~26 ms`** manteniendo exactamente los mismos `85` resultados.
3. **Pruebas específicas de Redis (Bloque 2):**
   - `php artisan tinker`: confirmar `Cache::store()->getStore()` es `RedisStore`, `queue.default === 'redis'`, `session.driver === 'redis'`.
   - Verificar que `php artisan cache:clear` **no** cierra sesiones activas ni borra jobs pendientes en cola (DB `1` vs DB `0`).
   - Verificar `throttle` (`SEG-03`, `SEG-10`), candado de sincronización ML y ejecución de un job real en `queue:work`.
   - Reiniciar el contenedor de Redis y confirmar que los jobs en cola sobreviven (`appendonly yes`).
4. **Suite PHPUnit completa:** `docker exec -u www-data -i jc-autopartes-app php artisan test` con **`0` fallos, `0` errores y `0` omitidas** (usando `array`/`sync` en `phpunit.xml`), más `php artisan optimize` y `queue:restart`.
