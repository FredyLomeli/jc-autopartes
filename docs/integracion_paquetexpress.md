# Integración API Paquetexpress — Especificación Completa y Plan (Bloque D)

**Última actualización:** 28 de diciembre de 2026 (Bloque D — Slices D1, D3 y D4 Completados — QA Aprobado)  
**Rama activa:** `feat/meli-sync-real`  
**Estado:** **Bloque D (Slices D1, D3 y D4) Completado — QA Aprobado (28 dic 2026)** (cotizador real, Carta Porte / PDF Hoja Carta, recolección mismo día `planCollDate`, cancelación, Tracking v3 con JWT RAD + job cada 2 h + toggle auto-entregado y rastreo público `/rastreo`).  
**Bitácora de acuerdos:** [registro_decisiones.md](registro_decisiones.md)  
**Estado general del proyecto:** [estado_actual_y_pendientes.md](estado_actual_y_pendientes.md)

> [!CAUTION]
> **Seguridad de credenciales:** Nunca incluir usuarios, contraseñas (en texto plano o Base64), tokens de contrato, JWT ni IDs numéricos de cliente (`billClntId`) en este documento, en el código fuente ni en Git. Todo secreto vivirá exclusivamente en variables de entorno (`.env`).  
> *Nota:* La colección Postman recibida contenía credenciales de prueba (QA); no fueron copiadas ni versionadas en ningún archivo del repositorio.

---

## 1. Contexto Actual en el Repositorio

La tienda ya cuenta con la base desacoplada para cotización de envíos (actualmente operando en modo simulado):

- **Contrato:** [`app/Contracts/ShippingQuoteProvider.php`](../app/Contracts/ShippingQuoteProvider.php) — actualmente `quote(string $destinationPostalCode, array $packages): array`.
- **Proveedor actual (simulado):** [`app/Services/Shipping/SimulatedPaquetexpressQuoteProvider.php`](../app/Services/Shipping/SimulatedPaquetexpressQuoteProvider.php), enlazado en [`app/Providers/AppServiceProvider.php`](../app/Providers/AppServiceProvider.php). Usa actualmente C.P. `47600` (se corregirá a **`47656`**).
- **Armado de paquetes:** [`app/Services/CartService.php`](../app/Services/CartService.php) (`buildShippingPackages()`), usando `weight_kg` (`decimal(8,3)`), `length_cm`, `width_cm` y `height_cm`.
- **Checkout y cálculo de IVA:** [`app/Http/Controllers/Public/CheckoutController.php`](../app/Http/Controllers/Public/CheckoutController.php) (invoca `quote()` vía `ReflectionMethod`) y [`app/Services/OrderService.php`](../app/Services/OrderService.php) (actualmente suma `+16% IVA` sobre productos tras descuento **+ envío** cuando el cliente solicita factura).
- **Auditoría previa de dimensiones:** activa en `/admin/articulos/auditoria-medidas` (`ProductDimensionsAuditService`, `dimensions_locked`). Pendiente operativo del cliente: corregir pesos reales faltantes/estimados antes de encender la cotización en vivo.

---

## 2. Ambientes y Doble Esquema de Autenticación

### Ambientes confirmados

| Ambiente | URL base | Notas |
|---|---|---|
| **QA (Pruebas)** | `https://qaglp.paquetexpress.com.mx` | Confirmada en Postman QA, Word y manual RAD. *(PDFs antiguos de InfoTrack/Cancel mencionan `http://qaglp.paquetexpress.mx:7007`, pero el Postman oficial usa HTTPS.)* |
| **Producción** | `https://cc.paquetexpress.com.mx` | Confirmada en RAD Electrónicas, InfoTrack ZPL, CancelShipment y Tracking v3. |

### Doble autenticación (muy importante — no mezclar)

1. **Auth A — Cotizador (`getQuotation`):**
   - Envía en `header.security`: `user`, `password` (propia del cotizador en texto plano), `token` (*número de contrato asignado para consumo de SW*, cadena hex de 32 caracteres) y `type: 1`.
   - **NO usa** el JWT del login RAD.
