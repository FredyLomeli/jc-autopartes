# Guía para Reunión con Cliente — Cierre y Salida a Producción (Bloque C / F)

**Fecha:** 28 de diciembre de 2026  
**Propósito:** Checklist listo para llevar a la reunión con el cliente y cerrar definiciones de **Paquetexpress (SAT / corte / seguro)**, **Mercado Pago e IVA**, **WhatsApp Cloud API (Meta)**, **operación diaria** e **infraestructura**.

---

## 1. Clave SAT Recomendada (`productIdSAT` / `c_ClaveProdServCP`) para Carta Porte

> [!IMPORTANT]
> - **`01010101`** (*No existe en el catálogo*) **solo** debe usarse en ambiente de pruebas (**QA**).
> - **`25170000`** es nivel de **grupo** (termina en `0000`); el SAT y Paquetexpress en producción pueden observar o rechazar claves demasiado genéricas. Conviene usar claves de **clase / 8 dígitos**.
> - La gran mayoría de las refacciones automotrices usadas **no** se consideran material peligroso (`0`), salvo aceites/líquidos inflamables o baterías especiales.

### Opciones para acordar con el cliente y su contador

1. **Opción simple (ya disponible hoy en `/admin/ajustes`):**
   - Definir **1 sola clave predeterminada** de 8 dígitos (preguntar al contador qué clave `2517xxxx` ya usan en sus facturas CFDI de autopartes; ej. `25174800` componentes y sistemas de vehículos, o la clase que más vendan) y editarla manualmente por bulto cuando aplique.
2. **Opción recomendada (más limpia ante el SAT — asignación automática por categoría):**
   - Precargar automáticamente la clave de 8 dígitos según las **10 categorías oficiales** de `config/catalog.php` (dejándola siempre editable por bulto antes de emitir la guía):

| Categoría en JC Autopartes | Clave SAT sugerida (8 dígitos) | Descripción SAT (`c_ClaveProdServCP`) |
|---|---|---|
| **Carrocería y Colisión** | `25172200` *(o `25172600`)* | Puertas para vehículos / Acabados y revestimientos exteriores |
| **Iluminación** | `25172900` | Iluminación exterior para vehículos |
| **Interior y Seguridad** | `25174400` | Sistemas del interior de vehículos |
| **Suspensión y Dirección** | `25172000` *(dir. `25174200`)* | Componentes del sistema de suspensión |
| **Frenos** | `25171700` | Sistemas de frenado y componentes |
| **Eléctrico y Sensores** | `25173900` | Componentes eléctricos / encendido |
| **Enfriamiento y Clima (A/C)** | `25174000` | Sistema de refrigeración del motor |
| **Motores** | `26101500` | Motores *(recordar drenar fluidos y usar embalaje `HUACAL`)* |
| **Transmisiones** | `25173800` | Sistemas de tren de transmisión |
| **Partes de Motor e Inyección** | `26101700` | Accesorios y componentes de motor |

*(Siempre validar la lista final con el contador del cliente y el ejecutivo de Paquetexpress antes de activar producción).*

---

## 2. Preguntas para Cerrar en la Reunión con el Cliente

### A. Paquetexpress y Logística
1. **Clave SAT (`productIdSAT`):** ¿Usamos **1 sola clave general** en `/admin/ajustes` (¿cuál usa su contador?) o activamos la **tabla automática por las 10 categorías**?
2. **Hora de corte diaria (RAD):** Confirmado con su ejecutivo de Paquetexpress, ¿hasta qué hora permiten solicitar recolección **el mismo día** (ej. `16:00` o `17:00 hrs`)? ¿Están de acuerdo en que el sistema permita **emitir la guía a cualquier hora**, y solo bloquee la recolección *del mismo día* después de esa hora (preseleccionando el siguiente día hábil)?
3. **Seguro de cobertura amplia (`invType = A`):** En el PDF de QA confirmamos que **Zurich (Póliza `1195467`) SÍ cubre bienes usados a valor comercial** (`0%` deducible daño, `20%` robo con violencia; `\$15.00 + IVA` para `\$930.26`). ¿Lo activamos por defecto en producción o lo dejamos desactivado / opcional?
4. **Entrega automática (`HDC`/`BDL`):** El sistema revisa el rastreo cada 2 horas. Al confirmarse la entrega, ¿prefieren que **marque el pedido como Entregado automáticamente** (enviando correo al cliente) o que **solo muestre el botón verde** para confirmación manual?
5. **Credenciales y sucursal de Producción:** ¿Ya tienen usuario/contraseña de **Producción** (`cc.paquetexpress.com.mx`), `billClntId` y dirección correcta de sucursal Tepatitlán (en QA salía Guadalajara)?
6. **Impresora de etiquetas:** ¿Siguen por ahora con PDF **Hoja Carta**, o piensan adquirir impresora térmica **`4×6"` (ZPL)** pronto?

