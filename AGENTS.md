# AGENTS.md — Libro Contable PHP

Documentación técnica para IAs/LLMs que trabajen con este proyecto.
Actualizado: 2026-03-06 (v1.5)
**CRÍTICO: NUNCA usar UTF-16. Todos los archivos DEBEN ser UTF-8 sin BOM (charset=utf-8).**
**IMPORTANTE: Todos los archivos DEBEN guardarse en UTF-8 sin BOM (Nunca UTF-16).**

---

## ¿Qué es esta app?

Aplicación web PHP para gestión contable de autónomos españoles. Permite emitir facturas, registrar gastos, gestionar clientes/proveedores y generar libros contables y resúmenes fiscales (Modelos 303 y 130).

- **Stack:** PHP 8.5, MariaDB 10.11.15, Bootstrap 5.3, Tom Select, Bootstrap Icons
- **Hosting:** Diseñada para WebEmpresa (Apache + mod_rewrite)
- **URL producción:** `https://contable.nelsongil.com/`
- **BD producción:** `nelsongi_contable` en `localhost`

---

## Arquitectura

```
Petición HTTP
    ↓
.htaccess (bloquea /config/, install.php, archivos .sql/.log)
    ↓
[página].php → require_once includes/header.php
                    ↓
               auth.php      → verifica $_SESSION['usuario_id'], redirige a /login.php
                    ↓
               functions.php → incluye config/database.php (getDB, helpers)
                    ↓
               [HTML sidebar + layout]
    ↓
[lógica de negocio + HTML de la página]
    ↓
require_once includes/footer.php (cierra </body></html>)
```

### Excepción al flujo estándar
- `login.php` — standalone, no usa header.php. Tiene su propio session_start().
- `facturas/ver.php?pdf=1` — renderiza HTML sin sidebar para imprimir/PDF. Tiene su propio session_start() al inicio.
- `libros/exportar.php?download=1` — envía CSV directamente sin header.php. Tiene su propio session_start() al inicio.
- `install.php` — standalone multi-paso. Se bloquea si existe `config/.installed`.

---

## Base de datos

### Tablas

| Tabla | Descripción |
|-------|-------------|
| `clientes` | Clientes de la empresa (nombre, NIF, dirección, etc.) |
| `proveedores` | Proveedores (misma estructura que clientes) |
| `facturas_emitidas` | Facturas de venta. Incluye base, IVA, IRPF, estado, trimestre |
| `facturas_emitidas_lineas` | Líneas de cada factura emitida (N:1 con facturas_emitidas) |
| `facturas_recibidas` | Facturas de compra/gasto. Incluye base, IVA, IRPF, trimestre, año fiscal y origen |
| `facturas_recibidas_lineas` | Líneas detalladas de cada factura recibida (N:1 con facturas_recibidas) |
| `numeracion` | Secuencia de numeración de facturas por año |
| `configuracion` | Pares clave-valor para ajustes en runtime (tema, empresa, factura, IA…) |
| `usuarios` | Usuarios de acceso (username, password BCrypt, ultimo_acceso) |
| `empleados` | Empleados (módulo opcional). nombre, NIF, puesto, salario, IRPF% |
| `retenciones_empleados` | Retenciones IRPF mensuales. UNIQUE (empleado_id, anio, mes) |
| `ia_uso` | Registro de uso del escaneo con IA (latencia, tokens, estado, usuario) |
| `verifactu_registros` | Libro append-only de registros Veri*Factu (alta, anulación, rectificación) |
| `verifactu_eventos` | Libro append-only de eventos del sistema Veri*Factu |
| `verifactu_secuencia` | Fila única con la última huella y el último registro de la cadena |

