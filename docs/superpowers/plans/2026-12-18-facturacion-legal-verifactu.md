# Facturación legal Veri*Factu — Plan de implantación

> **Para ejecutores:** REQUIRED SUB-SKILL: usar `superpowers:subagent-driven-development` o `superpowers:executing-plans` para implementar tarea a tarea. Marcar cada paso con `- [ ]`.

**Goal:** que la app pueda emitir facturas fiscales conformes al reglamento Veri*Factu (RD 1007/2023) y servir como sistema de facturación legal para el autónomo, con registro encadenado, QR y conservación de registros.

**Architecture:** separar los datos fiscales inmutables de la factura del estado comercial; añadir un libro append-only de registros y eventos con huella SHA-256 encadenada; generar el registro oficial y el QR desde un servicio PHP único; y dejar la puerta abierta a la modalidad verificable (envío a AEAT) sin acoplar el núcleo.

**Tech Stack:** PHP 8.5, MariaDB 10.11, PDO, `DOMDocument` para XML, SHA-256, QR vendorizado, PHPUnit PHAR como herramienta de desarrollo (no se empaqueta).

**Spec:** `docs/verifactu/spec/` (especificación técnica y XSD oficiales de la AEAT, a incorporar en la Tarea 1) + este plan.

## Decisiones cerradas

- **Plazo:** 1 de julio de 2027.
- **Modalidad:** no verificable (registros disponibles para la AEAT, sin envío en tiempo real).
- **Construcción propia**, con la opción más completa: alta/anulación/rectificación, huella encadenada, QR, eventos, XML/exportación, inmutabilidad y conservación.
- **Alcance:** facturas **no simplificadas** a particulares y empresas; operaciones **intracomunitarias B2B** con número de IVA, validación VIES, IVA 0/ISP, mención legal y Modelo 349; rectificativas y anulaciones.
- **Certificado:** no aplica.
- **Pendiente de confirmar con el asesor:** facturas a particulares de la UE (OSS), recargo de equivalencia, IGIC/IPSI, Facturae y declaración de productor si se distribuye el software.

## Global Constraints

- PHP 8.5, MariaDB 10.11, UTF-8 sin BOM, LF, indentación de 4 espacios.
- PDO con prepared statements; nada de concatenar datos de usuario.
- Los datos fiscales de una factura emitida son **inmutables**: número, fecha, nombre/NIF/dirección del cliente, base, IVA, IRPF, total y líneas.
- La factura guarda una copia de los datos fiscales del cliente (nombre, NIF, dirección, CP, ciudad y provincia) en el momento de la emisión. El PDF no lee la dirección en vivo del cliente: usa el snapshot.
- Los registros y eventos Veri*Factu son **append-only**: sin UPDATE ni DELETE.
- Los XML de **conservación/requerimiento** se firman con XAdES Enveloped. El servicio de validación no valida la firma, pero la AEAT la exige.
- No se guardan certificados, claves ni secretos en el repositorio; `config/certs/` queda fuera de git y del ZIP.
- Importes `DECIMAL(12,2)`; fechas y horas con zona `Europe/Madrid` y sello con huso.
- La huella y el XML se implementan contra la especificación oficial, no contra una fórmula inventada. Los vectores de prueba oficiales son obligatorios.
- Cada tarea termina con test y commit propio.
- Todo el código y la documentación en español.

## Review Focus

