<?php
/**
 * Veri*Factu — exportación oficial de los registros para conservación y
 * requerimientos (modalidad no verificable).
 *
 * Genera el XML RegFactuSistemaFacturacion de SuministroLR.xsd con la
 * cabecera del obligado y los registros de alta/anulación guardados. El
 * suministro admite hasta 1000 registros por XML; los lotes se empaquetan
 * en un ZIP junto con un LEEME.
 */

require_once __DIR__ . '/verifactu_xml.php';
require_once __DIR__ . '/verifactu_firma.php';

const VERIFACTU_LR_NS = 'https://www2.agenciatributaria.gob.es/static_files/common/internet/dep/aplicaciones/es/aeat/tike/cont/ws/SuministroLR.xsd';

/**
 * Registros del periodo, en el orden de la cadena (id ascendente).
 *
 * @return array<int, array{id:int, tipo:string, numero:string, fecha:string, huella:string, xml:string}>
 */
function verifactuRegistrosPeriodo(PDO $db, string $desde, string $hasta): array {
    $st = $db->prepare("SELECT id, tipo, numero, fecha, huella, xml
                        FROM verifactu_registros
                        WHERE fecha BETWEEN ? AND ?
                        ORDER BY id");
    $st->execute([$desde, $hasta]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Construye un XML RegFactuSistemaFacturacion con los registros indicados.
 *
 * @param array $registros filas con xml
 * @param array $emisor    ['nombre' => string, 'nif' => string]
 */
function verifactuExportarSuministro(array $registros, array $emisor): string {
    if ($registros === []) {
        throw new InvalidArgumentException('No hay registros que exportar.');
    }

    $nif = verifactuNormalizarNif((string)($emisor['nif'] ?? ''));
    if (strlen($nif) !== 9) {
        throw new InvalidArgumentException('El NIF del emisor debe tener 9 caracteres para la exportación.');
    }

    $doc  = new DOMDocument('1.0', 'UTF-8');
    $doc->formatOutput = true;
    $root = $doc->createElementNS(VERIFACTU_LR_NS, 'RegFactuSistemaFacturacion');
    $doc->appendChild($root);

    $cabecera = $doc->createElementNS(VERIFACTU_LR_NS, 'Cabecera');
    $root->appendChild($cabecera);

    $obligado = $doc->createElementNS(VERIFACTU_NS, 'ObligadoEmision');
    $cabecera->appendChild($obligado);

    $nombre = $doc->createElementNS(VERIFACTU_NS, 'NombreRazon');
    $nombre->appendChild($doc->createTextNode(verifactuTexto((string)($emisor['nombre'] ?? ''), 120)));
    $obligado->appendChild($nombre);

    $nifEl = $doc->createElementNS(VERIFACTU_NS, 'NIF');
    $nifEl->appendChild($doc->createTextNode($nif));
    $obligado->appendChild($nifEl);

    foreach ($registros as $registro) {
        $regDoc = new DOMDocument();
        if (!@$regDoc->loadXML((string)$registro['xml'], LIBXML_NONET)) {
            throw new RuntimeException('El registro ' . (int)$registro['id'] . ' tiene un XML inválido.');
        }
        $nodo = $regDoc->documentElement;
        if (!$nodo || !in_array($nodo->localName, ['RegistroAlta', 'RegistroAnulacion'], true)) {
            throw new RuntimeException('El registro ' . (int)$registro['id'] . ' no es un RegistroAlta/RegistroAnulacion.');
        }

        $contenedor = $doc->createElementNS(VERIFACTU_LR_NS, 'RegistroFactura');
        $contenedor->appendChild($doc->importNode($nodo, true));
        $root->appendChild($contenedor);
    }

    return (string)$doc->saveXML();
}

/**
 * Divide los registros en lotes de como máximo 1000 (límite del XSD) y
 * devuelve un XML por lote.
 *
 * @return string[]
 */
function verifactuExportarLotes(array $registros, array $emisor, int $maxPorLote = 1000): array {
    $maxPorLote = max(1, min(1000, $maxPorLote));
    $lotes = [];
    foreach (array_chunk($registros, $maxPorLote) as $grupo) {
        $lotes[] = verifactuExportarSuministro($grupo, $emisor);
    }
    return $lotes;
}

/**
 * Nombre seguro para el XML individual de un registro.
 */
function verifactuNombreArchivoRegistro(array $registro): string {
    $numero = preg_replace('/[^A-Za-z0-9._-]/', '_', (string)($registro['numero'] ?? ''));
    $numero = trim((string)$numero, '_.') ?: 'registro';
    $tipo   = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($registro['tipo'] ?? '')) ?: 'registro';
    return sprintf('%s_%s_%d.xml', $numero, $tipo, (int)($registro['id'] ?? 0));
}

/**
 * Prepara los archivos de la exportación: un XML por registro (firmado si
 * hay credenciales) y los suministros conjuntos sin firma.
 *
 * La especificación firma el nodo RegistroAlta/RegistroAnulacion, no el sobre
 * RegFactuSistemaFacturacion. Por eso el registro va como XML individual y el
 * suministro se incluye aparte como índice/envío.
 *
 * @return array<string,string> nombre => contenido
 */
function verifactuExportarRegistrosFirmados(array $registros, array $emisor, ?array $credenciales = null): array {
    $archivos = [];

    foreach ($registros as $registro) {
        $xml = (string)$registro['xml'];
        if ($credenciales !== null) {
            $xml = verifactuFirmarRegistro($xml, $credenciales);
        }
        $archivos['registros/' . verifactuNombreArchivoRegistro($registro)] = $xml;
    }

    foreach (verifactuExportarLotes($registros, $emisor) as $i => $xml) {
        $archivos[sprintf('suministro_%03d.xml', $i + 1)] = $xml;
    }

    return $archivos;
}

/**
 * Empaqueta un mapa nombre => contenido en un ZIP con un LEEME.
 */
function verifactuExportarZipArchivos(array $archivos, string $leeme = ''): string {
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('La extensión ZIP de PHP no está disponible en este servidor.');
    }

    $tmp = tempnam(sys_get_temp_dir(), 'verifactu_');
    if ($tmp === false) {
        throw new RuntimeException('No se pudo crear el archivo temporal para el ZIP.');
    }

    try {
        $zip = new ZipArchive();
        if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('No se pudo crear el ZIP de exportación.');
        }

        foreach ($archivos as $nombre => $contenido) {
            $nombre = str_replace('\\', '/', (string)$nombre);
            if ($nombre === '' || str_contains($nombre, '..') || str_starts_with($nombre, '/')) {
                throw new RuntimeException('Nombre de archivo no válido en la exportación.');
            }
            $zip->addFromString($nombre, (string)$contenido);
        }
        if ($leeme !== '') {
            $zip->addFromString('LEEME.txt', $leeme);
        }
        $zip->close();

        $contenido = file_get_contents($tmp);
        if ($contenido === false) {
            throw new RuntimeException('No se pudo leer el ZIP generado.');
        }
        return $contenido;
    } finally {
        @unlink($tmp);
    }
}

/**
 * Empaqueta los suministros en un ZIP con nombres numerados.
 *
 * @param string[] $lotes
 */
function verifactuExportarZip(array $lotes, string $nombreBase, string $leeme = ''): string {
    $archivos = [];
    foreach ($lotes as $i => $xml) {
        $archivos[sprintf('%s_%03d.xml', $nombreBase, $i + 1)] = $xml;
    }
    return verifactuExportarZipArchivos($archivos, $leeme);
}
