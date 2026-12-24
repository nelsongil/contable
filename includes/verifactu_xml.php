<?php
/**
 * Veri*Factu — registro oficial en XML y alta/anulación encadenadas.
 *
 * Los elementos y su orden salen de SuministroInformacion.xsd (v1.0) y del
 * diseño de registro DsRegistroVeriFactu.xlsx. No se inventan campos: el
 * XML generado se valida contra el XSD en tests/VerifactuRegistroTest.php.
 */

require_once __DIR__ . '/verifactu.php';

const VERIFACTU_NS = 'https://www2.agenciatributaria.gob.es/static_files/common/internet/dep/aplicaciones/es/aeat/tike/cont/ws/SuministroInformacion.xsd';

function verifactuXmlAdd(DOMDocument $doc, DOMElement $padre, string $nombre, ?string $valor = null): DOMElement {
    $el = $doc->createElementNS(VERIFACTU_NS, $nombre);
    if ($valor !== null) {
        $el->appendChild($doc->createTextNode($valor));
    }
    $padre->appendChild($el);
    return $el;
}

function verifactuXmlDocumento(string $raiz): array {
    $doc  = new DOMDocument('1.0', 'UTF-8');
    $doc->formatOutput = true;
    $root = $doc->createElementNS(VERIFACTU_NS, $raiz);
    $doc->appendChild($root);
    return [$doc, $root];
}

function verifactuXmlSistema(DOMElement $padre, DOMDocument $doc, array $sistema): void {
    $sis = verifactuXmlAdd($doc, $padre, 'SistemaInformatico');
    verifactuXmlAdd($doc, $sis, 'NombreRazon', verifactuTexto((string)$sistema['NombreRazon'], 120));
    verifactuXmlAdd($doc, $sis, 'NIF', (string)$sistema['NIF']);
    verifactuXmlAdd($doc, $sis, 'NombreSistemaInformatico', verifactuTexto((string)$sistema['NombreSistemaInformatico'], 30));
    verifactuXmlAdd($doc, $sis, 'IdSistemaInformatico', (string)$sistema['IdSistemaInformatico']);
    verifactuXmlAdd($doc, $sis, 'Version', verifactuTexto((string)$sistema['Version'], 50));
    verifactuXmlAdd($doc, $sis, 'NumeroInstalacion', verifactuTexto((string)$sistema['NumeroInstalacion'], 100));
    verifactuXmlAdd($doc, $sis, 'TipoUsoPosibleSoloVerifactu', (string)$sistema['TipoUsoPosibleSoloVerifactu']);
    verifactuXmlAdd($doc, $sis, 'TipoUsoPosibleMultiOT', (string)$sistema['TipoUsoPosibleMultiOT']);
    verifactuXmlAdd($doc, $sis, 'IndicadorMultiplesOT', (string)$sistema['IndicadorMultiplesOT']);
}

/**
 * <Encadenamiento>: primer registro o referencia al registro anterior de la
 * cadena global (no de la factura corregida).
 */
function verifactuXmlEncadenamiento(DOMElement $padre, DOMDocument $doc, array $cadena, string $nifEmisor): void {
    $enc = verifactuXmlAdd($doc, $padre, 'Encadenamiento');

    if (!empty($cadena['primer_registro'])) {
        verifactuXmlAdd($doc, $enc, 'PrimerRegistro', 'S');
        return;
    }

    $anterior = $cadena['registro_anterior'] ?? null;
    if (!$anterior) {
        throw new RuntimeException('La cadena tiene huella anterior pero no registro anterior.');
    }

    $reg = verifactuXmlAdd($doc, $enc, 'RegistroAnterior');
    verifactuXmlAdd($doc, $reg, 'IDEmisorFactura', $nifEmisor);
    verifactuXmlAdd($doc, $reg, 'NumSerieFactura', verifactuTexto((string)$anterior['numero'], 60));
    verifactuXmlAdd($doc, $reg, 'FechaExpedicionFactura', verifactuFecha((string)$anterior['fecha']));
    verifactuXmlAdd($doc, $reg, 'Huella', (string)$anterior['huella']);
}