- **Concurrencia:** dos emisiones simultáneas no pueden compartir número ni huella anterior.
- **Datos del cliente congelados:** cambiar la dirección, el nombre o el NIF del cliente no puede alterar una factura ya emitida; el PDF usa el snapshot capturado al emitir.
- **Fallo a mitad de emisión:** no debe quedar factura sin registro ni registro sin factura.
- **Anulación y rectificación:** la huella anterior es la del último registro del sistema, no la de la factura corregida.
- **QR:** URL y parámetros exactos, codificados y legibles; el QR debe apuntar al registro correcto.
- **Importes negativos, IRPF y redondeo:** una rectificativa o un abono no puede romper la huella ni el QR.
- **Zona horaria:** el sello de generación debe llevar huso y no depender de la zona del servidor.
- **Recuperación:** restaurar un backup debe conservar la cadena y permitir verificar los registros. **Se prueba en el Plan 3 (seguridad y producción).**
- **Certificado/entorno:** la modalidad no verificable no envía a la AEAT, pero **sí necesita certificado de firma** para los registros de conservación/requerimiento. El servicio de validación no comprueba la firma; la AEAT sí puede exigirla. **Se prueba en la Tarea 6d.**

## Roadmap

| Fase | Entregable | Objetivo |
|---|---|---|
| 0 | Especificación congelada y decisiones firmadas | Hecho |
| 1 | Esquema append-only, inmutabilidad y snapshot del cliente | Hecho |
| 2 | Huella, secuencia, QR y PDF con QR | **Hecho** (2026-12-24) |
| 3 | Eventos, anulación y rectificación encadenadas | **Hecho** (evento 08 de exportación) |
| 4 | Exportación oficial no verificable | **Hecho**: registros, firma XAdES y evento de exportación |
| 4b | Intracomunitarias B2B: VIES, IVA 0/ISP y Modelo 349; contenido legal | Abril–Mayo 2027 |
| 4c | Firma XAdES de los registros de conservación | Mayo 2027 |
| 5 | Seguridad, backups, RGPD y producción | Mayo–Junio 2027 |
| 6 | Validación, pilotaje y go-live | Junio 2027 (antes del 1/7/2027) |

---

## Plan 1 — Fundaciones (detallado)

### Task 1: Congelar especificación y decisiones

**Files:**
- Create: `docs/verifactu/DECISIONES.md`
- Create: `docs/verifactu/CHECKLIST.md`
- Create: `docs/verifactu/spec/README.md`
- Add (no commitear binarios grandes): `docs/verifactu/spec/` con XSD, PDF técnico y ejemplos oficiales.

**Interfaces:**
- Produce: modalidad elegida, alcance, versión de la especificación y vectores de prueba que consumirán las tareas 3–6.

- [ ] **Step 1: Confirmar plazo y modalidad con el asesor/AEAT.** Dejar por escrito en `DECISIONES.md` la fecha aplicable, la modalidad y el alcance. Si el plazo está vencido, anotar el SIF certificado que se usará mientras tanto.
- [ ] **Step 2: Descargar la especificación oficial.** Guardar en `docs/verifactu/spec/` las especificaciones técnicas, XSD, ejemplos y la URL/servicio de validación. Anotar la versión y la fecha de descarga en `spec/README.md`.
- [ ] **Step 3: Extraer los vectores de prueba.** Copiar en `DECISIONES.md` los ejemplos oficiales de huella y QR, con su resultado esperado. Sin estos vectores no se empieza la Tarea 3.
- [ ] **Step 4: Rellenar `CHECKLIST.md`.** Cubrir: plazo, modalidad, registro de alta, anulación, rectificación, eventos, QR, conservación, backups, acceso a BD y validación AEAT.
- [ ] **Step 5: Commit.**

```bash
git add docs/verifactu
git commit -m "docs(verifactu): congelar especificación y decisiones"
```

**Gate:** no se pasa a la Tarea 2 sin `DECISIONES.md` cerrado y la especificación descargada.

### Task 2: Esquema de datos append-only e inmutabilidad

**Files:**
- Create: `config/migrations/2027-01-15_verifactu.sql`
- Modify: `config/install.sql`
- Modify: `tools/build_zip.ps1` (excluir `docs`, `tests`, `phpunit.xml`)
- Test: `tests/VerifactuSchemaTest.php`

**Interfaces:**
- Produce: tablas `verifactu_registros`, `verifactu_eventos`, `verifactu_secuencia`; columnas `huella` y `registro_alta_id` en `facturas_emitidas`; triggers que impiden modificar datos fiscales y borrar registros.

