<?php
/**
 * Test de la huella Veri*Factu con los vectores oficiales v0.1.2.
 * Ejecutar: php tests/VerifactuHuellaTest.php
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

// ── Vectores oficiales ────────────────────────────────────────────────
$h1 = '3C464DAF61ACB827C65FDA19F352A4E3BDC2C640E9E9FC4CC058073F38F12F60';
$h2 = 'F7B94CFD8924EDFF273501B01EE5153E4CE8F259766F88CF6ACB8935802A2B97';
$h3 = '177547C0D57AC74748561D054A9CEC14B4C4EA23D1BEFD6F2E69E3A388F90C68';

$factura1 = [
    'numero'       => '12345678/G33',
    'fecha'        => '2024-01-01',
    'tipo_factura' => 'normal',
    'cuota_iva'    => 12.35,
    'total'        => 123.45,
];
$factura2 = [
    'numero'       => '12345679/G34',
    'fecha'        => '2024-01-01',
    'tipo_factura' => 'normal',
    'cuota_iva'    => 12.35,
    'total'        => 123.45,
];

$datos1 = verifactuDatosAltaDesdeFactura($factura1, '2024-01-01T19:20:30+01:00', '89890001K');
$datos2 = verifactuDatosAltaDesdeFactura($factura2, '2024-01-01T19:20:35+01:00', '89890001K');
$datos3 = verifactuDatosAnulacionDesdeFactura($factura2, '2024-01-01T19:20:40+01:00', '89890001K');

check(verifactuCanonicalizar($datos1) ===
    'IDEmisorFactura=89890001K&NumSerieFactura=12345678/G33&FechaExpedicionFactura=01-01-2024&TipoFactura=F1&CuotaTotal=12.35&ImporteTotal=123.45&Huella=&FechaHoraHusoGenRegistro=2024-01-01T19:20:30+01:00',
    'cadena canónica del caso 1');

check(verifactuCalcularHuella($datos1) === $h1, 'vector oficial alta 1', verifactuCalcularHuella($datos1));

$datos2['Huella'] = $h1;
check(verifactuCalcularHuella($datos2) === $h2, 'vector oficial alta 2', verifactuCalcularHuella($datos2));

$datos3['Huella'] = $h2;
check(verifactuCalcularHuella($datos3) === $h3, 'vector oficial anulación', verifactuCalcularHuella($datos3));

// Vector adicional del ejemplo de validación No Veri*Factu (rectificativa R3)
$r3 = [
    'IDEmisorFactura'          => '89890001K',
    'NumSerieFactura'          => '12345678-G66',
    'FechaExpedicionFactura'   => '03-02-2025',
    'TipoFactura'              => 'R3',
    'CuotaTotal'               => '41.4',
    'ImporteTotal'             => '241.4',
    'Huella'                   => 'C9AF4AF1EF5EBBA700350DE3EEF12C2D355C56AC56F13DB2A25E0031BD2B7ED5',
    'FechaHoraHusoGenRegistro' => '2025-02-03T14:30:00+01:00',
];
check(verifactuCalcularHuella($r3) === 'FF954378B64ED331A9B2366AD317D86E9DEC1716B12DD0ACCB172A6DC4C105AA',
    'vector oficial rectificativa R3 (validación no verificable)', verifactuCalcularHuella($r3));

// Recorte de espacios en los valores
$trim = ['NumSerieFactura' => '  12345678 / G33  '];
check(verifactuCanonicalizar($trim) === 'NumSerieFactura=12345678 / G33', 'recorta espacios de los valores');

// Tipo de factura rectificativa
$rect = ['numero' => 'R20260001', 'fecha' => '2026-12-18', 'tipo_factura' => 'rectificativa', 'cuota_iva' => 0, 'total' => -24.20];
$datosRect = verifactuDatosAltaDesdeFactura($rect, '2026-12-18T10:00:00+01:00', '89890001K');
check($datosRect['TipoFactura'] === 'R1', 'una rectificativa usa TipoFactura R1');

// Huso horario independiente de la zona configurada en PHP
$utc = new DateTimeImmutable('2026-01-15 10:00:00', new DateTimeZone('UTC'));
$antes = verifactuFechaHoraHuso($utc);
$zonaOriginal = date_default_timezone_get();
date_default_timezone_set('America/New_York');
$despues = verifactuFechaHoraHuso($utc);
date_default_timezone_set($zonaOriginal);
check($antes === '2026-01-15T11:00:00+01:00', 'el sello se convierte a Europe/Madrid', $antes);
check($antes === $despues, 'cambiar la zona del servidor no altera el sello', $despues);

// ── Secuencia encadenada en una BD temporal ──────────────────────────
$host = getenv('TEST_DB_HOST') ?: '127.0.0.1';
$user = getenv('TEST_DB_USER') ?: 'root';
$pass = getenv('TEST_DB_PASS') ?: '';
$dbName = getenv('TEST_DB_NAME') ?: 'contable_huella_test';

$root = new PDO("mysql:host=$host;charset=utf8mb4", $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

try {
    $root->exec("DROP DATABASE IF EXISTS `$dbName`");
    $root->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4");
    $root->exec("USE `$dbName`");
    $root->exec("CREATE TABLE verifactu_secuencia (
        id                 TINYINT NOT NULL PRIMARY KEY,
        ultima_huella      CHAR(64) NULL,
        ultimo_registro_id BIGINT NULL,
        actualizado_en     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $root->exec("INSERT INTO verifactu_secuencia (id) VALUES (1)");

    $root->beginTransaction();
    $r1 = verifactuSiguienteHuella($root, $datos1);
    check($r1['huella'] === $h1, 'secuencia: primera huella', $r1['huella']);
    check($r1['huella_anterior'] === '', 'secuencia: primera huella anterior vacía', $r1['huella_anterior']);

    $r2 = verifactuSiguienteHuella($root, $datos2);
    check($r2['huella'] === $h2, 'secuencia: segunda huella', $r2['huella']);
    check($r2['huella_anterior'] === $h1, 'secuencia: segunda encadena con la primera', $r2['huella_anterior']);

    $r3 = verifactuSiguienteHuella($root, $datos3);
    check($r3['huella'] === $h3, 'secuencia: anulación', $r3['huella']);
    check($r3['huella_anterior'] === $h2, 'secuencia: anulación encadena con la segunda', $r3['huella_anterior']);

    $ultima = $root->query("SELECT ultima_huella FROM verifactu_secuencia WHERE id=1")->fetchColumn();
    check($ultima === $h3, 'secuencia: se guarda la última huella', (string)$ultima);
    $root->commit();
} finally {
    try { $root->exec("DROP DATABASE IF EXISTS `$dbName`"); } catch (Throwable) {}
}

echo "\n" . ($fail === 0 ? "HUELLA Y SECUENCIA OK" : "$fail TEST(S) FALLIDOS") . "\n";
exit($fail === 0 ? 0 : 1);
