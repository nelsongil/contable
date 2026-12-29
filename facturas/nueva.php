<?php
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';

$id        = (int)get('id');
$factura   = $id ? getFacturaEmitida($id) : null;
if ($id && !$factura) {
    flash('La factura no existe.', 'error');
    redirect('/facturas/');
}
$lineas    = $id ? getLineasFactura($id) : [];
$clientes  = $id ? getClientes(false) : getClientes();   // al editar, incluir inactivos

$isEdit    = (bool)$id;
$esProformaEdit = $isEdit && ($factura['tipo_factura'] ?? 'normal') === 'proforma';

// ── Solo borradores y proformas no convertidas son editables ─────
// Una factura emitida está cerrada: para corregirla hay que emitir
// una rectificativa, no modificar el registro original.
if ($isEdit && !$esProformaEdit && $factura['estado'] !== 'borrador') {
    flash('Una factura emitida no se puede modificar. Para corregirla, emite una factura rectificativa.', 'error');
    redirect('/facturas/ver.php?id=' . $id);
}
if ($esProformaEdit && getFacturaDeProforma($id)) {
    flash('La proforma ya se convirtió en factura y no se puede modificar.', 'error');
    redirect('/facturas/ver.php?id=' . $id);
}

// ── Procesar formulario ───────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrfVerify();
    $db          = getDB();
    $accion      = post('accion', $esProformaEdit ? 'proforma' : 'guardar'); // guardar | emitir | proforma
    if ($esProformaEdit) $accion = 'proforma';   // una proforma nunca se emite como factura
    $emitir      = $accion === 'emitir';
    $esProforma  = $accion === 'proforma';
    $clienteId   = (int)post('cliente_id');
    $cliente     = $clienteId ? getCliente($clienteId) : null;
    $fecha       = post('fecha') ?: date('Y-m-d');
    $vencimiento = post('fecha_vencimiento');
    $pct_iva     = (float)post('pct_iva', 21);
    $pct_irpf    = (float)post('pct_irpf', 0);
    $notas       = post('notas');
    $trimManual  = post('trimestre_manual') === '' ? null : (int)post('trimestre_manual');
    $clienteNombre = (string)($cliente['nombre'] ?? '');
    if ($clienteNombre === '') $clienteNombre = trim((string)post('cliente_nombre'));
    // Snapshot fiscal del cliente: la dirección no se lee en vivo al generar el PDF.
    $clienteDireccion = (string)($cliente['direccion'] ?? '');
    $clienteCp        = (string)($cliente['cp'] ?? '');
    $clienteCiudad    = (string)($cliente['ciudad'] ?? '');
    $clienteProvincia = (string)($cliente['provincia'] ?? '');

    // Líneas
    $cantidades   = $_POST['cantidad']    ?? [];
    $descripciones= $_POST['descripcion'] ?? [];
    $precios      = $_POST['precio']      ?? [];

    $base = 0;
    $lineasValidas = [];
    foreach ($cantidades as $i => $cant) {
        $desc  = trim($descripciones[$i] ?? '');
        $precio= (float)str_replace(',', '.', $precios[$i] ?? 0);
        $cant  = (float)str_replace(',', '.', $cant);
        if (!$desc || $cant == 0) continue;
        $total  = round($cant * $precio, 2);
        $base  += $total;
        $lineasValidas[] = [$i, $cant, $desc, $precio, $total];
    }

    $cuota_iva  = round($base * $pct_iva  / 100, 2);
    $cuota_irpf = round($base * $pct_irpf / 100, 2);
    $total      = $base + $cuota_iva;
    $liquido    = $total - $cuota_irpf;
    $trimNatural = trimestre($fecha);
    $trim        = $trimManual ?? $trimNatural;

    // El periodo fiscal de una factura emitida es el año de su fecha y el
    // trimestre efectivo (manual o natural). Los informes de ventas usan
    // YEAR(fecha) + COALESCE(trimestre_manual, trimestre), así que la
    // validación del trimestre cerrado debe usar exactamente lo mismo.
    $anioFiscal = (int)date('Y', strtotime($fecha));

    // ── Validaciones ──────────────────────────────────────
    // Un borrador se puede guardar incompleto: no es una factura y no
    // computa en libros ni modelos. Al emitir o guardar una proforma se
    // exige que el documento sea presentable.
    if ($isEdit && !$esProformaEdit && $esProforma) {
        $error = 'Un borrador no se puede convertir en proforma. Crea una proforma nueva.';
    } elseif (($emitir || $esProforma) && !$lineasValidas) {
        $error = $esProforma
            ? 'Añade al menos una línea antes de guardar la proforma.'
            : 'Añade al menos una línea antes de emitir la factura.';
    } elseif (($emitir || $esProforma) && $clienteNombre === '') {
        $error = $esProforma
            ? 'Indica el cliente antes de guardar la proforma.'
            : 'Indica el cliente antes de emitir la factura.';
    } elseif ($emitir) {
        // Una proforma es un documento no fiscal: no se bloquea por un
        // trimestre cerrado. La factura resultante sí se validará al emitir.
        $valTrimestre = validarTrimestreEditable($anioFiscal, $trim);
        if (!$valTrimestre['ok']) {
            $error = $valTrimestre['error'];
        } else {
            $errorDestinatario = verifactuValidarDestinatario(
                $cliente['nif'] ?? '',
                $clienteNombre,
                $clienteDireccion,
                $clienteCp,
                $clienteCiudad,
                $clienteProvincia
            );
            if ($errorDestinatario !== null) {
                $error = $errorDestinatario;
            }
        }
    }

    if (empty($error)) {
        $estadoFinal = ($emitir || $esProforma) ? 'emitida' : 'borrador';
        $tipoFactura = $esProforma ? 'proforma' : 'normal';
        $emitidaEn   = ($emitir || $esProforma)
            ? ($esProformaEdit ? ($factura['emitida_en'] ?? date('Y-m-d H:i:s')) : date('Y-m-d H:i:s'))
            : null;
        // Al editar una proforma se conserva su número; al emitir una
        // factura se asigna más abajo, con la fila bloqueada.
        $numero      = $esProformaEdit ? $factura['numero'] : null;
        try {
            $db->beginTransaction();

            if ($isEdit) {
                // Bloquear la fila y comprobar que sigue en el estado esperado
                $stLock = $db->prepare("SELECT estado, tipo_factura FROM facturas_emitidas WHERE id=? FOR UPDATE");
                $stLock->execute([$id]);
                $lock = $stLock->fetch();
                $lockProforma = $lock && ($lock['tipo_factura'] ?? 'normal') === 'proforma';
                $lockEstado   = $lock ? $lock['estado'] : null;
                if (!$lock || $lockProforma !== $esProforma
                    || $lockEstado !== ($esProforma ? 'emitida' : 'borrador')) {
                    throw new RuntimeException($esProforma
                        ? 'La proforma ya no está disponible.'
                        : 'La factura ya no es un borrador.');
                }

                // Capturar estado anterior para audit trail
                $antes = [
                    'base_imponible' => $factura['base_imponible'],
                    'cuota_iva'      => $factura['cuota_iva'],
                    'cuota_irpf'     => $factura['cuota_irpf'],
                    'total'          => $factura['total'],
                    'estado'         => $factura['estado'],
                    'tipo_factura'   => $factura['tipo_factura'] ?? 'normal',
                    'fecha'          => $factura['fecha'],
                    'trimestre_manual' => $factura['trimestre_manual'] ?? null,
                ];
                if ($emitir) $numero = siguienteNumeroFactura();

                // Registro Veri*Factu antes del UPDATE: la factura sigue siendo
                // borrador, así que el trigger permite sellar número y huella
                // en el mismo statement que cambia el estado.
                $registroVerifactu = null;
                if ($emitir) {
                    $registroVerifactu = verifactuRegistrarAlta(
                        $db,
                        [
                            'id'                   => $id,
                            'numero'               => $numero,
                            'fecha'                => $fecha,
                            'tipo_factura'         => 'normal',
                            'base_imponible'       => $base,
                            'porcentaje_iva'       => $pct_iva,
                            'cuota_iva'            => $cuota_iva,
                            'porcentaje_irpf'      => $pct_irpf,
                            'cuota_irpf'           => $cuota_irpf,
                            'total'                => $total,
                            'liquido'              => $liquido,
                            'cliente_nombre'       => $clienteNombre,
                            'cliente_nif'          => $cliente['nif'] ?? '',
                        ],
                        array_map(fn(array $l) => ['descripcion' => $l[2]], $lineasValidas),
                        'alta'
                    );
                }

                $db->prepare("UPDATE facturas_emitidas SET fecha=?,fecha_vencimiento=?,cliente_id=?,
                              cliente_nombre=?,cliente_nif=?,cliente_direccion=?,cliente_cp=?,
                              cliente_ciudad=?,cliente_provincia=?,base_imponible=?,porcentaje_iva=?,cuota_iva=?,
                              porcentaje_irpf=?,cuota_irpf=?,total=?,liquido=?,notas=?,estado=?,numero=?,
                              emitida_en=?,tipo_factura=?,trimestre=?,trimestre_manual=?,huella=?,registro_alta_id=?
                              WHERE id=?")
                   ->execute([$fecha, $vencimiento ?: null, $clienteId ?: null,
                              $clienteNombre,
                              $cliente['nif'] ?? '',
                              $clienteDireccion, $clienteCp, $clienteCiudad, $clienteProvincia,
                              $base, $pct_iva, $cuota_iva, $pct_irpf, $cuota_irpf,
                              $total, $liquido, $notas, $estadoFinal, $numero, $emitidaEn,
                              $tipoFactura, $trimNatural, $trimManual,
                              $registroVerifactu['huella'] ?? null,
                              $registroVerifactu['registro_id'] ?? null,
                              $id]);
                $db->prepare("DELETE FROM facturas_emitidas_lineas WHERE factura_id=?")->execute([$id]);
                $fid = $id;
            } else {
                if ($emitir)      $numero = siguienteNumeroFactura();
                elseif ($esProforma) $numero = siguienteNumeroProforma();

                // Al emitir se inserta como borrador para sellar número,
                // estado y huella en un único UPDATE (el trigger bloquea
                // modificar una factura ya emitida).
                $estadoInsert   = $esProforma ? 'emitida' : 'borrador';
                $numeroInsert   = $esProforma ? $numero : null;
                $emitidaInsert  = $esProforma ? $emitidaEn : null;

                $db->prepare("INSERT INTO facturas_emitidas
                              (numero,fecha,fecha_vencimiento,cliente_id,cliente_nombre,cliente_nif,
                               cliente_direccion,cliente_cp,cliente_ciudad,cliente_provincia,
                               base_imponible,porcentaje_iva,cuota_iva,porcentaje_irpf,cuota_irpf,
                               total,liquido,notas,estado,emitida_en,tipo_factura,trimestre,trimestre_manual)
                              VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
                   ->execute([$numeroInsert, $fecha, $vencimiento ?: null, $clienteId ?: null,
                              $clienteNombre,
                              $cliente['nif'] ?? '',
                              $clienteDireccion, $clienteCp, $clienteCiudad, $clienteProvincia,
                              $base, $pct_iva, $cuota_iva, $pct_irpf, $cuota_irpf,
                              $total, $liquido, $notas, $estadoInsert, $emitidaInsert,
                              $tipoFactura, $trimNatural, $trimManual]);
                $fid = (int)$db->lastInsertId();
            }
            foreach ($lineasValidas as [$ord, $cant, $desc, $precio, $ltotal]) {
                $db->prepare("INSERT INTO facturas_emitidas_lineas (factura_id,orden,cantidad,descripcion,precio,total)
                              VALUES (?,?,?,?,?,?)")
                   ->execute([$fid, $ord, $cant, $desc, $precio, $ltotal]);
            }

            // Alta nueva: el registro se genera cuando la factura ya existe y
            // tiene sus líneas; el UPDATE sella número, estado y huella juntos.
            if ($emitir && !$isEdit) {
                $registroVerifactu = verifactuRegistrarAlta(
                    $db,
                    [
                        'id'                   => $fid,
                        'numero'               => $numero,
                        'fecha'                => $fecha,
                        'tipo_factura'         => 'normal',
                        'base_imponible'       => $base,
                        'porcentaje_iva'       => $pct_iva,
                        'cuota_iva'            => $cuota_iva,
                        'porcentaje_irpf'      => $pct_irpf,
                        'cuota_irpf'           => $cuota_irpf,
                        'total'                => $total,
                        'liquido'              => $liquido,
                        'cliente_nombre'       => $clienteNombre,
                        'cliente_nif'          => $cliente['nif'] ?? '',
                    ],
                    array_map(fn(array $l) => ['descripcion' => $l[2]], $lineasValidas),
                    'alta'
                );
                $db->prepare("UPDATE facturas_emitidas
                              SET numero=?, estado='emitida', emitida_en=?, huella=?, registro_alta_id=?
                              WHERE id=?")
                   ->execute([$numero, $emitidaEn, $registroVerifactu['huella'],
                              $registroVerifactu['registro_id'], $fid]);
            }

            $db->commit();

            // Audit trail (fuera de la transacción — no crítico)
            $despues = [
                'base_imponible' => $base,
                'cuota_iva'      => $cuota_iva,
                'cuota_irpf'     => $cuota_irpf,
                'total'          => $total,
                'estado'         => $estadoFinal,
                'tipo_factura'   => $tipoFactura,
                'numero'         => $numero,
                'fecha'          => $fecha,
            ];
            $accionAudit = $esProforma
                ? ($isEdit ? 'editar_proforma' : 'crear_proforma')
                : ($isEdit ? ($emitir ? 'emitir' : 'editar') : 'crear');
            auditLog('facturas_emitidas', $fid, $accionAudit, $isEdit ? $antes : null, $despues);

            if ($esProforma) {
                flash($isEdit
                    ? "Proforma {$numero} actualizada."
                    : "Proforma {$numero} guardada. Puedes convertirla en factura cuando quieras.");
            } elseif ($emitir) {
                flash("Factura {$numero} emitida correctamente. Ya no se puede modificar.");
            } elseif ($isEdit) {
                flash('Borrador actualizado.');
            } else {
                flash('Borrador guardado.');
            }
            redirect('/facturas/ver.php?id=' . $fid);
        } catch (InvalidArgumentException $e) {
            if ($db->inTransaction()) $db->rollBack();
            $error = $e->getMessage();
        } catch (RuntimeException $e) {
            if ($db->inTransaction()) $db->rollBack();
            $error = $e->getMessage();
        } catch (PDOException $e) {
            if ($db->inTransaction()) $db->rollBack();
            error_log("Error factura: " . $e->getMessage() . " | Code: " . $e->getCode());
            if ($e->getCode() == 23000) {
                $error = "Error: El número de factura ya existe.";
            } else {
                $error = "Error al guardar: " . $e->getMessage();
            }
        }
    }
}

// ── Preview del próximo número ────────────────────────────
// Informativos: el número solo se asigna al emitir. El borrador
// no consume número de la serie.
$previewNumero = null;
{
    $pref    = getConfig('factura_prefijo', 'F');
    $usaAnio = getConfig('factura_usa_anio', true);
    $digitos = (int)getConfig('factura_digitos', 5);
    $anioStr = $usaAnio ? date('Y') : '';
    $patron  = $pref . $anioStr . '%';
    $stmtPrev = getDB()->prepare(
        "SELECT COALESCE(MAX(CAST(SUBSTRING(numero, ?) AS UNSIGNED)), 0) + 1
         FROM facturas_emitidas WHERE numero LIKE ?"
    );
    $stmtPrev->execute([strlen($pref . $anioStr) + 1, $patron]);
    $proximo = (int)$stmtPrev->fetchColumn();
    $previewNumero = $pref . $anioStr . str_pad($proximo, $digitos, '0', STR_PAD_LEFT);
}

// Preview del próximo número de proforma (serie independiente).
$previewProforma = null;
if (!$isEdit) {
    try {
        $prefP   = getConfig('proforma_prefijo', 'P');
        if ($prefP === '') $prefP = 'P';
        $patronP = $prefP . $anioStr . '%';
        $stmtPrevP = getDB()->prepare(
            "SELECT COALESCE(MAX(CAST(SUBSTRING(numero, ?) AS UNSIGNED)), 0) + 1
             FROM facturas_emitidas WHERE tipo_factura='proforma' AND numero LIKE ?"
        );
        $stmtPrevP->execute([strlen($prefP . $anioStr) + 1, $patronP]);
        $proximoP = (int)$stmtPrevP->fetchColumn();
        $previewProforma = $prefP . $anioStr . str_pad($proximoP, $digitos, '0', STR_PAD_LEFT);
    } catch (PDOException) {
        // Migración de proformas aún no aplicada: no se muestra el preview.
        $previewProforma = null;
    }
}

// ── Obtener trimestres cerrados para validación JS ─────────
$trimestresCerrados = [];
try {
    $db = getDB();
    $st = $db->query("SELECT anio, trimestre FROM trimestres_fiscales WHERE estado = 'cerrado'");
    while ($row = $st->fetch()) {
        $trimestresCerrados[] = $row['anio'] . '-' . $row['trimestre'];
    }
} catch (Exception) {
    // Si la tabla no existe, no hay cerrados
}
$trimestresCerradosJson = json_encode($trimestresCerrados);

$pageTitle = $esProformaEdit
    ? 'Editar proforma ' . $factura['numero']
    : ($isEdit ? 'Editar borrador #' . $id : 'Nueva factura o proforma');
require_once __DIR__ . '/../includes/header.php';

$defaultFecha = $isEdit ? ($factura['fecha'] ?? date('Y-m-d')) : date('Y-m-d');
$defaultVenc  = $isEdit ? ($factura['fecha_vencimiento'] ?? '') : date('Y-m-d', strtotime('+7 days'));
?>

<div class="topbar">
  <div>
    <h1><i class="bi bi-receipt me-2"></i><?= $pageTitle ?></h1>
    <?php if ($esProformaEdit): ?>
    <p class="mb-0 mt-1" style="font-size:.78rem;color:#6b7280;">
      Documento no fiscal · número
      <strong style="color:var(--verde-a);font-family:monospace;font-size:.85rem;"><?= e($factura['numero']) ?></strong>
      · no computa en libros ni modelos
    </p>
    <?php elseif ($previewNumero): ?>
    <p class="mb-0 mt-1" style="font-size:.78rem;color:#6b7280;">
      Al emitir se le asignará el número
      <strong style="color:var(--verde-a);font-family:monospace;font-size:.85rem;"><?= e($previewNumero) ?></strong>
      · el borrador no consume número
      <?php if (!$isEdit && $previewProforma): ?>
      · Proforma: <strong style="font-family:monospace;font-size:.85rem;"><?= e($previewProforma) ?></strong>
      <?php endif; ?>
    </p>
    <?php endif; ?>
  </div>
  <a href="<?= $isEdit ? '/facturas/ver.php?id=' . $id : '/facturas/' ?>" class="btn btn-sm btn-outline-secondary">
    <i class="bi bi-arrow-left me-1"></i>Volver
  </a>
</div>

<?php if (!empty($error)): ?>
<div class="alert alert-danger"><?= e($error) ?></div>
<?php endif; ?>

<form method="post" id="formFactura">
<?= csrfField() ?>
<div class="row g-3">

  <!-- Cabecera factura -->
  <div class="col-lg-8">
    <div class="card">
      <div class="card-header"><i class="bi bi-person-lines-fill me-2"></i>Datos del cliente</div>
      <div class="card-body">
        <div class="row g-3">
          <div class="col-12">
            <label class="form-label">Cliente</label>
            <select name="cliente_id" id="selectCliente" class="form-select">
              <option value="">— Selecciona o escribe —</option>
              <?php foreach ($clientes as $cl): ?>
              <option value="<?= $cl['id'] ?>"
                data-nif="<?= e($cl['nif']) ?>"
                data-dir="<?= e($cl['direccion'] . ', ' . $cl['cp'] . ' ' . $cl['ciudad']) ?>"
                <?= ($factura['cliente_id'] ?? 0) == $cl['id'] ? 'selected' : '' ?>>
                <?= e($cl['nombre']) ?> <?= $cl['nif'] ? '— ' . e($cl['nif']) : '' ?>
              </option>
              <?php endforeach; ?>
            </select>
            <div class="mt-2">
              <button type="button" class="btn btn-sm" style="color:var(--verde-a);border:1.5px solid var(--verde-a);border-radius:6px" data-bs-toggle="modal" data-bs-target="#modalNuevoCliente">
                <i class="bi bi-person-plus me-1"></i>Nuevo cliente
              </button>
            </div>
          </div>
          <div class="col-md-6" id="clienteNifRow" style="<?= !($factura['cliente_id'] ?? 0) ? 'display:none' : '' ?>">
            <label class="form-label">NIF/CIF</label>
            <input type="text" class="form-control" id="clienteNif" readonly value="<?= e($factura['cliente_nif'] ?? '') ?>">
          </div>
          <div class="col-md-6" id="clienteDirRow" style="<?= !($factura['cliente_id'] ?? 0) ? 'display:none' : '' ?>">
            <label class="form-label">Dirección</label>
            <input type="text" class="form-control" id="clienteDir" readonly value="">
          </div>
          <!-- Fallback nombre libre si no está en BD -->
          <div class="col-12" id="clienteLibreRow" style="<?= ($isEdit && !($factura['cliente_id'] ?? 0)) ? '' : 'display:none' ?>">
            <label class="form-label">Nombre (si no está en la lista)</label>
            <input type="text" name="cliente_nombre" class="form-control" placeholder="Nombre del cliente"
                   value="<?= e($factura['cliente_nombre'] ?? '') ?>">
          </div>
        </div>
      </div>
    </div>
  </div>

  <!-- Datos factura -->
  <div class="col-lg-4">
    <div class="card">
      <div class="card-header"><i class="bi bi-hash me-2"></i>Datos de la factura</div>
      <div class="card-body">
        <div class="row g-3">
          <div class="col-12">
            <div class="form-floating">
              <input type="date" name="fecha" id="fecha" class="form-control" value="<?= e($defaultFecha) ?>" placeholder="Fecha" required>
              <label for="fecha">Fecha</label>
            </div>
          </div>
          <div class="col-12">
            <div class="form-floating">
              <input type="date" name="fecha_vencimiento" id="fecha_vencimiento" class="form-control" value="<?= e($defaultVenc) ?>" placeholder="Vencimiento">
              <label for="fecha_vencimiento">Vencimiento</label>
            </div>
          </div>
          <!-- Trimestre manual -->
          <div class="col-12">
            <label class="form-label">
              <i class="bi bi-calendar3 me-1"></i>Trimestre
              <i class="bi bi-info-circle-fill ms-1" style="font-size:.75rem;color:var(--verde-a)"
                 data-bs-toggle="tooltip" data-bs-placement="right"
                 title="El trimestre natural se calcula desde la fecha. Usa este selector para asignar manualmente un trimestre diferente si la factura pertenece a otro periodo."></i>
            </label>
            <div class="d-flex align-items-center gap-2">
              <select name="trimestre_manual" id="trimestreManual" class="form-select">
                <option value="">Automático (según fecha)</option>
                <?php
                $trimNatural = trimestre($defaultFecha);
                $anioActual = (int)date('Y');
                $anioFecha = (int)date('Y', strtotime($defaultFecha));

                // Determinar trimestre y año a seleccionar
                if ($isEdit && $factura['trimestre_manual']) {
                    $trimActual = (int)$factura['trimestre_manual'];
                    // El trimestre manual pertenece al año de la fecha: es el
                    // periodo que usan los informes de ventas (YEAR(fecha)).
                    $anioActualTrim = $anioFecha;
                } else {
                    $trimActual = $trimNatural;
                    $anioActualTrim = $anioFecha;
                }

                // Calcular trimestre y año actual (hoy, no la fecha por defecto)
                $trimHoy = trimestre(date('Y-m-d'));
                $anioHoy = (int)date('Y');

                // Determinar qué años mostrar: año anterior, año actual, y año siguiente SOLO si estamos en T4
                $aniosAMostrar = [$anioHoy - 1, $anioHoy];
                if ($trimHoy === 4) {
                    $aniosAMostrar[] = $anioHoy + 1;
                }

                // Encontrar el último trimestre cerrado (el más reciente)
                $ultimoCerrado = null; // ['anio' => X, 'trimestre' => Y]
                if (!empty($trimestresCerrados)) {
                    foreach ($trimestresCerrados as $cerrado) {
                        list($a, $t) = explode('-', $cerrado);
                        if (!$ultimoCerrado || $a > $ultimoCerrado['anio'] || ($a == $ultimoCerrado['anio'] && $t > $ultimoCerrado['trimestre'])) {
                            $ultimoCerrado = ['anio' => (int)$a, 'trimestre' => (int)$t];
                        }
                    }
                }

                // Generar opciones
                foreach ($aniosAMostrar as $anioTrim):
                  for ($t = 1; $t <= 4; $t++):
                    $label = "T$t " . $anioTrim . " - " . ['Ene-Mar','Abr-Jun','Jul-Sep','Oct-Dic'][$t-1];
                    // Deshabilitar si es igual o anterior al último trimestre cerrado
                    $esCerrado = $ultimoCerrado && (
                        $anioTrim < $ultimoCerrado['anio'] ||
                        ($anioTrim == $ultimoCerrado['anio'] && $t <= $ultimoCerrado['trimestre'])
                    );
                    $disabled = $esCerrado ? 'disabled' : '';
                    // Seleccionar el trimestre que corresponda
                    $isSelected = ($anioTrim == $anioActualTrim && $t == $trimActual);
                  ?>
                  <option value="<?= $t ?>" data-anio="<?= $anioTrim ?>" <?= $isSelected ? 'selected' : '' ?> <?= $disabled ?>><?= $label ?><?= $disabled ? ' (cerrado)' : '' ?></option>
                  <?php endfor; ?>
                <?php endforeach; ?>
              </select>
              <span id="trimestreInfo" class="badge" style="font-size:.75rem;white-space:nowrap"></span>
            </div>
            <small id="trimestreNaturalText" class="text-muted" style="font-size:.75rem">
              Trimestre natural: <strong>T<?= trimestre($defaultFecha) ?></strong>
            </small>
            <!-- Contenedor de alertas dinámicas para validación de trimestre -->
            <div id="trimestreAlertContainer" class="mt-2"></div>
          </div>
          <div class="col-12">
            <label class="form-label">IVA %</label>
            <select name="pct_iva" class="form-select" id="pctIva">
              <?php
                $defIva = (int)getConfig('empresa_iva_def', 21);
                foreach ([21, 10, 4, 0] as $t):
              ?>
              <option value="<?= $t ?>" <?= ($factura['porcentaje_iva'] ?? $defIva) == $t ? 'selected' : '' ?>><?= $t ?>%</option>
              <?php endforeach; ?>
            </select>
          </div>
          <?php if ($isEdit): ?>
          <div class="col-12">
            <label class="form-label">Estado</label>
            <?php if ($esProformaEdit): ?>
            <div class="form-control bg-light d-flex align-items-center gap-2">
              <span class="badge bg-info text-dark">Proforma</span>
              <small class="text-muted">Documento no fiscal. Se puede convertir en factura desde su ficha.</small>
            </div>
            <?php else: ?>
            <div class="form-control bg-light d-flex align-items-center gap-2">
              <span class="badge bg-secondary">Borrador</span>
              <small class="text-muted">Se convertirá en factura al emitirla.</small>
            </div>
            <?php endif; ?>
          </div>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </div>

  <!-- Líneas -->
  <div class="col-12">
    <div class="card">
      <div class="card-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-list-ul me-2"></i>Líneas de factura</span>
        <button type="button" class="btn btn-sm btn-outline-light" id="btnAddLinea">
          <i class="bi bi-plus-lg me-1"></i>Añadir línea
        </button>
      </div>
      <div class="card-body p-0">
        <table class="table lineas-table mb-0" id="tablaLineas">
          <thead>
            <tr>
              <th style="width:90px">Cant.</th>
              <th>Descripción / Concepto</th>
              <th style="width:130px" class="text-end">Precio unit.</th>
              <th style="width:120px" class="text-end">Total</th>
              <th style="width:40px"></th>
            </tr>
          </thead>
          <tbody id="lineasBody">
            <?php
            $lineasInit = $lineas ?: [
                ['cantidad'=>1,'descripcion'=>'','precio'=>0,'total'=>0],
                ['cantidad'=>1,'descripcion'=>'','precio'=>0,'total'=>0],
                ['cantidad'=>1,'descripcion'=>'','precio'=>0,'total'=>0],
            ];
            foreach ($lineasInit as $i => $l): ?>
            <tr class="linea-row">
              <?php $cantEntera = (float)$l['cantidad'] == floor((float)$l['cantidad']); ?>
              <td><input type="number" name="cantidad[]" class="linea-cant" value="<?= e(rtrim(rtrim(number_format((float)$l['cantidad'], 3, '.', ''), '0'), '.')) ?>" step="<?= $cantEntera ? '1' : '0.001' ?>" placeholder="1"></td>
              <td><input type="text"   name="descripcion[]" class="linea-desc" value="<?= e($l['descripcion']) ?>" placeholder="Descripción del servicio o producto"></td>
              <td><input type="number" name="precio[]" class="linea-precio text-end" value="<?= $l['precio'] ? moneyInput($l['precio']) : '' ?>" step="0.0001" placeholder="0.00"></td>
              <td class="text-end fw-semibold linea-total"><?= $l['total'] ? money($l['total']) : '—' ?></td>
              <td><button type="button" class="btn btn-sm btn-remove btn-outline-danger"><i class="bi bi-x"></i></button></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <!-- Totales -->
      <div class="card-footer bg-white">
        <div class="row justify-content-end">
          <div class="col-12 col-md-7">
            <table class="table table-sm mb-0 text-end" style="white-space:nowrap">
              <tr><td class="text-muted">Base imponible</td><td class="fw-semibold" id="resBase">0,00 €</td></tr>
              <tr><td class="text-muted" id="labelIva">IVA (21%)</td><td id="resIva">0,00 €</td></tr>
              <tr class="fw-bold fs-5"><td>TOTAL</td><td id="resTotal">0,00 €</td></tr>
            </table>
          </div>
        </div>
      </div>
    </div>
  </div>

  <!-- Notas -->
  <div class="col-12">
    <div class="card">
      <div class="card-body">
        <label class="form-label">Notas / Observaciones</label>
        <textarea name="notas" class="form-control" rows="2" placeholder="Información adicional que aparecerá en la factura"><?= e($factura['notas'] ?? '') ?></textarea>
      </div>
    </div>
  </div>

  <div class="col-12 pb-4">
    <div class="d-flex flex-wrap align-items-center gap-2">
      <?php if ($esProformaEdit): ?>
      <button type="submit" name="accion" value="proforma" class="btn btn-gold px-4" id="btnProforma">
        <span class="spinner-border spinner-border-sm d-none me-1" id="spinnerProforma"></span>
        <i class="bi bi-file-earmark-text me-1"></i>Guardar proforma
      </button>
      <?php else: ?>
      <button type="submit" name="accion" value="guardar" class="btn btn-outline-secondary px-4" id="btnGuardar">
        <span class="spinner-border spinner-border-sm d-none me-1" id="spinnerGuardar"></span>
        <i class="bi bi-save me-1"></i>Guardar borrador
      </button>
      <?php if (!$isEdit): ?>
      <button type="submit" name="accion" value="proforma" class="btn btn-outline-info px-4" id="btnProforma">
        <span class="spinner-border spinner-border-sm d-none me-1" id="spinnerProforma"></span>
        <i class="bi bi-file-earmark-text me-1"></i>Guardar proforma
      </button>
      <?php endif; ?>
      <button type="submit" name="accion" value="emitir" class="btn btn-gold px-4" id="btnEmitir">
        <span class="spinner-border spinner-border-sm d-none me-1" id="spinnerEmitir"></span>
        <i class="bi bi-check-circle me-1"></i>Emitir factura
      </button>
      <?php endif; ?>
      <a href="<?= $isEdit ? '/facturas/ver.php?id=' . $id : '/facturas/' ?>" class="btn btn-outline-secondary ms-2">Cancelar</a>
    </div>
    <div class="form-text mt-2">
      <?php if ($esProformaEdit): ?>
        La proforma es un documento no fiscal: no consume número de factura ni cuenta en libros ni modelos.
      <?php else: ?>
        El borrador no consume número y no cuenta en libros ni modelos.
        Al emitir se asigna el número definitivo y la factura deja de ser editable.
        <?php if (!$isEdit): ?>
        La proforma usa una serie propia y tampoco cuenta a efectos fiscales.
        <?php endif; ?>
      <?php endif; ?>
    </div>
  </div>

</div><!-- /row -->
</form>

<script>
document.addEventListener('DOMContentLoaded', function() {
    // ── Autocomplete cliente ───────────────────────────────
    document.getElementById('selectCliente').addEventListener('change', function() {
        const opt = this.options[this.selectedIndex];
        const nif = opt.dataset.nif || '';
        const dir = opt.dataset.dir || '';
        document.getElementById('clienteNif').value = nif;
        document.getElementById('clienteDir').value = dir;
        document.getElementById('clienteNifRow').style.display = this.value ? '' : 'none';
        document.getElementById('clienteDirRow').style.display = this.value ? '' : 'none';
        document.getElementById('clienteLibreRow').style.display = this.value ? 'none' : '';
    });

    // ── Tom Select para búsqueda en el select de clientes ──
    if (typeof TomSelect !== 'undefined') {
        window._tomSelectCliente = new TomSelect('#selectCliente', { create: false, sortField: 'text' });
    }

    // ── Modal nuevo cliente ────────────────────────────────
    document.getElementById('btnGuardarCliente').addEventListener('click', async function() {
        const btn    = this;
        const nombre = document.getElementById('mc_nombre').value.trim();
        const errEl  = document.getElementById('modalClienteError');
        if (!nombre) { errEl.textContent = 'El nombre es obligatorio.'; errEl.classList.remove('d-none'); return; }
        errEl.classList.add('d-none');
        btn.disabled = true;
        document.getElementById('spinnerMC').classList.remove('d-none');
        document.getElementById('iconMC').classList.add('d-none');
        const body = new URLSearchParams({
            nombre:    nombre,
            nif:       document.getElementById('mc_nif').value,
            direccion: document.getElementById('mc_direccion').value,
            ciudad:    document.getElementById('mc_ciudad').value,
            cp:        document.getElementById('mc_cp').value,
            provincia: document.getElementById('mc_provincia').value,
            telefono:  document.getElementById('mc_telefono').value,
            email:     document.getElementById('mc_email').value,
            notas:     '',
            csrf_token: document.querySelector('#formFactura input[name="csrf_token"]').value
        });
        try {
            const resp = await fetch('/clientes/nuevo.php?inline=1', { method: 'POST', body });
            const data = await resp.json();
            if (data.ok) {
                const ts    = window._tomSelectCliente;
                const label = data.nombre + (data.nif ? ' — ' + data.nif : '');
                const dir   = [data.direccion, data.cp, data.ciudad].filter(Boolean).join(', ');
                ts.addOption({ value: String(data.id), text: label });
                ts.setValue(String(data.id), true);
                document.getElementById('clienteNif').value = data.nif || '';
                document.getElementById('clienteDir').value = dir;
                document.getElementById('clienteNifRow').style.display = '';
                document.getElementById('clienteDirRow').style.display = '';
                document.getElementById('clienteLibreRow').style.display = 'none';
                bootstrap.Modal.getInstance(document.getElementById('modalNuevoCliente')).hide();
            } else {
                errEl.textContent = data.error || 'Error al crear el cliente.';
                errEl.classList.remove('d-none');
            }
        } catch (e) {
            errEl.textContent = 'Error de conexión.';
            errEl.classList.remove('d-none');
        }
        btn.disabled = false;
        document.getElementById('spinnerMC').classList.add('d-none');
        document.getElementById('iconMC').classList.remove('d-none');
    });
    document.getElementById('mc_nombre').addEventListener('keydown', function(e) {
        if (e.key === 'Enter') { e.preventDefault(); document.getElementById('btnGuardarCliente').click(); }
    });
    document.getElementById('modalNuevoCliente').addEventListener('hidden.bs.modal', function() {
        document.getElementById('modalClienteError').classList.add('d-none');
        document.getElementById('mc_nifWarning').classList.add('d-none');
        ['mc_nombre','mc_nif','mc_direccion','mc_ciudad','mc_cp','mc_provincia','mc_telefono','mc_email'].forEach(id => {
            document.getElementById(id).value = '';
        });
    });
    document.getElementById('modalNuevoCliente').addEventListener('shown.bs.modal', function() {
        document.getElementById('mc_nombre').focus();
    });

    // ── Comprobación de NIF duplicado en el modal ─────────────
    const mcNif = document.getElementById('mc_nif');
    const mcNifWarning = document.getElementById('mc_nifWarning');
    if (mcNif) {
        mcNif.addEventListener('blur', async function() {
            const nif = this.value.trim();
            if (!nif) { mcNifWarning.classList.add('d-none'); return; }
            try {
                const resp = await fetch('/clientes/check_nif.php?nif=' + encodeURIComponent(nif));
                const data = await resp.json();
                if (data.exists && data.cliente) {
                    document.getElementById('mc_nifWarningNombre').textContent = data.cliente.nombre;
                    document.getElementById('mc_nifWarningLink').href = '/clientes/editar.php?id=' + encodeURIComponent(data.cliente.id);
                    mcNifWarning.classList.remove('d-none');
                } else {
                    mcNifWarning.classList.add('d-none');
                }
            } catch (e) {
                // Silenciar errores de red
            }
        });
    }

    // ── Cálculo automático de totales ─────────────────────
    function fmt(v) {
        return v.toLocaleString('es-ES', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' €';
    }
    function recalc() {
        let base = 0;
        document.querySelectorAll('.linea-row').forEach(function(row) {
            const cant  = parseFloat(row.querySelector('.linea-cant').value)   || 0;
            const precio= parseFloat(row.querySelector('.linea-precio').value) || 0;
            const total = Math.round(cant * precio * 100) / 100;
            row.querySelector('.linea-total').textContent = total !== 0 ? fmt(total) : '—';
            base += total;
        });
        const pctIva = parseFloat(document.getElementById('pctIva').value) || 0;
        const iva    = Math.round(base * pctIva / 100 * 100) / 100;
        const total  = base + iva;

        document.getElementById('resBase').textContent  = fmt(base);
        document.getElementById('resIva').textContent   = fmt(iva);
        document.getElementById('resTotal').textContent = fmt(total);
        document.getElementById('labelIva').textContent = 'IVA (' + pctIva + '%)';
    }

    document.getElementById('tablaLineas').addEventListener('input', recalc);
    document.getElementById('pctIva').addEventListener('change', recalc);

    // ── Vencimiento automático: fecha + 7 días ────────────
    document.getElementById('fecha').addEventListener('change', function() {
        const d = new Date(this.value);
        if (isNaN(d)) return;
        d.setDate(d.getDate() + 7);
        const iso = d.toISOString().slice(0, 10);
        document.getElementById('fecha_vencimiento').value = iso;
        updateTrimestreInfo();
    });

    // ── Info de trimestre (natural vs manual) ─────────────
    function getTrimestreFromFecha(fechaStr) {
        if (!fechaStr) return null;
        const d = new Date(fechaStr + 'T00:00:00');
        const mes = d.getMonth() + 1;
        return Math.ceil(mes / 3);
    }
    function updateTrimestreInfo() {
        const fecha = document.getElementById('fecha').value;
        const trimManual = parseInt(document.getElementById('trimestreManual').value) || null;
        const trimNatural = getTrimestreFromFecha(fecha);
        const anioFecha = fecha ? new Date(fecha).getFullYear() : new Date().getFullYear();
        const anioSeleccionado = document.getElementById('trimestreManual')?.selectedOptions[0]?.dataset?.anio || anioFecha;
        const infoEl = document.getElementById('trimestreInfo');
        const naturalText = document.getElementById('trimestreNaturalText');

        if (naturalText) {
            naturalText.innerHTML = 'Trimestre natural: <strong>T' + trimNatural + '/' + anioFecha + '</strong>';
        }

        if (!trimManual) {
            if (infoEl) {
                infoEl.className = 'badge bg-success-subtle text-success-emphasis';
                infoEl.textContent = 'Automático';
            }
        } else if (trimManual !== trimNatural) {
            if (infoEl) {
                infoEl.className = 'badge bg-warning-subtle text-warning-emphasis';
                infoEl.textContent = 'Manual (T' + trimManual + '/' + anioSeleccionado + ')';
            }
        } else {
            if (infoEl) {
                infoEl.className = 'badge bg-success-subtle text-success-emphasis';
                infoEl.textContent = 'Coincide';
            }
        }
    }

    // ── Validación de trimestre: modal posterior ─────────────────────
    // Los trimestres cerrados ya están deshabilitados en el select (no seleccionables)

    console.log('Inicializando validación de trimestres (facturas)');
    console.log('trimestreManual existe:', !!document.getElementById('trimestreManual'));
    console.log('trimestresCerrados:', <?= json_encode($trimestresCerrados) ?>);

    // Variable para almacenar el valor anterior del dropdown
    var trimManualEl = document.getElementById('trimestreManual');
    var trimManualPrevio = trimManualEl ? (trimManualEl.value || '') : '';
    var anioPrevio = (trimManualEl && trimManualEl.selectedOptions && trimManualEl.selectedOptions[0] && trimManualEl.selectedOptions[0].dataset && trimManualEl.selectedOptions[0].dataset.anio) ? parseInt(trimManualEl.selectedOptions[0].dataset.anio) : new Date().getFullYear();

    /**
     * Determina si un trimestre seleccionado es posterior al natural de la fecha
     * Compara primero por año, luego por trimestre
     */
    function esTrimestrePosterior(trimNatural, anioFecha, trimManual, anioManual) {
        anioManual = parseInt(anioManual);
        anioFecha = parseInt(anioFecha);
        trimManual = parseInt(trimManual);
        trimNatural = parseInt(trimNatural);

        if (anioManual > anioFecha) return true;  // Año siguiente -> posterior
        if (anioManual < anioFecha) return false; // Año anterior -> anterior
        return trimManual > trimNatural;          // Mismo año: comparar trimestres
    }

    var trimManualEl = document.getElementById('trimestreManual');
    if (trimManualEl) {
        trimManualEl.addEventListener('change', function(e) {
            var fecha = document.getElementById('fecha').value || new Date().toISOString().slice(0, 10);
            var trimNatural = getTrimestreFromFecha(fecha);
            var anioFecha = new Date(fecha).getFullYear();

            var trimManual = this.value ? parseInt(this.value) : null;
            var selectedOption = this.selectedOptions[0];
            var anioSeleccionado = (selectedOption && selectedOption.dataset && selectedOption.dataset.anio) ? parseInt(selectedOption.dataset.anio) : anioFecha;

            console.log('Change triggered:', { fecha: fecha, trimNatural: trimNatural, anioFecha: anioFecha, trimManual: trimManual, anioSeleccionado: anioSeleccionado });

            if (!trimManual) {
                updateTrimestreInfo();
                trimManualPrevio = '';
                anioPrevio = anioFecha;
                return;
            }

            var esPosterior = esTrimestrePosterior(trimNatural, anioFecha, trimManual, anioSeleccionado);
            console.log('¿Es posterior?', esPosterior);

            // Mostrar modal si es trimestre posterior
            if (esPosterior) {
                var modal = new bootstrap.Modal(document.getElementById('trimestrePosteriorModal'));
                document.getElementById('modalFecha').textContent = fecha;
                document.getElementById('modalTrimNatural').textContent = 'T' + trimNatural + '/' + anioFecha;
                document.getElementById('modalTrimSelect').textContent = 'T' + trimManual + '/' + anioSeleccionado;

                // Confirmar: mantiene el trimestre seleccionado y actualiza el previo
                document.getElementById('btnConfirmarTrimestrePosterior').onclick = function() {
                    trimManualPrevio = trimManualEl.value;
                    anioPrevio = anioSeleccionado;
                    updateTrimestreInfo();
                    modal.hide();
                };

                // Cancelar: vuelve al trimestre anterior (natural o el que tenía antes)
                setTimeout(function() {
                    var btnCancelar = modal._element.querySelector('[data-bs-dismiss="modal"]');
                    if (btnCancelar) {
                        btnCancelar.onclick = function() {
                            if (!trimManualPrevio) {
                                trimManualEl.value = '';
                            } else {
                                for (var i = 0; i < trimManualEl.options.length; i++) {
                                    var opt = trimManualEl.options[i];
                                    if (opt.value === trimManualPrevio && opt.dataset.anio === anioPrevio) {
                                        opt.selected = true;
                                        break;
                                    }
                                }
                            }
                            updateTrimestreInfo();
                            modal.hide();
                        };
                    }
                }, 100);

                modal.show();
            } else {
                // Trimestre anterior o igual: solo actualizar info
                trimManualPrevio = trimManualEl.value;
                anioPrevio = anioSeleccionado;
                updateTrimestreInfo();
            }
        });
    }

    // Actualizar el valor previo cuando cambia la fecha (el natural cambia)
    var fechaEl = document.getElementById('fecha');
    if (fechaEl) {
        fechaEl.addEventListener('change', function() {
            var trimNatural = getTrimestreFromFecha(this.value);
            var anioFecha = new Date(this.value).getFullYear();
            // Si el dropdown estaba en automático, el previo se resetea
            if (!trimManualEl || !trimManualEl.value) {
                trimManualPrevio = '';
                anioPrevio = anioFecha;
            }
            updateTrimestreInfo();
        });
    }

    updateTrimestreInfo();

    // ── Añadir línea ──────────────────────────────────────
    document.getElementById('btnAddLinea').addEventListener('click', function() {
        const tbody = document.getElementById('lineasBody');
        const tr    = document.createElement('tr');
        tr.className = 'linea-row';
        tr.innerHTML = `
            <td><input type="number" name="cantidad[]"    class="linea-cant"              value="1" step="1"></td>
            <td><input type="text"   name="descripcion[]" class="linea-desc"              placeholder="Descripción"></td>
            <td><input type="number" name="precio[]"      class="linea-precio text-end"   step="0.0001" placeholder="0.00"></td>
            <td class="text-end fw-semibold linea-total">—</td>
            <td><button type="button" class="btn btn-sm btn-remove btn-outline-danger"><i class="bi bi-x"></i></button></td>
        `;
        tbody.appendChild(tr);
        tr.querySelector('.linea-desc').focus();
    });

    // ── Eliminar línea ────────────────────────────────────
    document.getElementById('lineasBody').addEventListener('click', function(e) {
        if (e.target.closest('.btn-remove')) {
            e.target.closest('tr').remove();
            recalc();
        }
    });

    recalc();

    // ── Spinner y confirmación en submit ─────────────────
    document.getElementById('formFactura').addEventListener('submit', function(e) {
        const accion = (e.submitter && e.submitter.value) || 'guardar';
        const emitir = accion === 'emitir';

        if (emitir) {
            const ok = confirm(
                '¿Emitir la factura?\n\n' +
                'Se le asignará el número definitivo y ya no podrá modificarse. ' +
                'Para corregirla tendrás que emitir una factura rectificativa.'
            );
            if (!ok) {
                e.preventDefault();
                return;
            }
        }

        // Guardar la acción en un campo oculto: un botón deshabilitado no
        // envía su name/value, así que sin esto se perdería la acción.
        const form = e.target;
        let accionInput = form.querySelector('input[type="hidden"][name="accion"]');
        if (!accionInput) {
            accionInput = document.createElement('input');
            accionInput.type = 'hidden';
            accionInput.name = 'accion';
            form.appendChild(accionInput);
        }
        accionInput.value = accion;

        const spinnerId = emitir
            ? 'spinnerEmitir'
            : (accion === 'proforma' ? 'spinnerProforma' : 'spinnerGuardar');
        const spinner = document.getElementById(spinnerId);

        // Deshabilitar los botones disponibles para evitar un doble envío
        ['btnGuardar', 'btnProforma', 'btnEmitir'].forEach(function (id) {
            const b = document.getElementById(id);
            if (b) b.disabled = true;
        });
        if (spinner) spinner.classList.remove('d-none');
    });
});
</script>

<!-- ── Modal: Nuevo cliente ─────────────────────────────────────────── -->
<div class="modal fade" id="modalNuevoCliente" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title"><i class="bi bi-person-plus me-2"></i>Nuevo cliente</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <div id="modalClienteError" class="alert alert-danger d-none py-2" style="font-size:.875rem"></div>
        <div class="row g-3">
          <div class="col-md-8">
            <label class="form-label">Nombre / Razón social *</label>
            <input type="text" id="mc_nombre" class="form-control" placeholder="Nombre o razón social">
          </div>
          <div class="col-md-4">
            <label class="form-label">NIF / CIF / DNI</label>
            <input type="text" id="mc_nif" class="form-control">
          </div>
          <div class="col-12">
            <div id="mc_nifWarning" class="alert alert-warning d-none py-2" style="font-size:.875rem">
              <i class="bi bi-exclamation-triangle-fill me-1"></i>
              Ya existe un cliente con este NIF: <strong id="mc_nifWarningNombre"></strong>.
              <a href="/clientes/editar.php" id="mc_nifWarningLink" target="_blank">Ver cliente</a>
            </div>
          </div>
          <div class="col-12">
            <label class="form-label">Dirección</label>
            <input type="text" id="mc_direccion" class="form-control">
          </div>
          <div class="col-md-5">
            <label class="form-label">Ciudad</label>
            <input type="text" id="mc_ciudad" class="form-control">
          </div>
          <div class="col-md-3">
            <label class="form-label">C.P.</label>
            <input type="text" id="mc_cp" class="form-control">
          </div>
          <div class="col-md-4">
            <label class="form-label">Provincia</label>
            <input type="text" id="mc_provincia" class="form-control">
          </div>
          <div class="col-md-6">
            <label class="form-label">Teléfono</label>
            <input type="text" id="mc_telefono" class="form-control">
          </div>
          <div class="col-md-6">
            <label class="form-label">Email</label>
            <input type="email" id="mc_email" class="form-control">
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
        <button type="button" class="btn btn-gold" id="btnGuardarCliente">
          <span class="spinner-border spinner-border-sm d-none me-1" id="spinnerMC"></span>
          <i class="bi bi-check-lg me-1" id="iconMC"></i>Crear cliente
        </button>
      </div>
    </div>
  </div>
</div>

<!-- ── Modal: Trimestre cerrado (bloqueante) ─────────────────────────── -->
<div class="modal fade" id="trimestreCerradoModal" tabindex="-1" data-bs-backdrop="static">
  <div class="modal-dialog">
    <div class="modal-content">
      <div class="modal-header bg-danger text-white">
        <h5 class="modal-title"><i class="bi bi-lock-fill me-2"></i>Trimestre cerrado</h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <p class="mb-3">
          <strong>El trimestre <span id="modalTrimCerrado"></span> está cerrado y presentado a la AEAT.</strong>
        </p>
        <p class="text-muted mb-0" style="font-size:.9rem">
          No se pueden añadir o modificar facturas en este trimestre.
          Selecciona otro trimestre o contacta con el administrador si necesitas asistencia.
        </p>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-primary" data-bs-dismiss="modal">Entendido</button>
      </div>
    </div>
  </div>
</div>

<!-- ── Modal: Trimestre posterior (confirmación) ──────────────────────── -->
<div class="modal fade" id="trimestrePosteriorModal" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content">
      <div class="modal-header bg-warning text-dark">
        <h5 class="modal-title"><i class="bi bi-exclamation-triangle-fill me-2"></i>Trimestre posterior</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <p class="mb-2">
          Estás asignando una factura con fecha <strong id="modalFecha"></strong>
          al trimestre <strong id="modalTrimSelect"></strong>,
          cuando su trimestre natural es <strong id="modalTrimNatural"></strong>.
        </p>
        <p class="text-muted mb-0" style="font-size:.9rem">
          Esto es útil para adelantar facturas al siguiente periodo fiscal.
          Confirma si deseas continuar.
        </p>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
        <button type="button" class="btn btn-warning" id="btnConfirmarTrimestrePosterior">
          <i class="bi bi-check-lg me-1"></i>Confirmar
        </button>
      </div>
    </div>
  </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
