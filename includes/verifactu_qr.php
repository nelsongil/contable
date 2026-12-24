<?php
/**
 * Veri*Factu — contenido del código QR.
 *
 * Especificación: docs/verifactu/spec/DetalleEspecificacTecnCodigoQRfactura.pdf (v0.5.0).
 * Para sistemas no verificables la URL base es ValidarQRNoVerifactu y los
 * parámetros obligatorios son nif, numserie, fecha e importe.
 */
require_once __DIR__ . '/verifactu.php';

/**
 * Importe para el QR: punto decimal, sin ceros a la derecha innecesarios.
 * El ejemplo oficial usa 241.4 para 241.40.
 */
function verifactuQrImporte(float $importe): string {
    $s = number_format($importe, 2, '.', '');
    $s = rtrim(rtrim($s, '0'), '.');
    return $s === '' ? '0' : $s;
}

/**
 * URL que se codifica dentro del QR.
 *
 * @param array  $factura  numero, fecha, total
 * @param string $entorno  'produccion' | 'pruebas'
 * @param string|null $nifEmisor
 */
function verifactuQrPayload(array $factura, string $entorno = 'produccion', ?string $nifEmisor = null): string {
    $base = $entorno === 'pruebas'
        ? 'https://prewww2.aeat.es/wlpl/TIKE-CONT/ValidarQRNoVerifactu'
        : 'https://www2.agenciatributaria.gob.es/wlpl/TIKE-CONT/ValidarQRNoVerifactu';

    $params = [
        'nif'      => verifactuNormalizarNif($nifEmisor ?? verifactuNifEmisor()),
        'numserie' => (string)$factura['numero'],
        'fecha'    => verifactuFecha((string)$factura['fecha']),
        'importe'  => verifactuQrImporte((float)$factura['total']),
    ];

    return $base . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
}

/**
 * Genera el QR como SVG inline, sin cabeceras HTTP ni archivos temporales.
 *
 * Se usa la matriz que devuelve el codificador vendorizado (vendor/qr) y se
 * dibuja un único <path> con los módulos negros. El SVG no lleva la
 * declaración XML: se incrusta directamente en el HTML de la factura.
 *
 * @param string $payload        URL del QR
 * @param int    $pixelPerPoint  tamaño de cada módulo en px
 * @param int    $margin         zona de silencio en módulos
 */
function verifactuQrSvg(string $payload, int $pixelPerPoint = 3, int $margin = 4): string {
    require_once __DIR__ . '/../vendor/qr/qrlib.php';

    $encoder = QRencode::factory(QR_ECLEVEL_M, $pixelPerPoint, $margin);
    $frame = $encoder->encode($payload);
    if (!is_array($frame) || $frame === []) return '';

    $h = count($frame);
    $w = strlen((string)$frame[0]);
    $lado = ($w + 2 * $margin) * $pixelPerPoint;

    $path = '';
    for ($y = 0; $y < $h; $y++) {
        for ($x = 0; $x < $w; $x++) {
            if ($frame[$y][$x] !== '1') continue;
            $px = ($x + $margin) * $pixelPerPoint;
            $py = ($y + $margin) * $pixelPerPoint;
            $path .= 'M' . $px . ' ' . $py . 'h' . $pixelPerPoint
                   . 'v' . $pixelPerPoint . 'h-' . $pixelPerPoint . 'z';
        }
    }

    return '<svg xmlns="http://www.w3.org/2000/svg" width="' . $lado . '" height="' . $lado . '"'
         . ' viewBox="0 0 ' . $lado . ' ' . $lado . '" role="img" aria-label="Código QR de verificación de la factura">'
         . '<rect width="100%" height="100%" fill="#ffffff"/>'
         . '<path d="' . $path . '" fill="#000000" shape-rendering="crispEdges"/>'
         . '</svg>';
}