/**
 * XML de un registro de alta (incluye rectificativas: TipoFactura R1).
 *
 * @param array $factura  numero, fecha, tipo_factura, cuota_iva, total,
 *                        base_imponible, porcentaje_iva, cliente_nombre,
 *                        cliente_nif, rectifica_a, rectifica_numero,
 *                        rectifica_fecha, motivo_rectificacion
 * @param array $lineas   líneas con descripcion
 * @param array $cadena   resultado de verifactuSiguienteHuella()
 * @param array $opciones emisor ['nombre','nif'], sistema y fecha_hora
 */
function verifactuXmlAlta(array $factura, array $lineas, array $cadena, array $opciones = []): string {
    $emisor = array_merge([
        'nombre' => verifactuNombreEmisor(),
        'nif'    => verifactuNifEmisor(),
    ], $opciones['emisor'] ?? []);
    $emisor['nif'] = verifactuNormalizarNif((string)$emisor['nif']);
    if (strlen($emisor['nif']) !== 9) {
        throw new InvalidArgumentException('El NIF del emisor debe tener 9 caracteres para el registro Veri*Factu.');
    }

    $sistema   = verifactuSistemaInformatico($opciones['sistema'] ?? []);
    $fechaHora = $opciones['fecha_hora'] ?? verifactuFechaHoraHuso();
    $rectifica = ($factura['tipo_factura'] ?? 'normal') === 'rectificativa';

    [$doc, $root] = verifactuXmlDocumento('RegistroAlta');

    verifactuXmlAdd($doc, $root, 'IDVersion', '1.0');

    $idf = verifactuXmlAdd($doc, $root, 'IDFactura');
    verifactuXmlAdd($doc, $idf, 'IDEmisorFactura', $emisor['nif']);
    verifactuXmlAdd($doc, $idf, 'NumSerieFactura', verifactuTexto((string)$factura['numero'], 60));
    verifactuXmlAdd($doc, $idf, 'FechaExpedicionFactura', verifactuFecha((string)$factura['fecha']));

    verifactuXmlAdd($doc, $root, 'NombreRazonEmisor', verifactuTexto((string)$emisor['nombre'], 120));
    verifactuXmlAdd($doc, $root, 'TipoFactura', $rectifica ? 'R1' : 'F1');

    if ($rectifica) {
        verifactuXmlAdd($doc, $root, 'TipoRectificativa', 'I');

        if (!empty($factura['rectifica_numero'])) {
            $facturas = verifactuXmlAdd($doc, $root, 'FacturasRectificadas');
            $rect     = verifactuXmlAdd($doc, $facturas, 'IDFacturaRectificada');
            verifactuXmlAdd($doc, $rect, 'IDEmisorFactura', $emisor['nif']);
            verifactuXmlAdd($doc, $rect, 'NumSerieFactura', verifactuTexto((string)$factura['rectifica_numero'], 60));
            verifactuXmlAdd($doc, $rect, 'FechaExpedicionFactura', verifactuFecha((string)$factura['rectifica_fecha']));
        }
    }

    verifactuXmlAdd($doc, $root, 'DescripcionOperacion', verifactuDescripcionOperacion($factura, $lineas));

    // Destinatario: solo si el NIF es válido para el patrón oficial. Las
    // facturas sin NIF completo quedan pendientes de la validación de
    // contenido (Task 6c); el elemento Destinatarios es opcional en el XSD.
    $nifCliente = verifactuNormalizarNif((string)($factura['cliente_nif'] ?? ''));
    $nombreCliente = verifactuTexto((string)($factura['cliente_nombre'] ?? ''), 120);
    if (strlen($nifCliente) === 9 && $nombreCliente !== '') {
        $destinatarios = verifactuXmlAdd($doc, $root, 'Destinatarios');
        $destinatario  = verifactuXmlAdd($doc, $destinatarios, 'IDDestinatario');
        verifactuXmlAdd($doc, $destinatario, 'NombreRazon', $nombreCliente);
        verifactuXmlAdd($doc, $destinatario, 'NIF', $nifCliente);
    }

    $desglose = verifactuXmlAdd($doc, $root, 'Desglose');
    $detalle  = verifactuXmlAdd($doc, $desglose, 'DetalleDesglose');
    verifactuXmlAdd($doc, $detalle, 'Impuesto', '01');
    verifactuXmlAdd($doc, $detalle, 'CalificacionOperacion', 'S1');
    verifactuXmlAdd($doc, $detalle, 'TipoImpositivo', number_format((float)$factura['porcentaje_iva'], 2, '.', ''));
    verifactuXmlAdd($doc, $detalle, 'BaseImponibleOimporteNoSujeto', verifactuImporte((float)$factura['base_imponible']));
    verifactuXmlAdd($doc, $detalle, 'CuotaRepercutida', verifactuImporte((float)$factura['cuota_iva']));

    verifactuXmlAdd($doc, $root, 'CuotaTotal', verifactuImporte((float)$factura['cuota_iva']));
    verifactuXmlAdd($doc, $root, 'ImporteTotal', verifactuImporte((float)$factura['total']));

    verifactuXmlEncadenamiento($root, $doc, $cadena, $emisor['nif']);
    verifactuXmlSistema($root, $doc, $sistema);
    verifactuXmlAdd($doc, $root, 'FechaHoraHusoGenRegistro', $fechaHora);
    verifactuXmlAdd($doc, $root, 'TipoHuella', '01');
    verifactuXmlAdd($doc, $root, 'Huella', (string)$cadena['huella']);

    return (string)$doc->saveXML();
}