### Convenciones de BD
- Todos los campos monetarios son `DECIMAL(12,2)`
- El campo `trimestre` se calcula al guardar con la función PHP `trimestre(fecha)`
- En `facturas_recibidas`, `trimestre_manual` indica el trimestre asignado (NULL = natural) y `anio_fiscal` el año efectivo (NULL = año de la fecha). **Los informes de compras deben usar `COALESCE(anio_fiscal, YEAR(fecha))` y `COALESCE(trimestre_manual, trimestre)`**, no el año/trimestre natural directamente.
- `facturas_recibidas.origen` puede ser `manual`, `pdf` o `ia`; `confianza` y `modelo_ia` guardan metadatos del escaneo.
- `facturas_emitidas.estado`: ENUM `borrador | emitida | pagada | cancelada` (por defecto `borrador`)
- `facturas_emitidas.numero` es **NULL mientras es borrador**; se asigna al emitir. Un borrador no computa en libros, modelos ni exportaciones: cualquier consulta agregada de ventas debe filtrar `estado <> 'borrador'`.
- `facturas_emitidas.tipo_factura` (`normal | rectificativa | proforma`), `rectifica_a` (id de la original), `motivo_rectificacion` y `proforma_origen_id` describen las rectificativas por diferencias y las proformas. La original conserva su número y su periodo; la rectificativa lleva su propio número y el delta.
- Una **proforma** es un documento no fiscal: usa la serie `numeracion_proforma` (prefijo configurable, por defecto `P202600001`), no computa en libros ni modelos y se convierte en un borrador normal. Al excluir documentos no fiscales hay que filtrar `estado <> 'borrador'` **y** `tipo_factura <> 'proforma'`.
- Las facturas emitidas solo son editables mientras son borrador. Una factura emitida se corrige con una rectificativa o se anula (`cancelada`, conservando el número). Las proformas no convertidas también se pueden editar o eliminar.
- Las facturas emitidas copian `cliente_nombre`, `cliente_nif` y la dirección fiscal (`cliente_direccion`, `cliente_cp`, `cliente_ciudad`, `cliente_provincia`) en el momento de emisión (desnormalización intencional para histórico). El PDF debe usar ese snapshot, no el cliente actual.
- Los registros de clientes/proveedores nunca se borran físicamente — se desactivan (`activo=0`)

### Schema
Ver `config/install.sql` para el DDL completo.

---

## Funciones clave (`includes/functions.php`)

