# xmlseclibs (vendorizado)

Librería original: <https://github.com/robrichards/xmlseclibs> · versión 3.0.4 ·
licencia BSD-3-Clause (ver `LICENSE`).

Se usa solo para construir y firmar XMLDSig de los registros Veri*Factu que
genera la propia aplicación (`includes/verifactu_firma.php`). No procesa XML
de terceros.

## Por qué la 3.0.4

Las versiones 4.x y 5.x requieren `phpseclib/phpseclib` y Composer. La 3.0.4
solo necesita `ext-openssl`, que ya usa la app, y funciona con PHP 8.0+.

## Perfil XAdES

`xmlseclibs` cubre XMLDSig; el perfil XAdES (política de firma de la AGE,
`SigningCertificate`, `DataObjectFormat`, `SignedProperties`) se construye en
PHP en `includes/verifactu_firma.php`. La verificación de referencia de
`xmlseclibs` no soporta XAdES (elimina la firma antes de resolver
`SignedProperties`), por eso los tests verifican los digests y la firma
criptográfica por separado.