### B. Mercado Pago, Precios y Facturación
7. **Cuenta cobradora real y MSI:** ¿Qué cuenta de Mercado Pago conectarán vía OAuth en producción? ¿Activar **3 o 6 Meses Sin Intereses (MSI)** o dejar solo 1 pago sin MSI? *(Aclarar el impacto de la comisión extra de MSI).*
8. **Validación contable/PROFECO de precios sin IVA:** ¿Su contador ya dio visto bueno al esquema actual de mostrar precios **sin IVA** (`-10%` vs. ML) y sumar **`+16% IVA`** solo cuando el cliente solicita factura?

### C. WhatsApp Business y CRM
9. **Número definitivo para Cloud API:** ¿Qué número usarán para conectar a **Meta WhatsApp Cloud API**? *(Confirmar que aceptan que ese número dejará de abrirse en la app móvil tradicional; ver aviso en Sección 3).*
10. **Horario de atención y mensaje de ausencia:** Confirmar días/horas laborales oficiales y el texto exacto de auto-respuesta fuera de horario (actualmente con candado de 12 h por conversación).
11. **Asesores del equipo:** ¿Quiénes tendrán cuenta en `/admin/equipo`, con qué rol (*Ventas*, *Almacén*, *Soporte*, *Admin*) y quiénes participarán en el reparto automático (*round-robin*) del CRM?

### D. Catálogo y Operación Diaria
12. **Auditoría de pesos y medidas:** Fecha estimada para terminar de corregir los artículos pendientes en `/admin/articulos/auditoria-medidas` (sobre todo motores/transmisiones) antes de encender cotización pública en vivo.
13. **Embalaje de motores:** Confirmar si su almacén cuenta con **huacales de madera** y proceso de drenado de fluidos (requisito de la Cláusula Cuarta de Paquetexpress para motores y piezas mecánicas).
14. **Políticas, logo y video:** Confirmar si los PDFs de **Garantía Escrita**, **Aviso de Privacidad**, el **video de YouTube**, teléfonos y redes en `/admin/ajustes` ya son los definitivos.

### E. Dominio, Correo e Infraestructura
15. **Dominio `jc-autopartes-tepa.com` y alojamiento:** ¿Quién administra los DNS para apuntar al servidor de producción y emitir SSL?
16. **Correos transaccionales:** ¿Siguen al inicio con **Gmail SMTP** (tope ~500 correos/día) o prefieren configurar dominio propio `@jc-autopartes-tepa.com` (ej. Resend/Postmark/Google Workspace) con `SPF`/`DKIM`/`DMARC`?
17. **Respaldos y alertas:** ¿Dónde desean guardar copia externa de los respaldos diarios (BD + fotos) y a qué correo/WhatsApp enviar alertas si algo falla?

### F. Limpieza Previa al Arranque
18. **Pedido de prueba `JC-2026-00015` (pendiente hoy):** Cancelar/reembolsar `JC-2026-00015` (y cancelar guía QA `11168706373`) para reactivar **`CHCRU11-2124` (`MLM3998736579`)** en Mercado Libre.
19. **Reinicio de folios antes de abrir:** Confirmar si limpiamos todos los pedidos, clientes y chats de prueba para arrancar desde el folio `JC-2026-00001`.

---

## 3. Pasos para Activar Meta WhatsApp Cloud API (con Insignia / Verificación Ya Avanzada)

> [!WARNING]
> **Aclaración clave sobre la «insignia»:**  
> Tener la insignia azul de **Meta Verified** en la app móvil de WhatsApp Business **no** activa automáticamente la API ni genera un token.  
> Además, al conectar un número directamente a **WhatsApp Cloud API**, ese número **deja de funcionar en la app móvil tradicional** y se atiende únicamente desde tu panel CRM (`/admin/crm`).  
> *Recomendación:* definir si migran el número principal al CRM web o si conectan un número dedicado para atención web/API.