- [ ] **Step 1: Escribir el test que falla.** Comprobar que existen las tablas, que `verifactu_registros` tiene `huella CHAR(64)` y `huella_anterior CHAR(64)`, que `facturas_emitidas` tiene `cliente_direccion`, `cliente_cp`, `cliente_ciudad` y `cliente_provincia`, y que un `UPDATE` de `base_imponible` o de `cliente_direccion` sobre una factura emitida lanza error.
- [ ] **Step 2: Ejecutar el test.** Debe fallar porque las tablas/columnas/triggers no existen.
- [ ] **Step 3: Crear la migración idempotente.** Tablas:
  - `verifactu_secuencia`: una fila con `id`, `ultima_huella CHAR(64)`, `ultimo_registro_id BIGINT`, `actualizado_en`.
  - `verifactu_registros`: `id BIGINT AUTO_INCREMENT`, `factura_id INT NOT NULL`, `tipo ENUM('alta','anulacion','rectificacion')`, `serie VARCHAR(20)`, `numero VARCHAR(20)`, `fecha DATE`, `huella CHAR(64)`, `huella_anterior CHAR(64)`, `xml MEDIUMTEXT`, `estado_envio ENUM('no_aplica','pendiente','enviado','error') DEFAULT 'no_aplica'`, `enviado_en DATETIME NULL`, `error TEXT NULL`, `creado_en TIMESTAMP`.
  - `verifactu_eventos`: `id BIGINT AUTO_INCREMENT`, `tipo VARCHAR(50)`, `huella CHAR(64)`, `huella_anterior CHAR(64)`, `datos MEDIUMTEXT`, `creado_en TIMESTAMP`.
  - `facturas_emitidas`: `cliente_direccion VARCHAR(255)`, `cliente_cp VARCHAR(10)`, `cliente_ciudad VARCHAR(100)`, `cliente_provincia VARCHAR(100)`, `huella CHAR(64)`, `registro_alta_id BIGINT`.
  - Backfill de las facturas existentes desde `clientes` (mejor esfuerzo; congela el PDF desde la migración).
  - Triggers `BEFORE UPDATE` y `BEFORE DELETE` sobre `facturas_emitidas` que bloquean cambios en `numero`, `fecha`, datos del cliente (incluida la dirección), `base_imponible`, `porcentaje_*`, `cuota_*`, `total`, `liquido` y bloquean el borrado de filas con `tipo_factura <> 'proforma'` y `estado <> 'borrador'`. Se permite el sellado inicial de los campos nuevos (NULL → valor).
  - Triggers `BEFORE UPDATE/DELETE` sobre `verifactu_registros` y `verifactu_eventos` que siempre bloquean.
- [ ] **Step 4: Aplicar en una BD de prueba y ejecutar el test.** Debe pasar.
- [ ] **Step 5: Repetir la migración dos veces.** Debe ser idempotente.
- [ ] **Step 6: Commit.**

```bash
git add config/migrations/2027-01-15_verifactu.sql config/install.sql tools/build_zip.ps1 tests/VerifactuSchemaTest.php
git commit -m "feat(verifactu): esquema append-only e inmutabilidad fiscal"
```

### Task 2b: Snapshot de los datos del cliente en la factura

**Files:**
- Modify: `includes/functions.php`
- Modify: `facturas/nueva.php`
- Modify: `facturas/rectificar.php`
- Modify: `facturas/ver.php`
- Test: `tests/VerifactuSchemaTest.php` (caso de snapshot) o `tests/VerifactuClienteTest.php`

**Consumes:** columnas de la Tarea 2.
**Produces:** el PDF y la factura usan los datos congelados del cliente; el cliente actual solo es respaldo para facturas antiguas.