2. **Auth B — Servicios RAD (`guia`, `infotrack`, `cancelguia`, `order`) y Trazabilidad v3 (`historico`):**
   - Paso 1: `POST /RadRestFul/api/rad/loginv1/login` enviando `header.security` con `user` y **`password` codificada en Base64**.
   - Respuesta: `body.response.data.token` (JWT HS256).
   - **Regla crítica de expiración:** el JWT generado expira en **30 segundos** para ser usado (ante expiración responde `code: "500"`, `"The Token has expired..."`). El cliente HTTP debe solicitar el token justo antes de cada operación RAD/Trazabilidad (o usar caché de ~15–20 s con reintento automático si expira).

### Variables de entorno previstas (`.env` / `config/services.php`)

```env
PAQUETEXPRESS_ENV=qa
PAQUETEXPRESS_BASE_URL_QA=https://qaglp.paquetexpress.com.mx
PAQUETEXPRESS_BASE_URL_PROD=https://cc.paquetexpress.com.mx
PAQUETEXPRESS_USER=
PAQUETEXPRESS_QUOTER_PASSWORD=
PAQUETEXPRESS_QUOTER_TOKEN=
PAQUETEXPRESS_RAD_PASSWORD=
# Alternativa si se guarda ya codificada en Base64:
# PAQUETEXPRESS_RAD_PASSWORD_B64=
PAQUETEXPRESS_CLIENT_ID=
```

---

## 3. Especificación Consolidada y Catálogos Oficiales (`detalles.zip` + Postman QA)

Fuentes revisadas:
- `1_Cotizador/MC_1009_Cotizador_Rest.xls` (hojas *Modelo Canónico*, *Mensajes*, *Anexos*)
- `2_Generar envío/InfoAdicional_Complemento Carta Porte/Requerimiento Técnico de clave Producto Servicio Clientes WE.pdf`
- `2_Generar envío/Opción1_Generar guía a consumo/Especificación de API RAD Electrónicas - Paquetexpress (1).pdf` (v1.6, 02/02/2026)
- `2_Generar envío/Opción1_Generar guía a consumo/Tipos de embalaje.xls`
- `3_Impresión/URL PDF/Solicitud de Servicio y etiquetas.txt`
- `3_Impresión/ZPL/API_InfoTrack_ZPL.pdf`
- `4_Cancelaciones/Specification API CancelShipment - Paquetexpress.pdf`
- `5_Trazabilidad/APISpecification_AllEventsTrackingShipment.pdf` (v2.0 / API v3)
- `5_Trazabilidad/StatusList_Tracking v4.9.xlsx` (4 hojas: *Status*, *HNR - subcode*, *HDR - subcode*, *EXL - subcode*)
- Colección Postman `QA WS JUAN CARLOS BARBA HERNANDEZ` (7 requests)

### 3.1 Cotizador — `POST /WsQuotePaquetexpress/api/apiQuoter/v2/getQuotation`

- **Cabecera (`header`):** `security` (`user`, `password`, `type: 1`, `token`), `device` (`appName: "Customer"`, `type: "Web"`, `ip: ""`, `idDevice: ""`), `target` (`module: "QUOTER"`, `version: "1.0"`, `service: "quoter"`, `uri: "quotes"`, `event: "R"`), `output: "JSON"`, `language: null`.
- **Parámetros clave (`body.request.data`):**
  - `clientAddrOrig` / `clientAddrDest`: `zipCode` (req), `colonyName` (req en diccionario), opcionales `country`, `state`, `city`.
  - `services`:
    - `dlvyType`: **`"0"` = Ocurre**, **`"1"` = Entrega a domicilio (EAD)**.
    - `radType`: **`"0"` = No**, **`"1"` = Sí (Recolección a domicilio RAD)** — *nota oficial del manual:* para documentación en línea siempre se carga RAD.
    - `invType`: **`"N"` = Sin seguro**, **`"A"` = Cobertura amplia** (requiere `totlDeclVlue` numérico; grafía exacta sin las `a`).
    - `ackType`: **`"N"` = Sin acuse** (`"C"` Cliente, `"I"` Interno, `"X"` Extendida).
  - `quoteServices`: **`["ST"]`** para cotizar solo Standard (convenio) o `["ALL"]` (`ST`, `2D`, `DS`, `A12`, `MD`).
  - `dateTime` (opcional): formato `yyyy-MM-dd HH:mm:ss` (evalúa `onTime` respecto al `cutoffDateTime`).
  - `shipmentDetail.shipments[]`: `sequence`, `quantity`, `shpCode`, `weight`, `longShip`, `widthShip`, `highShip` (numéricos, cm y kg).