/**
 * XML de un registro de anulación.
 */
function verifactuXmlAnulacion(array $factura, array $cadena, array $opciones = []): string {
    $emisor = array_merge([
        'nombre' => verifactuNombreEmisor(),
        'nif'    => verifactuNifEmisor(),
    ], $opciones['emisor'] ?? []);
    $emisor['nif'] = verifactuNormalizarNif((string)$emisor['nif']);
    if (strlen($emisor['nif']) !== 9) {
        throw new InvalidArgumentException('El NIF del emisor debe tener 9 caracteres para el registro Veri*Factu.');
    }

    $sistema   = verifactuSistemaInformatico($opciones['sistema'] ?? []);
    $fechaHora = $opciones['fecha_hora'] ?? verifactuFechaHoraHuso();

    [$doc, $root] = verifactuXmlDocumento('RegistroAnulacion');

    verifactuXmlAdd($doc, $root, 'IDVersion', '1.0');

    $idf = verifactuXmlAdd($doc, $root, 'IDFactura');
    verifactuXmlAdd($doc, $idf, 'IDEmisorFacturaAnulada', $emisor['nif']);
    verifactuXmlAdd($doc, $idf, 'NumSerieFacturaAnulada', verifactuTexto((string)$factura['numero'], 60));
    verifactuXmlAdd($doc, $idf, 'FechaExpedicionFacturaAnulada', verifactuFecha((string)$factura['fecha']));

    verifactuXmlEncadenamiento($root, $doc, $cadena, $emisor['nif']);
    verifactuXmlSistema($root, $doc, $sistema);
    verifactuXmlAdd($doc, $root, 'FechaHoraHusoGenRegistro', $fechaHora);
    verifactuXmlAdd($doc, $root, 'TipoHuella', '01');
    verifactuXmlAdd($doc, $root, 'Huella', (string)$cadena['huella']);

    return (string)$doc->saveXML();
}

/**
 * Inserta un registro de alta o rectificación y sella la secuencia.
 * Debe ejecutarse dentro de la transacción que crea la factura.
 *
 * @return array{ok:bool, registro_id:int, huella:string, huella_anterior:string, xml:string}
 */
