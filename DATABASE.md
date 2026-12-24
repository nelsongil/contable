# Documentación de Base de Datos — Libro Contable

Esquema de datos y convenciones aplicadas en la base de datos MySQL/MariaDB.

## Tablas y propósito

### `usuarios`
Gestión de acceso a la aplicación.
- `id`: Autoincremental (PK).
- `username`: Nombre de usuario para login (Unique).
- `password`: Hash BCrypt.
- `nombre`: Nombre legible del usuario.
- `ultimo_acceso`: Timestamp de la última vez que entró.
- `creado_en`: Fecha de registro.

### `clientes`
Directorio de clientes para la emisión de facturas.
- `id`: Autoincremental (PK).
- `nombre`: Razón social o nombre completo.
- `nif`: NIF/CIF fiscal.
- `direccion`, `ciudad`, `cp`, `provincia`: Datos de facturación.
- `activo`: Estado (1: activo, 0: inactivo).

### `proveedores`
Directorio de proveedores para el registro de compras/gastos.
- Estructura idéntica a la tabla `clientes`.

### `facturas_emitidas` (Ventas)
Cabecera de las facturas enviadas a clientes.
- `numero`: Código de factura (Unique, ej: F20260001). **NULL mientras es borrador**; se asigna al emitir.
- `cliente_id`: Relación con la tabla clientes.
- `cliente_nombre`, `cliente_nif`: Copia de datos en el momento de emisión (histórico).
- `cliente_direccion`, `cliente_cp`, `cliente_ciudad`, `cliente_provincia`: Copia de la dirección fiscal en el momento de emisión. El PDF usa esta copia, no la dirección actual del cliente.
- `base_imponible`, `cuota_iva`, `cuota_irpf`, `total`, `liquido`: Importes calculados.
- `estado`: `borrador` (por defecto), `emitida`, `pagada`, `cancelada`. Solo los borradores y las proformas no convertidas son editables o eliminables.
- `emitida_en`: Fecha y hora exactas de la emisión (NULL mientras es borrador).
- `tipo_factura`: `normal`, `rectificativa` o `proforma`.
- `rectifica_a`: `id` de la factura original, solo en rectificativas.
- `motivo_rectificacion`: Texto del motivo de la rectificación (máx. 300 caracteres).
- `proforma_origen_id`: `id` de la proforma desde la que se creó esta factura (NULL si no procede).
- `trimestre`: 1, 2, 3 o 4 (calculado según fecha).
- `trimestre_manual`: Trimestre asignado manualmente (NULL = natural).
- `huella`: Huella SHA-256 del registro de alta Veri*Factu (NULL hasta emitir).
- `registro_alta_id`: `id` del registro de alta en `verifactu_registros`.

> **Borradores, proformas y rectificativas.** Un borrador no consume número ni computa en libros, dashboards, exportaciones ni modelos fiscales. Una proforma es un documento no fiscal con serie propia (`P202600001`) que se puede convertir en un borrador de factura y se conserva como histórico. Una rectificativa se emite con su propio número por la **diferencia** respecto a la original (puede ser negativa); la original conserva su número y su periodo. Todas las consultas agregadas de ventas deben excluir `estado = 'borrador'` y `tipo_factura = 'proforma'`.

### `facturas_emitidas_lineas`
Detalle de artículos o servicios en facturas emitidas.
- `factura_id`: Relación N:1 con `facturas_emitidas`.
- `cantidad`, `descripcion`, `precio`, `total`: Datos de cada línea.

### `facturas_recibidas` (Compras)
Gastos y compras registrados.
- `numero`: Número de factura del proveedor.
- `proveedor_id`: Relación con la tabla proveedores.
- `proveedor_nombre`, `proveedor_nif`: Copia de datos en el momento de creación.
- `base_imponible`, `cuota_iva`, `cuota_irpf`, `total`: Desglose de importes.
- `descripcion`: Resumen del gasto.
- `trimestre`: Trimestre natural calculado desde la fecha.
- `trimestre_manual`: Trimestre asignado manualmente (NULL = natural).
- `anio_fiscal`: Año fiscal efectivo (NULL = año de la fecha). Permite mover una factura a un trimestre de otro año.
- `origen`: `manual`, `pdf` o `ia`.
- `confianza`, `modelo_ia`: Metadatos de la extracción con IA.

### `facturas_recibidas_lineas`
Detalle de artículos o servicios en facturas recibidas.
- `factura_id`: Relación N:1 con `facturas_recibidas` (CASCADE DELETE).
- `orden`, `cantidad`, `descripcion`, `precio`, `total`: Datos de cada línea.

### `numeracion`
Control de secuencia anual para facturas emitidas.
- `anio`: Año fiscal (PK).
- `ultimo`: Último número correlativo utilizado.

### `numeracion_proforma`
Secuencia anual independiente para proformas (documentos no fiscales).
- `anio`: Año fiscal (PK).
- `ultimo`: Último número correlativo de proforma utilizado.

### `configuracion`
Almacén clave-valor para ajustes en tiempo de ejecución.
- `clave`: VARCHAR(100) PRIMARY KEY.
- `valor`: TEXT — siempre string; la conversión a bool/int la hace `getConfig()`.
- Acceder **exclusivamente** via `getConfig('clave', $default)` y `setConfig('clave', $valor)`.

### `empleados` (módulo opcional, v1.4+)
Empleados registrados en la empresa.
- `nombre`: Nombre completo.
- `nif`: NIF del empleado.
- `puesto`: Descripción del puesto.
- `salario_mensual`: `DECIMAL(12,2)`.
- `porcentaje_irpf`: `DECIMAL(5,2)` — retención aplicada.
- `fecha_alta`: `DATE`.
- `activo`: `TINYINT(1)` — soft delete (nunca DELETE físico).