- **Anexo 1 — Catálogo `shpCode` (selección principal):**
  - `1` = Sobre, **`2` = Caja** (default recomendado para refacciones), `3` = Paquete, `4` = Bolsa, `5` = Pieza, `6` = Cubeta, `7` = Bidón, `8` = Porrón, `9` = Galón, `10` = Tambor, **`11` = Tarima**, `12` = Costal, **`14` = Palett**, **`15` = Huacal**, `16` = Termo, `22` = Reja Mede, `23` = Saco, `24` = Atado A, `25` = Lote, `26` = Rollos, `27` = Bulto, `28` = Caja A, `32` = Huacal \*, `33` = Sobre Anexo, `42` = Hielera, `50` = Valija, `60`–`63` = Embalaje PE CH/MED/GDE/EXGDE.
- **Anexo 2 — Tarifas `SlabNo` (confirma soporte pesado / LTL para motores y transmisiones):**
  - `TS`: `1 kg` (NA)
  - `T0`: `0.001–5.9999 kg` | `0–0.010999 m³`
  - `T1`: `6–10.9999 kg` | `0.011–0.023999 m³`
  - `T2`: `11–20.9999 kg` | `0.024–0.048999 m³`
  - `T3`: `21–31.5 kg` | `0.049–0.075999 m³`
  - `T4`: `31.5001–40.9999 kg` | `0.076–0.144999 m³`
  - `T5`: `41–50.9999 kg` | `0.145–0.245999 m³`
  - `T6`: `51–60.9999 kg` | `0.246–0.319999 m³`
  - **`T7`: `61–9999 kg` | `0.32–99999 m³`** *(cubre motores, transmisiones y tarimas).*
- **Desglose fiscal en respuesta (`quotations[].amount`):**
  - Ejemplo `STD-T` (`convenio: "Y"`): `shpAmnt` (`456.03`) − `discAmnt` (`0.09`) + `srvcAmnt` (`114.25`: EAD `50.15` + RAD `50.15` + Seguro `IV-PF` `13.95`) = `subTotlAmnt` (`570.19` sin IVA) + `taxAmnt` (`91.22`, IVA 16%) − `taxRetAmnt` (`18.24`, retención IVA 4% sobre flete) = **`totalAmnt` (`643.17`)**.
  - En el ejemplo, `STD-T` fue la única con `convenio: "Y"` (las opciones Express `SEG-DS`, `SEG-A12`, `SEG-2D`, `SEG-MD` costaron 3.4×–5.4× más).
  - Latencia QA observada: ~`2.5 s`.
- **Mensajes y reglas críticas (`Mensajes`, códigos `0`–`55`):**
  - `1` / `2` / `34` / `35`: Credenciales o contrato inválido.
  - `5`: Dirección origen desconfigurada (contactar ejecutivo Paquetexpress).
  - `7` / `8`: Colonia o sucursal no asignada correctamente al destino.
  - **`15`: Máximo 6 líneas de captura** en `shipments[]` → si el carrito tiene >6 líneas distintas, consolidar en ≤6 bultos.
  - `23`: Excede peso máximo permitido.
  - `27`: Para tarifa `T7`, peso y volumen no deben ser menores a `61` y `0.32` respectivamente.
  - `37`: Monto asegurado no permitido para operador logístico (zona extendida).
  - **`42`: Zona extendida NO permite tarifa `T7` ni peso ≥ 61 kg / volumen ≥ 0.32 m³** (ej. motor hacia zona extendida).
  - `43` (`INFO`): El domicilio destino es Zona Extendida (incluye costo adicional por unidad sin IVA).
  - `44` / `45`: Sin cobertura para Código Postal / Código Postal inválido.
  - **`46`: No se permite entrega Ocurre a Zona Extendida** (informar al comprador y sugerir Envío a Domicilio).

