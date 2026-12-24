<?php
/**
 * Test del payload QR Veri*Factu con los ejemplos oficiales v0.5.0.
 * Ejecutar: php tests/VerifactuQrTest.php
 */
require __DIR__ . '/../includes/verifactu_qr.php';

$fail = 0;
function check(bool $cond, string $label, string $detail = ''): void {
    global $fail;
    if ($cond) {
        echo "OK   $label\n";
    } else {
        $fail++;
        echo "FAIL $label" . ($detail !== '' ? " -> $detail" : '') . "\n";
    }
}

$basePruebas = 'https://prewww2.aeat.es/wlpl/TIKE-CONT/ValidarQRNoVerifactu';
$baseProd    = 'https://www2.agenciatributaria.gob.es/wlpl/TIKE-CONT/ValidarQRNoVerifactu';

$factura = [
    'numero' => '12345678-G33',
    'fecha'  => '2024-09-01',
    'total'  => 241.40,
];

$url = verifactuQrPayload($factura, 'pruebas', '89890001K');
check($url === $basePruebas . '?nif=89890001K&numserie=12345678-G33&fecha=01-09-2024&importe=241.4',
    'ejemplo oficial de pruebas (no verificable)', $url);

$urlProd = verifactuQrPayload($factura, 'produccion', '89890001K');
check($urlProd === $baseProd . '?nif=89890001K&numserie=12345678-G33&fecha=01-09-2024&importe=241.4',
    'URL de producción (no verificable)', $urlProd);

// Ejemplo de URL encoding del documento: 12345678&G33 -> 12345678%26G33
$facturaAmp = [
    'numero' => '12345678&G33',
    'fecha'  => '2024-01-01',
    'total'  => 241.4,
];
$urlAmp = verifactuQrPayload($facturaAmp, 'pruebas', '89890001K');
check($urlAmp === $basePruebas . '?nif=89890001K&numserie=12345678%26G33&fecha=01-01-2024&importe=241.4',
    'codifica el & del número de serie', $urlAmp);

// NIF con separadores: el QR usa el mismo NIF normalizado que el XML
$urlNif = verifactuQrPayload($factura, 'pruebas', 'B-12345678');
check(str_contains($urlNif, 'nif=B12345678&'), 'normaliza el NIF del emisor en el QR', $urlNif);

// Barra en el número de serie
$facturaSlash = [
    'numero' => '12345678/G33',
    'fecha'  => '2024-01-01',
    'total'  => 123.45,
];
$urlSlash = verifactuQrPayload($facturaSlash, 'pruebas', '89890001K');
check(str_contains($urlSlash, 'numserie=12345678%2FG33'), 'codifica la barra del número de serie', $urlSlash);

// Importes con dos decimales y ceros
check(verifactuQrImporte(123.45) === '123.45', 'importe con dos decimales');
check(verifactuQrImporte(121.00) === '121', 'importe entero sin decimales');
check(verifactuQrImporte(-24.20) === '-24.2', 'importe negativo de rectificativa');

// ── SVG generado ──────────────────────────────────────────────────────
$svg = verifactuQrSvg($url);
check(str_starts_with($svg, '<svg '), 'el QR es un SVG inline');
check(str_contains($svg, 'viewBox="0 0 '), 'el SVG lleva viewBox');
check(str_contains($svg, '<path d="M'), 'el SVG dibuja los módulos en un path');
check(!str_contains($svg, '<?xml'), 'el SVG no lleva declaración XML para poder incrustarlo');
check(!str_contains($svg, 'http://www.w3.org/TR/2001/REC-SVG-20010904/DTD/svg10.dtd'), 'el SVG no lleva DOCTYPE externo');
check(verifactuQrSvg($url) === $svg, 'el QR es determinista para el mismo payload');
check(verifactuQrSvg($basePruebas . '?nif=89890001K&numserie=OTRO&fecha=01-01-2024&importe=1') !== $svg,
    'un payload distinto produce un QR distinto');

echo "\n" . ($fail === 0 ? "QR OK" : "$fail TEST(S) FALLIDOS") . "\n";
exit($fail === 0 ? 0 : 1);
