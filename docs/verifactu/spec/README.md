# Especificación oficial Veri*Factu

Documentación oficial descargada de la AEAT. No se incluye en el ZIP del instalador ni se commitean certificados.

## Registro de la descarga

- Fecha: 2026-12-18
- Fuente: Portal de Desarrolladores de la AEAT
- Modalidad prevista: **no verificable**

## Descargado

### Documentos

- `DsRegistroVeriFactu.xlsx` — Diseño de registro de facturación v1.0 (hojas de alta, anulación, evento y sistema informático).
- `Validaciones_Errores_Veri-Factu.pdf` — Validaciones y errores v1.2.2.
- `Veri-Factu_especificaciones_huella_hash_registros.pdf` — Huella/hash v0.1.2.
- `DetalleEspecificacTecnCodigoQRfactura.pdf` — Código QR v0.5.0.
- `Descripcion_ServicioWeb_ValidacionNoVerifactu.pdf` — Servicio de validación de registros no verificables v0.2.
- `FAQs-Desarrolladores.pdf` — FAQ de empresas de desarrollo (14-12-2026).
- `EjemplosDeclaracionResponsable.pdf` — Ejemplos de declaración responsable (referencia).
- `EspecTecGenerFirmaElectRfact.pdf` — Firma electrónica de los registros v0.1.5.

### XSD

- `SuministroLR.xsd` — Alta/anulación.
- `RespuestaSuministro.xsd` — Respuesta a alta/anulación.
- `ConsultaLR.xsd` — Consulta de registros.
- `RespuestaConsultaLR.xsd` — Respuesta a la consulta.
- `SuministroInformacion.xsd` — Tipos comunes, encadenamiento, destinatarios, desglose, firma.
- `EventosSIF.xsd` — Registro de eventos.
- `RespuestaValRegistNoVeriFactu.xsd` — Respuesta del servicio de validación no verificable.
- `xmldsig-core-schema.xsd` — Esquema estándar XMLDSig que importan `SuministroInformacion.xsd` y `EventosSIF.xsd`.

## Pendiente

- Ninguno para la modalidad no verificable.

## Opcional (solo si se pasa a modalidad verificable)

- `Veri-Factu_Descripcion_SWeb.pdf` — Descripción de servicios web v1.0.3.
- WSDL de los servicios web.
- Especificaciones de los servicios de remisión voluntaria de registros y sus validaciones.
- Acceso al Portal de Pruebas externas de la AEAT.

## Regla

La huella, el XML y el QR se implementan contra estos documentos. No se usa una fórmula de memoria ni un ejemplo de terceros sin contrastarlo con la especificación oficial.

## Notas de cumplimiento

- Los XML de **conservación/requerimiento** deben ir firmados con **XAdES Enveloped** (`EspecTecGenerFirmaElectRfact.pdf` v0.1.5). El servicio de validación no valida la firma, pero la AEAT puede exigirla.
- El **servicio de validación** de la AEAT exige autenticación con certificado electrónico de cliente, aunque el XML de prueba no vaya firmado.
- `xmldsig-core-schema.xsd` se usa para validar los XSD en local sin depender de internet.
