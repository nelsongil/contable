<?php
/**
 * Test del registro de eventos Veri*Factu: huella propia, cadena de eventos,
 * XML contra EventosSIF.xsd y firma XAdES con certificado autofirmado.
 *
 * Ejecutar: php tests/VerifactuEventosTest.php
 */
require __DIR__ . '/../includes/verifactu_eventos.php';

$host   = getenv('TEST_DB_HOST') ?: '127.0.0.1';
$user   = getenv('TEST_DB_USER') ?: 'root';
$pass   = getenv('TEST_DB_PASS') ?: '';
$dbName = getenv('TEST_DB_NAME') ?: 'contable_verifactu_eventos_test';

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

// Certificado autofirmado de prueba.
$config = getenv('OPENSSL_CONF') ?: '';
foreach ([$config, 'C:/xampp/php/extras/openssl/openssl.cnf', 'C:/xampp/apache/conf/openssl.cnf', '/etc/ssl/openssl.cnf'] as $c) {
    if ($c !== '' && is_file($c)) { $config = $c; break; }
}
if ($config === '') {
    echo "SKIP: no se encontró openssl.cnf.\n";
    exit(0);
}
$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'config' => $config]);
$dn  = ['commonName' => 'Prueba Eventos', 'countryName' => 'ES', 'organizationName' => 'Test'];
$csr = $key ? openssl_csr_new($dn, $key, ['digest_alg' => 'sha256', 'config' => $config]) : false;
$cert = $csr ? openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256', 'config' => $config]) : false;
if (!$cert) {
    echo "SKIP: no se pudo generar el certificado.\n";
    exit(0);
}
openssl_x509_export($cert, $certPem);
$p12 = '';
openssl_pkcs12_export($cert, $p12, $key, 'test1234', ['config' => $config]);
$p12Path = tempnam(sys_get_temp_dir(), 'vfeve_');
file_put_contents($p12Path, $p12);
putenv('VERIFACTU_CERT_PATH=' . $p12Path);
putenv('VERIFACTU_CERT_PASS=test1234');

$emisor = ['nombre' => 'Empresa Test SL', 'nif' => 'B12345678'];
$sistema = [
    'NombreRazon'              => 'Empresa Test SL',
    'NIF'                      => 'B12345678',
    'NombreSistemaInformatico' => 'Libro Contable',
    'IdSistemaInformatico'     => 'LC',
    'Version'                  => '9.9.9',
    'NumeroInstalacion'        => '1',
    'TipoUsoPosibleSoloVerifactu' => 'S',
    'TipoUsoPosibleMultiOT'    => 'N',
    'IndicadorMultiplesOT'     => 'N',
];

$eventoBase = [
    'tipo'             => '08',
    'fecha_hora'       => '2026-03-10T10:00:00+01:00',
    'periodo_inicio'   => '2026-01-01T00:00:00+01:00',
    'periodo_fin'      => '2026-12-31T23:59:59+01:00',
    'registro_inicial' => ['numero' => 'F20260001', 'fecha' => '2026-03-10', 'huella' => str_repeat('A', 64)],
    'registro_final'   => ['numero' => 'F20260002', 'fecha' => '2026-03-11', 'huella' => str_repeat('B', 64)],
    'num_altas'        => 2,
    'suma_cuota'       => 63.00,
    'suma_importe'     => 363.00,
    'num_anulaciones'  => 0,
];