- [ ] **Step 1: Capturar el snapshot en `nueva.php`.** Al guardar/emitir, copiar `direccion`, `cp`, `ciudad` y `provincia` del cliente seleccionado a las columnas `cliente_*`.
- [ ] **Step 2: Capturar el snapshot en `rectificar.php`.** Usar el cliente seleccionado o, si no hay, el snapshot de la factura original.
- [ ] **Step 3: Copiar el snapshot en `convertirProformaEnBorrador`.** El borrador hereda la dirección de la proforma; al emitir se refresca desde el cliente.
- [ ] **Step 4: Refrescar al emitir en `emitirFactura`.** Leer el cliente actual y actualizar nombre, NIF y dirección dentro de la transacción de emisión.
- [ ] **Step 5: Usar el snapshot en el PDF (`facturas/ver.php`).** Mostrar `cliente_direccion`, `cliente_cp`, `cliente_ciudad` y `cliente_provincia` de la factura; el cliente actual solo como respaldo si el snapshot está vacío.
- [ ] **Step 6: Test.** Editar la dirección de un cliente y comprobar que una factura emitida conserva la anterior; comprobar que una factura emitida no se puede actualizar por SQL.
- [ ] **Step 7: Commit.**

```bash
git add includes/functions.php facturas/nueva.php facturas/rectificar.php facturas/ver.php tests/VerifactuSchemaTest.php
git commit -m "feat(facturas): congelar los datos fiscales del cliente en la factura"
```

> La migración rellena las facturas existentes con los datos actuales del cliente. Es un mejor esfuerzo: no reconstruye la dirección histórica, pero evita que el PDF cambie a partir de ahora.

### Task 3: Huella y secuencia

**Files:**
- Create: `includes/verifactu.php`
- Test: `tests/VerifactuHuellaTest.php`

**Interfaces:**
- `function verifactuCanonicalizar(array $registro): string`
- `function verifactuCalcularHuella(array $registro, string $huellaAnterior): string`
- `function verifactuSiguienteHuella(PDO $db, array $registro): array` → `['huella' => string, 'huella_anterior' => string, 'secuencia' => int]`
- `function verifactuRegistrarAlta(int $facturaId, array $registro): array` → `['ok' => bool, 'error' => ?string, 'registro_id' => ?int]`

**Consumes:** vectores de prueba de la Tarea 1, tablas de la Tarea 2.
**Produces:** servicio único de huella/secuencia que usarán QR, PDF, anulación y rectificación.

- [ ] **Step 1: Escribir el test con el vector oficial.** `verifactuCalcularHuella($registroEjemplo, $huellaAnteriorEjemplo)` debe devolver exactamente la huella del ejemplo oficial.
- [ ] **Step 2: Ejecutar el test.** Debe fallar.
- [ ] **Step 3: Implementar la canonicalización y el SHA-256 exactos del anexo oficial.** No inventar separadores ni orden de campos; copiarlos del documento. `verifactuSiguienteHuella` bloquea la fila de `verifactu_secuencia` con `FOR UPDATE`, lee `ultima_huella`, calcula y devuelve.
- [ ] **Step 4: Ejecutar el test.** Debe pasar.
- [ ] **Step 5: Test de cadena.** Tres registros consecutivos: la huella anterior del segundo es la huella del primero; la del tercero, la del segundo.
- [ ] **Step 6: Test de concurrencia.** Dos transacciones que llaman a `verifactuSiguienteHuella` no obtienen la misma secuencia ni la misma huella anterior.
- [ ] **Step 7: Test de importes negativos e IRPF.** Una rectificativa con base/total negativo y retención IRPF produce una huella válida y estable.
- [ ] **Step 8: Test de huso horario.** El sello de generación incluye `Europe/Madrid` y no depende de la zona del servidor; cambiar `date_default_timezone_set()` no altera el resultado esperado.
- [ ] **Step 9: Commit.**

```bash
git add includes/verifactu.php tests/VerifactuHuellaTest.php
git commit -m "feat(verifactu): huella y secuencia encadenada"
```

