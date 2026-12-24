<?php
/**
 * Test del registro oficial XML y de la cadena de alta, anulación y
 * rectificación. Valida cada XML contra SuministroInformacion.xsd.
 *
 * Ejecutar: php tests/VerifactuRegistroTest.php
 */
require __DIR__ . '/../includes/verifactu_xml.php';

$host   = getenv('TEST_DB_HOST') ?: '127.0.0.1';
$user   = getenv('TEST_DB_USER') ?: 'root';
$pass   = getenv('TEST_DB_PASS') ?: '';
$dbName = getenv('TEST_DB_NAME') ?: 'contable_verifactu_registro_test';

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

$xsd = __DIR__ . '/../docs/verifactu/spec/SuministroInformacion.xsd';

// El XSD oficial importa xmldsig desde una URL. Se redirige al archivo local
// para que la validación no dependa de internet.
libxml_set_external_entity_loader(function ($public, $system) {
    $system = (string)$system;
    if (str_contains($system, 'xmldsig-core-schema.xsd')) {
        return fopen(__DIR__ . '/../docs/verifactu/spec/xmldsig-core-schema.xsd', 'r');
    }
    if ($system !== '' && is_file($system)) {
        return fopen($system, 'r');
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

$emisor = ['nombre' => 'Empresa Test SL', 'nif' => 'B12345678'];
$sistema = [
    'NombreRazon'              => 'Empresa Test SL',
    'NIF'                      => 'B12345678',
    'NombreSistemaInformatico' => 'Libro Contable',
    'IdSistemaInformatico'     => 'LC',
    'Version'                  => '9.9.9',
    'NumeroInstalacion'        => '1',
];

$root = new PDO("mysql:host=$host;charset=utf8mb4", $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

try {
    $root->exec("DROP DATABASE IF EXISTS `$dbName`");
    $root->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $root->exec("USE `$dbName`");

    $sql = file_get_contents(__DIR__ . '/../config/install.sql');
    $sql = preg_replace('/--[^\n]*/', '', $sql);
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
        if (!$stmt || preg_match('/^\s*SET\s+/i', $stmt)) continue;
        try { $root->exec($stmt); } catch (PDOException $e) { /* igual que el instalador */ }
    }
    $root->exec(file_get_contents(__DIR__ . '/../config/migrations/2027-01-15_verifactu.sql'));

    $root->exec("INSERT INTO clientes (nombre,nif,direccion,cp,ciudad,provincia)
                  VALUES ('Cliente Test SL','A12345678','Calle Mayor 1','28001','Madrid','Madrid')");
    $clienteId = (int)$root->lastInsertId();

    /** Inserta un borrador y devuelve el array que usará el registro. */
    $crearBorrador = function (array $datos) use ($root, $clienteId): array {
        $root->prepare("INSERT INTO facturas_emitidas
            (numero,fecha,cliente_id,cliente_nombre,cliente_nif,
             cliente_direccion,cliente_cp,cliente_ciudad,cliente_provincia,
             base_imponible,porcentaje_iva,cuota_iva,porcentaje_irpf,cuota_irpf,
             total,liquido,estado,tipo_factura,rectifica_a,motivo_rectificacion,trimestre)
            VALUES (?,'2026-01-15',?,?,?, 'Calle Mayor 1','28001','Madrid','Madrid',
             ?,21,?,0,0,?,?, 'borrador',?,?,?,1)")
        ->execute([
            $datos['numero'], $clienteId, 'Cliente Test SL', 'A12345678',
            $datos['base'], $datos['cuota'], $datos['total'], $datos['total'],
            $datos['tipo'] ?? 'normal', $datos['rectifica_a'] ?? null,
            $datos['motivo'] ?? null,
        ]);
        $datos['id'] = (int)$root->lastInsertId();
        $datos['cliente_nombre'] = 'Cliente Test SL';
        $datos['cliente_nif'] = 'A12345678';
        $datos['base_imponible'] = $datos['base'];
        $datos['porcentaje_iva'] = 21;
        $datos['cuota_iva'] = $datos['cuota'];
        $datos['tipo_factura'] = $datos['tipo'] ?? 'normal';
        $datos['fecha'] = '2026-01-15';
        return $datos;
    };

    $selllar = function (int $id, array $r, string $tipo = 'alta') use ($root): void {
        $root->prepare("UPDATE facturas_emitidas
                        SET numero=?, estado='emitida', emitida_en=NOW(), huella=?, registro_alta_id=?
                        WHERE id=?")
             ->execute([$r['numero'], $r['huella'], $r['registro_id'], $id]);
    };

    // ── Alta 1 ────────────────────────────────────────────────────────
    $f1 = $crearBorrador(['numero' => 'F20260001', 'base' => 100.00, 'cuota' => 21.00, 'total' => 121.00]);
    $lineas1 = [['descripcion' => 'Servicio de desarrollo web']];
    $f1['numero'] = 'F20260001';

    $root->beginTransaction();
    $r1 = verifactuRegistrarAlta($root, $f1, $lineas1, 'alta', [
        'emisor' => $emisor, 'sistema' => $sistema, 'fecha_hora' => '2026-01-15T10:00:00+01:00',
    ]);
    $root->commit();
    $selllar($f1['id'], ['numero' => 'F20260001'] + $r1);

    check($r1['huella_anterior'] === '', 'la primera huella anterior está vacía');
    check(str_contains($r1['xml'], '<PrimerRegistro>S</PrimerRegistro>'), 'el primer registro marca PrimerRegistro=S');
    check(str_contains($r1['xml'], '<TipoFactura>F1</TipoFactura>'), 'el alta normal usa TipoFactura F1');
    check(str_contains($r1['xml'], '<DescripcionOperacion>Servicio de desarrollo web</DescripcionOperacion>'),
        'la descripción sale de las líneas');
    check(str_contains($r1['xml'], '<FechaHoraHusoGenRegistro>2026-01-15T10:00:00+01:00</FechaHoraHusoGenRegistro>'),
        'el sello lleva fecha, hora y huso');
    check(str_contains($r1['xml'], '<TipoHuella>01</TipoHuella>'), 'TipoHuella es SHA-256 (01)');

    [$ok, $err] = xmlValido($r1['xml'], $xsd);
    check($ok, 'el XML de alta valida contra el XSD oficial', $err);

    $huella1 = $r1['huella'];
    $esperada1 = verifactuCalcularHuella(verifactuDatosAltaDesdeFactura($f1, '2026-01-15T10:00:00+01:00', 'B12345678'));
    check($huella1 === $esperada1, 'la huella guardada coincide con el cálculo oficial');

    // ── Alta 2: encadenada con la primera ─────────────────────────────
    $f2 = $crearBorrador(['numero' => 'F20260002', 'base' => 200.00, 'cuota' => 42.00, 'total' => 242.00]);
    $f2['numero'] = 'F20260002';
    $root->beginTransaction();
    $r2 = verifactuRegistrarAlta($root, $f2, [['descripcion' => 'Mantenimiento anual']], 'alta', [
        'emisor' => $emisor, 'sistema' => $sistema, 'fecha_hora' => '2026-01-15T10:05:00+01:00',
    ]);
    $root->commit();
    $selllar($f2['id'], ['numero' => 'F20260002'] + $r2);

    check($r2['huella_anterior'] === $huella1, 'la segunda huella encadena con la primera');
    check(str_contains($r2['xml'], '<RegistroAnterior>'), 'el segundo XML lleva RegistroAnterior');
    check(str_contains($r2['xml'], '<NumSerieFactura>F20260001</NumSerieFactura>'), 'RegistroAnterior referencia la factura previa');
    check(str_contains($r2['xml'], '<Huella>' . $huella1 . '</Huella>'), 'RegistroAnterior lleva la huella previa');
    [$ok, $err] = xmlValido($r2['xml'], $xsd);
    check($ok, 'el XML del segundo alta valida contra el XSD', $err);

    // ── Anulación de la primera ────────────────────────────────────────
    $root->beginTransaction();
    $ra = verifactuRegistrarAnulacion($root, $f1, [
        'emisor' => $emisor, 'sistema' => $sistema, 'fecha_hora' => '2026-01-15T10:10:00+01:00',
    ]);
    $root->exec("UPDATE facturas_emitidas SET estado='cancelada' WHERE id={$f1['id']}");
    $root->commit();

    check($ra['huella_anterior'] === $r2['huella'], 'la anulación encadena con el último registro');
    check(str_contains($ra['xml'], '<RegistroAnulacion'), 'el XML es de anulación');
    check(str_contains($ra['xml'], '<NumSerieFacturaAnulada>F20260001</NumSerieFacturaAnulada>'),
        'la anulación referencia el número anulado');
    [$ok, $err] = xmlValido($ra['xml'], $xsd);
    check($ok, 'el XML de anulación valida contra el XSD', $err);

    // ── Rectificativa por diferencias ─────────────────────────────────
    $f3 = $crearBorrador([
        'numero' => 'R20260001', 'base' => -20.00, 'cuota' => -4.20, 'total' => -24.20,
        'tipo' => 'rectificativa', 'rectifica_a' => $f2['id'], 'motivo' => 'Precio incorrecto',
    ]);
    $f3['numero'] = 'R20260001';
    $f3['rectifica_numero'] = 'F20260002';
    $f3['rectifica_fecha'] = '2026-01-15';
    $f3['motivo_rectificacion'] = 'Precio incorrecto';

    $root->beginTransaction();
    $rr = verifactuRegistrarAlta($root, $f3, [['descripcion' => 'Rectificación F20260002']], 'rectificacion', [
        'emisor' => $emisor, 'sistema' => $sistema, 'fecha_hora' => '2026-01-15T10:15:00+01:00',
    ]);
    $root->commit();
    $selllar($f3['id'], ['numero' => 'R20260001'] + $rr, 'rectificacion');

    check(str_contains($rr['xml'], '<TipoFactura>R1</TipoFactura>'), 'la rectificativa usa TipoFactura R1');
    check(str_contains($rr['xml'], '<TipoRectificativa>I</TipoRectificativa>'), 'la rectificativa por diferencias es incremental (I)');
    check(str_contains($rr['xml'], '<NumSerieFactura>F20260002</NumSerieFactura>'), 'la rectificativa referencia la factura original');
    check(str_contains($rr['xml'], '<ImporteTotal>-24.20</ImporteTotal>'), 'el importe negativo se escribe con signo');
    [$ok, $err] = xmlValido($rr['xml'], $xsd);
    check($ok, 'el XML de rectificativa valida contra el XSD', $err);

    // ── Persistencia y secuencia ──────────────────────────────────────
    $cuenta = (int)$root->query("SELECT COUNT(*) FROM verifactu_registros")->fetchColumn();
    check($cuenta === 4, 'se guardan los cuatro registros', (string)$cuenta);
    $ultimo = (int)$root->query("SELECT ultimo_registro_id FROM verifactu_secuencia WHERE id=1")->fetchColumn();
    check($ultimo === $rr['registro_id'], 'la secuencia apunta al último registro');
    $xmlGuardado = $root->query("SELECT xml FROM verifactu_registros WHERE id={$rr['registro_id']}")->fetchColumn();
    check($xmlGuardado === $rr['xml'], 'el XML guardado es el generado');

    // ── Huella con IRPF y negativos estable ───────────────────────────
    $conIrpf = $f1;
    $conIrpf['porcentaje_irpf'] = 15;
    $conIrpf['cuota_irpf'] = 15;
    $h1 = verifactuCalcularHuella(verifactuDatosAltaDesdeFactura($conIrpf, '2026-01-15T10:00:00+01:00', 'B12345678'));
    $h2 = verifactuCalcularHuella(verifactuDatosAltaDesdeFactura($conIrpf, '2026-01-15T10:00:00+01:00', 'B12345678'));
    check($h1 === $h2, 'la huella con IRPF es estable');
    check(strlen($h1) === 64, 'la huella tiene 64 caracteres SHA-256');

    // ── Casos límite del XML (sin insertar en la cadena real) ──────────
    $cadenaSim = [
        'huella'            => str_repeat('A', 64),
        'huella_anterior'   => '',
        'registro_anterior' => null,
        'primer_registro'   => true,
    ];

    $sinNif = $f1;
    $sinNif['cliente_nif'] = '';
    $sinNif['cliente_nombre'] = 'Cliente sin NIF';
    $xmlSinNif = verifactuXmlAlta($sinNif, $lineas1, $cadenaSim, ['emisor' => $emisor, 'sistema' => $sistema]);
    check(!str_contains($xmlSinNif, '<Destinatarios>'), 'sin NIF no se inventa un destinatario');
    [$ok, $err] = xmlValido($xmlSinNif, $xsd);
    check($ok, 'el XML sin NIF de cliente valida contra el XSD', $err);

    $raro = $f1;
    $raro['cliente_nombre'] = str_repeat('Ñandú & Cía <test> ', 20);
    $raro['notas'] = "Línea 1\nLínea 2";
    $xmlRaro = verifactuXmlAlta($raro, [['descripcion' => 'Servicio & soporte <urgente>']], $cadenaSim, [
        'emisor' => $emisor, 'sistema' => $sistema,
    ]);
    check(str_contains($xmlRaro, 'Servicio &amp; soporte &lt;urgente&gt;'), 'el XML escapa & y < correctamente');
    [$ok, $err] = xmlValido($xmlRaro, $xsd);
    check($ok, 'el XML con caracteres especiales valida contra el XSD', $err);

    $cero = $f1;
    $cero['base_imponible'] = 0;
    $cero['porcentaje_iva'] = 0;
    $cero['cuota_iva'] = 0;
    $cero['total'] = 0;
    $xmlCero = verifactuXmlAlta($cero, [['descripcion' => 'Cortesía']], $cadenaSim, [
        'emisor' => $emisor, 'sistema' => $sistema,
    ]);
    check(str_contains($xmlCero, '<ImporteTotal>0.00</ImporteTotal>'), 'un importe cero se escribe 0.00');
    [$ok, $err] = xmlValido($xmlCero, $xsd);
    check($ok, 'el XML con importe cero valida contra el XSD', $err);

    // ── Concurrencia: la segunda conexión no lee la secuencia bloqueada ──
    $db2 = new PDO("mysql:host=$host;dbname=$dbName;charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $root->beginTransaction();
    verifactuEstadoCadena($root);   // bloquea la fila de secuencia
    $db2->beginTransaction();
    try {
        $db2->query("SELECT ultima_huella FROM verifactu_secuencia WHERE id=1 FOR UPDATE NOWAIT");
        check(false, 'la segunda conexión no puede leer la secuencia mientras está bloqueada');
    } catch (PDOException $e) {
        check(true, 'la segunda conexión queda bloqueada por la secuencia');
    }
    $db2->rollBack();
    $root->rollBack();

    echo "\n" . ($fail === 0 ? "REGISTRO Y XML OK" : "$fail TEST(S) FALLIDOS") . "\n";
} finally {
    try { $root->exec("DROP DATABASE IF EXISTS `$dbName`"); } catch (Throwable) {}
}

exit($fail === 0 ? 0 : 1);
