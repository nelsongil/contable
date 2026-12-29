<?php
/**
 * Veri*Factu — huella y secuencia encadenada.
 *
 * Especificación: docs/verifactu/spec/Veri-Factu_especificaciones_huella_hash_registros.pdf (v0.1.2).
 * La huella es SHA-256 en mayúsculas sobre una cadena UTF-8 con el formato
 * "Campo=valor&Campo=valor...", en el orden exacto del diseño de registro.
 */

/**
 * Construye la cadena canónica que se pasa al algoritmo.
 * El orden del array es el orden de los campos en el registro oficial.
 */
function verifactuCanonicalizar(array $datos): string {
    $partes = [];
    foreach ($datos as $campo => $valor) {
        $partes[] = $campo . '=' . trim((string)$valor);
    }
    return implode('&', $partes);
}

/**
 * Calcula la huella SHA-256 de un registro.
 * El array debe incluir el campo "Huella" (o "HuellaEvento") en su posición
 * exacta, con el valor de la huella anterior o vacío si es el primer registro.
 */
function verifactuCalcularHuella(array $datos): string {
    return strtoupper(hash('sha256', verifactuCanonicalizar($datos)));
}

/**
 * Canonicaliza una lista ordenada de pares [campo, valor]. Se usa en la
 * huella de eventos, donde el campo NIF aparece dos veces (sistema y
 * obligado) y un array asociativo no puede representarlo.
 */
function verifactuCanonicalizarPares(array $pares): string {
    $partes = [];
    foreach ($pares as $par) {
        $partes[] = (string)$par[0] . '=' . trim((string)$par[1]);
    }
    return implode('&', $partes);
}

function verifactuCalcularHuellaEvento(array $pares): string {
    return strtoupper(hash('sha256', verifactuCanonicalizarPares($pares)));
}

/**
 * Estado actual de la cadena: última huella y registro anterior.
 * Bloquea la fila de secuencia para que dos emisiones simultáneas no lean
 * la misma huella anterior. Debe llamarse dentro de una transacción.
 *
 * @return array{ultima_huella:string, registro_anterior:?array}
 */