| Función | Qué hace |
|---------|----------|
| `getDB()` | Singleton PDO con `ERRMODE_EXCEPTION` y `FETCH_ASSOC` |
| `e(string)` | `htmlspecialchars()` seguro para output en HTML |
| `post(key)` / `get(key)` | Acceso seguro a `$_POST` / `$_GET` con trim |
| `money(float)` | Formatea a `1.234,56 €` |
| `moneyInput(float)` | Formatea a `1234.56` para inputs numéricos |
| `trimestre(fecha)` | Devuelve 1-4 para una fecha dada |
| `siguienteNumeroFactura()` | Genera el siguiente `F{AÑO}{NNNN}` con UPDATE atómico en tabla `numeracion` vía `LAST_INSERT_ID(ultimo+1)` — sin race condition |
| `getClientes()` / `getCliente(id)` | Leer clientes |
| `getProveedores()` / `getProveedor(id)` | Leer proveedores |
| `getFacturasEmitidas(anio, trim, incluirBorradores=false)` | Lista facturas con JOIN a clientes. Por defecto excluye borradores; pasar `true` solo en el listado de facturas |
| `getFacturaEmitida(id)` | Una factura con JOIN a clientes |
| `getLineasFactura(facturaId)` | Líneas de una factura emitida |
| `emitirFactura(id)` | Emite un borrador: revalida trimestre abierto, asigna número definitivo, marca `emitida_en` y audita. Con `FOR UPDATE` |
| `eliminarBorrador(id)` | Borra físicamente un borrador y sus líneas (CASCADE). Solo si sigue siendo borrador |
| `siguienteNumeroProforma()` | Genera el siguiente número de la serie de proformas (`P202600001`) con secuencia propia |
| `convertirProformaEnBorrador(id)` | Copia una proforma a un borrador normal (datos y líneas) y la vincula con `proforma_origen_id` |
| `getFacturaDeProforma(id)` | Factura creada desde una proforma, o `false` si aún no se convirtió |
| `eliminarProforma(id)` | Borra una proforma no convertida y sus líneas |
| `getRectificativasDe(facturaId)` | Rectificativas que corrigen una factura, en orden cronológico |
| `getFacturasRecibidas(anio, trim)` | Lista compras con JOIN a proveedores. Filtra por año fiscal y trimestre efectivos |
| `getLineasFacturaRecibida(facturaId)` | Líneas de una factura recibida |
| `guardarLineasFacturaRecibida(facturaId, lineas)` | Reemplaza las líneas de una factura recibida |
| `resumenTrimestral(anio, trim)` | Devuelve array con ventas_base, compras_base, iva_resultado, rendimiento, etc. Usa año fiscal y trimestre efectivos en compras |
| `getEmpleados(soloActivos)` | Lista empleados activos (o todos) |
| `getEmpleado(id)` | Un empleado por ID |
| `resumenModelo111(anio, trim)` | Perceptores, base y retenciones IRPF del trimestre |
| `generateSQLDump()` | Genera volcado SQL completo de la BD (usado en backup y updater) |
| `getThemeCSS()` | Devuelve `<style>` con variables `:root` personalizadas desde configuracion |
| `flash(msg, type)` | Guarda mensaje en `$_SESSION['flash']` |
| `showFlash()` | Consume y renderiza el flash como alerta Bootstrap |
| `redirect(url)` | Header Location + exit |

---

## Autenticación

- `includes/auth.php` se incluye desde `header.php`
- Verifica `$_SESSION['usuario_id']`; si no existe → `header('Location: /login.php?redirect=...')`
- Logout vía `?logout=1` en cualquier página (maneja `auth.php`)
- Las contraseñas se guardan con `password_hash(..., PASSWORD_BCRYPT)` y se verifican con `password_verify()`
- **Sesión:** `session_start()` se llama en `auth.php` si no está iniciada

---

## Numeración de facturas

Formato: `F{AÑO}{NNNN}` — Ej: `F20260001`

`siguienteNumeroFactura()` usa la tabla `numeracion` con doble operación atómica:
1. `INSERT IGNORE INTO numeracion (anio, ultimo) VALUES (?, inicio)` — crea la fila si no existe,
   inicializando `ultimo` a `factura_proximo - 1` para compatibilidad con instalaciones existentes.
2. `UPDATE numeracion SET ultimo = LAST_INSERT_ID(ultimo + 1) WHERE anio = ?` — incremento atómico;
   `LAST_INSERT_ID(expr)` fija el valor de retorno a nivel de conexión, sin race condition.
3. `SELECT LAST_INSERT_ID()` — lee el valor exacto que se asignó en este UPDATE (scoped a conexión).

El prefijo, año y dígitos siguen configurándose desde la tabla `configuracion` (claves `factura_prefijo`,
`factura_usa_anio`, `factura_digitos`). La clave `factura_proximo` se mantiene en `configuracion` solo
para leer el valor inicial en instalaciones ya existentes; ya no se escribe desde el código.

---

## Cálculo de importes

```
base_imponible = Σ(cantidad × precio) de cada línea
cuota_iva      = round(base × pct_iva / 100, 2)
cuota_irpf     = round(base × pct_irpf / 100, 2)
total          = base + cuota_iva
liquido        = total - cuota_irpf
trimestre      = ceil(mes / 3)
```

El cálculo se hace en PHP al guardar Y en JavaScript en tiempo real en el formulario.

---

## Frontend