### 3.2 Generar Carta Porte / Guía — `POST /RadRestFul/api/rad/v1/guia`
- Auth: `header.security` con `user`, `type: 0`, `token` (JWT de 30 s).
- `radGuiaAddrDTOList`: `ORIGIN` y `DESTINATION` obligatorias (`REQUEST`/`FISCAL` opcionales). En el Postman QA, `addrLin3`/`addrLin4`/`addrLin5` en `DESTINATION` aceptaron `" "` apoyándose en `zipCode` (conviene poblarlos cuando el cliente los capture).
- `radSrvcItemDTOList[]`: campos numéricos como **strings**. `srvcId` según `Tipos de embalaje.xls`: **`PACKETS` (`CAJA`)**, `ENVELOP` (`SOBRE`), `TARIMA`, `PALLET`, `HUACAL`, `PAQUETE`, `PIEZA`, `BULTO`, `EMB-CAJA`, etc.
- `productIdSAT`: 8 dígitos obligatorios (en Postman QA se usa `"01010101"`; en producción conviene configurar clave SAT de autopartes en `/admin/ajustes` con override opcional por producto).
- `listSrvcItemDTO[]`: `RAD` (recolección), `EAD` (domicilio; omitir en Ocurre), `INV` (`value1` = monto asegurado MXN), `ACK` (`value1` = `X`/`C`/`I`).
- `typeSrvcId`: `"STD-T"` (default).
- `listRefs[]`: `[{ "grGuiaRefr": "{order_number}" }]`.
- Response exitoso: `data` (número de rastreo), `objectDTO` (`folioLetterPorte:...`), `additionalData` (`creditAmnt`, `subTotlAmnt`, `totalAmnt`).

### 3.3 Impresión PDF y ZPL
- **PDF (GET, parámetro `trackingNoGen` en camelCase):**
  - Etiqueta térmica 4×6": `/wsReportPaquetexpress/GenCartaPorte?trackingNoGen={trackingNumber}&measure=4x6`
  - Tamaño carta: `/wsReportPaquetexpress/GenCartaPorte?trackingNoGen={trackingNumber}`
- **ZPL (`POST /RadRestFul/api/rad/v1/infotrack`):**
  - `header.security`: `user`, `token` (JWT 30 s).
  - `claveDataAd: "getZPL"`, `valorDataAd`:
    - `0` = Solo info general sin `cadenaImpresion`.
    - `1` = Solicitud de servicio + etiquetas en `cadenaImpresion`.
    - `2` = Solo solicitud de servicio en `cadenaImpresion`.
    - `3` = Solo ZPL en etiquetas individuales.
    - `4` = Solo solicitud en `cadenaImpresion` + ZPL individual.
    - `5` = Solicitud + etiquetas en `cadenaImpresion` + ZPL individual.

### 3.4 Cancelación — `POST /RadRestFul/api/rad/v1/cancelguia`
- Auth: `header.security` con `user`, `token` (JWT 30 s).
- `body.request.data`: `["{trackingNumber}"]`.
- Solo procede mientras la guía **no** haya sido recolectada.
- Response exitoso: `data: "Cancelación exitosa"`.

### 3.5 Orden de Recolección — `POST /RadRestFul/api/rad/v1/order`
- Auth: `header.security` con `user`, `type: 0`, `token` (JWT 30 s).
- `body.request.data[0]`: `numbPack` (string), `planCollDate` (epoch ms), `hourFrom`, `hourTo`, `guiaNo` (uno o varios separados por coma), `radGuiaAddrDTOList: []`.
- Response exitoso: `data: "OR..."`.
- *Validado en QA en vivo (Slice D3):* las órdenes `OR113739913` (`JC-2026-00011`) y `OR113739914` (`JC-2026-00012`) confirmaron el formato oficial del PDF (`planCollDate` epoch ms al inicio del día y `hourFrom`/`hourTo` en ms desde medianoche en `America/Mexico_City`), pese a la variante de Postman QA.