function verifactuEstadoCadena(PDO $db): array {
    $db->exec("INSERT IGNORE INTO verifactu_secuencia (id) VALUES (1)");
    $st = $db->query("SELECT ultima_huella, ultimo_registro_id FROM verifactu_secuencia WHERE id=1 FOR UPDATE");
    $fila = $st->fetch(PDO::FETCH_ASSOC);
    if (!$fila) {
        throw new RuntimeException('No se pudo leer verifactu_secuencia.');
    }

    $anterior = null;
    if (!empty($fila['ultimo_registro_id'])) {
        $st = $db->prepare("SELECT id, tipo, numero, fecha, huella
                            FROM verifactu_registros WHERE id=?");
        $st->execute([(int)$fila['ultimo_registro_id']]);
        $anterior = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    return [
        'ultima_huella'     => (string)($fila['ultima_huella'] ?? ''),
        'registro_anterior' => $anterior,
    ];
}

/**
 * Reserva la siguiente huella de la cadena.
 * Debe llamarse dentro de la misma transacción que crea la factura/registro:
 * si el INSERT posterior falla, el llamador revierte la secuencia con él.
 *
 * @return array{huella:string, huella_anterior:string, registro_anterior:?array, primer_registro:bool}
 */
function verifactuSiguienteHuella(PDO $db, array $datos, string $campoHuella = 'Huella'): array {
    if (!$db->inTransaction()) {
        throw new RuntimeException('La huella Veri*Factu debe reservarse dentro de una transacción.');
    }

    $estado   = verifactuEstadoCadena($db);
    $anterior = $estado['ultima_huella'];
    $datos[$campoHuella] = $anterior;
    $huella = verifactuCalcularHuella($datos);

    // La secuencia apunta ya a la huella nueva. Si el INSERT del registro
    // falla, el llamador revierte la transacción completa.
    $db->prepare("UPDATE verifactu_secuencia SET ultima_huella=?, actualizado_en=NOW() WHERE id=1")
       ->execute([$huella]);

    return [
        'huella'            => $huella,
        'huella_anterior'   => $anterior,
        'registro_anterior' => $estado['registro_anterior'],
        'primer_registro'   => $anterior === '',
    ];
}

/**
 * Enlaza la secuencia con el registro recién insertado. Se llama después
 * del INSERT y antes del commit; el siguiente registro leerá estos datos
 * para rellenar <RegistroAnterior>.
 */
function verifactuSellarRegistro(PDO $db, int $registroId): void {
    $db->prepare("UPDATE verifactu_secuencia SET ultimo_registro_id=?, actualizado_en=NOW() WHERE id=1")
       ->execute([$registroId]);
}

// ─── Cadena de eventos ───────────────────────────────────────

/**
 * Estado de la cadena de eventos (independiente de la de facturación).
 *
 * @return array{ultima_huella_evento:string, evento_anterior:?array}
 */
function verifactuEstadoCadenaEventos(PDO $db): array {
    $db->exec("INSERT IGNORE INTO verifactu_secuencia (id) VALUES (1)");
    $st = $db->query("SELECT ultima_huella_evento, ultimo_evento_id
                      FROM verifactu_secuencia WHERE id=1 FOR UPDATE");
    $fila = $st->fetch(PDO::FETCH_ASSOC);
    if (!$fila) {
        throw new RuntimeException('No se pudo leer verifactu_secuencia.');
    }

    $anterior = null;
    if (!empty($fila['ultimo_evento_id'])) {
        $st = $db->prepare("SELECT id, tipo, fecha_hora_huso, huella
                            FROM verifactu_eventos WHERE id=?");
        $st->execute([(int)$fila['ultimo_evento_id']]);
        $anterior = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    return [
        'ultima_huella_evento' => (string)($fila['ultima_huella_evento'] ?? ''),
        'evento_anterior'      => $anterior,
    ];
}

/**
 * Reserva la huella del siguiente evento. `$pares` es la lista ordenada de
 * campos con un par ['HuellaEvento', ''] que esta función rellena.
 *
 * @return array{huella:string, huella_anterior:string, evento_anterior:?array, primer_evento:bool}
 */
function verifactuSiguienteHuellaEvento(PDO $db, array $pares): array {
    if (!$db->inTransaction()) {
        throw new RuntimeException('La huella del evento debe reservarse dentro de una transacción.');
    }

    $estado   = verifactuEstadoCadenaEventos($db);
    $anterior = $estado['ultima_huella_evento'];

    $encontrado = false;
    foreach ($pares as $i => $par) {
        if ($par[0] === 'HuellaEvento') {
            $pares[$i][1] = $anterior;
            $encontrado = true;
            break;
        }
    }
    if (!$encontrado) {
        throw new InvalidArgumentException('La cadena del evento no incluye HuellaEvento.');
    }

    $huella = verifactuCalcularHuellaEvento($pares);
    $db->prepare("UPDATE verifactu_secuencia SET ultima_huella_evento=?, actualizado_en=NOW() WHERE id=1")
       ->execute([$huella]);

    return [
        'huella'          => $huella,
        'huella_anterior' => $anterior,
        'evento_anterior' => $estado['evento_anterior'],
        'primer_evento'   => $anterior === '',
    ];
}

function verifactuSellarEvento(PDO $db, int $eventoId): void {
    $db->prepare("UPDATE verifactu_secuencia SET ultimo_evento_id=?, actualizado_en=NOW() WHERE id=1")
       ->execute([$eventoId]);
}

// ─── Datos de entrada ────────────────────────────────────────

function verifactuImporte(float $importe): string {
    return number_format($importe, 2, '.', '');
}

function verifactuFecha(string $fecha): string {
    return date('d-m-Y', strtotime($fecha));
}

/**
 * Fecha y hora del registro con huso, en formato ISO 8601.
 * Se fija Europe/Madrid independientemente de la zona del servidor.
 */
function verifactuFechaHoraHuso(?DateTimeInterface $fecha = null): string {
    $dt = $fecha
        ? DateTimeImmutable::createFromInterface($fecha)
        : new DateTimeImmutable('now');
    $dt = $dt->setTimezone(new DateTimeZone('Europe/Madrid'));
    return $dt->format('Y-m-d\TH:i:sP');
}

function verifactuTipoFactura(string $tipo): string {
    return $tipo === 'rectificativa' ? 'R1' : 'F1';
}

function verifactuNifEmisor(): string {
    $nif = function_exists('getConfig')
        ? (string)getConfig('empresa_cif', defined('EMPRESA_CIF') ? EMPRESA_CIF : '')
        : (defined('EMPRESA_CIF') ? (string)EMPRESA_CIF : '');
    // El registro Veri*Factu exige el NIF español sin prefijo de país.
    return verifactuNormalizarNif($nif);
}

function verifactuNombreEmisor(): string {
    if (function_exists('getConfig')) {
        return (string)getConfig('empresa_nombre', defined('EMPRESA_NOMBRE') ? EMPRESA_NOMBRE : '');
    }
    return defined('EMPRESA_NOMBRE') ? (string)EMPRESA_NOMBRE : '';
}

/** Quita espacios, guiones y puntos del NIF para compararlo con el patrón oficial. */
function verifactuNormalizarNif(string $nif): string {
    $nif = strtoupper((string)preg_replace('/[^A-Za-z0-9]/', '', $nif));
    // Algunas instalaciones guardan el CIF con el prefijo de país de la UE
    // ("ES04310609H"). El NIF español se registra sin prefijo: 9 caracteres.
    if (strlen($nif) === 11 && str_starts_with($nif, 'ES')) {
        $nif = substr($nif, 2);
    }
    return $nif;
}

/**
 * Valida el contenido mínimo de una factura no simplificada: NIF y dirección
 * completa del destinatario. Devuelve null si es correcto o el error legible.
 */
function verifactuValidarDestinatario(
    ?string $nif,
    ?string $nombre,
    ?string $direccion,
    ?string $cp,
    ?string $ciudad,
    ?string $provincia
): ?string {
    if (trim((string)$nombre) === '') {
        return 'Indica el nombre o razón social del cliente.';
    }
    if (strlen(verifactuNormalizarNif((string)$nif)) !== 9) {
        return 'Para emitir una factura no simplificada, el cliente necesita un NIF de 9 caracteres.';
    }
    if (trim((string)$direccion) === '' || trim((string)$cp) === ''
        || trim((string)$ciudad) === '' || trim((string)$provincia) === '') {
        return 'Para emitir una factura no simplificada, completa la dirección fiscal del cliente: dirección, CP, ciudad y provincia.';
    }
    return null;
}

/** Recorta un texto al máximo del campo oficial y elimina controles no válidos en XML 1.0. */
function verifactuTexto(string $texto, int $max): string {
    $limpio = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $texto);
    if ($limpio === null) {
        // Bytes no UTF-8 (p. ej. un nombre importado en ISO-8859-1): se
        // convierten a UTF-8 antes de recortar, en vez de perder el texto.
        $texto  = function_exists('mb_convert_encoding')
            ? mb_convert_encoding($texto, 'UTF-8', 'UTF-8')
            : $texto;
        $limpio = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $texto) ?? '';
    }
    $texto = trim($limpio);
    return function_exists('mb_substr')
        ? mb_substr($texto, 0, $max, 'UTF-8')
        : substr($texto, 0, $max);
}

/**
 * Descripción de la operación para el registro oficial.
 * En rectificativas se explica la corrección; en facturas normales se unen
 * las descripciones de las líneas.
 */
function verifactuDescripcionOperacion(array $factura, array $lineas): string {
    if (($factura['tipo_factura'] ?? 'normal') === 'rectificativa') {
        $motivo = trim((string)($factura['motivo_rectificacion'] ?? ''));
        $texto  = 'Rectificación de la factura ' . (string)($factura['rectifica_numero'] ?? '');
        if ($motivo !== '') $texto .= ': ' . $motivo;
        return verifactuTexto($texto, 500);
    }

    $partes = [];
    foreach ($lineas as $linea) {
        $desc = trim((string)($linea['descripcion'] ?? ''));
        if ($desc !== '') $partes[] = $desc;
    }
    $texto = implode('; ', $partes);
    if ($texto === '') {
        $texto = 'Factura ' . (string)($factura['numero'] ?? '');
    }
    return verifactuTexto($texto, 500);
}

/**
 * Datos del sistema informático que firma el registro.
 * Para una instalación de uso propio el número de instalación es estable
 * y el sistema solo se usa para Veri*Factu y un único obligado.
 */
function verifactuSistemaInformatico(array $override = []): array {
    return array_merge([
        'NombreRazon'                   => verifactuNombreEmisor(),
        'NIF'                           => verifactuNormalizarNif(verifactuNifEmisor()),
        'NombreSistemaInformatico'      => 'Libro Contable',
        'IdSistemaInformatico'          => 'LC',
        'Version'                       => defined('APP_VERSION') ? (string)APP_VERSION : '0',
        'NumeroInstalacion'             => '1',
        'TipoUsoPosibleSoloVerifactu'   => 'S',
        'TipoUsoPosibleMultiOT'         => 'N',
        'IndicadorMultiplesOT'          => 'N',
    ], $override);
}

/**
 * Datos de entrada de un registro de alta (incluye rectificativas: TipoFactura R1).
 */
function verifactuDatosAltaDesdeFactura(array $factura, ?string $fechaHora = null, ?string $nifEmisor = null): array {
    return [
        'IDEmisorFactura'            => verifactuNormalizarNif($nifEmisor ?? verifactuNifEmisor()),
        'NumSerieFactura'            => (string)$factura['numero'],
        'FechaExpedicionFactura'     => verifactuFecha((string)$factura['fecha']),
        'TipoFactura'                => verifactuTipoFactura((string)($factura['tipo_factura'] ?? 'normal')),
        'CuotaTotal'                 => verifactuImporte((float)$factura['cuota_iva']),
        'ImporteTotal'               => verifactuImporte((float)$factura['total']),
        'Huella'                     => '',
        'FechaHoraHusoGenRegistro'   => $fechaHora ?? verifactuFechaHoraHuso(),
    ];
}

/**
 * Datos de entrada de un registro de anulación.
 */
function verifactuDatosAnulacionDesdeFactura(array $factura, ?string $fechaHora = null, ?string $nifEmisor = null): array {
    return [
        'IDEmisorFacturaAnulada'          => verifactuNormalizarNif($nifEmisor ?? verifactuNifEmisor()),
        'NumSerieFacturaAnulada'          => (string)$factura['numero'],
        'FechaExpedicionFacturaAnulada'   => verifactuFecha((string)$factura['fecha']),
        'Huella'                          => '',
        'FechaHoraHusoGenRegistro'        => $fechaHora ?? verifactuFechaHoraHuso(),
    ];
}
