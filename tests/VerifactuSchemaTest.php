<?php
/**
 * Test de esquema Veri*Factu.
 * Crea una BD temporal, ejecuta install.sql como el instalador y aplica la
 * migración 2027-01-15_verifactu.sql completa (triggers).
 *
 * Ejecutar: php tests/VerifactuSchemaTest.php
 */

$host   = getenv('TEST_DB_HOST') ?: '127.0.0.1';
$user   = getenv('TEST_DB_USER') ?: 'root';
$pass   = getenv('TEST_DB_PASS') ?: '';
$dbName = getenv('TEST_DB_NAME') ?: 'contable_verifactu_test';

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

function expectPdoError(callable $fn, string $needle, string $label): void {
    global $fail;
    try {
        $fn();
        $fail++;
        echo "FAIL $label (no se lanzó excepción)\n";
    } catch (PDOException $e) {
        if (stripos($e->getMessage(), $needle) !== false) {
            echo "OK   $label\n";
        } else {
            $fail++;
            echo "FAIL $label -> " . $e->getMessage() . "\n";
        }
    }
}

$root = new PDO("mysql:host=$host;charset=utf8mb4", $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

try {
    $root->exec("DROP DATABASE IF EXISTS `$dbName`");
    $root->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $root->exec("USE `$dbName`");

    // 1. Instalar el esquema como lo hace install.php (splitter por ;)
    $sql = file_get_contents(__DIR__ . '/../config/install.sql');
    $sql = preg_replace('/--[^\n]*/', '', $sql);
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
        if (!$stmt || preg_match('/^\s*SET\s+/i', $stmt)) continue;
        try { $root->exec($stmt); } catch (PDOException $e) { /* igual que el instalador */ }
    }

    // 2. Aplicar la migración completa (triggers)
    $migration = file_get_contents(__DIR__ . '/../config/migrations/2027-01-15_verifactu.sql');
    $root->exec($migration);
    echo "OK   migración aplicada\n";

    // 3. Estructura
    foreach (['verifactu_registros', 'verifactu_eventos', 'verifactu_secuencia'] as $table) {
        $st = $root->query("SHOW TABLES LIKE '$table'");
        check((bool)$st->fetch(), "existe la tabla $table");
    }
    $cols = array_column($root->query("SHOW COLUMNS FROM facturas_emitidas")->fetchAll(), 'Field');
    check(in_array('huella', $cols, true), 'facturas_emitidas.huella existe');
    check(in_array('registro_alta_id', $cols, true), 'facturas_emitidas.registro_alta_id existe');
    foreach (['cliente_direccion', 'cliente_cp', 'cliente_ciudad', 'cliente_provincia'] as $col) {
        check(in_array($col, $cols, true), "facturas_emitidas.$col existe");
    }

    // 4. Factura emitida: datos fiscales y del cliente inmutables
    $root->exec("INSERT INTO clientes (nombre,nif,direccion,cp,ciudad,provincia)
                  VALUES ('Cliente Test','00000000T','Calle 1','28001','Madrid','Madrid')");
    $clienteId = (int)$root->lastInsertId();

    $root->exec("INSERT INTO facturas_emitidas
        (numero,fecha,cliente_id,cliente_nombre,cliente_nif,
         cliente_direccion,cliente_cp,cliente_ciudad,cliente_provincia,
         base_imponible,porcentaje_iva,cuota_iva,porcentaje_irpf,cuota_irpf,
         total,liquido,estado,tipo_factura,trimestre,emitida_en)
        VALUES ('F20990001','2099-01-01',$clienteId,'Cliente Test','00000000T',
                'Calle 1','28001','Madrid','Madrid',100,21,21,0,0,121,121,
                'emitida','normal',1,NOW())");
    $facturaId = (int)$root->lastInsertId();

    $root->exec("UPDATE clientes SET direccion='Calle 2' WHERE id=$clienteId");
    check($root->query("SELECT cliente_direccion FROM facturas_emitidas WHERE id=$facturaId")->fetchColumn() === 'Calle 1',
        'editar el cliente no altera la dirección de la factura emitida');
    expectPdoError(fn() => $root->exec("UPDATE facturas_emitidas SET cliente_direccion='Calle 3' WHERE id=$facturaId"),
        'datos fiscales', 'no se modifica la dirección de una factura emitida');

    expectPdoError(fn() => $root->exec("UPDATE facturas_emitidas SET base_imponible=999 WHERE id=$facturaId"),
        'datos fiscales', 'no se modifica la base de una factura emitida');
    expectPdoError(fn() => $root->exec("UPDATE facturas_emitidas SET numero='F20990002' WHERE id=$facturaId"),
        'datos fiscales', 'no se modifica el número de una factura emitida');

    $root->exec("UPDATE facturas_emitidas SET estado='pagada' WHERE id=$facturaId");
    check($root->query("SELECT estado FROM facturas_emitidas WHERE id=$facturaId")->fetchColumn() === 'pagada',
        'sí se permite cambiar el estado comercial a pagada');

    // 5. Sellado inicial de huella/registro (NULL -> valor), solo una vez
    $root->exec("INSERT INTO verifactu_registros
        (factura_id,tipo,serie,numero,fecha,huella,huella_anterior,xml,estado_envio)
        VALUES ($facturaId,'alta','F','20990001','2099-01-01',REPEAT('a',64),REPEAT('0',64),'<xml/>','no_aplica')");
    $registroId = (int)$root->lastInsertId();

    $root->exec("UPDATE facturas_emitidas SET huella=REPEAT('a',64), registro_alta_id=$registroId WHERE id=$facturaId");
    check($root->query("SELECT huella FROM facturas_emitidas WHERE id=$facturaId")->fetchColumn() === str_repeat('a', 64),
        'se permite el sellado inicial de huella y registro_alta_id');
    expectPdoError(fn() => $root->exec("UPDATE facturas_emitidas SET huella=REPEAT('b',64) WHERE id=$facturaId"),
        'datos fiscales', 'no se puede cambiar una huella ya sellada');

    expectPdoError(fn() => $root->exec("UPDATE facturas_emitidas SET estado='borrador' WHERE id=$facturaId"),
        'volver a borrador', 'una factura emitida no puede volver a borrador');

    expectPdoError(fn() => $root->exec("DELETE FROM facturas_emitidas WHERE id=$facturaId"),
        'eliminar', 'no se puede eliminar una factura emitida');

    // 6. Append-only de registros y eventos
    expectPdoError(fn() => $root->exec("UPDATE verifactu_registros SET xml='<otro/>' WHERE id=$registroId"),
        'append-only', 'no se modifica un registro Veri*Factu');
    expectPdoError(fn() => $root->exec("DELETE FROM verifactu_registros WHERE id=$registroId"),
        'append-only', 'no se elimina un registro Veri*Factu');

    $root->exec("INSERT INTO verifactu_eventos (tipo,huella,huella_anterior,datos)
                  VALUES ('sistema',REPEAT('b',64),REPEAT('0',64),'{}')");
    $eventoId = (int)$root->lastInsertId();
    expectPdoError(fn() => $root->exec("UPDATE verifactu_eventos SET datos='x' WHERE id=$eventoId"),
        'append-only', 'no se modifica un evento Veri*Factu');
    expectPdoError(fn() => $root->exec("DELETE FROM verifactu_eventos WHERE id=$eventoId"),
        'append-only', 'no se elimina un evento Veri*Factu');

    // 7. Borradores y proformas siguen siendo editables/eliminables
    $root->exec("INSERT INTO facturas_emitidas
        (numero,fecha,cliente_nombre,cliente_nif,base_imponible,porcentaje_iva,cuota_iva,
         total,liquido,estado,tipo_factura,trimestre)
        VALUES (NULL,'2099-01-01','Borrador Test','00000000T',50,21,10.5,60.5,60.5,
                'borrador','normal',1)");
    $borradorId = (int)$root->lastInsertId();
    $root->exec("UPDATE facturas_emitidas SET base_imponible=55 WHERE id=$borradorId");
    check(true, 'un borrador se puede editar');
    $root->exec("DELETE FROM facturas_emitidas WHERE id=$borradorId");
    check($root->query("SELECT COUNT(*) FROM facturas_emitidas WHERE id=$borradorId")->fetchColumn() == 0,
        'un borrador se puede eliminar');

    $root->exec("INSERT INTO facturas_emitidas
        (numero,fecha,cliente_nombre,cliente_nif,base_imponible,porcentaje_iva,cuota_iva,
         total,liquido,estado,tipo_factura,trimestre,emitida_en)
        VALUES ('P20990001','2099-01-01','Proforma Test','00000000T',25,21,5.25,30.25,30.25,
                'emitida','proforma',1,NOW())");
    $proformaId = (int)$root->lastInsertId();
    $root->exec("UPDATE facturas_emitidas SET base_imponible=30 WHERE id=$proformaId");
    check(true, 'una proforma se puede editar');
    $root->exec("DELETE FROM facturas_emitidas WHERE id=$proformaId");
    check($root->query("SELECT COUNT(*) FROM facturas_emitidas WHERE id=$proformaId")->fetchColumn() == 0,
        'una proforma no convertida se puede eliminar');

    // 8. Idempotencia de la migración
    $root->exec($migration);
    echo "OK   migración idempotente (segunda ejecución)\n";

    echo "\n" . ($fail === 0 ? "TODOS LOS TESTS OK" : "$fail TEST(S) FALLIDOS") . "\n";
} finally {
    try { $root->exec("DROP DATABASE IF EXISTS `$dbName`"); } catch (Throwable) {}
}

exit($fail === 0 ? 0 : 1);
