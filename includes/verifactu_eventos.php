<?php
/**
 * Veri*Factu — registro de eventos del sistema.
 *
 * Especificación: docs/verifactu/spec/EventosSIF.xsd y
 * docs/verifactu/spec/Veri-Factu_especificaciones_huella_hash_registros.pdf.
 * La huella del evento usa una cadena propia, con la secuencia de eventos
 * independiente de la de facturación. El evento exige firma XAdES.
 */

require_once __DIR__ . '/verifactu_xml.php';
require_once __DIR__ . '/verifactu_firma.php';

const VERIFACTU_EVENTOS_NS = 'https://www2.agenciatributaria.gob.es/static_files/common/internet/dep/aplicaciones/es/aeat/tike/cont/ws/EventosSIF.xsd';

function verifactuEventoEl(DOMDocument $doc, ?DOMNode $padre, string $nombre, ?string $texto = null): DOMElement {
    $el = $doc->createElementNS(VERIFACTU_EVENTOS_NS, $nombre);
    if ($texto !== null) {
        $el->appendChild($doc->createTextNode($texto));
    }
    if ($padre !== null) {
        $padre->appendChild($el);
    }
    return $el;
}

function verifactuEventoIdFactura(DOMDocument $doc, DOMNode $padre, string $nombre, array $registro, string $nifEmisor): void {
    $nodo = verifactuEventoEl($doc, $padre, $nombre);
    verifactuEventoEl($doc, $nodo, 'IDEmisorFactura', $nifEmisor);
    verifactuEventoEl($doc, $nodo, 'NumSerieFactura', verifactuTexto((string)$registro['numero'], 60));
    verifactuEventoEl($doc, $nodo, 'FechaExpedicionFactura', verifactuFecha((string)$registro['fecha']));
    verifactuEventoEl($doc, $nodo, 'Huella', (string)$registro['huella']);
}

/**
 * XML de un registro de evento (TipoEvento 08: exportación de registros de
 * facturación de un periodo).
 *
 * @param array $evento  tipo, fecha_hora, periodo_inicio, periodo_fin,
 *                       registro_inicial, registro_final, num_altas,
 *                       suma_cuota, suma_importe, num_anulaciones
 * @param array $cadena  resultado de verifactuSiguienteHuellaEvento()
 * @param array $opciones emisor y sistema
 */
function verifactuXmlEvento(array $evento, array $cadena, array $opciones = []): string {
    $emisor = array_merge([
        'nombre' => verifactuNombreEmisor(),
        'nif'    => verifactuNifEmisor(),
    ], $opciones['emisor'] ?? []);
    $emisor['nif'] = verifactuNormalizarNif((string)$emisor['nif']);
    if (strlen($emisor['nif']) !== 9) {
        throw new InvalidArgumentException('El NIF del emisor debe tener 9 caracteres para el evento Veri*Factu.');
    }

    $sistema = verifactuSistemaInformatico($opciones['sistema'] ?? []);

    $doc  = new DOMDocument('1.0', 'UTF-8');
    $doc->formatOutput = true;
    $root = verifactuEventoEl($doc, null, 'RegistroEvento');
    $doc->appendChild($root);

    verifactuEventoEl($doc, $root, 'IDVersion', '1.0');

    $eventoEl = verifactuEventoEl($doc, $root, 'Evento');

    $sis = verifactuEventoEl($doc, $eventoEl, 'SistemaInformatico');
    verifactuEventoEl($doc, $sis, 'NombreRazon', verifactuTexto((string)$sistema['NombreRazon'], 120));
    verifactuEventoEl($doc, $sis, 'NIF', (string)$sistema['NIF']);
    verifactuEventoEl($doc, $sis, 'NombreSistemaInformatico', verifactuTexto((string)$sistema['NombreSistemaInformatico'], 30));
    verifactuEventoEl($doc, $sis, 'IdSistemaInformatico', (string)$sistema['IdSistemaInformatico']);
    verifactuEventoEl($doc, $sis, 'Version', verifactuTexto((string)$sistema['Version'], 50));
    verifactuEventoEl($doc, $sis, 'NumeroInstalacion', verifactuTexto((string)$sistema['NumeroInstalacion'], 100));
    verifactuEventoEl($doc, $sis, 'TipoUsoPosibleSoloVerifactu', (string)$sistema['TipoUsoPosibleSoloVerifactu']);
    verifactuEventoEl($doc, $sis, 'TipoUsoPosibleMultiOT', (string)$sistema['TipoUsoPosibleMultiOT']);
    verifactuEventoEl($doc, $sis, 'IndicadorMultiplesOT', (string)$sistema['IndicadorMultiplesOT']);

    $obl = verifactuEventoEl($doc, $eventoEl, 'ObligadoEmision');
    verifactuEventoEl($doc, $obl, 'NombreRazon', verifactuTexto((string)$emisor['nombre'], 120));
    verifactuEventoEl($doc, $obl, 'NIF', $emisor['nif']);

    verifactuEventoEl($doc, $eventoEl, 'FechaHoraHusoGenEvento', (string)$evento['fecha_hora']);
    verifactuEventoEl($doc, $eventoEl, 'TipoEvento', (string)$evento['tipo']);

    $datos = verifactuEventoEl($doc, $eventoEl, 'DatosPropiosEvento');
    $export = verifactuEventoEl($doc, $datos, 'ExportacionRegFacturacionPeriodo');
    verifactuEventoEl($doc, $export, 'FechaHoraHusoInicioPeriodoExport', (string)$evento['periodo_inicio']);
    verifactuEventoEl($doc, $export, 'FechaHoraHusoFinPeriodoExport', (string)$evento['periodo_fin']);
    verifactuEventoIdFactura($doc, $export, 'RegistroFacturacionInicialPeriodo', $evento['registro_inicial'], $emisor['nif']);
    verifactuEventoIdFactura($doc, $export, 'RegistroFacturacionFinalPeriodo', $evento['registro_final'], $emisor['nif']);
    verifactuEventoEl($doc, $export, 'NumeroDeRegistrosFacturacionAltaExportados', (string)(int)$evento['num_altas']);
    verifactuEventoEl($doc, $export, 'SumaCuotaTotalAlta', verifactuImporte((float)$evento['suma_cuota']));
    verifactuEventoEl($doc, $export, 'SumaImporteTotalAlta', verifactuImporte((float)$evento['suma_importe']));
    verifactuEventoEl($doc, $export, 'NumeroDeRegistrosFacturacionAnulacionExportados', (string)(int)$evento['num_anulaciones']);
    verifactuEventoEl($doc, $export, 'RegistrosFacturacionExportadosDejanDeConservarse', 'N');

    $enc = verifactuEventoEl($doc, $eventoEl, 'Encadenamiento');
    if (!empty($cadena['primer_evento'])) {
        verifactuEventoEl($doc, $enc, 'PrimerEvento', 'S');
    } else {
        $anterior = $cadena['evento_anterior'] ?? null;
        if (!$anterior) {
            throw new RuntimeException('La cadena de eventos tiene huella anterior pero no evento anterior.');
        }
        $evAnt = verifactuEventoEl($doc, $enc, 'EventoAnterior');
        verifactuEventoEl($doc, $evAnt, 'TipoEvento', (string)$anterior['tipo']);
        verifactuEventoEl($doc, $evAnt, 'FechaHoraHusoGenEvento', (string)$anterior['fecha_hora_huso']);
        verifactuEventoEl($doc, $evAnt, 'HuellaEvento', (string)$anterior['huella']);
    }

    verifactuEventoEl($doc, $eventoEl, 'TipoHuella', '01');
    verifactuEventoEl($doc, $eventoEl, 'HuellaEvento', (string)$cadena['huella']);

    return (string)$doc->saveXML();
}