- **Bootstrap 5.3** (CDN) — layout responsivo, cards, badges, tablas
- **Bootstrap Icons 1.11** (CDN) — iconos
- **Tom Select 2.3** (CDN) — select con búsqueda en clientes/proveedores
- **Inter** (Google Fonts) — tipografía principal
- **CSS custom** en `includes/header.php` (inline en `<style>`) — paleta verde/dorado, sidebar, KPIs
- **No hay bundler** — todo es PHP tradicional con HTML inline

### Paleta de colores
```css
--verde:   #1A2E2A  /* Verde oscuro — sidebar, headers */
--verde-m: #2D5245  /* Verde medio — hover */
--verde-a: #3E7B64  /* Verde claro — botón primary */
--gold:    #C9A84C  /* Dorado — acento, botón gold */
--bg:      #F4F7F5  /* Fondo general */
```

---

## Convenciones de código

- **PHP:** Sin framework. Todo procedural. Funciones helpers en `functions.php`.
- **SQL:** PDO con prepared statements en todas las queries con parámetros de usuario.
- **Output:** Siempre usar `e()` (alias de `htmlspecialchars`) al imprimir datos de BD en HTML.
- **Redirects:** Siempre usar `redirect()` (que hace `exit`) en lugar de `header()` directo.
- **Mensajes de éxito/error:** Usar `flash()` + `redirect()` tras formularios POST (PRG pattern).
- **$pageTitle:** Debe asignarse *antes* de `require_once header.php` para que aparezca en `<title>`.
 
 ---
 
 ## Reglas de trabajo para IAs
 
 ### Antes de tocar cualquier archivo:
 1. Leer `CONVENTIONS.md` para respetar el estilo del proyecto.
 2. Leer `SECURITY.md` para no introducir vulnerabilidades.
 3. Si modificas la base de datos, leer `DATABASE.md` y crear una migración SQL si el esquema cambia.
 
 ### Al crear archivos nuevos PHP con formulario:
 - **SIEMPRE:** `session_start()` → `require functions.php` → procesar `POST` → `redirect` si éxito → **LUEGO** incluir `header.php` → HTML.
 - **NUNCA** incluir `header.php` antes de haber procesado completamente el `POST`.
 
 ### Al añadir funcionalidades:
 - Reutilizar funciones existentes en `functions.php`.
 - Si una funcionalidad se repite en más de dos sitios, debe moverse a una función en `functions.php`.
 - No duplicar lógica de cálculo de impuestos (IVA/IRPF) que ya está centralizada.
 
 ### Al corregir bugs:
 - No cambiar nombres de variables o funciones sin actualizar TODAS las referencias en el proyecto.
 - No alterar la estructura de tablas sin crear una migración documentada.
 - Actualizar `CHANGELOG.md` con cada corrección o mejora.
 
 ### Lo que NUNCA debes hacer:
 - Subir credenciales o el archivo `config/database.php` al repositorio.
 - Hacer `echo` de variables externas (`$_GET`, `$_POST`) sin usar la función `e()`.
 - Alterar el flujo de autenticación centralizado en `auth.php`.
 - Cambiar el formato de numeración de facturas sin planificar la migración de las existentes.
 - Hardcodear colores CSS fuera de las variables `:root`.
 
 ---
 
 ## Instalador (`install.php`)

Wizard de 4 pasos:
1. **Bienvenida** — comprueba requisitos PHP
2. **BD** — datos de conexión, verifica conexión MySQL
3. **Empresa + admin** — datos de empresa y usuario administrador
4. **Instalar** — crea BD, ejecuta `install.sql`, crea tabla `usuarios`, guarda `config/database.php`, genera `.htaccess`, crea `config/.installed`

Se bloquea mientras exista `config/.installed`. Para reinstalar: borrar ese archivo vía FTP.

### Notas importantes del instalador
- Ejecuta el SQL de `install.sql` filtrando las sentencias `SET` (NAMES, FOREIGN_KEY_CHECKS) para evitar errores de contexto
- Genera `config/database.php` con `chmod 600`
- Genera `.htaccess` con bloqueo de `/config/`, `install.php`, y archivos `.sql/.log/.md`