$root = new PDO("mysql:host=$host;charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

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

    $credenciales = verifactuCredenciales();
    check(is_array($credenciales), 'se cargan las credenciales');

    // ── Primer evento ─────────────────────────────────────────────────
    $root->beginTransaction();
    $e1 = verifactuRegistrarEvento($root, $eventoBase, $credenciales, ['emisor' => $emisor, 'sistema' => $sistema]);
    $root->commit();

    check($e1['ok'] === true, 'el evento se registra');
    check(strlen($e1['huella']) === 64 && strtoupper($e1['huella']) === $e1['huella'], 'la huella es SHA-256 en mayúsculas');
    check(str_contains($e1['xml'], '<TipoEvento>08</TipoEvento>'), 'el XML lleva TipoEvento 08');
    check(str_contains($e1['xml'], 'ExportacionRegFacturacionPeriodo'), 'el XML lleva los datos de exportación');
    check(str_contains($e1['xml'], '<PrimerEvento>S</PrimerEvento>'), 'el primer evento marca PrimerEvento=S');
    check(str_contains($e1['xml'], '<ds:Signature'), 'el evento va firmado');

    $pares1 = [
        ['NIF', 'B12345678'],
        ['IdSistemaInformatico', 'LC'],
        ['Version', '9.9.9'],
        ['NumeroInstalacion', '1'],
        ['NIF', 'B12345678'],
        ['TipoEvento', '08'],
        ['HuellaEvento', ''],
        ['FechaHoraHusoGenEvento', '2026-03-10T10:00:00+01:00'],
    ];
    check($e1['huella'] === verifactuCalcularHuellaEvento($pares1), 'la huella coincide con el cálculo de la especificación');

    // XSD
    libxml_set_external_entity_loader(function ($public, $system) {
        $system = (string)$system;
        if (str_contains($system, 'xmldsig-core-schema.xsd')) {
            return fopen(__DIR__ . '/../docs/verifactu/spec/xmldsig-core-schema.xsd', 'r');
        }
        if ($system !== '' && is_file($system)) return fopen($system, 'r');
        return null;
    });
    $doc = new DOMDocument();
    $doc->preserveWhiteSpace = true;
    $doc->loadXML($e1['xml']);
    libxml_use_internal_errors(true);
    $ok = $doc->schemaValidate(__DIR__ . '/../docs/verifactu/spec/EventosSIF.xsd');
    $err = implode(' | ', array_map(fn($x) => trim($x->message), array_slice(libxml_get_errors(), 0, 5)));
    libxml_clear_errors();
    check($ok, 'el XML del evento valida contra EventosSIF.xsd', $err);

    // Firma criptográfica.
    $dsig = new \RobRichards\XMLSecLibs\XMLSecurityDSig();
    $dsig->locateSignature($doc);
    $dsig->canonicalizeSignedInfo();
    $pub = new \RobRichards\XMLSecLibs\XMLSecurityKey(
        \RobRichards\XMLSecLibs\XMLSecurityKey::RSA_SHA256,
        ['type' => 'public']
    );
    $pub->loadKey($certPem, false);
    check($dsig->verify($pub) === 1, 'la firma del evento es válida');

    // ── Segundo evento encadenado ─────────────────────────────────────
    $evento2 = $eventoBase;
    $evento2['fecha_hora'] = '2026-03-10T11:00:00+01:00';
    $root->beginTransaction();
    $e2 = verifactuRegistrarEvento($root, $evento2, $credenciales, ['emisor' => $emisor, 'sistema' => $sistema]);
    $root->commit();

    check(str_contains($e2['xml'], '<EventoAnterior>'), 'el segundo evento lleva EventoAnterior');
    check(str_contains($e2['xml'], '<HuellaEvento>' . $e1['huella'] . '</HuellaEvento>'),
        'el segundo evento encadena con la huella del primero');

    $pares2 = $pares1;
    $pares2[6][1] = $e1['huella'];
    $pares2[7][1] = '2026-03-10T11:00:00+01:00';
    check($e2['huella'] === verifactuCalcularHuellaEvento($pares2), 'la segunda huella encadena con la primera');

    // ── Persistencia y secuencia ──────────────────────────────────────
    check((int)$root->query("SELECT COUNT(*) FROM verifactu_eventos")->fetchColumn() === 2,
        'se guardan los dos eventos');
    $ultimo = (int)$root->query("SELECT ultimo_evento_id FROM verifactu_secuencia WHERE id=1")->fetchColumn();
    check($ultimo === $e2['evento_id'], 'la secuencia apunta al último evento');
    $xmlGuardado = $root->query("SELECT xml FROM verifactu_eventos WHERE id={$e1['evento_id']}")->fetchColumn();
    check($xmlGuardado === $e1['xml'], 'el XML guardado es el firmado');

    // ── Sin certificado no se puede registrar ─────────────────────────
    try {
        $root->beginTransaction();
        verifactuRegistrarEvento($root, $eventoBase, []);
        $root->rollBack();
        check(false, 'un evento sin certificado debe rechazarse');
    } catch (InvalidArgumentException $ex) {
        if ($root->inTransaction()) $root->rollBack();
        check(true, 'un evento sin certificado no se registra');
    }

    echo "\n" . ($fail === 0 ? "EVENTOS OK" : "$fail TEST(S) FALLIDOS") . "\n";
} finally {
    putenv('VERIFACTU_CERT_PATH');
    putenv('VERIFACTU_CERT_PASS');
    @unlink($p12Path);
    try { $root->exec("DROP DATABASE IF EXISTS `$dbName`"); } catch (Throwable) {}
}

exit($fail === 0 ? 0 : 1);