### 3.6 Trazabilidad — `GET /ptxws/rest/api/v3/guia/historico/{rastreo}/{token}`
- Auth: token en el path `{token}`. En el Postman QA se utiliza un JWT estático dedicado (`PAQUETEXPRESS_TRACKING_TOKEN`, payload `{"iss": ...}` sin campo `exp`), distinto de `PAQUETEXPRESS_QUOTER_TOKEN` y del JWT de 30 s del login RAD (con fallback al JWT de login RAD si no se define token estático).
- Devuelve arreglo de eventos con: `fecha`, `hora`, `sucursal`, `status`, `eventoId`, `eventoDescripcion`, `eventoImagen`, `sucursalOrigen`, `sucursalDestino`, `promesa`, `ciudadDestino`, `ciudadEvento`, `guia`, `rastreo`, `referencia`, `tipoEntrega` (`ENT_EAD` / `ENT_OCU`), `fechahora` (epoch ms).
- **Catálogo `StatusList_Tracking v4.9.xlsx` (30 claves principales):**
  - Ciclo normal: `SWB` (Documentación WS), `HCP` (RAD planeada), `HCM` (Recolección realizada), `HCA` (Confirmación en almacén origen), `TRN` (En tránsito), `WHU` (Recibida en sucursal), `HTC` (En ruta EAD), `OTN` (Entrega a operador logístico), `HDC` (Entregada a domicilio), `BDL` (Entregada ocurre en sucursal).
  - Cancelaciones / ajustes: `CWB` (cancelada sin recolección), `CBK` (cancelada con recolección), `HCC` (RAD cancelada), `CBD` (cancelación entrega ocurre), `HCE` (reversión EAD), `CRT` (validación de tarifas por peso/medidas distintas), `CDG`/`CGS`/`CLS`/`DEC`/`EOP`/`ERS`/`SIN` (cancelaciones extemporáneas).
  - Excepciones / devoluciones: `BSR` (bloqueo), `NRC` (no recibida), `RGR` (retorno a origen), `RGS` (reexpedición), **`HNR`** (RAD no realizada — hoja *HNR - subcode*), **`HDR`** (devolución EAD — hoja *HDR - subcode*), **`EXL`** (excepción centralizada — hoja *EXL - subcode*).

---

## 4. Acuerdos de Negocio Confirmados (26 dic 2026)

1. **Origen oficial actualizado (reemplaza `47600`):** `Bertha Padilla Gutiérrez #2020`, Col. **`Los Adobes`**, C.P. **`47656`**, `Tepatitlán de Morelos, Jalisco`.
2. **Recolección (`radType`):** **`"1"`** (RAD — Paquetexpress pasa regularmente por los paquetes a JC Autopartes).
3. **Servicio visible en checkout:** únicamente **`Standard (STD-T)`** (`quoteServices: ["ST"]`) para mantener la tarifa de convenio y ofrecer un checkout simple con las 3 modalidades existentes: *Envío a Domicilio*, *Servicio Ocurre* o *Recoger en Tienda*.
4. **Precio final del envío (sin doble IVA ni comisión extra):** cobrar el precio final de Paquetexpress (`totalAmnt`) tal cual para asegurar que el envío siempre se cubra al 100%. Implementado en `OrderService`, `CheckoutController` y `checkout/index.blade.php` para que, al marcar *«Requiero factura (+16% IVA)»*, el `+16%` extra aplique **únicamente sobre las refacciones (tras descuento)** sin volver a gravar el envío.
5. **Seguro de mercancía (`invType`):** toggle dedicado en `/admin/ajustes` (pestaña **Envíos y Paquetexpress**), **desactivado por defecto (`0` / `N`)** para activarlo o desactivarlo según se necesite mientras confirman con Paquetexpress si cubre autopartes usadas. Incluye fallback automático ante código `37`.