### Task 4: QR y PDF

**Files:**
- Create: `includes/verifactu_qr.php`
- Create: `vendor/qr/` (librería QR vendorizada, licencia compatible)
- Modify: `facturas/ver.php`
- Test: `tests/VerifactuQrTest.php`

**Interfaces:**
- `function verifactuQrPayload(array $registro): string`
- `function verifactuQrSvg(string $payload): string`
- Produce: el PDF de factura incluye el QR y el texto legal de verificación.

- [ ] **Step 1: Test del payload exacto.** Comparar con el ejemplo oficial: URL, parámetros, orden y codificación.
- [ ] **Step 2: Test con importe negativo.** Una rectificativa con total negativo codifica el signo correctamente en el QR.
- [ ] **Step 3: Implementar `verifactuQrPayload` y `verifactuQrSvg`.** Usar la librería vendorizada; el SVG se incrusta como `data:image/svg+xml;base64,...`.
- [ ] **Step 4: Integrar en `facturas/ver.php`.** Añadir el QR en la cabecera o junto al número; en borradores/proformas no se muestra.
- [ ] **Step 5: Verificar visualmente.** Imprimir una factura de prueba y comprobar que el QR se lee y que la URL abre la verificación.
- [ ] **Step 6: Commit.**

```bash
git add includes/verifactu_qr.php vendor/qr facturas/ver.php tests/VerifactuQrTest.php
git commit -m "feat(verifactu): QR en la factura"
```

### Task 5: Eventos, anulación y rectificación

**Files:**
- Modify: `includes/verifactu.php`
- Modify: `includes/functions.php`
- Modify: `facturas/ver.php`
- Modify: `facturas/rectificar.php`
- Test: `tests/VerifactuEventosTest.php`

**Interfaces:**
- `function verifactuRegistrarAnulacion(int $facturaId, string $motivo): array`
- `function verifactuRegistrarRectificacion(int $facturaOriginalId, int $rectificativaId): array`
- `function verifactuRegistrarEvento(string $tipo, array $datos): array`

- [ ] **Step 1: Test de alta → anulación.** La anulación genera un registro encadenado y deja la factura en `cancelada`; el `DELETE` sigue bloqueado.
- [ ] **Step 2: Implementar la anulación dentro de la misma transacción que el cambio de estado.** Si falla la huella, no se anula la factura.
- [ ] **Step 3: Test de alta → rectificativa.** La rectificativa genera su registro de alta y un registro de rectificación que referencia la original; la cadena sigue siendo válida.
- [ ] **Step 4: Implementar la rectificación en `facturas/rectificar.php`.** El registro de la rectificativa se genera antes del commit.
- [ ] **Step 5: Test de evento de sistema.** Arranque/parada o evento manual queda en `verifactu_eventos` con huella encadenada.
- [ ] **Step 6: Commit.**

```bash
git add includes/verifactu.php includes/functions.php facturas/ver.php facturas/rectificar.php tests/VerifactuEventosTest.php
git commit -m "feat(verifactu): eventos, anulación y rectificación encadenadas"
```

### Task 6: Exportación oficial no verificable

**Files:**
- Create: `libros/verifactu_export.php`
- Create: `libros/verifactu_export_process.php`
- Modify: `libros/index.php`
- Test: `tests/VerifactuExportTest.php`

**Interfaces:**
- Produce: descarga de un ZIP/XML con los registros y eventos en el formato oficial, validable contra el XSD de la Tarea 1.

- [ ] **Step 1: Test de estructura.** El XML generado valida contra el XSD oficial y contiene todos los registros en orden.
- [ ] **Step 2: Implementar la exportación.** Sin envío a AEAT; solo generación y descarga. Si el modo es verificable, esta tarea se sustituye por el Plan 2.
- [ ] **Step 3: Verificar con el validador de la AEAT.** Guardar el resultado en `docs/verifactu/spec/validacion.md`.
- [ ] **Step 4: Commit.**