---

## Módulo Empleados (opcional, v1.4+)

Activable desde `ajustes/empleados.php` → guarda `setConfig('modulo_empleados', true)`.

- **`empleados/index.php`** — lista con toggle activo/inactivo
- **`empleados/nuevo.php`** — crear/editar empleado (`?id=N` para editar)
- **`empleados/retenciones.php`** — registro mensual de salario + IRPF retenido por empleado
- **`empleados/modelo111.php`** — resumen trimestral para declaración Mod. 111

Cuando el módulo está inactivo, el sidebar oculta la sección entera (`getConfig('modulo_empleados')`).

---

## Importación PDF de facturas de compra (v1.2+)

`compras/importar_pdf.php` — endpoint AJAX POST que recibe un archivo PDF y devuelve JSON con datos extraídos.

- Librería: `smalot/pdfparser` en `vendor/pdfparser/` (vendored, sin Composer)
- Uso: `$parser->parseFile($tmpFile)->getText()` → texto plano
- Extrae: NIF/CIF, número, fecha, base, IVA%, cuota IVA, total, nombre proveedor
- Busca el proveedor en BD por NIF, luego por nombre LIKE
- Responde JSON con campo `confianza` (alta/media/baja) por cada dato

El formulario `compras/nueva.php` tiene un panel drag & drop que llama al endpoint y auto-rellena los campos.
El panel actual usa el escaneo con IA (ver siguiente sección); este endpoint se mantiene por compatibilidad.

---

## Escaneo de facturas de compra con IA (v2.1.x)

Flujo móvil para dar de alta facturas de compra desde una foto o un PDF.

- **UI:** panel "Escanear o importar factura" en `compras/nueva.php` (solo facturas nuevas).
  Cámara (`accept="image/*" capture="environment"`), subida de imagen/PDF, compresión en canvas
  (máx. 2000 px, JPEG 0.82), vista previa y fases reales de subida/análisis.
- **PDF:** primera página renderizada en el navegador con `vendor/pdfjs/` (local, sin CDN).
- **Endpoint:** `compras/analizar_ia.php` (POST multipart `documento` + `csrf_token`).
  Requiere sesión (admin o colaborador), CSRF, límite de 30 análisis/hora por usuario y máx. 10 MB.
  No guarda el documento: lee el temporal de PHP y lo descarta.
- **IA:** `includes/ia.php` llama a Ollama Cloud (`https://ollama.com/api/chat`) con el modelo
  configurado. Prompt específico para facturas de compra: proveedor emisor, NIF, número, fecha,
  base, IVA, IRPF, total y líneas. Normaliza importes/fechas, valida cuadres y calcula confianza.
- **Revisión:** el resultado rellena el formulario normal (no guarda directamente). El usuario
  revisa, corrige y guarda con el flujo de compras (trimestres, categorías, deducibilidad, auditoría).
  Si el proveedor no existe, se abre el modal de proveedor pre-rellenado.
- **Líneas:** se guardan en `facturas_recibidas_lineas`.
- **Duplicados:** busca por proveedor + número y, como respaldo, por número + fecha + total.
- **Ajustes:** `ajustes/ia.php` (solo admin): URL, modelo con visión, API key cifrada
  AES-256-GCM (derivada de `SECRET_KEY`), prueba de conexión y recarga de modelos.
- **Trimestre:** al escanear, si la factura no es del trimestre activo (hoy), se pregunta si
  mantenerla en su trimestre natural, asignarla al trimestre activo o elegir otro. Si el natural
  está cerrado o no disponible, no se permite; se asigna al activo o a otro trimestre abierto.
  La asignación cruzada de año usa `anio_fiscal`.
- **Seguridad:** la API key nunca llega al navegador; los logs no guardan imagen ni respuesta cruda.

