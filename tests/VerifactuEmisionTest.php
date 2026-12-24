<?php
/**
 * Test de integración: emite un borrador con emitirFactura() contra una BD
 * temporal y comprueba que la factura queda sellada con su registro oficial.
 *
 * Ejecutar: php tests/VerifactuEmisionTest.php
 */

// getDB() usa DB_NAME de config/database.php. Se define antes para que el
// test trabaje sobre una base temporal y nunca sobre la base real.
error_reporting(E_ALL & ~E_WARNING);
define('DB_NAME', 'contable_emision_verifactu_test');

require __DIR__ . '/../includes/functions.php';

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

$admin = new PDO('mysql:host=' . DB_HOST . ';charset=utf8mb4', DB_USER, DB_PASS, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

try {
    $admin->exec("DROP DATABASE IF EXISTS `" . DB_NAME . "`");
    $admin->exec("CREATE DATABASE `" . DB_NAME . "` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $admin->exec("USE `" . DB_NAME . "`");

    $sql = preg_replace('/--[^\n]*/', '', file_get_contents(__DIR__ . '/../config/install.sql'));
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
        if (!$stmt || preg_match('/^\s*SET\s+/i', $stmt)) continue;
        try { $admin->exec($stmt); } catch (PDOException $e) { /* igual que el instalador */ }
    }
    $admin->exec(file_get_contents(__DIR__ . '/../config/migrations/2027-01-15_verifactu.sql'));

    $admin->exec("INSERT INTO clientes (nombre,nif,direccion,cp,ciudad,provincia)
                  VALUES ('Cliente Emisión SL','A12345678','Calle Mayor 1','28001','Madrid','Madrid')");
    $clienteId = (int)$admin->lastInsertId();

    $admin->prepare("INSERT INTO facturas_emitidas
        (numero,fecha,cliente_id,cliente_nombre,cliente_nif,
         cliente_direccion,cliente_cp,cliente_ciudad,cliente_provincia,
         base_imponible,porcentaje_iva,cuota_iva,porcentaje_irpf,cuota_irpf,
         total,liquido,estado,tipo_factura,trimestre)
        VALUES (NULL,'2026-02-10',?,?,?, 'Calle Mayor 1','28001','Madrid','Madrid',
         100,21,21,0,0,121,121,'borrador','normal',1)")
        ->execute([$clienteId, 'Cliente Emisión SL', 'A12345678']);
    $facturaId = (int)$admin->lastInsertId();
    $admin->prepare("INSERT INTO facturas_emitidas_lineas
        (factura_id,orden,cantidad,descripcion,precio,total) VALUES (?,0,1,'Servicio profesional',100,100)")
        ->execute([$facturaId]);

    // ── Emisión real ──────────────────────────────────────────────────
    $r = emitirFactura($facturaId);
    check($r['ok'] === true, 'emitirFactura devuelve ok', (string)($r['error'] ?? ''));
    check(!empty($r['numero']), 'se asigna un número definitivo');

    $db = getDB();
    $f = $db->query("SELECT numero, estado, huella, registro_alta_id FROM facturas_emitidas WHERE id=$facturaId")
            ->fetch(PDO::FETCH_ASSOC);
    check($f['estado'] === 'emitida', 'la factura queda emitida');
    check(strlen((string)$f['huella']) === 64, 'la factura queda sellada con una huella SHA-256');
    check((int)$f['registro_alta_id'] > 0, 'la factura apunta a su registro de alta');

    $reg = $db->query("SELECT tipo, numero, huella, xml, estado_envio
                       FROM verifactu_registros WHERE id=" . (int)$f['registro_alta_id'])
              ->fetch(PDO::FETCH_ASSOC);
    check($reg && $reg['tipo'] === 'alta', 'existe el registro de alta');
    check($reg['huella'] === $f['huella'], 'la huella del registro coincide con la de la factura');
    check($reg['numero'] === $f['numero'], 'el registro lleva el número de la factura');
    check($reg['estado_envio'] === 'no_aplica', 'en modalidad no verificable no se envía');
    check(str_contains($reg['xml'], '<RegistroAlta'), 'el XML guardado es un RegistroAlta');
    check(str_contains($reg['xml'], '<PrimerRegistro>S</PrimerRegistro>'), 'es el primer registro de la cadena');
    check(str_contains($reg['xml'], '<ImporteTotal>121.00</ImporteTotal>'), 'el importe total es el de la factura');

    // ── La factura ya no se puede volver a emitir ──────────────────────
    $r2 = emitirFactura($facturaId);
    check($r2['ok'] === false, 'no se puede emitir dos veces la misma factura');

    // ── Segundo alta encadenada ───────────────────────────────────────
    $admin->prepare("INSERT INTO facturas_emitidas
        (numero,fecha,cliente_id,cliente_nombre,cliente_nif,
         cliente_direccion,cliente_cp,cliente_ciudad,cliente_provincia,
         base_imponible,porcentaje_iva,cuota_iva,porcentaje_irpf,cuota_irpf,
         total,liquido,estado,tipo_factura,trimestre)
        VALUES (NULL,'2026-02-11',?,?,?, 'Calle Mayor 1','28001','Madrid','Madrid',
         50,21,10.5,0,0,60.5,60.5,'borrador','normal',1)")
        ->execute([$clienteId, 'Cliente Emisión SL', 'A12345678']);
    $factura2Id = (int)$admin->lastInsertId();
    $admin->prepare("INSERT INTO facturas_emitidas_lineas
        (factura_id,orden,cantidad,descripcion,precio,total) VALUES (?,0,1,'Segundo servicio',50,50)")
        ->execute([$factura2Id]);

    $r3 = emitirFactura($factura2Id);
    check($r3['ok'] === true, 'la segunda factura se emite', (string)($r3['error'] ?? ''));

    $f2 = $db->query("SELECT huella, registro_alta_id FROM facturas_emitidas WHERE id=$factura2Id")
             ->fetch(PDO::FETCH_ASSOC);
    $reg2 = $db->query("SELECT huella_anterior, xml FROM verifactu_registros WHERE id=" . (int)$f2['registro_alta_id'])
                ->fetch(PDO::FETCH_ASSOC);
    check($reg2['huella_anterior'] === $f['huella'], 'la segunda alta encadena con la primera');
    check(str_contains($reg2['xml'], '<RegistroAnterior>'), 'el segundo XML lleva RegistroAnterior');

    // ── Anulación encadenada ───────────────────────────────────────────
    $db->beginTransaction();
    $anulacion = verifactuRegistrarAnulacion($db, [
        'id'     => $facturaId,
        'numero' => $f['numero'],
        'fecha'  => '2026-02-10',
    ]);
    $db->exec("UPDATE facturas_emitidas SET estado='cancelada' WHERE id=$facturaId");
    $db->commit();

    check($anulacion['huella_anterior'] === $f2['huella'], 'la anulación encadena con el último registro');
    check($db->query("SELECT estado FROM facturas_emitidas WHERE id=$facturaId")->fetchColumn() === 'cancelada',
        'la factura queda cancelada');

    // ── Factura no simplificada sin NIF/dirección: no se emite ────────
    $admin->prepare("INSERT INTO facturas_emitidas
        (numero,fecha,cliente_id,cliente_nombre,cliente_nif,
         cliente_direccion,cliente_cp,cliente_ciudad,cliente_provincia,
         base_imponible,porcentaje_iva,cuota_iva,porcentaje_irpf,cuota_irpf,
         total,liquido,estado,tipo_factura,trimestre)
        VALUES (NULL,'2026-02-13',NULL,?,?, '', '', '', '',
         10,21,2.1,0,0,12.1,12.1,'borrador','normal',1)")
        ->execute(['Cliente sin NIF', '']);
    $facturaSinNif = (int)$admin->lastInsertId();
    $admin->prepare("INSERT INTO facturas_emitidas_lineas
        (factura_id,orden,cantidad,descripcion,precio,total) VALUES (?,0,1,'Servicio',10,10)")
        ->execute([$facturaSinNif]);

    $rSinNif = emitirFactura($facturaSinNif);
    check($rSinNif['ok'] === false, 'una factura sin NIF no se emite');
    check(str_contains((string)($rSinNif['error'] ?? ''), 'NIF'), 'el error explica que falta el NIF',
        (string)($rSinNif['error'] ?? ''));
    $fSinNif = $db->query("SELECT numero, estado FROM facturas_emitidas WHERE id=$facturaSinNif")->fetch(PDO::FETCH_ASSOC);
    check($fSinNif['estado'] === 'borrador' && $fSinNif['numero'] === null,
        'la factura sin NIF sigue en borrador y sin número');

    // ── Fallo a mitad: sin secuencia no se emite ni se consume número ──
    $admin->prepare("INSERT INTO facturas_emitidas
        (numero,fecha,cliente_id,cliente_nombre,cliente_nif,
         cliente_direccion,cliente_cp,cliente_ciudad,cliente_provincia,
         base_imponible,porcentaje_iva,cuota_iva,porcentaje_irpf,cuota_irpf,
         total,liquido,estado,tipo_factura,trimestre)
        VALUES (NULL,'2026-02-12',?,?,?, 'Calle Mayor 1','28001','Madrid','Madrid',
         10,21,2.1,0,0,12.1,12.1,'borrador','normal',1)")
        ->execute([$clienteId, 'Cliente Emisión SL', 'A12345678']);
    $factura3Id = (int)$admin->lastInsertId();
    $admin->prepare("INSERT INTO facturas_emitidas_lineas
        (factura_id,orden,cantidad,descripcion,precio,total) VALUES (?,0,1,'Tercer servicio',10,10)")
        ->execute([$factura3Id]);

    $admin->exec("RENAME TABLE verifactu_secuencia TO verifactu_secuencia_off");
    $rFallo = emitirFactura($factura3Id);
    $admin->exec("RENAME TABLE verifactu_secuencia_off TO verifactu_secuencia");

    check($rFallo['ok'] === false, 'la emisión falla si no se puede registrar la huella');
    $f3 = $db->query("SELECT numero, estado FROM facturas_emitidas WHERE id=$factura3Id")->fetch(PDO::FETCH_ASSOC);
    check($f3['estado'] === 'borrador', 'el borrador sigue en borrador tras el fallo');
    check($f3['numero'] === null, 'el fallo no consume número de factura');
    check((int)$db->query("SELECT COUNT(*) FROM verifactu_registros WHERE factura_id=$factura3Id")->fetchColumn() === 0,
        'el fallo no deja un registro huérfano');

    echo "\n" . ($fail === 0 ? "EMISIÓN INTEGRADA OK" : "$fail TEST(S) FALLIDOS") . "\n";
} finally {
    try { $admin->exec("DROP DATABASE IF EXISTS `" . DB_NAME . "`"); } catch (Throwable) {}
}

exit($fail === 0 ? 0 : 1);
