<?php
/**
 * Test de la exportación oficial: XML RegFactuSistemaFacturacion validado
 * contra SuministroLR.xsd, división en lotes y ZIP.
 *
 * Ejecutar: php tests/VerifactuExportTest.php
 */
require __DIR__ . '/../includes/verifactu_export.php';

$host   = getenv('TEST_DB_HOST') ?: '127.0.0.1';
$user   = getenv('TEST_DB_USER') ?: 'root';
$pass   = getenv('TEST_DB_PASS') ?: '';
$dbName = getenv('TEST_DB_NAME') ?: 'contable_verifactu_export_test';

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

$xsd = __DIR__ . '/../docs/verifactu/spec/SuministroLR.xsd';
libxml_set_external_entity_loader(function ($public, $system) {
    $system = (string)$system;
    if (str_contains($system, 'xmldsig-core-schema.xsd')) {
        return fopen(__DIR__ . '/../docs/verifactu/spec/xmldsig-core-schema.xsd', 'r');
    }
    if ($system !== '' && is_file($system)) {
        return fopen($system, 'r');
    }
    // SuministroLR.xsd importa SuministroInformacion.xsd con ruta relativa.
    $local = __DIR__ . '/../docs/verifactu/spec/' . basename($system);
    if (is_file($local)) {
        return fopen($local, 'r');
    }
    return null;
});

function xmlValido(string $xml, string $xsd): array {
    $doc = new DOMDocument();
    if (!$doc->loadXML($xml)) {
        return [false, 'XML mal formado'];
    }
    libxml_use_internal_errors(true);
    $ok = $doc->schemaValidate($xsd);
    $errores = [];
    foreach (libxml_get_errors() as $e) {
        $errores[] = trim($e->message);
    }
    libxml_clear_errors();
    return [$ok, implode(' | ', array_slice($errores, 0, 5))];
}

$emisor  = ['nombre' => 'Empresa Test SL', 'nif' => 'B12345678'];
$sistema = ['NombreRazon' => 'Empresa Test SL', 'NIF' => 'B12345678'];

