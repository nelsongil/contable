# PHP QR Code (vendorizado)

Librería original: <https://github.com/t0k4rt/phpqrcode> · versión 1.1.4 · licencia LGPL-3
(ver `LICENSE`).

Se usa solo para generar la matriz del QR de Veri*Factu desde PHP. El SVG lo
dibuja `includes/verifactu_qr.php` (`verifactuQrSvg()`), sin cabeceras HTTP ni
archivos temporales.

## Cambios locales

- `qrconfig.php`: `QR_CACHEABLE` pasa a `false`. La app puede vivir en un
  hosting compartido sin permisos de escritura en `vendor/` y el QR de una
  factura se genera una vez. No se modificó ningún otro archivo de la
  librería.

## No incluye

- `phpqrcode.php` (versión monolítica antigua), `bindings/`, `cache/`, `temp/`,
  `tools/` ni `index.php` del repositorio original. Solo se copiaron los
  archivos que necesita `qrlib.php`.
