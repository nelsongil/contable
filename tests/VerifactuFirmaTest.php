<?php
/**
 * Test de la firma XAdES de los registros con un certificado autofirmado.
 * Verifica la firma criptográfica, los digests de las dos referencias y que
 * el XML firmado valide contra el XSD oficial.
 *
 * Ejecutar: php tests/VerifactuFirmaTest.php
 */
require __DIR__ . '/../includes/verifactu_export.php';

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

$config = getenv('OPENSSL_CONF') ?: '';
$candidatos = [
    $config,
    'C:/xampp/php/extras/openssl/openssl.cnf',
    'C:/xampp/apache/conf/openssl.cnf',
    '/etc/ssl/openssl.cnf',
    '/usr/local/etc/openssl/openssl.cnf',
];
$config = '';
foreach ($candidatos as $c) {
    if ($c !== '' && is_file($c)) { $config = $c; break; }
}
if ($config === '') {
    echo "SKIP: no se encontró openssl.cnf para generar el certificado de prueba.\n";
    exit(0);
}

$key = openssl_pkey_new([
    'private_key_bits' => 2048,
    'private_key_type' => OPENSSL_KEYTYPE_RSA,
    'config'           => $config,
]);
if (!$key) {
    echo "SKIP: OpenSSL no pudo crear la clave de prueba.\n";
    exit(0);
}

$dn = ['commonName' => 'Prueba Veri*Factu', 'countryName' => 'ES', 'organizationName' => 'Test'];
$csr = openssl_csr_new($dn, $key, ['digest_alg' => 'sha256', 'config' => $config]);
$cert = $csr ? openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256', 'config' => $config]) : false;
if (!$cert) {
    echo "SKIP: OpenSSL no pudo firmar el certificado de prueba.\n";
    exit(0);
}
openssl_x509_export($cert, $certPem);
$p12 = '';
openssl_pkcs12_export($cert, $p12, $key, 'test1234', ['config' => $config]);
$p12Path = tempnam(sys_get_temp_dir(), 'vfcert_');
file_put_contents($p12Path, $p12);

putenv('VERIFACTU_CERT_PATH=' . $p12Path);
putenv('VERIFACTU_CERT_PASS=test1234');

