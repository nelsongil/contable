# Changelog

Todos los cambios notables en este proyecto serán documentados en este archivo siguiendo el formato de [Keep a Changelog](https://keepachangelog.com/en/1.0.0/).

## [Unreleased]

### Added
- **Facturas rectificativas por diferencias**: desde una factura emitida o pagada se puede pulsar «Rectificar», corregir los datos y emitir una rectificativa. La original se conserva en su periodo y la rectificativa recoge la diferencia (positiva o negativa) en el trimestre de su fecha, por lo que funciona aunque la original ya esté presentada. El PDF identifica la factura original, el motivo y el detalle original / rectificación / corregido.
- **Borradores de factura**: al crear una factura se puede elegir entre «Guardar borrador» y «Emitir factura». Un borrador no consume número de la serie, no cuenta en el dashboard, libros, exportaciones ni modelos fiscales y se puede editar o eliminar. Al emitir se asigna el número definitivo, se registra `emitida_en` y la factura queda bloqueada.
- **Emisión controlada**: los borradores se emiten desde el formulario o desde la vista de la factura, con confirmación y registro en auditoría. La emisión revalida en ese momento que el trimestre no esté cerrado.
- **Facturas proforma**: documento no fiscal para presentar una oferta o pedir un anticipo. Usa una serie propia (`P202600001`, prefijo configurable en Empresa y nº), su PDF va marcado como PROFORMA y no computa en dashboard, libros, exportaciones ni modelos. Desde la proforma se puede **convertir en factura**: se crea un borrador con los mismos datos y líneas, y la proforma se conserva como histórico vinculada a la factura resultante.
- **Filtro de vista en el listado de facturas**: permite mostrar todo, solo facturas fiscales, solo borradores o solo proformas, con contadores y totales propios de cada vista. Al cambiar de año o trimestre se conserva la vista seleccionada.
- Nuevas migraciones idempotentes `2026-12-18_facturas_borrador.sql`, `2026-12-18_facturas_rectificativas.sql` y `2026-12-18_facturas_proforma.sql`.
- **Registro Veri\*Factu**: cada alta, anulación y rectificativa genera un registro con huella SHA-256 encadenada, dentro de la misma transacción que la operación. Si la huella o el XML fallan, la factura no se emite. El registro guarda el XML oficial (`RegistroAlta` / `RegistroAnulacion`), que se valida contra el XSD de la AEAT en los tests.
- **QR Veri\*Factu en el PDF**: las facturas emitidas, pagadas y anuladas llevan un QR con la URL oficial y los parámetros `nif`, `numserie`, `fecha` e `importe`. Los borradores y las proformas no lo llevan. El entorno (pruebas o producción) se configura en `%LOCALAPPDATA%\Contable\.env` y por defecto usa producción.
- **Protección de los registros**: `verifactu_registros` y `verifactu_eventos` son append-only (sin UPDATE ni DELETE). Una factura emitida no se puede borrar, no puede volver a borrador y no se pueden modificar sus datos fiscales. Los borradores y las proformas siguen siendo editables.
- **Rectificativas y anulaciones sin duplicados**: la rectificación bloquea la factura original mientras calcula el registro y no permite una segunda rectificativa viva; una factura con rectificativa no se puede anular.
- **Exportación oficial Veri\*Factu**: en Libros → Registros Veri\*Factu se descarga un ZIP con un XML por registro (`RegistroAlta`/`RegistroAnulacion`) y los `RegFactuSistemaFacturacion` conjuntos, en lotes de hasta 1.000 registros y con un LEEME. Incluye altas, anulaciones y rectificaciones.
- **Firma XAdES de los registros**: cada registro se firma con XAdES Enveloped y la política de firma de la AGE al exportarlo. El certificado se lee de `%LOCALAPPDATA%\Contable\.env`; si no hay, los registros salen sin firmar y el LEEME lo indica. Al renovar el certificado solo hay que sustituir el `.p12` y la contraseña.
- **Registro de eventos Veri\*Factu**: la exportación genera y firma el evento `08` (exportación de registros de un periodo) con su propia cadena de huellas. Requiere certificado, igual que la firma de los registros.
- **Validación de contenido**: una factura no simplificada ya no se emite sin NIF y dirección completa del destinatario. Los borradores siguen guardándose incompletos; la validación se aplica al emitir y al rectificar. Las facturas simplificadas para particulares sin NIF quedan fuera de esta versión.
- Nueva migración idempotente `2027-01-15_verifactu.sql`, librería QR vendorizada en `vendor/qr/` (LGPL-3) y librería de firma en `vendor/xmlseclibs/` (BSD-3).

### Changed
- **Datos del cliente congelados en la factura**: se guarda una copia de nombre, NIF y dirección fiscal al emitir; editar el cliente ya no altera el PDF de facturas anteriores. Las facturas existentes se rellenan con los datos actuales del cliente en la migración.
- **Las facturas emitidas ya no son editables**: el formulario solo permite editar borradores. Para corregir una factura emitida se emite una rectificativa; la opción «Anular» conserva el número y deja de computarla en libros y modelos.
- Los borradores y las proformas se excluyen de los totales del listado de facturas, del dashboard, del libro de ventas, de los resúmenes trimestrales (303/130), del modelo 347, de la exportación AEAT y de la exportación CSV.
- La vista previa/PDF de un borrador lleva la marca de agua «BORRADOR» y aparece como «Sin numerar».
- **Cantidades enteras en las líneas**: los campos de cantidad de facturas, rectificativas y compras avanzan de uno en uno (antes 0,001). Las líneas antiguas con decimales conservan su precisión.
- **Resultado del escaneo IA**: el aviso genérico pasa a un bloque de resultado con título, nivel de confianza, tiempo, modelo y lista de avisos, adaptado al tema claro y oscuro.
- **Selector de cliente y proveedor en modo oscuro**: el texto de Tom Select era casi invisible sobre el fondo oscuro; ahora usa los colores del tema.

### Fixed
- **Error «El NIF del emisor debe tener 9 caracteres» al emitir**: el CIF de la empresa podía estar guardado como `ES04310609H`. Veri*Factu exige 9 caracteres sin prefijo de país, la transacción se revertía y la factura parecía perdida. Ahora el CIF se normaliza al leerlo y al guardarlo en Ajustes → Empresa.
- **Aplicación en blanco tras actualizar a 2.1.38**: la cabecera llamaba a `esAdmin()`, una función que no existe (`isAdmin()` es la correcta), y provocaba un error fatal en todas las páginas: se veía parte del menú lateral pero no cargaba el dashboard ni ninguna sección, y los enlaces parecían no hacer nada porque cada página moría en el mismo punto.
- **Los errores fatales ya no dejan la página en blanco**: un fallo de PHP muestra una tarjeta con la causa, el archivo y la línea, la registra en el log y ofrece un enlace al actualizador. En peticiones AJAX devuelve JSON con el mensaje.

### Changed
- **Actualizaciones a prueba de roturas**: la pantalla de actualización pasa a `actualizar.php`, autónoma y sin la cabecera de la app, para que se pueda abrir aunque una actualización deje el menú roto (`/ajustes/updater.php` redirige allí). El proceso ahora comprueba la sintaxis de todos los PHP del paquete antes de copiar nada, guarda copia de los archivos que va a sustituir y, después de instalar, pide la portada con la sesión actual: si la versión nueva falla (error fatal, respuesta truncada o HTTP 5xx) restaura automáticamente los archivos anteriores y explica la causa, sin dejar la aplicación a medias. Si el servidor no puede alcanzarse por su propio dominio, la comprobación se puede fijar con `CONTABLE_SMOKE_BASE_URL` en el `.env`.

---

## [2.1.36] - 2026-12-09

### Added
- **Escaneo de facturas de compra con IA**: desde `compras/nueva.php` se puede hacer una foto con el móvil o subir un PDF/imagen. El documento se envía a Ollama Cloud, se extraen proveedor, NIF, número, fecha, base, IVA, IRPF, total y líneas, y el formulario se rellena para revisión antes de guardar. El documento no se almacena en el servidor.
- **Líneas de facturas recibidas**: nueva tabla `facturas_recibidas_lineas` y editor de líneas en el formulario de compras (crear y editar).
- **Ajustes de IA** (`ajustes/ia.php`, solo admin): URL de Ollama, modelo con visión, API key cifrada AES-256-GCM, prueba de conexión y recarga de modelos.
- **Metadatos de origen**: columnas `origen`, `confianza` y `modelo_ia` en `facturas_recibidas` y tabla `ia_uso` para límite de peticiones (30/hora por usuario).
- **Detección de duplicados** por proveedor + número (y respaldo por número + fecha + total) con aviso en la revisión.
- **Aviso de trimestre al escanear**: si la factura no es del trimestre activo (según la fecha de hoy), se pregunta si mantenerla en su trimestre natural, asignarla al trimestre activo o elegir otro. Si el trimestre natural está cerrado, no se permite y se asigna al activo.
- **Año fiscal efectivo** (`facturas_recibidas.anio_fiscal`): permite que una factura cuente en un trimestre de otro año (p. ej., T4 2026 → T1 2027). Todos los informes de compras (dashboard, libros, Modelos 115/130/303/347, exportación AEAT y CSV) usan el año fiscal y el trimestre efectivos.
- **Selector de trimestre en facturas nuevas** ahora queda en "Automático" por defecto, para que el trimestre siga a la fecha; antes se preseleccionaba el trimestre actual y podía asignar mal una factura de otro trimestre.
- **pdf.js local** en `vendor/pdfjs/` para convertir la primera página de un PDF a imagen en el navegador, sin depender de CDN.
- Nueva migración idempotente `2026-12-09_ia_facturas.sql`.

### Fixed
- **recuperar.php**: añadida auto-migración de la tabla `password_reset_tokens` y corrección de la columna `token` a `VARCHAR(255)` si estaba truncada a `VARCHAR(6)`. Envuelta la lógica de envío/reenvío en `try/catch` para evitar pantalla en blanco ante errores de BD. Lectura directa de `$_GET['action']` en el endpoint AJAX para evitar problemas con OPcache.

---

## [2.1.32] - 2026-06-15

### Fixed
- **facturas/nueva.php**: corregido el INSERT de `facturas_emitidas` que tenía 18 valores en lugar de 17, causando error `Column count doesn't match value count` al crear facturas nuevas.

---

## [2.1.31] - 2026-06-15

### Fixed
- **Migración de `trimestre_manual`**: añadida migración idempotente para garantizar que las columnas `trimestre_manual` existan en `facturas_emitidas` y `facturas_recibidas` en instalaciones donde la migración de v2.1.0 no se ejecutó correctamente.

### Database
- Nueva migración `2026-06-15_add_trimestre_manual.sql`: añade las columnas `trimestre_manual` con `IF NOT EXISTS` para evitar errores en instalaciones ya actualizadas.

---

## [2.1.0] - 2026-05-31

### Added
- **Gestión de trimestres fiscales**: tabla `trimestres_fiscales` para registrar el estado (abierto/cerrado) de cada trimestre.
- **Trimestre manual en facturas**: campo `trimestre_manual` en `facturas_emitidas` y `facturas_recibidas` permite asignar un trimestre diferente al natural de la fecha.
- **Validación de trimestres cerrados**: las facturas no pueden crearse, editarse o moverse en trimestres cerrados (ya presentados a AEAT).
- **Página de administración de trimestres** (`ajustes/trimestres.php`): interfaz para cerrar trimestres con confirmación y auditoría.
- **Auditoría de cambios**: tabla `auditoria_trimestres` registra cuándo y quién cierra/abre trimestres.
- **Funciones PHP nuevas**: `trimestreEfectivo()`, `estadoTrimestre()`, `trimestreCerrado()`, `listarTrimestresFiscales()`, `cerrarTrimestre()`, `validarTrimestreEditable()`.
- **Selectores de trimestre manual** en formularios de nueva factura (ventas y compras) con indicador visual.

### Changed
- `getFacturasEmitidas()`, `getFacturasRecibidas()`, `resumenTrimestral()`: ahora usan `COALESCE(trimestre_manual, trimestre)` para consultas.
- `.htaccess`: añadidos headers CSP, Permissions-Policy y HSTS (para producción con HTTPS).
- CDNs actualizados con versiones fijas y `crossorigin="anonymous"`.

### Security
- Eliminado archivo `debug_login.php` con datos sensibles expuestos.
- Headers de seguridad reforzados: CSP, HSTS, Permissions-Policy.

### Database
- Nueva tabla `trimestres_fiscales` (anio, trimestre, estado, fecha_cierre, usuario_cierre, notas_cierre).
- Nueva tabla `auditoria_trimestres` (anio, trimestre, accion, usuario_id, fecha, notas).
- Columna `trimestre_manual` añadida a `facturas_emitidas` y `facturas_recibidas`.

---

## [2.0.x] - 2026-04-19

### Added
- **Módulo usuarios y roles**: tabla `usuarios` con schema completo (email, password_hash, rol ENUM admin/colaborador, estado, intentos_fallidos, bloqueado_hasta). Login por email en lugar de username.
- **Brute-force protection**: bloqueo automático de cuenta tras 5 intentos fallidos durante 15 minutos; indicador de intentos restantes en el mensaje de error.
- **`requireAdmin()` / `requireColaborador()` / `isAdmin()`** en `auth.php`: control de acceso por rol aplicado en todas las páginas admin (libros, fiscal, empleados, ajustes).
- **Sidebar condicional**: colaborador ve solo Facturación + Agenda; secciones LABORAL, LIBROS, FISCAL y CONFIGURACIÓN visibles solo para admin.
- **`ajustes/usuarios.php`**: CRUD completo de usuarios. Incluye protección para no eliminar el último admin activo ni desactivar la propia cuenta.
- **`ajustes/perfil.php`**: cambio de nombre, email y contraseña propios accesible para todos los roles.
- **`errors/403.php`**: página de error 403 amigable con botón de vuelta.
- **Migración idempotente** `config/migrations/2026-04-19_usuarios_roles.sql`: añade columnas sin romper instancias existentes.
- **Post-migración PHP** en `update_process.php`: asigna email desde `EMPRESA_EMAIL`, añade clave UNIQUE en email, elimina columnas obsoletas (username, password).
- Enlace "Usuarios" en sección CONFIGURACIÓN del menú lateral (solo admin).
- Enlace "Mi perfil" en la zona inferior del sidebar (todos los roles).

### Changed
- `install.php`: paso 3 ahora pide email del admin en lugar de username; crea tabla con nuevo schema.
- `config/install.sql`: tabla `usuarios` añadida al schema para fresh installs.
- `login.php`: campo login cambiado de username a email; protección brute-force activa.

---

## [1.9.x] - 2026-04-19

### Added
- **Liquidación trimestral imprimible** (`libros/liquidacion_trimestral.php`): documento A4 de una página que consolida Modelo 303 + Modelo 130 + Modelo 111 (condicional al módulo de empleados), con cabecera de empresa, total a ingresar a Hacienda, línea de firma y pie legal. CSS `@media print` oculta sidebar, topbar y controles; accesible desde el menú FISCAL y desde el botón "Liquidación completa" en el resumen trimestral.

---

## [1.8.x] - 2026-04-19

### Added
- **Modelo 303 — Autoliquidación trimestral IVA** (`libros/modelo303.php`): casillas oficiales agrupadas en bloques A/B/C, cálculo automático desde `resumenTrimestral()`, campos editables para bienes de inversión (cas. 30/31) y compensaciones anteriores (cas. 48), recálculo en tiempo real vía JS, gestión del resultado negativo con distinción T1-T3 (A COMPENSAR) vs T4 (A DEVOLVER / A COMPENSAR), botón "Guardar compensación" que pre-rellena la cas. 48 del trimestre siguiente, exportación CSV con BOM+semicolón compatible AEAT, 5 helpTips en casillas clave.
- **Sistema de ayuda en 3 niveles**: tooltips contextuales (`helpTip()`) en los 4 KPIs del dashboard, 5 filas clave del resumen trimestral y 3 campos del formulario de categorías de gasto.
- **Cajas de información fiscal** (`fiscalInfoBox()`): bloques colapsables con explicación, cálculo y ejemplo numérico real en los modelos 130, 115, 347, 111 y el resumen trimestral.
- **Manual de ayuda** (`ajustes/ayuda.php`): guía completa para autónomos en 4 secciones con accordion, orientada a tareas y con ejemplos con números reales. Incluye sección sobre exportación de libros AEAT.
- **Enlace "Ayuda"** en la sección Configuración del menú lateral.

### Fixed
- `getCategoriasGasto()` y `getCategoriaGasto()` ahora incluyen el campo `codigo_aeat` en el SELECT.

---

## [1.6.18] - 2026-04-18

### Added
- **Control de migraciones SQL** (`migration_log`): cada migración se registra al ejecutarse; las ya aplicadas se saltan en actualizaciones posteriores, evitando errores por ejecuciones dobles al saltar versiones.
- **Visualización de migraciones en el modal de actualización**: el paso `install` devuelve `applied/skipped/errors` y el modal los muestra al finalizar.
- `migration_log` añadida a `install.sql` para fresh installs.

---

## [1.6.17] - 2026-04-18

### Added
- **Exportación AEAT — Libros Registro de Facturas**: genera CSV según Orden HAC/773/2019 (UTF-8 + BOM, separador `;`, decimales con coma, fechas DD/MM/AAAA). Disponible en LIBROS → Exportación AEAT.
- **Código AEAT en categorías de gasto**: nuevo campo `codigo_aeat VARCHAR(3)` con 14 categorías preconfiguradas con códigos G01–G21.
- `libros/exportacion_aeat.php` y `libros/exportacion_aeat_process.php`.
- `ajustes/categorias_gasto.php` ampliado con columna y campo de edición para el código AEAT.

---

## [1.6.16] - 2026-04-16

### Added
- **Reorganización del sidebar**: nuevas secciones FACTURACIÓN, AGENDA, LABORAL, LIBROS, FISCAL, CONFIGURACIÓN.
- **Fondo del logo en sidebar**: opción en Tema interfaz (Transparente / Blanco / Negro / color personalizado), guardado como `logo_background_color`.

---

## [1.5.6] - 2026-03-24

### Fixed
- **facturas/nueva.php — Bloqueo pagada/cancelada**: redirige a la vista de la factura con mensaje de error si se intenta editar una factura en estado `pagada` o `cancelada`; el bloqueo ocurre antes de cargar el formulario para evitar modificaciones accidentales.
- **facturas/nueva.php — Preview de número**: muestra bajo el título el número que se asignará a la nueva factura (calculado sin consumir el contador), usando el mismo formato que `siguienteNumeroFactura()`.

## [1.5.5] - 2026-03-24

### Changed
- **facturas/nueva.php — IRPF**: eliminado el campo "Ret. IRPF %" del formulario y las filas de IRPF/Líquido de los totales; el backend sigue almacenando `pct_irpf=0` para mantener compatibilidad con la BD.
- **facturas/nueva.php — Descuentos**: eliminado `min="0"` de los inputs de cantidad y precio (filas estáticas y dinámicas); ahora se pueden introducir valores negativos para aplicar descuentos como línea.
- **facturas/nueva.php — Vencimiento automático**: al cambiar la fecha de facturación, la fecha de vencimiento se recalcula automáticamente a fecha+7 días; el valor por defecto en facturas nuevas cambia de +30 a +7 días.

## [1.5.4] - 2026-03-24

### Fixed
- **install.php — Parser SQL**: eliminados comentarios `--` del SQL antes de dividir por `;`; el bug hacía que cada `CREATE TABLE` precedido de un comentario fuera descartado entero, dejando la base de datos sin tablas.
- **install.sql**: añadida tabla `configuracion` con valores por defecto (`empresa_irpf`, `last_update_check`, `factura_prefijo`, `factura_ceros`).
- **header.php**: `checkForUpdates()` envuelto en `try/catch` para evitar pantalla en blanco si el updater lanza cualquier excepción.
- **updater.php**: comprobación de `function_exists('curl_init')` antes de usar cURL; evita error fatal en hostings sin la extensión habilitada.

## [1.5.3] - 2026-03-24

### Security
- **install.php — CSRF**: añadida protección con token CSRF en los pasos 1-4 del instalador; cada formulario incluye un token de sesión verificado server-side con `hash_equals()`.
- **install.php — Auto-destrucción**: al completar la instalación, paso 5 se renderiza directamente (sin redirect) y `register_shutdown_function` renombra `install.php` a `install.php.installed` después de enviar la página — protege en servidores sin `mod_rewrite` donde el `.htaccess` no surtiría efecto. Bonus: la página de éxito detallada (checklist) ahora sí se muestra, ya que antes el lock file la bloqueaba antes de renderizarse.
- **install.php — IBAN**: validación de formato completo (`/^[A-Z]{2}[0-9]{2}[A-Z0-9]{4,30}$/`) con normalización de espacios; reemplaza la anterior comprobación de solo longitud.

## [1.5.2] - 2026-03-24

### Fixed
- **build_zip.php**: reemplazado patrón obsoleto `/\.antigravity/` (que nunca matcheaba) por `/\.claude\//`; añadidas exclusiones de `backups/`, `.htaccess`, `.well-known/`, `Thumbs.db` y todos los `.md` de la raíz.
- **install.php**: el mensaje de error de conexión a BD ya no expone detalles internos del driver PDO (host, usuario, password).
- **install.php**: validación de `db_host` vacío ahora genera error (antes solo se validaba `db_name` y `db_user`).
- **install.php**: añadida validación server-side de NIF/CIF/NIE con regex (`/^[A-Z0-9][0-9]{7}[A-Z0-9]$/i`).
- **install.php**: añadida validación server-side de email con `filter_var(..., FILTER_VALIDATE_EMAIL)`.
- **install.php**: `admin_user` validado contra patrón alfanumérico seguro (`[a-zA-Z0-9_.\-]{3,80}`).
- **install.php**: contraseña requiere ahora al menos una letra Y un número (server-side), no solo longitud mínima.
- **install.php**: añadidos atributos `maxlength` en todos los campos del formulario (150 chars para nombres, 9 para CIF, 34 para IBAN, etc.).

## [1.5.1] - 2026-03-24

### Added
- **Archivo VERSION**: fuente única de verdad para la versión. Todos los componentes leen de `/VERSION` en lugar de tener el número hardcodeado.

### Fixed
- **Auto-updater (finalize)**: escribe la nueva versión en `/VERSION` (antes solo hacía preg_replace en `config/database.php`, que fallaba en instalaciones frescas).
- **install.php**: el instalador leía la versión de una constante fija `'1.2'`; ahora lee `/VERSION`.
- **tools/build_zip.php**: leía la versión de `install.php` (obteniendo `1.2`); ahora lee `/VERSION`.
- **Dashboard**: panel "Últimas facturas" vacío por variable `$ultimas` sin definir.
- **Importación PDF compras**: campo "Concepto" nunca detectado — añadidos patrones `Concepto:`, `Descripción:`, `Objeto:`, etc.
- **Importación PDF compras**: botón "Confirmar y guardar" mostraba siempre error porque JS comprobaba `resp.redirected` en lugar del JSON `{ok:true}` devuelto por PHP.
- **Responsive**: añadido `<meta name="viewport">` ausente en todo el proyecto.
- **Responsive**: sidebar colapsable con hamburguesa en móvil, scroll horizontal en tablas, inputs 16px (anti-zoom iOS), botones táctiles 44px, modal PDF fullscreen en móvil.

## [1.5] - 2026-03-06

### Changed
- **Sidebar**: ahora es scrollable (`overflow-y: auto`) cuando el contenido supera la altura de pantalla; evita que items de Configuración queden ocultos con el módulo Empleados activo.
- **Menú activo**: corregidos los estados activos duplicados en varios módulos:
  - "Nueva factura" ya no se marca activa en `/compras/nueva.php`.
  - "Libros contables" ya no se marca activa al navegar a Resumen fiscal o Modelo 347.
  - "Dashboard" ya no se marca activa en páginas de submódulos con `index.php`.

### Fixed
- **Confirmaciones Bootstrap**: todos los `confirm()` y `alert()` del navegador reemplazados por modales Bootstrap (`bsConfirm`) en facturas, clientes, proveedores, empleados y backups.
- **Copia de seguridad automática**: corregida conversión de tipo en `getConfig()` que impedía persistir el estado activo del toggle de backup automático.
- **Menú**: enlace al Dashboard añadido y accesible desde cualquier módulo.
- **Dropdown**: resuelto el problema de z-index que hacía que el menú "+Nuevo ingreso/gasto" quedara detrás de las tarjetas.

## [1.4] - 2026-03-04

### Added
- **Módulo Empleados** (opcional, activable desde Ajustes): gestión de empleados, registro de retenciones mensuales y resumen Modelo 111 trimestral.
- **Modelo 347**: nuevo informe en Libros con clientes y proveedores con operaciones anuales ≥ 3.005,06 €, desglosado por trimestres.
- **CLAUDE.md**: guía técnica para Claude Code con arquitectura, comandos y convenciones del proyecto.

### Changed
- **Factura PDF**: suprimidas las cabeceras del navegador al imprimir (`@page { margin:0 }` + padding en `body`).
- **Factura PDF**: nombre y CIF de la empresa ahora aparecen junto al logo en la cabecera.
- **Factura PDF**: eliminado el recuadro redundante de datos del emisor en el pie; los datos se muestran como texto simple.
- **Factura PDF**: nota LOPD a ancho completo y fuente reducida a 6pt.
- **Factura PDF**: color de acento (`invoice_color_accent`) ahora controla la línea separadora del encabezado (antes usaba `invoice_color_gold`, clave no configurable).
- **Backup**: los datos de empresa definidos como constantes PHP se incluyen en todos los backups como `INSERT IGNORE INTO configuracion`.
- **Backup**: límite configurable de copias manuales y automáticas con rotación automática de las más antiguas.
- **Auto-updater**: paso `backup` reescrito para usar `generateSQLDump()` directamente (el método anterior con `ob_start + require` fallaba porque `exportar.php` llama a `exit`).
- **Auto-updater**: `User-Agent` dinámico usando `APP_VERSION`.
- `generateSQLDump()` centralizada en `includes/functions.php` y eliminada de los tres sitios donde estaba duplicada.
- Enlace del logo en la barra lateral actúa como botón "Volver al dashboard".

### Fixed
- Nombre del cliente en factura PDF: si `cliente_nombre` estaba vacío en la tabla (campo desnormalizado), ahora recupera el nombre desde `getCliente()` como fallback.

## [1.3] - 2026-03-03
### Added
- **Módulo Auto-updater**: Actualización automática desde GitHub con gestión de versiones.
- **Sistema de Backup (Manual/Auto)**: Exportación e importación SQL (PDO) y copias semanales automáticas.
- **Exportación de Configuración**: Traspaso de ajustes entre instalaciones vía JSON.
- **Generador LOPD**: Creación automática de textos legales para la factura.
- Nuevo importador de facturas PDF local (sin API externa) usando `smalot/pdfparser`.
- Indicadores visuales de confianza (Verde/Amarillo/Rojo) en la detección de campos del PDF.
- Documentación técnica detallada: `CONVENTIONS.md`, `SECURITY.md`, `DATABASE.md`.
- Actualización de reglas para IAs en `AGENTS.md`.

### Changed
- El procesamiento de PDFs ahora ocurre íntegramente en el servidor en lugar del navegador.
- Mejora en la detección del nombre del proveedor buscando líneas cercanas al NIF.

### Fixed
- Eliminado archivo obsoleto `compras/parse_pdf.php`.

## [1.2] - 2026-03-03
### Added
- Nuevo importador de facturas PDF local (sin API externa) usando `smalot/pdfparser`.
- Indicadores visuales de confianza (Verde/Amarillo/Rojo) en la detección de campos del PDF.
- **Módulo Auto-updater**: Actualización automática desde GitHub con gestión de versiones.
- **Sistema de Backup (Manual/Auto)**: Exportación e importación SQL (PDO) y copias semanales automáticas.
- **Exportación de Configuración**: Traspaso de ajustes entre instalaciones vía JSON.
- **Generador LOPD**: Creación automática de textos legales para la factura.
- Documentación técnica detallada: `CONVENTIONS.md`, `SECURITY.md`, `DATABASE.md`.
- Actualización de reglas para IAs en `AGENTS.md`.

### Changed
- El procesamiento de PDFs ahora ocurre íntegramente en el servidor en lugar del navegador.
- Mejora en la detección del nombre del proveedor buscando líneas cercanas al NIF.

### Fixed
- Eliminado archivo obsoleto `compras/parse_pdf.php`.

## [1.1] - 2026-03-02
### Added
- Creado `AGENTS.md` con documentación técnica inicial para IAs.

### Fixed
- `session_start()` añadido en `facturas/ver.php` para corregir errores de mensajes flash.
- `session_start()` añadido en `libros/exportar.php` (descarga CSV).
- Enlace roto en exportación de libros: `/libros/compras.php` corregido a `/compras/`.
- Título de página dinámico: `$pageTitle` ahora se asigna correctamente en clientes y proveedores antes de cargar el header.
- Atributo `style` malformado en la lista de compras.
- Instalador mejorado para filtrar sentencias `SET` conflictivas durante la importación del SQL.
- Solucionado bug crítico en creación de proveedores que guardaba datos en la tabla de clientes.

## [1.0] - 2026-02-15
### Added
- Primera versión funcional: instalador guiado, login, dashboard, facturas, compras, clientes y libros contables.
