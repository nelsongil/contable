# Decisiones Veri*Factu

Estado: **cerrado en lo principal** · Fecha: 2026-12-18 · Responsable: Nelson

## 1. Plazo aplicable

- [x] Confirmado con el asesor: **1 de julio de 2027**.
- Con ese plazo hay margen para implementar, validar con la AEAT y pilotar antes del go-live.

## 2. Modalidad

- [x] **No verificable** (registros disponibles para la AEAT, sin envío en tiempo real).
- **No requiere certificado para enviar** (no hay envío en tiempo real ni cola de envíos), pero **sí un certificado de firma cualificado y vigente** para firmar los XML de conservación/requerimiento con XAdES Enveloped.
- Sigue exigiendo huella encadenada, QR, registro de eventos y conservación de registros.

## 3. Construir o integrar

- [x] **Construir el núcleo en la app**, con la opción más completa:
  - registro de alta, anulación y rectificación;
  - huella SHA-256 encadenada;
  - QR en la factura;
  - registro de eventos;
  - XML oficial y exportación;
  - inmutabilidad y conservación;
  - **firma XAdES Enveloped de los registros de conservación/requerimiento**.
- La declaración responsable de productor es una obligación del productor de software. Para uso propio no se distribuye; si algún día se comparte con terceros, habrá que asumir esa obligación. Confirmar con el asesor si quiere cubrirse también por ese lado.

## 4. Alcance

Incluido:
- Facturas **no simplificadas** a particulares y empresas.
- Operaciones **intracomunitarias B2B** a clientes de la UE: número de IVA, validación VIES, IVA 0/ISP, mención legal y **Modelo 349**.
- Facturas rectificativas por diferencias.
- Anulaciones.
- Proformas (no fiscales).

Fuera de la primera entrega:
- Facturas simplificadas B2C.
- Facturae/FACe y factura electrónica B2B.
- OSS y ventas B2C a la UE.
- Regímenes especiales no confirmados (recargo de equivalencia, IGIC, etc.).

## 5. Pendiente de confirmar con el asesor

- [ ] ¿Facturas también a **particulares de la UE**? Si es así, entra OSS y el tratamiento cambia.
- [ ] ¿Vendes a **minoristas con recargo de equivalencia**? Si es así, hay que añadir el recargo a la factura y al registro.
- [ ] ¿Alguna operación con **Canarias, Ceuta o Melilla** (IGIC/IPSI)?
- [ ] ¿Necesitas **Facturae** para administraciones públicas?
- [ ] ¿Confirmas que basta con la modalidad no verificable para tu caso?
- [ ] **Certificado de firma:** hay un PKCS#12 del titular, pero **está caducado** (válido 15/03/2021–15/03/2025). Hay que renovarlo en FNMT antes de firmar registros de producción. No se guarda en git ni en el ZIP.

## 6. Certificado

- [x] **No aplica para envío a la AEAT** (modalidad no verificable).
- [x] **Certificado de firma localizado y legible**: PKCS#12 con certificado + clave privada; la clave coincide; `keyUsage` incluye Digital Signature y Non Repudiation; `extendedKeyUsage` incluye TLS Web Client Authentication.
- [ ] **Renovar en FNMT**: el certificado actual caducó el **15/03/2025**. Hasta la renovación no se pueden firmar registros de producción ni autenticarse en el servicio de validación.
- [x] Config local: `%LOCALAPPDATA%\Contable\.env` con `VERIFACTU_CERT_PATH`, `VERIFACTU_CERT_PASS` y `VERIFACTU_ENTORNO`. La app lo carga con `config/env.php`; el archivo queda fuera del proyecto, de git y del ZIP.
- [x] El certificado de firma es **personal del titular** y no se comparte con el asesor. Para que el asesor actúe en la AEAT debe usar su propio certificado con apoderamiento/colaboración, no una copia del `.p12` del titular.

## 7. Vectores de prueba oficiales

Incorporados a los tests el 2026-12-24 y en verde:

- Alta 1: `3C464DAF61ACB827C65FDA19F352A4E3BDC2C640E9E9FC4CC058073F38F12F60`
- Alta 2: `F7B94CFD8924EDFF273501B01EE5153E4CE8F259766F88CF6ACB8935802A2B97`
- Anulación: `177547C0D57AC74748561D054A9CEC14B4C4EA23D1BEFD6F2E69E3A388F90C68`
- Rectificativa R3: `FF954378B64ED331A9B2366AD317D86E9DEC1716B12DD0ACCB172A6DC4C105AA`
- QR (pruebas): `https://prewww2.aeat.es/wlpl/TIKE-CONT/ValidarQRNoVerifactu?nif=89890001K&numserie=12345678-G33&fecha=01-09-2024&importe=241.4`

Verificación adicional: el QR generado por `vendor/qr` se decodificó con OpenCV y devolvió
exactamente esa URL.

## 7b. Estado de implementación (2026-12-24)

- [x] Huella y secuencia encadenada.
- [x] Registro de alta al emitir, dentro de la transacción.
- [x] Registro de anulación y de rectificación encadenados.
- [x] XML oficial validado contra `SuministroInformacion.xsd`.
- [x] QR en el PDF de facturas fiscales.
- [x] Exportación XML/ZIP de los registros (SuministroLR.xsd, lotes de 1.000).
- [x] Firma XAdES de conservación (implementada y probada con certificado autofirmado; pendiente el FNMT para producción).
- [x] Registro de eventos del sistema (evento 08 de exportación; firmado y con cadena propia).
- [x] Validación de contenido: NIF y dirección completa del destinatario.
- [ ] Facturas simplificadas para particulares sin NIF (fuera del alcance inicial).

## 8. Validación

- [ ] Asesor fiscal revisa contenido y tratamiento (incluidas intracomunitarias).
- [ ] Validación contra el servicio de pruebas de la AEAT.
- [ ] Prueba de restauración de backup y verificación de la cadena.