try {
    $credenciales = verifactuCredenciales();
    check(is_array($credenciales) && !empty($credenciales['cert']), 'se cargan las credenciales del PKCS#12');

    $emisor = ['nombre' => 'Empresa Test SL', 'nif' => 'B12345678'];
    $sistema = ['NombreRazon' => 'Empresa Test SL', 'NIF' => 'B12345678'];
    $factura = [
        'id' => 1, 'numero' => 'F20260001', 'fecha' => '2026-03-10', 'tipo_factura' => 'normal',
        'cuota_iva' => 21, 'total' => 121, 'base_imponible' => 100, 'porcentaje_iva' => 21,
        'cliente_nombre' => 'Cliente Test SL', 'cliente_nif' => 'A12345678',
    ];
    $cadena = ['huella' => str_repeat('A', 64), 'huella_anterior' => '', 'registro_anterior' => null, 'primer_registro' => true];
    $xml = verifactuXmlAlta($factura, [['descripcion' => 'Servicio']], $cadena, [
        'emisor' => $emisor, 'sistema' => $sistema, 'fecha_hora' => '2026-03-10T10:00:00+01:00',
    ]);

    check(!str_contains($xml, '<ds:Signature'), 'el XML sin firmar no lleva Signature');

    $firmado = verifactuFirmarRegistro($xml, $credenciales);
    check(str_contains($firmado, '<ds:Signature'), 'el XML firmado lleva Signature');
    check(str_contains($firmado, 'xades:QualifyingProperties'), 'incluye el bloque XAdES');
    check(str_contains($firmado, 'urn:oid:2.16.724.1.3.1.1.2.1.9'), 'incluye la política de firma de la AGE');
    check(str_contains($firmado, '<xades:SigningCertificate>'), 'incluye SigningCertificate');
    check(str_contains($firmado, '<ds:X509Certificate>'), 'incluye el certificado en KeyInfo');

    // Validación estructural contra el XSD.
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
    $doc->loadXML($firmado);
    libxml_use_internal_errors(true);
    $ok = $doc->schemaValidate(__DIR__ . '/../docs/verifactu/spec/SuministroInformacion.xsd');
    $err = implode(' | ', array_map(fn($e) => trim($e->message), array_slice(libxml_get_errors(), 0, 5)));
    libxml_clear_errors();
    check($ok, 'el XML firmado valida contra el XSD oficial', $err);

    // Firma criptográfica con la clave pública.
    $dsig = new \RobRichards\XMLSecLibs\XMLSecurityDSig();
    $dsig->locateSignature($doc);
    $dsig->canonicalizeSignedInfo();
    $pub = new \RobRichards\XMLSecLibs\XMLSecurityKey(
        \RobRichards\XMLSecLibs\XMLSecurityKey::RSA_SHA256,
        ['type' => 'public']
    );
    $pub->loadKey($certPem, false);
    $res = $dsig->verify($pub);
    check($res === 1, 'la firma criptográfica es válida', var_export($res, true));

    // Digests de las dos referencias.
    $xp = new DOMXPath($doc);
    $xp->registerNamespace('ds', 'http://www.w3.org/2000/09/xmldsig#');
    $todasOk = true;
    $nRefs = 0;
    foreach ($xp->query('//ds:Reference') as $ref) {
        $nRefs++;
        $uri = $ref->getAttribute('URI');
        $guardado = trim($xp->query('./ds:DigestValue', $ref)->item(0)->textContent);
        if ($uri === '') {
            $clone = new DOMDocument();
            $clone->preserveWhiteSpace = true;
            $clone->loadXML($doc->saveXML());
            $xp2 = new DOMXPath($clone);
            $xp2->registerNamespace('ds', 'http://www.w3.org/2000/09/xmldsig#');
            $sig = $xp2->query('//ds:Signature')->item(0);
            if ($sig) $sig->parentNode->removeChild($sig);
            $calculado = base64_encode(hash('sha256', $clone->documentElement->C14N(), true));
        } else {
            $node = $xp->query('//*[@Id="' . substr($uri, 1) . '"]')->item(0);
            $calculado = $node ? base64_encode(hash('sha256', $node->C14N(), true)) : 'X';
        }
        if ($guardado !== $calculado) $todasOk = false;
    }
    check($nRefs === 2, 'la firma tiene dos referencias', (string)$nRefs);
    check($todasOk, 'los digests de las dos referencias coinciden');

    // Exportación firmada: registro individual firmado + suministro sin firma.
    $registros = [
        [
            'id' => 1, 'tipo' => 'alta', 'numero' => 'F20260001', 'fecha' => '2026-03-10',
            'huella' => str_repeat('A', 64), 'xml' => $xml,
        ],
    ];
    $archivos = verifactuExportarRegistrosFirmados($registros, $emisor, $credenciales);
    $claveRegistro = 'registros/F20260001_alta_1.xml';
    check(isset($archivos[$claveRegistro]), 'la exportación incluye el registro individual');
    check(str_contains($archivos[$claveRegistro] ?? '', '<ds:Signature'), 'el registro exportado va firmado');
    check(isset($archivos['suministro_001.xml']), 'la exportación incluye el suministro conjunto');
    check(!str_contains($archivos['suministro_001.xml'] ?? '', '<ds:Signature'), 'el suministro va sin firma');

    $sinFirma = verifactuExportarRegistrosFirmados($registros, $emisor, null);
    check(!str_contains($sinFirma[$claveRegistro] ?? '', '<ds:Signature'), 'sin certificado el registro no se firma');

    // Un XML que no es un registro no se firma.
    try {
        verifactuFirmarRegistro('<otro/>', $credenciales);
        check(false, 'un XML que no es un registro debe rechazarse');
    } catch (RuntimeException $e) {
        check(true, 'un XML que no es un registro no se firma');
    }

    // Un certificado caducado no debe permitir firmar.
    $caducado = openssl_csr_sign($csr, null, $key, -1, ['digest_alg' => 'sha256', 'config' => $config]);
    if ($caducado) {
        $p12Cad = '';
        openssl_pkcs12_export($caducado, $p12Cad, $key, 'cad', ['config' => $config]);
        $pathCad = tempnam(sys_get_temp_dir(), 'vfcad_');
        file_put_contents($pathCad, $p12Cad);
        putenv('VERIFACTU_CERT_PATH=' . $pathCad);
        putenv('VERIFACTU_CERT_PASS=cad');
        try {
            verifactuCredenciales();
            check(false, 'un certificado caducado debe rechazarse');
        } catch (RuntimeException $e) {
            check(str_contains($e->getMessage(), 'caducado'), 'un certificado caducado no permite firmar', $e->getMessage());
        }
        @unlink($pathCad);
        putenv('VERIFACTU_CERT_PATH=' . $p12Path);
        putenv('VERIFACTU_CERT_PASS=test1234');
    }
} finally {
    putenv('VERIFACTU_CERT_PATH');
    putenv('VERIFACTU_CERT_PASS');
    @unlink($p12Path);
}

echo "\n" . ($fail === 0 ? "FIRMA XAdES OK" : "$fail TEST(S) FALLIDOS") . "\n";
exit($fail === 0 ? 0 : 1);
