<?php
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/verifactu_export.php';
require_once __DIR__ . '/../includes/verifactu_eventos.php';
requireAdmin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('/libros/verifactu_export.php');
}

csrfVerify();

$desde = trim((string)post('desde'));
$hasta = trim((string)post('hasta'));

$fechaValida = function (string $fecha): bool {
    $d = DateTime::createFromFormat('Y-m-d', $fecha);
    return $d !== false && $d->format('Y-m-d') === $fecha;
};

if (!$fechaValida($desde) || !$fechaValida($hasta) || $desde > $hasta) {
    flash('Indica un periodo válido: la fecha inicial no puede ser posterior a la final.', 'error');
    redirect('/libros/verifactu_export.php');
}

try {
    $registros = verifactuRegistrosPeriodo(getDB(), $desde, $hasta);
    if ($registros === []) {
        flash('No hay registros Veri*Factu en ese periodo.', 'error');
        redirect('/libros/verifactu_export.php');
    }

    $emisor = [
        'nombre' => verifactuNombreEmisor(),
        'nif'    => verifactuNifEmisor(),
    ];

    // Si hay certificado configurado pero no se puede abrir, es un error:
    // no se exporta en silencio sin firma.
    $credenciales = verifactuCredenciales();
    $firmado = $credenciales !== null ? 'sí' : 'no';

    $archivos = verifactuExportarRegistrosFirmados($registros, $emisor, $credenciales);

    // Evento 08: exportación de registros de facturación de un periodo.
    // Exige firma, así que solo se registra si hay certificado.
    $eventoEstado = 'no (requiere certificado)';
    if ($credenciales !== null) {
        $zona = new DateTimeZone('Europe/Madrid');
        $primero = $registros[0];
        $ultimo  = $registros[count($registros) - 1];
        $numAltas = $numAnulaciones = 0;
        $sumaCuota = $sumaImporte = 0.0;

        foreach ($registros as $reg) {
            if ($reg['tipo'] === 'anulacion') {
                $numAnulaciones++;
                continue;
            }
            $numAltas++;
            $docReg = new DOMDocument();
            if (@$docReg->loadXML((string)$reg['xml'], LIBXML_NONET)) {
                $cuota   = $docReg->getElementsByTagName('CuotaTotal')->item(0);
                $importe = $docReg->getElementsByTagName('ImporteTotal')->item(0);
                if ($cuota)   $sumaCuota   += (float)$cuota->nodeValue;
                if ($importe) $sumaImporte += (float)$importe->nodeValue;
            }
        }

        $evento = [
            'tipo'             => '08',
            'fecha_hora'       => verifactuFechaHoraHuso(),
            'periodo_inicio'   => (new DateTimeImmutable($desde . ' 00:00:00', $zona))->format('Y-m-d\TH:i:sP'),
            'periodo_fin'      => (new DateTimeImmutable($hasta . ' 23:59:59', $zona))->format('Y-m-d\TH:i:sP'),
            'registro_inicial' => ['numero' => $primero['numero'], 'fecha' => $primero['fecha'], 'huella' => $primero['huella']],
            'registro_final'   => ['numero' => $ultimo['numero'], 'fecha' => $ultimo['fecha'], 'huella' => $ultimo['huella']],
            'num_altas'        => $numAltas,
            'suma_cuota'       => $sumaCuota,
            'suma_importe'     => $sumaImporte,
            'num_anulaciones'  => $numAnulaciones,
        ];

        $db = getDB();
        $db->beginTransaction();
        try {
            $resEvento = verifactuRegistrarEvento($db, $evento, $credenciales);
            $db->commit();
            $archivos['eventos/evento_exportacion_' . $resEvento['evento_id'] . '.xml'] = $resEvento['xml'];
            $eventoEstado = 'sí (id ' . $resEvento['evento_id'] . ')';
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    $leeme = "REGISTROS VERI*FACTU\n"
           . "Periodo: {$desde} a {$hasta}\n"
           . 'Registros: ' . count($registros) . "\n"
           . 'Firmado: ' . $firmado . "\n"
           . 'Evento de exportación: ' . $eventoEstado . "\n"
           . 'Generado: ' . date('Y-m-d H:i:s') . "\n\n"
           . "registros/: un XML por registro (RegistroAlta o RegistroAnulacion).\n"
           . "eventos/: RegistroEvento de la exportación, firmado.\n"
           . "suministro_*.xml: RegFactuSistemaFacturacion de SuministroLR.xsd con los\n"
           . "registros agrupados de hasta 1.000 en 1.000, sin firma, como índice/envío.\n\n";
    if ($credenciales === null) {
        $leeme .= "AVISO: no hay certificado configurado. Los registros NO están firmados y\n"
                . "no se ha generado el evento de exportación.\n"
                . "Configura VERIFACTU_CERT_PATH y VERIFACTU_CERT_PASS para firmarlos.\n\n";
    }

    $nombreBase = 'verifactu_' . str_replace('-', '', $desde) . '_' . str_replace('-', '', $hasta);
    $zip = verifactuExportarZipArchivos($archivos, $leeme);
    $nombreZip = $nombreBase . '.zip';

    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $nombreZip . '"');
    header('Content-Length: ' . strlen($zip));
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');
    echo $zip;
    exit;
} catch (Throwable $e) {
    error_log('Error al exportar registros Veri*Factu: ' . $e->getMessage());
    flash('No se pudo generar la exportación. Revisa el registro de errores; si persiste, avisa al administrador.', 'error');
    redirect('/libros/verifactu_export.php');
}