---

## 5. Plan de Implementación — Slice D1 (Cotizador Real + Conmutador en `/admin/ajustes`)

> **Estado:** **Completado — QA Aprobado (27 dic 2026).** Validado en vivo contra QA `qaglp` (con/sin seguro ~$130 MXN, multi-bulto y carga pesada `T7` multi-motor, desglose en resumen colapsable, persistencia al recargar, recálculo automático al cambiar carrito y modal de retención simplificado).  
> **Migraciones:** **Ninguna** (los ajustes viven en `site_settings` y los secretos en `.env`).  
> **Validación automática ejecutada:** suite completa `291 passed (1,904 assertions)` tras cargar `.env` y suites focalizadas post-refinamiento UX (`ShippingQuoteCheckoutTest`: `5 passed, 43 assertions`).

### Archivos a crear
1. `src/app/Services/Shipping/PaquetexpressQuoteProvider.php`
   - Cliente HTTP (`Illuminate\Support\Facades\Http`) contra `/WsQuotePaquetexpress/api/apiQuoter/v2/getQuotation` con soporte `qa` / `production`.
   - Timeout de `12 s` y caché breve (`5 min`) por hash de `(ambiente, origen, destino CP/colonia, modalidad, seguro, paquetes, valor declarado)`.
   - Envía `quoteServices: ["ST"]`, `dlvyType` (`"1"` domicilio / `"0"` ocurre), `radType: "1"`, `invType` (`"A"` o `"N"` según ajuste en `/admin/ajustes`) y `totlDeclVlue` (subtotal declarado cuando `invType = "A"`).
   - Consolida automáticamente en **≤ 6 líneas** si el carrito supera 6 artículos distintos (regla de código `15`).
   - Mapeo explícito en español para códigos `1/2/34/35`, `5`, `7/8`, `15`, `23`, `27`, `37` (con fallback claro si operador logístico no admite seguro), `42` (zona extendida no admite T7/motor ≥61 kg), `43` (aviso informativo de zona extendida), `44/45` (sin cobertura / C.P. inválido) y `46` (no Ocurre en zona extendida → sugerir domicilio).
   - Devuelve `cost` (precio final `totalAmnt`), `tax_included: true`, `breakdown` (`subtotal`, `tax`, `tax_ret`, `total`, `slab_no`, `extended_zone`, `insurance_applied`, `promise_date`), `carrier: 'Paquetexpress'`, `service_id: 'STD-T'`.
2. `src/app/Services/Shipping/ShippingQuoteManager.php`
   - Implementa `ShippingQuoteProvider` y delega dinámicamente a `SimulatedPaquetexpressQuoteProvider` o `PaquetexpressQuoteProvider` según el ajuste `shipping_mode` en `CompanySettingService` (mismo patrón que `WhatsAppChannelManager`).
3. `src/tests/Feature/PaquetexpressQuoteProviderTest.php`
   - Suite con `Http::fake()` cubriendo: domicilio, ocurre, pickup, carga pesada `T7` (motor), consolidación `>6` líneas a `≤6`, códigos `42`/`43`/`46` (zona extendida), `37` (fallback seguro), `44`/`45` (sin cobertura), caché, conmutador simulado/real y cero doble IVA en checkout con factura.