$root = new PDO("mysql:host=$host;charset=utf8mb4", $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

try {
    $root->exec("DROP DATABASE IF EXISTS `$dbName`");
    $root->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $root->exec("USE `$dbName`");

    $sql = preg_replace('/--[^\n]*/', '', file_get_contents(__DIR__ . '/../config/install.sql'));
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
        if (!$stmt || preg_match('/^\s*SET\s+/i', $stmt)) continue;
        try { $root->exec($stmt); } catch (PDOException $e) { /* igual que el instalador */ }
    }
    $root->exec(file_get_contents(__DIR__ . '/../config/migrations/2027-01-15_verifactu.sql'));

    $root->exec("INSERT INTO clientes (nombre,nif,direccion,cp,ciudad,provincia)
                  VALUES ('Cliente Test SL','A12345678','Calle Mayor 1','28001','Madrid','Madrid')");
    $clienteId = (int)$root->lastInsertId();

    $crear = function (string $numero, float $base, float $cuota) use ($root, $clienteId): array {
        $root->prepare("INSERT INTO facturas_emitidas
            (numero,fecha,cliente_id,cliente_nombre,cliente_nif,
             cliente_direccion,cliente_cp,cliente_ciudad,cliente_provincia,
             base_imponible,porcentaje_iva,cuota_iva,porcentaje_irpf,cuota_irpf,
             total,liquido,estado,tipo_factura,trimestre)
            VALUES (?,'2026-03-10',?,?,?, 'Calle Mayor 1','28001','Madrid','Madrid',
             ?,21,?,0,0,?,?, 'borrador','normal',1)")
        ->execute([$numero, $clienteId, 'Cliente Test SL', 'A12345678',
                   $base, $cuota, $base + $cuota, $base + $cuota]);
        return [
            'id' => (int)$root->lastInsertId(), 'numero' => $numero, 'fecha' => '2026-03-10',
            'tipo_factura' => 'normal', 'base_imponible' => $base, 'porcentaje_iva' => 21,
            'cuota_iva' => $cuota, 'porcentaje_irpf' => 0, 'cuota_irpf' => 0,
            'total' => $base + $cuota, 'cliente_nombre' => 'Cliente Test SL',
            'cliente_nif' => 'A12345678',
        ];
    };

    $f1 = $crear('F20260001', 100, 21);
    $f2 = $crear('F20260002', 200, 42);

    $root->beginTransaction();
    $r1 = verifactuRegistrarAlta($root, $f1, [['descripcion' => 'Servicio uno']], 'alta', [
        'emisor' => $emisor, 'sistema' => $sistema, 'fecha_hora' => '2026-03-10T10:00:00+01:00',
    ]);
    $r2 = verifactuRegistrarAlta($root, $f2, [['descripcion' => 'Servicio dos']], 'alta', [
        'emisor' => $emisor, 'sistema' => $sistema, 'fecha_hora' => '2026-03-10T10:05:00+01:00',
    ]);
    $ra = verifactuRegistrarAnulacion($root, $f1, [
        'emisor' => $emisor, 'sistema' => $sistema, 'fecha_hora' => '2026-03-10T10:10:00+01:00',
    ]);
    $root->commit();

    // ── Selección por periodo ─────────────────────────────────────────
    $registros = verifactuRegistrosPeriodo($root, '2026-01-01', '2026-12-31');
    check(count($registros) === 3, 'el periodo devuelve los tres registros', (string)count($registros));
    check(array_map('intval', array_column($registros, 'id')) === [$r1['registro_id'], $r2['registro_id'], $ra['registro_id']],
        'los registros salen en el orden de la cadena');
    check(verifactuRegistrosPeriodo($root, '2025-01-01', '2025-12-31') === [],
        'un periodo sin registros devuelve una lista vacía');

    // ── XML de suministro ─────────────────────────────────────────────
    $xml = verifactuExportarSuministro($registros, $emisor);
    check(str_contains($xml, '<RegFactuSistemaFacturacion'), 'el XML es un RegFactuSistemaFacturacion');
    check(str_contains($xml, '<Cabecera>'), 'incluye la cabecera');
    check(str_contains($xml, 'ObligadoEmision'), 'incluye el obligado a emitir');
    check(str_contains($xml, '<NIF>B12345678</NIF>'), 'la cabecera normaliza el NIF del emisor');
    check(substr_count($xml, 'RegistroFactura') === 6, 'hay tres RegistroFactura (apertura y cierre)',
        (string)substr_count($xml, 'RegistroFactura'));
    check(strpos($xml, $r1['huella']) < strpos($xml, $r2['huella']),
        'los registros conservan el orden de la cadena');

    [$ok, $err] = xmlValido($xml, $xsd);
    check($ok, 'el XML de suministro valida contra SuministroLR.xsd', $err);

    // ── Lotes ─────────────────────────────────────────────────────────
    $lotes = verifactuExportarLotes($registros, $emisor);
    check(count($lotes) === 1, 'tres registros caben en un solo lote', (string)count($lotes));

    $lotes1 = verifactuExportarLotes($registros, $emisor, 1);
    check(count($lotes1) === 3, 'con lote de 1 salen tres XML', (string)count($lotes1));
    foreach ($lotes1 as $i => $lote) {
        [$ok, $err] = xmlValido($lote, $xsd);
        check($ok, 'el lote ' . ($i + 1) . ' valida contra el XSD', $err);
    }

    // ── ZIP ───────────────────────────────────────────────────────────
    $zipBin = verifactuExportarZip($lotes, 'verifactu_20260310', "Periodo: prueba\n");
    check(str_starts_with($zipBin, "PK"), 'el ZIP tiene firma PK');

    $tmp = tempnam(sys_get_temp_dir(), 'vftest_');
    file_put_contents($tmp, $zipBin);
    $zip = new ZipArchive();
    if ($zip->open($tmp) === true) {
        check($zip->numFiles === 2, 'el ZIP contiene el XML y el LEEME', (string)$zip->numFiles);
        check($zip->locateName('verifactu_20260310_001.xml') !== false, 'el ZIP contiene el XML del lote');
        check($zip->locateName('LEEME.txt') !== false, 'el ZIP contiene el LEEME');
        $zip->close();
    } else {
        check(false, 'el ZIP se puede abrir');
    }
    @unlink($tmp);

    // ── Errores controlados ───────────────────────────────────────────
    try {
        verifactuExportarSuministro($registros, ['nombre' => 'X', 'nif' => '123']);
        check(false, 'un NIF de emisor inválido debe fallar');
    } catch (InvalidArgumentException $e) {
        check(true, 'un NIF de emisor inválido lanza un error de negocio');
    }

    $malo = $registros;
    $malo[0]['xml'] = '<no-es-un-registro/>';
    try {
        verifactuExportarSuministro($malo, $emisor);
        check(false, 'un XML guardado inválido debe fallar');
    } catch (RuntimeException $e) {
        check(true, 'un XML guardado inválido no se exporta en silencio');
    }

    echo "\n" . ($fail === 0 ? "EXPORTACIÓN OK" : "$fail TEST(S) FALLIDOS") . "\n";
} finally {
    try { $root->exec("DROP DATABASE IF EXISTS `$dbName`"); } catch (Throwable) {}
}

exit($fail === 0 ? 0 : 1);