---

## Veri*Factu (v2.1.x+)

Sistema de facturación conforme al RD 1007/2023 en modalidad **no verificable**:
los registros se conservan y se ponen a disposición de la AEAT, sin envío en tiempo real.

- `includes/verifactu.php` — huella SHA-256, canonicalización, secuencia y datos de entrada.
- `includes/verifactu_xml.php` — XML oficial `RegistroAlta`/`RegistroAnulacion` y funciones
  `verifactuRegistrarAlta()` / `verifactuRegistrarAnulacion()`.
- `includes/verifactu_qr.php` — payload del QR y `verifactuQrSvg()`; usa `vendor/qr/`.
- `emitirFactura()` crea el registro de alta dentro de la misma transacción que la emisión.
  Si la huella o el XML fallan, la factura no se emite ni consume número.
- La anulación y la rectificación también generan su registro antes del commit.
- La huella se calcula con los campos y el orden de la especificación v0.1.2; los vectores
  oficiales están en `tests/VerifactuHuellaTest.php`. El XML se valida contra el XSD oficial
  en `tests/VerifactuRegistroTest.php`.
- La cadena es **global**, no por factura: `verifactu_secuencia.ultimo_registro_id` indica el
  registro anterior para `<Encadenamiento>`. La anulación de una factura encadena con el
  último registro del sistema, no con el alta de esa factura.
- Facturas emitidas: `huella` y `registro_alta_id` quedan sellados al emitir. El trigger
  `trg_facturas_emitidas_datos_fiscales` impide modificar datos fiscales y volver a
  `borrador`; `trg_facturas_emitidas_no_delete` impide borrarlas. Borradores y proformas
  siguen editables.
- La emisión se hace desde `facturas/nueva.php` y desde `emitirFactura()`; ambos caminos
  generan el registro. Cualquier flujo nuevo que ponga `estado='emitida'` debe sellar
  `huella` y `registro_alta_id` en el mismo `UPDATE`.
- La rectificación bloquea la factura original con `FOR UPDATE` y rechaza una segunda
  rectificativa viva; la anulación rechaza facturas con rectificativa.
- El QR se muestra en el PDF de facturas fiscales (no en borradores ni proformas). El entorno
  se lee de `VERIFACTU_ENTORNO` (`pruebas`/`produccion`) en `%LOCALAPPDATA%\Contable\.env`;
  si no existe, se usa producción.
- **Exportación** (`includes/verifactu_export.php`): empaqueta un ZIP con un XML por registro
  (`RegistroAlta`/`RegistroAnulacion`) y los `RegFactuSistemaFacturacion` de
  `SuministroLR.xsd` en lotes de 1.000. La UI es `libros/verifactu_export.php` +
  `libros/verifactu_export_process.php` (solo admin). Incluye altas, anulaciones y
  rectificaciones.
- **Firma XAdES** (`includes/verifactu_firma.php`): firma cada registro de forma individual
  con XAdES Enveloped y la política de la AGE. La firma va sobre `RegistroAlta`/
  `RegistroAnulacion`, nunca sobre el sobre. El certificado se lee de
  `VERIFACTU_CERT_PATH`/`VERIFACTU_CERT_PASS`; si no hay, la exportación sale sin firmar y
  el LEEME lo indica. Es configuración, no código: al renovar el FNMT solo se sustituye el
  `.p12` y la contraseña. `vendor/xmlseclibs/` (BSD-3) hace la parte XMLDSig; el perfil
  XAdES (política, SigningCertificate, DataObjectFormat) se construye en PHP.
- **Eventos** (`includes/verifactu_eventos.php`): la exportación registra y firma el evento
  `08` (`ExportacionRegFacturacionPeriodo`). La cadena de eventos es independiente de la de
  facturas (`verifactu_secuencia.ultima_huella_evento`). El evento exige certificado; sin él
  no se registra. La huella usa la cadena propia de la especificación v0.1.2 (dos `NIF`:
  sistema y obligado).