### Pasos en PC junto con el cliente (`business.facebook.com` y `developers.facebook.com`)

1. **Verificar estado de la empresa en Meta Business Suite (`business.facebook.com` → Configuración → Centro de seguridad):**
   - Confirmar que la empresa aparezca como **Verificada** (si la verificación de negocio ya está aprobada, facilita el acceso de producción y límites mayores de mensajes).
2. **Crear o abrir la App de Meta (`developers.facebook.com` → Mis Apps):**
   - Tipo **Negocios (Business)**, vinculada al **Portafolio Comercial** verificado de JC Autopartes.
   - *(Para pruebas previas ya existía la app `jc-autopartes`, ID `1170687595677475` — validar si la usan como base o crean la definitiva del portafolio del cliente).*
3. **Agregar el producto *WhatsApp* y registrar el número:**
   - En la sección **WhatsApp → Configuración de la API**:
     - Agregar y verificar el número definitivo por **SMS o llamada** (si estaba en la app móvil, primero debe desvincularse/eliminarse de la app para poder registrarlo en Cloud API).
     - Anotar **`Phone Number ID`** → va en `WHATSAPP_PHONE_NUMBER_ID`.
     - Anotar **`WhatsApp Business Account ID (WABA)`** → va en `WHATSAPP_BUSINESS_ACCOUNT_ID`.
4. **Configurar método de pago en Facturación (Meta Business):**
   - Ir a **Facturación y pagos → Cuentas de WhatsApp Business** y agregar tarjeta bancaria del cliente (Meta cobra directamente por conversaciones/plantillas fuera de ventana de servicio gratuita).
5. **Crear un *Usuario del Sistema* y generar Token Permanente (MUY IMPORTANTE):**
   - No usar el token temporal de 24 horas de la pantalla inicial.
   - Ir a `business.facebook.com` → **Configuración → Usuarios → Usuarios del sistema → Agregar** (rol **Administrador**, ej. `jc-crm-bot`).
   - En **Asignar activos**: darle acceso total a la **App** y a la **Cuenta de WhatsApp Business (WABA)**.
   - Clic en **Generar nuevo token**:
     - Elegir la App.
     - Vencimiento: **Nunca (`Never`)**.
     - Permisos obligatorios: **`whatsapp_business_messaging`** y **`whatsapp_business_management`**.
   - Copiar y guardar el token directamente en `.env` como **`WHATSAPP_ACCESS_TOKEN`**.
6. **Obtener el `App Secret`:**
   - En `developers.facebook.com` → **Configuración de la app → Básica** → copiar **Clave secreta de la app** → va en **`WHATSAPP_APP_SECRET`** (valida firma HMAC `X-Hub-Signature-256`).
7. **Configurar el Webhook oficial:**
   - Inventar una cadena aleatoria segura y ponerla en `.env` como **`WHATSAPP_VERIFY_TOKEN`**.
   - En **WhatsApp → Configuración → Webhook**:
     - URL de devolución de llamada:
       - Pruebas (homelab): `https://jc-autopartes.frexal.net/api/webhooks/whatsapp`
       - Producción: `https://jc-autopartes-tepa.com/api/webhooks/whatsapp`
     - Token de verificación: el mismo `WHATSAPP_VERIFY_TOKEN`.
     - Clic en **Verificar y guardar** y **suscribirse** al campo **`messages`**.
8. **Activar la App en modo «En vivo (Live)»:**
   - En **Configuración de la app → Básica**, completar **URL de Política de Privacidad** (`https://jc-autopartes-tepa.com/aviso-de-privacidad`), **Condiciones del Servicio** (`https://jc-autopartes-tepa.com/terminos-y-condiciones`), categoría e ícono.
   - Cambiar el interruptor superior de **Desarrollo → En vivo (Live)**.
   - En `/admin/ajustes` → pestaña **WhatsApp y CRM**, cambiar de *Simulado* a **Meta Cloud API (Real)** y hacer una prueba real de envío/recepción + auto-respuesta fuera de horario.