```bash
git add libros/verifactu_export.php libros/verifactu_export_process.php libros/index.php tests/VerifactuExportTest.php
git commit -m "feat(verifactu): exportación oficial no verificable"
```

### Task 6b: Operaciones intracomunitarias B2B (VIES + Modelo 349)

**Files:**
- Create: `includes/vies.php`
- Create: `libros/modelo349.php` y `libros/modelo349_process.php`
- Create: `config/migrations/2027-04-15_intracomunitarias.sql`
- Modify: `clientes/nuevo.php`, `clientes/editar.php`, `facturas/nueva.php`, `facturas/ver.php`
- Test: `tests/VerifactuIntracomunitariaTest.php`

**Interfaces:**
- `function viesValidar(string $nifIva): array` → `['ok'=>bool, 'nombre'=>?string, 'error'=>?string]`
- `function modelo349Datos(int $anio, int $trimestre): array`
- Campos nuevos: `clientes.pais`, `clientes.nif_iva`, `clientes.vies_estado`, `clientes.vies_fecha`; `facturas_emitidas.cliente_pais`, `facturas_emitidas.tipo_operacion` (`nacional`, `intracomunitaria`, `isp`), `facturas_emitidas.nif_iva_comunitario`.

- [ ] **Step 1: Migración.** Añadir los campos de país, NIF-IVA y validación VIES a clientes, y el snapshot/`tipo_operacion` a facturas. Incluir las columnas nuevas en los triggers de inmutabilidad.
- [ ] **Step 2: VIES.** Implementar la consulta al servicio VIES (SOAP/REST), guardar estado y fecha. Si VIES no responde, no bloquear la emisión: marcar `pendiente` y avisar.
- [ ] **Step 3: UI de cliente.** Capturar país, NIF-IVA y validar VIES en alta/edición.
- [ ] **Step 4: Factura intracomunitaria/ISP.** En `nueva.php`, marcar la operación, aplicar IVA 0 y guardar el NIF-IVA. En `ver.php`, añadir la mención legal: «Operación intracomunitaria exenta» o «Inversión del sujeto pasivo».
- [ ] **Step 5: Registro y PDF.** Mapear `tipo_operacion` a los campos oficiales del registro y al desglose de IVA; confirmar con la especificación y el asesor.
- [ ] **Step 6: Modelo 349.** Generar los datos del trimestre y la exportación; validar el formato con el asesor.
- [ ] **Step 7: Test.** Factura B2B UE con NIF-IVA válido, IVA 0 y mención; factura nacional no alterada; VIES caído no bloquea; 349 incluye la operación.
- [ ] **Step 8: Commit.**

```bash
git add includes/vies.php libros/modelo349.php libros/modelo349_process.php config/migrations/2027-04-15_intracomunitarias.sql clientes/nuevo.php clientes/editar.php facturas/nueva.php facturas/ver.php tests/VerifactuIntracomunitariaTest.php
git commit -m "feat(facturas): operaciones intracomunitarias B2B y modelo 349"
```

### Task 6c: Contenido legal de la factura no simplificada

**Files:**
- Create: `docs/verifactu/CONTENIDO_FACTURA.md`
- Modify: `facturas/nueva.php`, `facturas/ver.php`
- Test: `tests/FacturaContenidoTest.php`

**Interfaces:**
- Produce: validación en la emisión y menciones legales completas en el PDF.

- [ ] **Step 1: Checklist de contenido.** Documentar los campos obligatorios de la factura no simplificada y las menciones especiales (exención, ISP, intracomunitaria, rectificativa, proforma).
- [ ] **Step 2: Exigir datos completos al emitir.** Para factura no simplificada, exigir NIF y dirección del destinatario. Si el cliente es de texto libre, añadir los campos o bloquear la emisión con un aviso.
- [ ] **Step 3: Menciones en el PDF.** Añadir la mención de intracomunitaria/ISP, la referencia a la original en rectificativas y el aviso de proforma.
- [ ] **Step 4: Test.** Emisión sin NIF/dirección bloqueada; factura B2C completa; factura UE con mención; rectificativa con referencia.
- [ ] **Step 5: Commit.**

