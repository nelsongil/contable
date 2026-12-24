<?php
/**
 * Veri*Factu — firma XAdES Enveloped de los registros de facturación.
 *
 * Perfil: ETSI EN 319 132, XAdES Enveloped EPES, política de firma de la AGE
 * (OID urn:oid:2.16.724.1.3.1.1.2.1.9). Se firma el nodo RegistroAlta o
 * RegistroAnulacion, nunca el sobre RegFactuSistemaFacturacion.
 *
 * Especificación: docs/verifactu/spec/EspecTecGenerFirmaElectRfact.pdf (v0.1.5).
 * El certificado es local (%LOCALAPPDATA%\Contable\.env) y nunca entra en git.
 */

use RobRichards\XMLSecLibs\XMLSecurityDSig;
use RobRichards\XMLSecLibs\XMLSecurityKey;

require_once __DIR__ . '/../vendor/xmlseclibs/xmlseclibs.php';

const VERIFACTU_XADES_NS  = 'http://uri.etsi.org/01903/v1.3.2#';
const VERIFACTU_DSIG_NS   = 'http://www.w3.org/2000/09/xmldsig#';
const VERIFACTU_POLICY_ID = 'urn:oid:2.16.724.1.3.1.1.2.1.9';
const VERIFACTU_POLICY_HASH = 'G7roucf600+f03r/o0bAOQ6WAs0=';
const VERIFACTU_POLICY_URI  = 'https://sede.administracion.gob.es/politica_de_firma_anexo_1.pdf';