### Archivos a modificar
1. `src/app/Contracts/ShippingQuoteProvider.php` — formalizar `quote(string $destinationPostalCode, array $packages, string $deliveryVariant = 'domicilio', array $options = []): array`.
2. `src/app/Services/Shipping/SimulatedPaquetexpressQuoteProvider.php` — firma compatible + origen default `47656` (`Los Adobes, Tepatitlán de Morelos, Jalisco`).
3. `src/app/Providers/AppServiceProvider.php` — enlazar `ShippingQuoteProvider` a `ShippingQuoteManager`.
4. `src/config/services.php` — agregar bloque `'paquetexpress'` leyendo solo variables `env()`.
5. `src/app/Services/CompanySettingService.php`, `src/app/Http/Controllers/Admin/SettingController.php`, `src/resources/js/Pages/Admin/Settings/Index.vue` — pestaña/sección **Envíos / Paquetexpress**:
   - Selector `Simulado` / `Paquetexpress Real`.
   - Ambiente `QA` / `Producción`.
   - C.P. y colonia de origen (default `47656` / `LOS ADOBES`).
   - Toggle **Seguro Cobertura Amplia (`invType = A`)**.
   - Estado de credenciales `.env` (sin exponer valores secretos).
   - Botón **Probar cotización QA/Real** (ej. destino `44100` / `80000` o configurable) para validar en vivo antes de activar en tienda pública.
6. `src/app/Http/Controllers/Public/CheckoutController.php`, `src/app/Services/OrderService.php`, `src/resources/views/public/checkout/index.blade.php` — eliminar `ReflectionMethod`, pasar `declared_value` y `colony_name` (si ya fue capturada), actualizar default `47600` → `47656`, y *(si se aprueba)* evitar cobrar doble `+16% IVA` sobre el envío cuando `tax_included` sea `true` al facturar.
7. Tests existentes afectados: `src/tests/Feature/ShippingQuoteCheckoutTest.php`, `src/tests/Feature/CheckoutInvoiceTaxTest.php`, `src/tests/Feature/CompanySettingServiceTest.php`.

### Comandos de verificación (después de implementar)
```bash
docker exec -u www-data -i jc-autopartes-app php artisan optimize:clear
docker exec -i jc-autopartes-app npm run build
docker exec -i jc-autopartes-app php artisan test tests/Feature/PaquetexpressQuoteProviderTest.php tests/Feature/ShippingQuoteCheckoutTest.php tests/Feature/CheckoutInvoiceTaxTest.php tests/Feature/CompanySettingServiceTest.php
```
*Seguido de prueba en vivo contra QA desde `/admin/ajustes` una vez cargadas las variables `PAQUETEXPRESS_*` en `.env` (confirmando especialmente `47656 / LOS ADOBES` y el comportamiento de `clientAddrDest.colonyName`).*

---

## 6. Roadmap Completo (Slices D1–D4)

| Slice | Alcance | Estado / Dependencia |
|---|---|---|
| **D1** | `PaquetexpressQuoteProvider` + `ShippingQuoteManager` + ajustes en `/admin/ajustes` + botón de prueba QA/Real + ajuste de doble IVA + UX de checkout | **Completado — QA Aprobado (27 dic 2026)** |
| **D2** | Consulta/validación de colonia exacta en checkout | **No requerido para cotizar** (QA aceptó cotizar por C.P. sin colonia exacta; la separación calle/número exterior se cubrirá directamente dentro de **Slice D3**). |
| **D3** | Emisión de Carta Porte / Guía (`POST /rad/v1/guia`), **PDF Hoja Carta** (`GenCartaPorte?trackingNoGen=...`), cancelación (`cancelguia`) y orden de recolección (`rad/v1/order`) desde `/admin/pedidos/{id}` + botón **Probar Login RAD** | **Completado — QA Aprobado (27 dic 2026)** *(PDF Hoja Carta, sin `4×6"` ni ZPL; candado `paid` + `ready_to_ship`, layout móvil corregido y flujo `OR...` + cancelación validados en vivo.)* |
| **D4** | Trazabilidad (`GET /ptxws/rest/api/v3/guia/historico/{rastreo}/{token}`) con mapeo de los 30 estatus de `StatusList_Tracking v4.9.xlsx`, job automático cada 2 h, toggle `auto_mark_delivered`, panel en `/admin/pedidos/{id}` y seguimiento público `/rastreo` | **Completado — QA Aprobado (28 dic 2026)** *(validado en vivo con JWT RAD en `JC-2026-00015`/`18`; sin requerir `PAQUETEXPRESS_TRACKING_TOKEN`.)* |
