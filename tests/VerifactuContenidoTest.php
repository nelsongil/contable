<?php
/**
 * Test de la validación de contenido de la factura no simplificada:
 * NIF y dirección completa del destinatario.
 *
 * Ejecutar: php tests/VerifactuContenidoTest.php
 */
require __DIR__ . '/../includes/verifactu.php';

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

$ok = ['A12345678', 'Cliente Test SL', 'Calle Mayor 1', '28001', 'Madrid', 'Madrid'];
check(verifactuValidarDestinatario(...$ok) === null, 'una factura con NIF y dirección completa es válida');

$sinNif = $ok;
$sinNif[0] = '';
check(verifactuValidarDestinatario(...$sinNif) !== null, 'sin NIF se bloquea');

$nifCorto = $ok;
$nifCorto[0] = 'A1234567';
check(verifactuValidarDestinatario(...$nifCorto) !== null, 'un NIF de 8 caracteres se bloquea');

$nifLargo = $ok;
$nifLargo[0] = 'A123456789';
check(verifactuValidarDestinatario(...$nifLargo) !== null, 'un NIF de 10 caracteres se bloquea');

$nifGuiones = $ok;
$nifGuiones[0] = 'A-12345678';
check(verifactuValidarDestinatario(...$nifGuiones) === null, 'el NIF con guiones se normaliza');

$sinNombre = $ok;
$sinNombre[1] = '';
check(verifactuValidarDestinatario(...$sinNombre) !== null, 'sin nombre se bloquea');

foreach ([2 => 'dirección', 3 => 'CP', 4 => 'ciudad', 5 => 'provincia'] as $i => $campo) {
    $incompleto = $ok;
    $incompleto[$i] = '';
    check(verifactuValidarDestinatario(...$incompleto) !== null, "sin {$campo} se bloquea");
}

check(str_contains((string)verifactuValidarDestinatario('', 'Cliente', '', '', '', ''), 'NIF'),
    'el error de NIF explica qué falta');
check(str_contains((string)verifactuValidarDestinatario('A12345678', 'Cliente', '', '', '', ''), 'dirección'),
    'el error de dirección explica qué falta');

echo "\n" . ($fail === 0 ? "CONTENIDO OK" : "$fail TEST(S) FALLIDOS") . "\n";
exit($fail === 0 ? 0 : 1);
