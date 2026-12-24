# Checklist de cumplimiento Veri*Factu

## Legal

- [ ] Plazo aplicable confirmado: **1 de julio de 2027**.
- [ ] Modalidad elegida: **no verificable**.
- [ ] Asesor fiscal revisa el contenido de la factura y el tratamiento de IVA/IRPF.
- [ ] Decidido si se necesita Facturae/FACe.
- [ ] Confirmado si hay facturas a particulares de la UE (OSS), recargo de equivalencia o IGIC/IPSI.

## Fiscalidad del destinatario

- [x] Facturas no simplificadas con NIF y dirección del destinatario (bloqueado al emitir y rectificar).
- [ ] Intracomunitarias B2B: NIF-IVA, validación VIES, IVA 0/ISP, mención legal y Modelo 349.
- [ ] Rectificativas con referencia a la original y motivo.
- [ ] Proformas marcadas como no fiscales.

## Registro

- [x] Datos fiscales del cliente congelados en la factura: nombre, NIF, dirección, CP, ciudad y provincia.
- [x] Editar el cliente no altera facturas ya emitidas.
- [x] Huella SHA-256 con el algoritmo oficial y vectores de prueba.
- [x] Cadena de huellas sin huecos ni modificaciones.
- [x] Registro de alta por cada factura.
- [x] Registro de anulación por cada anulación.
- [x] Registro de rectificación por cada rectificativa.
- [x] Registro de eventos del sistema (evento 08 de exportación; requiere certificado).
- [x] XML validado contra el XSD oficial.
- [x] Exportación XML/ZIP de los registros para conservación/requerimiento.
- [x] XML firmado con XAdES Enveloped para conservación/requerimiento (probado con autofirmado; pendiente el certificado FNMT para producción).
- [x] QR con URL y parámetros oficiales en el PDF.

## Integridad

- [x] Facturas emitidas inmutables (sin UPDATE de datos fiscales).
- [x] Sin DELETE de facturas emitidas.
- [x] Registros y eventos append-only.
- [ ] Usuario de MySQL con permisos mínimos.
- [ ] Certificado de firma cualificado y **vigente**, fuera de git y del ZIP.
- [ ] Backups cifrados y fuera del equipo.
- [ ] Restauración probada y cadena verificada tras restaurar.

## Operación

- [ ] HTTPS y servidor de producción (no el PHP integrado).
- [ ] Contraseñas fuertes y acceso restringido.
- [ ] Conservación 4/6 años.
- [ ] RGPD: política de privacidad, base jurídica y conservación de datos de clientes.
- [ ] Actualizaciones y migraciones probadas.

## Validación

- [ ] Servicio de pruebas AEAT superado.
- [ ] Prueba de extremo a extremo con factura, rectificativa y anulación.
- [ ] Pilotaje en paralelo antes del go-live.
- [ ] Criterio de reversión definido.