```bash
git add docs/verifactu/CONTENIDO_FACTURA.md facturas/nueva.php facturas/ver.php tests/FacturaContenidoTest.php
git commit -m "feat(facturas): contenido legal y validación de la factura no simplificada"
```

### Task 6d: Firma XAdES de los registros de conservación

**Files:**
- Create: `includes/verifactu_firma.php`
- Create: `tests/VerifactuFirmaTest.php`
- Create: `config/certs/` (fuera de git y del ZIP)
- Modify: `includes/verifactu.php` (registrar la firma antes de guardar el XML)
- Modify: `docs/verifactu/spec/README.md`

**Interfaces:**
- `function verifactuFirmarXml(string $xml, string $certPem, string $keyPem, ?string $passphrase = null): string`
- La firma es **XAdES Enveloped** y va como último hijo de `RegistroAlta`/`RegistroAnulacion`.
- Produce: XML firmado que se guarda en `verifactu_registros.xml`; el servicio de validación no valida la firma, pero la AEAT puede exigirla en conservación/requerimiento.

- [ ] **Step 1: Test con certificado de prueba.** Generar un certificado autofirmado solo para tests; firmar un XML; validar contra el XSD y verificar la firma con OpenSSL.
- [ ] **Step 2: Implementar la firma XAdES Enveloped.** Usar una librería vendorizada con licencia compatible (por ejemplo, `xmlseclibs`) o DOM/OpenSSL siguiendo la especificación v0.1.5. No inventar la estructura de `Signature`.
- [ ] **Step 3: Integrar en el registro.** Firmar el XML antes de insertarlo en `verifactu_registros`; el `xml` guardado debe ser el firmado. No guardar el certificado ni la clave privada en el repositorio.
- [ ] **Step 4: Test de verificación.** El XML firmado valida contra el XSD y la firma se verifica con la clave pública.
- [ ] **Step 5: Documentar el certificado de producción.** FNMT u otro certificado cualificado; ruta fuera de git; permisos; rotación y backup.
- [ ] **Step 6: Commit.**

```bash
git add includes/verifactu_firma.php includes/verifactu.php tests/VerifactuFirmaTest.php docs/verifactu/spec/README.md
git commit -m "feat(verifactu): firma XAdES de los registros de conservación"
```

> **Certificado de producción:** el PKCS#12 actual caducó el 15/03/2025. Los tests de firma usan un certificado autofirmado con validez actual; la firma de producción espera la renovación FNMT. No se guarda ningún certificado en el repositorio.

---

## Plan 2 — Envío AEAT verificable (no aplica con la modalidad elegida)

Se escribirá solo si en el futuro se cambia a la modalidad verificable. Incluye certificado, endpoint de pruebas/producción, cola de envíos, reintentos idempotentes, gestión de errores y conciliación. No se mezcla con el núcleo del Plan 1.

## Plan 3 — Facturae, RGPD y producción (futuro)

- Facturae 3.2.2 y XAdES si hay B2B/administraciones.
- HTTPS, usuario de BD restringido, backups cifrados, retención y registro de actividades.
- Validación con el asesor y pilotaje en paralelo antes del go-live.

## Criterios de aceptación del programa

- Una factura emitida no se puede modificar ni borrar por la app ni por SQL directo.
- Cada alta, anulación y rectificación tiene un registro con huella encadenada y verificable con los vectores oficiales.
- El PDF incluye un QR cuyo destino verifica el registro.
- La exportación oficial valida contra el XSD y puede ponerse a disposición de la AEAT.
- La cadena se puede reconstruir desde un backup restaurado.
- El asesor confirma que el contenido de la factura y el tratamiento fiscal son correctos para el caso concreto.