/** Indica si hay un certificado configurado y legible. */
function verifactuCertificadoDisponible(): bool {
    try {
        return verifactuCredenciales() !== null;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Carga el PKCS#12 configurado en el entorno.
 * Devuelve null si no hay certificado; lanza si está configurado pero no se puede abrir.
 *
 * @return array{cert:string, key:string, extracerts:string[]}|null
 */
function verifactuCredenciales(): ?array {
    $path = (string)(getenv('VERIFACTU_CERT_PATH') ?: '');
    if ($path === '') return null;
    if (!is_file($path) || !is_readable($path)) {
        throw new RuntimeException('El certificado Veri*Factu configurado no existe o no se puede leer.');
    }

    $pass = (string)(getenv('VERIFACTU_CERT_PASS') ?: '');
    $p12  = file_get_contents($path);
    if ($p12 === false) {
        throw new RuntimeException('No se pudo leer el certificado Veri*Factu.');
    }

    $certs = [];
    if (!openssl_pkcs12_read($p12, $certs, $pass)) {
        throw new RuntimeException('No se pudo abrir el PKCS#12 Veri*Factu. Revisa la ruta y la contraseña.');
    }
    if (empty($certs['cert']) || empty($certs['pkey'])) {
        throw new RuntimeException('El PKCS#12 no contiene certificado y clave privada.');
    }

    $parsed = openssl_x509_parse($certs['cert']);
    $ahora  = time();
    if (!$parsed || (int)($parsed['validTo_time_t'] ?? 0) < $ahora) {
        throw new RuntimeException('El certificado Veri*Factu está caducado. Renueva el certificado antes de firmar.');
    }
    if ((int)($parsed['validFrom_time_t'] ?? 0) > $ahora) {
        throw new RuntimeException('El certificado Veri*Factu todavía no es válido.');
    }

    return [
        'cert'       => (string)$certs['cert'],
        'key'        => (string)$certs['pkey'],
        'extracerts' => array_values(array_filter((array)($certs['extracerts'] ?? []), 'is_string')),
    ];
}

function verifactuXadesEl(DOMDocument $doc, ?DOMNode $padre, string $ns, string $nombre, ?string $texto = null): DOMElement {
    $el = $doc->createElementNS($ns, $nombre);
    if ($texto !== null) {
        $el->appendChild($doc->createTextNode($texto));
    }
    if ($padre !== null) {
        $padre->appendChild($el);
    }
    return $el;
}

function verifactuUuid(): string {
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

function verifactuPemADer(string $pem): string {
    $limpio = preg_replace('/-----BEGIN CERTIFICATE-----|-----END CERTIFICATE-----|\s+/', '', $pem);
    $der = base64_decode((string)$limpio, true);
    if ($der === false) {
        throw new RuntimeException('El certificado no es un PEM válido.');
    }
    return $der;
}

function verifactuDnDesdeArray(array $dn): string {
    $partes = [];
    foreach (['CN', 'OU', 'O', 'C'] as $clave) {
        if (empty($dn[$clave])) continue;
        $valor = is_array($dn[$clave]) ? implode(',', $dn[$clave]) : $dn[$clave];
        $partes[] = strtolower($clave) . '=' . $valor;
    }
    if ($partes === []) {
        foreach ($dn as $clave => $valor) {
            $valor = is_array($valor) ? implode(',', $valor) : $valor;
            $partes[] = strtolower((string)$clave) . '=' . $valor;
        }
    }
    return implode(',', $partes);
}

function verifactuHexADecimal(string $hex): string {
    $hex = strtoupper(ltrim($hex, '0'));
    if ($hex === '') return '0';
    if (function_exists('bcadd')) {
        $dec = '0';
        foreach (str_split($hex) as $c) {
            $dec = bcadd(bcmul($dec, '16'), (string)hexdec($c));
        }
        return $dec;
    }
    $dec = [0];
    foreach (str_split($hex) as $c) {
        $carry = hexdec($c);
        for ($i = count($dec) - 1; $i >= 0; $i--) {
            $v = $dec[$i] * 16 + $carry;
            $dec[$i] = $v % 10;
            $carry = intdiv($v, 10);
        }
        while ($carry > 0) {
            array_unshift($dec, $carry % 10);
            $carry = intdiv($carry, 10);
        }
    }
    return implode('', $dec);
}

function verifactuSerialDecimal(array $parsed): string {
    $serial = (string)($parsed['serialNumber'] ?? '');
    if ($serial !== '' && ctype_digit($serial)) {
        return $serial;
    }
    $hex = (string)($parsed['serialNumberHex'] ?? '');
    return $hex !== '' ? verifactuHexADecimal($hex) : '0';
}

/**
 * Nodo <xades:Cert> con el digest SHA-1 y el emisor/serie del certificado.
 * El ejemplo de la AEAT usa SHA-1 para el CertDigest.
 */
function verifactuXadesCertNodo(DOMDocument $doc, string $certPem): DOMElement {
    $parsed = openssl_x509_parse($certPem);
    if (!$parsed) {
        throw new RuntimeException('No se pudo interpretar el certificado para la firma.');
    }

    $cert = verifactuXadesEl($doc, null, VERIFACTU_XADES_NS, 'xades:Cert');

    $digest = verifactuXadesEl($doc, $cert, VERIFACTU_XADES_NS, 'xades:CertDigest');
    $dm = verifactuXadesEl($doc, $digest, VERIFACTU_DSIG_NS, 'ds:DigestMethod');
    $dm->setAttribute('Algorithm', 'http://www.w3.org/2000/09/xmldsig#sha1');
    verifactuXadesEl($doc, $digest, VERIFACTU_DSIG_NS, 'ds:DigestValue',
        base64_encode(hash('sha1', verifactuPemADer($certPem), true)));

    $issuer = verifactuXadesEl($doc, $cert, VERIFACTU_XADES_NS, 'xades:IssuerSerial');
    verifactuXadesEl($doc, $issuer, VERIFACTU_DSIG_NS, 'ds:X509IssuerName', verifactuDnDesdeArray((array)($parsed['issuer'] ?? [])));
    verifactuXadesEl($doc, $issuer, VERIFACTU_DSIG_NS, 'ds:X509SerialNumber', verifactuSerialDecimal($parsed));

    return $cert;
}

/**
 * Firma un XML cuyo nodo raíz es RegistroAlta o RegistroAnulacion.
 * Devuelve el XML firmado, sin reformatear (el reformateo rompería la firma).
 */
function verifactuFirmarRegistro(string $xml, array $credenciales): string {
    if (empty($credenciales['cert']) || empty($credenciales['key'])) {
        throw new InvalidArgumentException('Faltan el certificado o la clave para firmar el registro.');
    }

    $doc = new DOMDocument();
    $doc->preserveWhiteSpace = true;
    if (!$doc->loadXML($xml, LIBXML_NONET)) {
        throw new RuntimeException('El registro a firmar no es un XML válido.');
    }
    $root = $doc->documentElement;
    if (!$root || !in_array($root->localName, ['RegistroAlta', 'RegistroAnulacion', 'RegistroEvento'], true)) {
        throw new RuntimeException('Solo se firman RegistroAlta, RegistroAnulacion o RegistroEvento.');
    }
    if ($doc->getElementsByTagNameNS(VERIFACTU_DSIG_NS, 'Signature')->length > 0) {
        return $xml; // ya firmado: no se duplica la firma
    }

    // En los registros de facturación la firma va al final del nodo raíz; en
    // los de evento, al final de <Evento>, como exige EventosSIF.xsd.
    $destinoFirma = $root;
    if ($root->localName === 'RegistroEvento') {
        $evento = $root->getElementsByTagNameNS('*', 'Evento')->item(0);
        if (!$evento) {
            throw new RuntimeException('El RegistroEvento no contiene el nodo Evento.');
        }
        $destinoFirma = $evento;
    }

    $sigId  = 'xmldsig-' . verifactuUuid();
    $spId   = $sigId . '-signedprops';
    $ref0Id = $sigId . '-ref0';

    $dsig = new XMLSecurityDSig();
    $dsig->setCanonicalMethod(XMLSecurityDSig::C14N);
    $dsig->sigNode->setAttribute('Id', $sigId);

    // Referencia enveloped al propio registro (la raíz del documento).
    $dsig->addReference(
        $doc,
        XMLSecurityDSig::SHA256,
        ['http://www.w3.org/2000/09/xmldsig#enveloped-signature'],
        ['force_uri' => true]
    );

    // xmlseclibs no pone Id a la referencia del documento; se lo damos para
    // que DataObjectFormat/ObjectReference pueda apuntar a ella.
    $refs = $dsig->sigNode->getElementsByTagNameNS(VERIFACTU_DSIG_NS, 'Reference');
    foreach ($refs as $ref) {
        if ($ref->getAttribute('URI') === '') {
            $ref->setAttribute('Id', $ref0Id);
            break;
        }
    }

    // SignedProperties (XAdES EPES con la política de la AGE).
    $now = new DateTimeImmutable('now', new DateTimeZone('Europe/Madrid'));
    $qp  = verifactuXadesEl($doc, null, VERIFACTU_XADES_NS, 'xades:QualifyingProperties');
    $qp->setAttribute('Target', '#' . $sigId);
    $sp = verifactuXadesEl($doc, $qp, VERIFACTU_XADES_NS, 'xades:SignedProperties');
    $sp->setAttribute('Id', $spId);

    $ssp = verifactuXadesEl($doc, $sp, VERIFACTU_XADES_NS, 'xades:SignedSignatureProperties');
    verifactuXadesEl($doc, $ssp, VERIFACTU_XADES_NS, 'xades:SigningTime', $now->format('Y-m-d\TH:i:s.vP'));

    $sc = verifactuXadesEl($doc, $ssp, VERIFACTU_XADES_NS, 'xades:SigningCertificate');
    $sc->appendChild(verifactuXadesCertNodo($doc, $credenciales['cert']));
    foreach (($credenciales['extracerts'] ?? []) as $extra) {
        $sc->appendChild(verifactuXadesCertNodo($doc, $extra));
    }

    $spi = verifactuXadesEl($doc, $ssp, VERIFACTU_XADES_NS, 'xades:SignaturePolicyIdentifier');
    $spid = verifactuXadesEl($doc, $spi, VERIFACTU_XADES_NS, 'xades:SignaturePolicyId');
    $sigPolicyId = verifactuXadesEl($doc, $spid, VERIFACTU_XADES_NS, 'xades:SigPolicyId');
    verifactuXadesEl($doc, $sigPolicyId, VERIFACTU_XADES_NS, 'xades:Identifier', VERIFACTU_POLICY_ID);
    verifactuXadesEl($doc, $sigPolicyId, VERIFACTU_XADES_NS, 'xades:Description', '');
    $policyHash = verifactuXadesEl($doc, $spid, VERIFACTU_XADES_NS, 'xades:SigPolicyHash');
    $phMethod = verifactuXadesEl($doc, $policyHash, VERIFACTU_DSIG_NS, 'ds:DigestMethod');
    $phMethod->setAttribute('Algorithm', 'http://www.w3.org/2000/09/xmldsig#sha1');
    verifactuXadesEl($doc, $policyHash, VERIFACTU_DSIG_NS, 'ds:DigestValue', VERIFACTU_POLICY_HASH);
    $qualifiers = verifactuXadesEl($doc, $spid, VERIFACTU_XADES_NS, 'xades:SigPolicyQualifiers');
    $qualifier = verifactuXadesEl($doc, $qualifiers, VERIFACTU_XADES_NS, 'xades:SigPolicyQualifier');
    verifactuXadesEl($doc, $qualifier, VERIFACTU_XADES_NS, 'xades:SPURI', VERIFACTU_POLICY_URI);

    $sdop = verifactuXadesEl($doc, $sp, VERIFACTU_XADES_NS, 'xades:SignedDataObjectProperties');
    $dof  = verifactuXadesEl($doc, $sdop, VERIFACTU_XADES_NS, 'xades:DataObjectFormat');
    $dof->setAttribute('ObjectReference', '#' . $ref0Id);
    $objId = verifactuXadesEl($doc, $dof, VERIFACTU_XADES_NS, 'xades:ObjectIdentifier');
    verifactuXadesEl($doc, $objId, VERIFACTU_XADES_NS, 'xades:Identifier', 'urn:oid:1.2.840.10003.5.109.10');
    verifactuXadesEl($doc, $objId, VERIFACTU_XADES_NS, 'xades:Description', '');
    verifactuXadesEl($doc, $dof, VERIFACTU_XADES_NS, 'xades:MimeType', 'text/xml');
    verifactuXadesEl($doc, $dof, VERIFACTU_XADES_NS, 'xades:Encoding', 'UTF-8');

    $dsig->addObject($qp);

    // Certificado en KeyInfo (y cadena, si el PKCS#12 la incluye).
    $pemCadena = $credenciales['cert'] . "\n" . implode("\n", $credenciales['extracerts'] ?? []);
    $dsig->add509Cert($pemCadena, true, false);

    // Insertar la firma en el documento y trabajar sobre el nodo insertado:
    // la canonicalización de SignedProperties depende del contexto final.
    $sigInsertado = $dsig->appendSignature($destinoFirma);
    if (!$sigInsertado instanceof DOMElement) {
        throw new RuntimeException('No se pudo insertar la firma en el registro.');
    }

    $sinfo = $sigInsertado->getElementsByTagNameNS(VERIFACTU_DSIG_NS, 'SignedInfo')->item(0);
    if (!$sinfo) {
        throw new RuntimeException('La firma no tiene SignedInfo.');
    }

    if (!$sinfo->getElementsByTagNameNS(VERIFACTU_DSIG_NS, 'CanonicalizationMethod')->length) {
        $cm = $doc->createElementNS(VERIFACTU_DSIG_NS, 'ds:CanonicalizationMethod');
        $cm->setAttribute('Algorithm', XMLSecurityDSig::C14N);
        $sinfo->insertBefore($cm, $sinfo->firstChild);
    }
    $sm = $sinfo->getElementsByTagNameNS(VERIFACTU_DSIG_NS, 'SignatureMethod')->item(0);
    if (!$sm) {
        throw new RuntimeException('La firma no tiene SignatureMethod.');
    }
    $sm->setAttribute('Algorithm', XMLSecurityKey::RSA_SHA256);

    $spInsertado = $sigInsertado->getElementsByTagNameNS(VERIFACTU_XADES_NS, 'SignedProperties')->item(0);
    if (!$spInsertado) {
        throw new RuntimeException('No se pudo preparar SignedProperties.');
    }

    // Segunda referencia, ya en su posición final del documento.
    $refSp = $doc->createElementNS(VERIFACTU_DSIG_NS, 'ds:Reference');
    $refSp->setAttribute('Type', 'http://uri.etsi.org/01903#SignedProperties');
    $refSp->setAttribute('URI', '#' . $spId);
    $transforms = $doc->createElementNS(VERIFACTU_DSIG_NS, 'ds:Transforms');
    $transform  = $doc->createElementNS(VERIFACTU_DSIG_NS, 'ds:Transform');
    $transform->setAttribute('Algorithm', XMLSecurityDSig::C14N);
    $transforms->appendChild($transform);
    $refSp->appendChild($transforms);
    $digestMethod = $doc->createElementNS(VERIFACTU_DSIG_NS, 'ds:DigestMethod');
    $digestMethod->setAttribute('Algorithm', XMLSecurityDSig::SHA256);
    $refSp->appendChild($digestMethod);
    $digestValue = $doc->createElementNS(VERIFACTU_DSIG_NS, 'ds:DigestValue');
    $digestValue->appendChild($doc->createTextNode(base64_encode(hash('sha256', $spInsertado->C14N(), true))));
    $refSp->appendChild($digestValue);
    $sinfo->appendChild($refSp);

    // Firmar el SignedInfo con la clave privada.
    $key = new XMLSecurityKey(XMLSecurityKey::RSA_SHA256, ['type' => 'private']);
    $key->loadKey($credenciales['key'], false);
    $firma = $key->signData($sinfo->C14N());

    $sigValue = $doc->createElementNS(VERIFACTU_DSIG_NS, 'ds:SignatureValue');
    $sigValue->appendChild($doc->createTextNode(base64_encode($firma)));
    $sigInsertado->insertBefore($sigValue, $sinfo->nextSibling);

    $doc->formatOutput = false;
    return (string)$doc->saveXML();
}