function verifactuRegistrarAlta(PDO $db, array $factura, array $lineas, string $tipoRegistro = 'alta', array $opciones = []): array {
    if (!in_array($tipoRegistro, ['alta', 'rectificacion'], true)) {
        throw new InvalidArgumentException('Tipo de registro de alta no válido: ' . $tipoRegistro);
    }
    if (!$db->inTransaction()) {
        throw new RuntimeException('El registro Veri*Factu debe crearse dentro de una transacción.');
    }

    $fechaHora = $opciones['fecha_hora'] ?? verifactuFechaHoraHuso();
    $emisor    = array_merge([
        'nombre' => verifactuNombreEmisor(),
        'nif'    => verifactuNifEmisor(),
    ], $opciones['emisor'] ?? []);
    $emisor['nif'] = verifactuNormalizarNif((string)$emisor['nif']);

    $datos  = verifactuDatosAltaDesdeFactura($factura, $fechaHora, $emisor['nif']);
    $cadena = verifactuSiguienteHuella($db, $datos);

    $opciones['emisor']    = $emisor;
    $opciones['fecha_hora'] = $fechaHora;
    $xml = verifactuXmlAlta($factura, $lineas, $cadena, $opciones);

    $db->prepare("INSERT INTO verifactu_registros
                  (factura_id, tipo, serie, numero, fecha, huella, huella_anterior, xml, estado_envio)
                  VALUES (?,?,?,?,?,?,?,?,'no_aplica')")
       ->execute([
           (int)$factura['id'],
           $tipoRegistro,
           '',
           verifactuTexto((string)$factura['numero'], 60),
           (string)$factura['fecha'],
           $cadena['huella'],
           $cadena['huella_anterior'],
           $xml,
       ]);
    $registroId = (int)$db->lastInsertId();
    verifactuSellarRegistro($db, $registroId);

    return [
        'ok'              => true,
        'registro_id'     => $registroId,
        'huella'          => $cadena['huella'],
        'huella_anterior' => $cadena['huella_anterior'],
        'xml'             => $xml,
    ];
}

/**
 * Inserta un registro de anulación y sella la secuencia.
 * Debe ejecutarse dentro de la transacción que anula la factura.
 */
function verifactuRegistrarAnulacion(PDO $db, array $factura, array $opciones = []): array {
    if (!$db->inTransaction()) {
        throw new RuntimeException('El registro Veri*Factu debe crearse dentro de una transacción.');
    }
    $fechaHora = $opciones['fecha_hora'] ?? verifactuFechaHoraHuso();
    $emisor    = array_merge([
        'nombre' => verifactuNombreEmisor(),
        'nif'    => verifactuNifEmisor(),
    ], $opciones['emisor'] ?? []);
    $emisor['nif'] = verifactuNormalizarNif((string)$emisor['nif']);

    $datos  = verifactuDatosAnulacionDesdeFactura($factura, $fechaHora, $emisor['nif']);
    $cadena = verifactuSiguienteHuella($db, $datos);

    $opciones['emisor']     = $emisor;
    $opciones['fecha_hora'] = $fechaHora;
    $xml = verifactuXmlAnulacion($factura, $cadena, $opciones);

    $db->prepare("INSERT INTO verifactu_registros
                  (factura_id, tipo, serie, numero, fecha, huella, huella_anterior, xml, estado_envio)
                  VALUES (?, 'anulacion', ?, ?, ?, ?, ?, ?, 'no_aplica')")
       ->execute([
           (int)$factura['id'],
           '',
           verifactuTexto((string)$factura['numero'], 60),
           (string)$factura['fecha'],
           $cadena['huella'],
           $cadena['huella_anterior'],
           $xml,
       ]);
    $registroId = (int)$db->lastInsertId();
    verifactuSellarRegistro($db, $registroId);

    return [
        'ok'              => true,
        'registro_id'     => $registroId,
        'huella'          => $cadena['huella'],
        'huella_anterior' => $cadena['huella_anterior'],
        'xml'             => $xml,
    ];
}