/**
 * Registra un evento del sistema y lo firma. Debe ejecutarse dentro de una
 * transacción. El evento exige certificado: sin él no se puede generar un
 * RegistroEvento válido.
 *
 * @return array{ok:bool, evento_id:int, huella:string, xml:string}
 */
function verifactuRegistrarEvento(PDO $db, array $evento, array $credenciales, array $opciones = []): array {
    if (empty($credenciales['cert']) || empty($credenciales['key'])) {
        throw new InvalidArgumentException('El registro de eventos Veri*Factu exige el certificado de firma.');
    }
    if (!$db->inTransaction()) {
        throw new RuntimeException('El evento Veri*Factu debe crearse dentro de una transacción.');
    }

    $emisor = array_merge([
        'nombre' => verifactuNombreEmisor(),
        'nif'    => verifactuNifEmisor(),
    ], $opciones['emisor'] ?? []);
    $emisor['nif'] = verifactuNormalizarNif((string)$emisor['nif']);
    $sistema = verifactuSistemaInformatico($opciones['sistema'] ?? []);

    $pares = [
        ['NIF', (string)$sistema['NIF']],
        ['IdSistemaInformatico', (string)$sistema['IdSistemaInformatico']],
        ['Version', (string)$sistema['Version']],
        ['NumeroInstalacion', (string)$sistema['NumeroInstalacion']],
        ['NIF', $emisor['nif']],
        ['TipoEvento', (string)$evento['tipo']],
        ['HuellaEvento', ''],
        ['FechaHoraHusoGenEvento', (string)$evento['fecha_hora']],
    ];
    $cadena = verifactuSiguienteHuellaEvento($db, $pares);

    $opciones['emisor']  = $emisor;
    $opciones['sistema'] = $sistema;
    $xml = verifactuXmlEvento($evento, $cadena, $opciones);
    $xmlFirmado = verifactuFirmarRegistro($xml, $credenciales);

    $db->prepare("INSERT INTO verifactu_eventos
                  (tipo, fecha_hora_huso, huella, huella_anterior, datos, xml)
                  VALUES (?,?,?,?,?,?)")
       ->execute([
           (string)$evento['tipo'],
           (string)$evento['fecha_hora'],
           $cadena['huella'],
           $cadena['huella_anterior'],
           json_encode($evento, JSON_UNESCAPED_UNICODE),
           $xmlFirmado,
       ]);
    $eventoId = (int)$db->lastInsertId();
    verifactuSellarEvento($db, $eventoId);

    return [
        'ok'       => true,
        'evento_id'=> $eventoId,
        'huella'   => $cadena['huella'],
        'xml'      => $xmlFirmado,
    ];
}