- **Validación de contenido** (`verifactuValidarDestinatario` en `includes/verifactu.php`):
  una factura no simplificada exige NIF de 9 caracteres y dirección, CP, ciudad y provincia
  del destinatario. Se aplica al emitir (`nueva.php` y `emitirFactura()`) y al rectificar.
  Los borradores siguen guardándose incompletos. Las facturas simplificadas para
  particulares sin NIF **no** están implementadas.
- La firma y los eventos están probados con certificado autofirmado; firmar en producción y
  validar contra la AEAT exige renovar el FNMT (el actual caducó el 15/03/2025).

## Exportación AEAT — Libros Registro (v1.7+)

Genera los Libros Registro de Facturas Expedidas y Recibidas en formato CSV según Orden HAC/773/2019.

- **Página:** `libros/exportacion_aeat.php` — filtro por año y trimestre, contadores, botones de descarga
- **Generador:** `libros/exportacion_aeat_process.php` — standalone (sin header.php), parámetros GET: `tipo`, `anio`, `trimestre`
- **Formato:** CSV separado por `;`, UTF-8 con BOM, fechas `DD/MM/AAAA`, decimales con coma (`1.234,56`)
- **`categorias_gasto.codigo_aeat`:** columna VARCHAR(3) que mapea cada categoría a un código AEAT G01-G39.
  El proceso usa `COALESCE(cg.codigo_aeat, 'G16')` — fallback G16 si la factura no tiene categoría.

### Deuda técnica conocida (exportación AEAT)

| Campo | Valor actual | Cuándo cambiar |
|---|---|---|
| `tipo_factura` | `F1` para normales y `R1` para rectificativas (`facturas_emitidas.tipo_factura`) | Si se necesitan otros códigos AEAT de rectificación (R2-R5) |
| `concepto_ingreso` | Hardcodeado `I01` | Si se necesita soportar regímenes distintos a estimación directa IRPF |
| Nº recepción recibidas | `id` de la tabla | Correlativo único, cumple requisito AEAT; no requiere cambio |

---

## Sistema de Backup (v1.3+)

- **Manual:** `ajustes/backup.php` → botón que llama `ajustes/backup_process.php` vía AJAX
- **Automático:** Toggle en `ajustes/backup.php`, config key `backup_auto` (bool). Si activo, `backup_process.php` genera backup periódico
- **Función central:** `generateSQLDump()` en `functions.php` — genera SQL completo incluyendo `INSERT IGNORE` de datos de empresa desde constantes PHP
- **Almacenamiento:** `backups/backup_YYYYMMDD_HHiiss.sql` (rotación configurable)
- **Protección:** Carpeta `backups/` bloqueada por `.htaccess`

---

## Auto-updater (v1.3+)

- **Detección:** `includes/updater.php` → `checkForUpdates()` — consulta GitHub API una vez cada 24h
- **Cache:** `getConfig('last_update_check')` guarda timestamp. Bypass: `?force_check=1` en updater.php
- **UI:** `ajustes/updater.php` — muestra versión disponible, notas y botón de actualización
- **Proceso:** `ajustes/update_process.php` — 5 pasos AJAX: `backup → download → prepare → install → finalize`
- **ZIP:** GitHub genera automáticamente el zipball del tag. El paso `install` usa `rcopy_recursive()` respetando exclusiones (database.php, .htaccess, backups/, assets/logo.png…)
- **Migraciones:** El paso `install` ejecuta automáticamente todos los `.sql` de `config/migrations/`
- **Versión:** El paso `finalize` actualiza `APP_VERSION` en `config/database.php`

---

## Confirmaciones (bsConfirm, v1.5+)

Ningún `confirm()` ni `alert()` del navegador. Todo usa `bsConfirm()` definida en `includes/footer.php`:

```js
// Directo
bsConfirm('¿Eliminar?', () => { location.href = '/ruta/?id=1&accion=eliminar'; });

// En enlaces (automático vía event delegation)
<a href="/ruta/" data-confirm="¿Confirmar?">Acción</a>

// En formularios (automático)
<form method="post" data-confirm="¿Guardar?">
```

---

## Historial de cambios

### v1.1 — 2026-03-02
- **Fix Bug #1:** `session_start()` añadido al inicio de `facturas/ver.php`
  - Causa: el bloque PDF (`?pdf=1`) llama a `functions.php` directamente sin pasar por `header.php`/`auth.php`; y la lógica de "marcar como pagada" usa `flash()` → `$_SESSION` antes del PDF
- **Fix Bug #2:** `session_start()` añadido al inicio de `libros/exportar.php`
  - Causa: el modo `?download=1` incluye `functions.php` directamente (sin `header.php`)
- **Fix Bug #3:** Enlace `/libros/compras.php` → `/compras/` en `libros/exportar.php:99`
  - Causa: `libros/compras.php` no existe; el libro de compras es `compras/index.php`
- **Fix Bug #4:** `$pageTitle` movido antes de `require_once header.php` en `clientes/nuevo.php` y `clientes/editar.php`
  - Causa: `header.php` usa `$pageTitle` en el `<title>`; si se asigna después, el título siempre es "Contabilidad"
- **Fix Bug #5:** `compras/index.php:52` — atributo `style` malformado
  - Causa: `style="max-width:160px text-muted small"` tenía clases Bootstrap mezcladas; correcto: `class="text-truncate text-muted small" style="max-width:160px"`
- **Fix Bug #6:** `install.php` — filtrado SQL extendido para saltar todas las sentencias `SET`, no solo `SET NAMES`
  - Causa: `SET FOREIGN_KEY_CHECKS = 0` requiere contexto de BD activo; ahora se salta

### v1.2 — 2026-03-02
- **Feature:** Importación de facturas de compra desde PDF
  - `compras/parse_pdf.php` (nuevo) — endpoint AJAX POST, recibe texto extraído por PDF.js, devuelve JSON con datos de la factura parcheados vía regex (NIF/CIF, fecha, importes)
  - `compras/nueva.php` — panel colapsable «Importar desde PDF» con drag & drop, PDF.js (ES module CDN), barra de progreso, auto-relleno del formulario y alerta para crear proveedor nuevo
  - `proveedores/nuevo.php` — acepta `?nombre=&nif=` en URL para pre-rellenar desde el PDF import
- **Fix:** `proveedores/nuevo.php` usaba la tabla `clientes` en lugar de `proveedores` (bug crítico latente)
- **Fix:** `proveedores/nuevo.php` `$pageTitle` movido antes de `header.php`

### v1.1 — 2026-03-02
- (ver changelog anterior)

### v1.0 — 2026-02-XX
- Primera versión: instalador, login, dashboard, facturas emitidas, compras, clientes, proveedores, libros, exportación CSV

---

## Troubleshooting frecuente

| Síntoma | Causa probable | Solución |
|---------|---------------|----------|
| `SQLSTATE[42S02] Table not found` | `install.sql` no se ejecutó | Ejecutar `install.sql` en phpMyAdmin |
| Título `<title>Contabilidad` en páginas de clientes | `$pageTitle` asignado tarde | Ya corregido en v1.1 |
| Error 404 en "Libro de compras" desde exportar | Enlace apuntaba a `libros/compras.php` | Ya corregido en v1.1 |
| CSV descarga con error de sesión | `session_start()` faltante | Ya corregido en v1.1 |
| El instalador se bloquea | Existe `config/.installed` | Borrar ese archivo vía FTP para reinstalar |
| Contraseña olvidada | — | Generar hash con `password_hash()` y actualizar en tabla `usuarios` vía phpMyAdmin |