### `retenciones_empleados` (módulo opcional, v1.4+)
Registro mensual de retenciones IRPF por empleado.
- `empleado_id`: FK → `empleados.id` (CASCADE DELETE).
- `anio`: `YEAR`.
- `mes`: `TINYINT UNSIGNED` (1-12).
- `salario_pagado`: `DECIMAL(12,2)`.
- `retencion_irpf`: `DECIMAL(12,2)`.
- UNIQUE KEY `(empleado_id, anio, mes)` — un registro por empleado y mes.

### `ia_uso` (escaneo con IA)
Registro técnico de cada análisis de factura. No guarda imágenes ni datos del documento.
- `usuario_id`: Usuario que realizó el análisis.
- `modelo`: Modelo de Ollama usado.
- `latencia_ms`, `prompt_tokens`, `completion_tokens`: Métricas de uso.
- `estado`: `ok`, `error`, `duplicado`, etc.
- `creado_en`: Fecha del análisis. Se usa para el límite de 30 análisis/hora.

### `verifactu_registros` (Veri*Factu)
Libro append-only de registros de facturación. Sin UPDATE ni DELETE.
- `factura_id`: Factura emitida a la que pertenece el registro (FK con `ON DELETE RESTRICT`).
- `tipo`: `alta`, `anulacion` o `rectificacion` (la rectificativa es un alta con `TipoFactura` R1).
- `serie`, `numero`, `fecha`: Identificación de la factura registrada.
- `huella`, `huella_anterior`: Huella SHA-256 y huella del registro anterior de la cadena global.
- `xml`: XML oficial `RegistroAlta`/`RegistroAnulacion` validado contra el XSD.
- `estado_envio`: `no_aplica` en modalidad no verificable (reservado para envío futuro).
- `enviado_en`, `error`: Reservados para la modalidad verificable.

### `verifactu_eventos` (Veri*Factu)
Registro append-only de eventos del sistema. Misma protección que los registros.
- `tipo`: código del evento (08 = exportación de registros de un periodo).
- `fecha_hora_huso`: `FechaHoraHusoGenEvento` del XML, en ISO 8601.
- `huella`, `huella_anterior`: huella del evento y de la cadena de eventos.
- `datos`: resumen JSON del evento.
- `xml`: `RegistroEvento` firmado con XAdES.

### `verifactu_secuencia` (Veri*Factu)
Fila única que encadena las huellas de facturas y eventos (cadenas independientes).
- `ultima_huella`: Última huella de factura (NULL antes del primer registro).
- `ultimo_registro_id`: Último registro de `verifactu_registros`, usado para `<RegistroAnterior>`.
- `ultima_huella_evento`: Última huella de evento.
- `ultimo_evento_id`: Último registro de `verifactu_eventos`, usado para `<EventoAnterior>`.
- `actualizado_en`: Última actualización de la secuencia.

## Relaciones

```mermaid
erDiagram
    usuarios ||--o| facturas_emitidas : "puede gestionar"
    clientes ||--o{ facturas_emitidas : "recibe"
    facturas_emitidas ||--o{ facturas_emitidas_lineas : "contiene"
    facturas_emitidas ||--o{ verifactu_registros : "registra"
    proveedores ||--o{ facturas_recibidas : "emite"
    facturas_recibidas ||--o{ facturas_recibidas_lineas : "contiene"
    empleados ||--o{ retenciones_empleados : "tiene"
```

## Convenciones de BD
- **Charset**: `utf8mb4_unicode_ci` en todas las tablas.
- **Engine**: `InnoDB` para asegurar integridad referencial y transacciones.
- **Importes**: `DECIMAL(12,2)` para dinero, `DECIMAL(10,3)` para cantidades.
- **Fechas**: `DATE` para fechas contables, `TIMESTAMP` para creación/auditoría.
- **Booleanos**: `TINYINT(1)` (0 o 1).
- **Periodo fiscal en compras**: usar `COALESCE(anio_fiscal, YEAR(fecha))` y `COALESCE(trimestre_manual, trimestre)` en consultas e informes.

## Migraciones
Los cambios en el esquema deben documentarse aquí y aplicarse mediante scripts idempotentes en `config/migrations/`.
El auto-updater ejecuta automáticamente todos los `.sql` de esa carpeta en el paso `install` (orden alfabético).

Historial de migraciones aplicadas:
- `2026-03-04_empleados.sql` — Tablas `empleados` y `retenciones_empleados` (v1.4)
- `2026-12-18_facturas_borrador.sql` — `numero` nullable, `emitida_en`, estado por defecto `borrador`
- `2026-12-18_facturas_rectificativas.sql` — `tipo_factura`, `rectifica_a`, `motivo_rectificacion`
- `2026-12-18_facturas_proforma.sql` — tipo `proforma`, `proforma_origen_id` y tabla `numeracion_proforma`
- `2027-01-15_verifactu.sql` — registro append-only, secuencia de huellas, snapshot del cliente e inmutabilidad fiscal

Formato recomendado para nuevas migraciones:
```sql
-- Usar IF NOT EXISTS / IF EXISTS para que sean idempotentes
ALTER TABLE facturas_recibidas ADD COLUMN IF NOT EXISTS tipo_gasto VARCHAR(50) DEFAULT NULL;
```

## Backup
- **Método automático**: `generateSQLDump()` en `functions.php` — genera SQL completo de todas las tablas.
- **Almacenamiento**: `backups/` (bloqueado por `.htaccess`).
- **Backup pre-actualización**: El auto-updater genera un backup antes de instalar cada versión nueva.
- **Backup manual**: Desde `ajustes/backup.php` o exportación desde phpMyAdmin.
