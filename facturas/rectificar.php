<?php
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';

$id       = (int)get('id');
$original = $id ? getFacturaEmitida($id) : null;
if (!$original) {
    flash('La factura no existe.', 'error');
    redirect('/facturas/');
}
if (($original['tipo_factura'] ?? 'normal') === 'proforma') {
    flash('Una proforma no se rectifica: conviértela en factura y corrige la factura resultante.', 'error');
    redirect('/facturas/ver.php?id=' . $id);
}
if (!in_array($original['estado'], ['emitida', 'pagada'], true)) {
    flash('Solo se pueden rectificar facturas emitidas o pagadas.', 'error');
    redirect('/facturas/ver.php?id=' . $id);
}

$clientes       = getClientes(false);   // incluye inactivos: el cliente original debe poder mantenerse
$lineasOriginal = getLineasFactura($id);
$error          = '';

// ── Procesar formulario ───────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrfVerify();
    $db            = getDB();
    $fecha         = post('fecha') ?: date('Y-m-d');
    $motivo        = trim((string)post('motivo'));
    $clienteId     = (int)post('cliente_id');
    $cliente       = $clienteId ? getCliente($clienteId) : null;
    $clienteNombre = (string)($cliente['nombre'] ?? '');
    if ($clienteNombre === '') {
        $clienteNombre = trim((string)post('cliente_nombre')) ?: (string)($original['cliente_nombre'] ?? '');
    }
    $clienteNif    = ($cliente['nif'] ?? '') ?: (string)($original['cliente_nif'] ?? '');
    $clienteDireccion = ($cliente['direccion'] ?? '') ?: (string)($original['cliente_direccion'] ?? '');
    $clienteCp        = ($cliente['cp'] ?? '') ?: (string)($original['cliente_cp'] ?? '');
    $clienteCiudad    = ($cliente['ciudad'] ?? '') ?: (string)($original['cliente_ciudad'] ?? '');
    $clienteProvincia = ($cliente['provincia'] ?? '') ?: (string)($original['cliente_provincia'] ?? '');
    $pctIva        = (float)post('pct_iva', 21);
    $pctIrpf       = (float)post('pct_irpf', 0);

    // Líneas de la factura CORREGIDA (no de la diferencia)
    $cantidades    = $_POST['cantidad']    ?? [];
    $descripciones = $_POST['descripcion'] ?? [];
    $precios       = $_POST['precio']      ?? [];

    $baseCorregida = 0;
    $lineasValidas = [];
    foreach ($cantidades as $i => $cant) {
        $desc   = trim((string)($descripciones[$i] ?? ''));
        $precio = (float)str_replace(',', '.', (string)($precios[$i] ?? 0));
        $cant   = (float)str_replace(',', '.', (string)$cant);
        if (!$desc || $cant == 0) continue;
        $total  = round($cant * $precio, 2);
        $baseCorregida += $total;
        $lineasValidas[] = [$i, $cant, $desc, $precio, $total];
    }

    $ivaCorregida     = round($baseCorregida * $pctIva  / 100, 2);
    $irpfCorregido    = round($baseCorregida * $pctIrpf / 100, 2);
    $totalCorregido   = $baseCorregida + $ivaCorregida;
    $liquidoCorregido = $totalCorregido - $irpfCorregido;

    // Diferencia = factura corregida − factura original.
    // Es lo que se factura en la rectificativa (puede ser negativa).
    $dBase    = round($baseCorregida  - (float)$original['base_imponible'], 2);
    $dIva     = round($ivaCorregida   - (float)$original['cuota_iva'],     2);
    $dIrpf    = round($irpfCorregido  - (float)$original['cuota_irpf'],    2);
    $dTotal   = round($dBase + $dIva, 2);
    $dLiquido = round($dTotal - $dIrpf, 2);

    $datosCambiados = $clienteNombre !== (string)($original['cliente_nombre'] ?? '')
                   || $clienteNif    !== (string)($original['cliente_nif'] ?? '');

    $motivoLargo = function_exists('mb_strlen') ? mb_strlen($motivo) : strlen($motivo);

    if ($motivo === '') {
        $error = 'Indica el motivo de la rectificación.';
    } elseif ($motivoLargo > 300) {
        $error = 'El motivo no puede superar los 300 caracteres.';
    } elseif (!$lineasValidas) {
        $error = 'Añade al menos una línea con la factura corregida.';
    } elseif (abs($dBase) < 0.005 && abs($dIva) < 0.005 && abs($dIrpf) < 0.005 && !$datosCambiados) {
        $error = 'No hay diferencias que rectificar. Cambia los importes o los datos del cliente.';
    } else {
        $valTrimestre = validarTrimestreEditable((int)date('Y', strtotime($fecha)), trimestre($fecha));
        if (!$valTrimestre['ok']) {
            $error = $valTrimestre['error'];
        } else {
            $errorDestinatario = verifactuValidarDestinatario(
                $clienteNif,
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
        try {
            $db->beginTransaction();

            // Bloquear la original y revalidar dentro de la transacción: dos
            // pestañas no pueden emitir dos rectificativas por la misma factura.
            $st = $db->prepare("SELECT id, estado FROM facturas_emitidas WHERE id=? FOR UPDATE");
            $st->execute([$id]);
            $origLock = $st->fetch();
            if (!$origLock || !in_array($origLock['estado'], ['emitida', 'pagada'], true)) {
                throw new InvalidArgumentException('La factura original ya no se puede rectificar.');
            }
            $st = $db->prepare("SELECT id FROM facturas_emitidas
                                WHERE rectifica_a=? AND estado <> 'cancelada' LIMIT 1");
            $st->execute([$id]);
            if ($st->fetch()) {
                throw new InvalidArgumentException('Ya existe una rectificativa para esta factura. Anúlala antes de emitir otra.');
            }

            $numero = siguienteNumeroFactura();
            $trim   = trimestre($fecha);

            $notas = "Rectificación de la factura {$original['numero']} de "
                   . date('d/m/Y', strtotime($original['fecha'])) . ".\nMotivo: {$motivo}";

            $descLinea = "Rectificación de la factura {$original['numero']}: {$motivo}";
            if (function_exists('mb_substr')) {
                $descLinea = mb_substr($descLinea, 0, 300, 'UTF-8');
            } else {
                $descLinea = substr($descLinea, 0, 300);
            }

            $db->prepare("INSERT INTO facturas_emitidas
                          (numero,fecha,fecha_vencimiento,cliente_id,cliente_nombre,cliente_nif,
                           cliente_direccion,cliente_cp,cliente_ciudad,cliente_provincia,
                           base_imponible,porcentaje_iva,cuota_iva,porcentaje_irpf,cuota_irpf,
                           total,liquido,notas,estado,emitida_en,tipo_factura,rectifica_a,
                           motivo_rectificacion,trimestre,trimestre_manual)
                          VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
               ->execute([$numero, $fecha, null, $clienteId ?: null, $clienteNombre, $clienteNif,
                          $clienteDireccion, $clienteCp, $clienteCiudad, $clienteProvincia,
                          $dBase, $pctIva, $dIva, $pctIrpf, $dIrpf,
                          $dTotal, $dLiquido, $notas, 'emitida', date('Y-m-d H:i:s'),
                          'rectificativa', $id, $motivo, $trim, null]);
            $nuevoId = (int)$db->lastInsertId();

            $db->prepare("INSERT INTO facturas_emitidas_lineas
                          (factura_id,orden,cantidad,descripcion,precio,total)
                          VALUES (?,0,1,?,?,?)")
               ->execute([$nuevoId, $descLinea, $dBase, $dBase]);

            // Registro Veri*Factu de la rectificativa (TipoFactura R1). Se
            // genera antes del commit: si falla, no queda factura sin registro.
            $facturaRect = [
                'id'                   => $nuevoId,
                'numero'               => $numero,
                'fecha'                => $fecha,
                'tipo_factura'         => 'rectificativa',
                'base_imponible'       => $dBase,
                'porcentaje_iva'       => $pctIva,
                'cuota_iva'            => $dIva,
                'porcentaje_irpf'      => $pctIrpf,
                'cuota_irpf'           => $dIrpf,
                'total'                => $dTotal,
                'liquido'              => $dLiquido,
                'cliente_nombre'       => $clienteNombre,
                'cliente_nif'          => $clienteNif,
                'rectifica_a'          => $id,
                'rectifica_numero'     => $original['numero'],
                'rectifica_fecha'      => $original['fecha'],
                'motivo_rectificacion' => $motivo,
            ];
            $registro = verifactuRegistrarAlta(
                $db,
                $facturaRect,
                [['descripcion' => $descLinea]],
                'rectificacion'
            );
            $db->prepare("UPDATE facturas_emitidas SET huella=?, registro_alta_id=? WHERE id=?")
               ->execute([$registro['huella'], $registro['registro_id'], $nuevoId]);

            $db->commit();

            auditLog('facturas_emitidas', $nuevoId, 'rectificar',
                ['numero' => $original['numero'], 'base' => $original['base_imponible'],
                 'iva' => $original['cuota_iva'], 'total' => $original['total']],
                ['numero' => $numero, 'base' => $dBase, 'iva' => $dIva,
                 'total' => $dTotal, 'motivo' => $motivo]);

            flash("Factura rectificativa {$numero} emitida correctamente.");
            redirect('/facturas/ver.php?id=' . $nuevoId);
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            error_log("Error rectificativa: " . $e->getMessage() . " | Code: " . $e->getCode());
            $error = $e instanceof InvalidArgumentException
                ? $e->getMessage()
                : "No se pudo emitir la rectificativa ni su registro Veri*Factu. Inténtalo de nuevo; si persiste, revisa el registro de errores.";
        }
    }
}

// ── Valores para el formulario ────────────────────────────
$postFailed = ($_SERVER['REQUEST_METHOD'] === 'POST' && $error !== '');

$fechaVal      = $postFailed ? (post('fecha') ?: date('Y-m-d')) : date('Y-m-d');
$motivoVal     = $postFailed ? post('motivo') : '';
$pctIvaVal     = $postFailed ? (float)post('pct_iva', 21) : (float)$original['porcentaje_iva'];
$pctIrpfVal    = $postFailed ? (float)post('pct_irpf', 0) : (float)$original['porcentaje_irpf'];
$clienteSel    = $postFailed ? (int)post('cliente_id') : (int)($original['cliente_id'] ?? 0);
$clienteLibre  = $postFailed
    ? post('cliente_nombre')
    : ($original['cliente_id'] ? '' : (string)$original['cliente_nombre']);

$lineasInit = [];
if ($postFailed) {
    foreach (($_POST['cantidad'] ?? []) as $i => $c) {
        $cant   = (float)str_replace(',', '.', (string)$c);
        $precio = (float)str_replace(',', '.', (string)($_POST['precio'][$i] ?? 0));
        $lineasInit[] = [
            'cantidad'    => $c,
            'descripcion' => (string)($_POST['descripcion'][$i] ?? ''),
            'precio'      => $precio,
            'total'       => round($cant * $precio, 2),
        ];
    }
}
if (!$lineasInit) {
    $lineasInit = $lineasOriginal ?: [['cantidad' => 1, 'descripcion' => '', 'precio' => 0, 'total' => 0]];
}

$pageTitle = 'Rectificar factura ' . $original['numero'];
require_once __DIR__ . '/../includes/header.php';
?>

<div class="topbar">
  <div>
    <h1><i class="bi bi-arrow-counterclockwise me-2"></i>Rectificar factura <?= e($original['numero']) ?></h1>
    <p class="mb-0 mt-1" style="font-size:.78rem;color:#6b7280;">
      La factura original no se modifica: se emitirá una rectificativa con la diferencia.
    </p>
  </div>
  <a href="/facturas/ver.php?id=<?= $id ?>" class="btn btn-sm btn-outline-secondary">
    <i class="bi bi-arrow-left me-1"></i>Volver
  </a>
</div>

<?php if ($error): ?>
<div class="alert alert-danger"><?= e($error) ?></div>
<?php endif; ?>

<!-- Resumen de la factura original -->
<div class="card mb-3">
  <div class="card-header"><i class="bi bi-info-circle me-2"></i>Factura original</div>
  <div class="card-body">
    <div class="row g-3" style="font-size:.87rem">
      <div class="col-sm-6 col-lg-3">
        <div class="text-muted">Número</div>
        <div class="fw-semibold"><?= e($original['numero']) ?></div>
      </div>
      <div class="col-sm-6 col-lg-3">
        <div class="text-muted">Fecha</div>
        <div><?= date('d/m/Y', strtotime($original['fecha'])) ?></div>
      </div>
      <div class="col-sm-6 col-lg-3">
        <div class="text-muted">Cliente</div>
        <div><?= e($original['cliente_nombre']) ?></div>
      </div>
      <div class="col-sm-6 col-lg-3">
        <div class="text-muted">Total</div>
        <div class="fw-semibold"><?= money($original['total']) ?></div>
      </div>
    </div>
  </div>
</div>

<form method="post" id="formRectificativa">
<?= csrfField() ?>
<div class="row g-3">

  <!-- Motivo y datos -->
  <div class="col-lg-5">
    <div class="card h-100">
      <div class="card-header"><i class="bi bi-pencil-square me-2"></i>Datos de la rectificación</div>
      <div class="card-body">
        <div class="row g-3">
          <div class="col-12">
            <label class="form-label">Motivo <span class="text-danger">*</span></label>
            <textarea name="motivo" class="form-control" rows="2" required maxlength="300"
                      placeholder="Ej.: precio incorrecto, IVA aplicado erróneo, datos del cliente..."><?= e($motivoVal) ?></textarea>
          </div>
          <div class="col-12">
            <label class="form-label">Fecha de la rectificativa</label>
            <input type="date" name="fecha" id="fecha" class="form-control" value="<?= e($fechaVal) ?>" required>
            <small class="text-muted" style="font-size:.75rem">
              Se asigna al trimestre natural de esta fecha. La original permanece en su periodo.
            </small>
          </div>
          <div class="col-12">
            <label class="form-label">Cliente</label>
            <select name="cliente_id" id="selectCliente" class="form-select">
              <option value="">— Sin cliente en agenda —</option>
              <?php foreach ($clientes as $cl): ?>
              <option value="<?= $cl['id'] ?>" data-nif="<?= e($cl['nif']) ?>"
                <?= $clienteSel === (int)$cl['id'] ? 'selected' : '' ?>>
                <?= e($cl['nombre']) ?><?= $cl['nif'] ? ' — ' . e($cl['nif']) : '' ?>
              </option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-12" id="clienteNifRow" style="<?= $clienteSel ? '' : 'display:none' ?>">
            <label class="form-label">NIF/CIF</label>
            <input type="text" class="form-control" id="clienteNif" readonly
                   value="<?= e($clienteSel ? ($original['cliente_nif'] ?? '') : '') ?>">
          </div>
          <div class="col-12" id="clienteLibreRow" style="<?= $clienteSel ? 'display:none' : '' ?>">
            <label class="form-label">Nombre del cliente</label>
            <input type="text" name="cliente_nombre" class="form-control"
                   value="<?= e($clienteLibre) ?>" placeholder="Nombre o razón social">
          </div>
          <div class="col-6">
            <label class="form-label">IVA %</label>
            <select name="pct_iva" class="form-select" id="pctIva">
              <?php foreach ([21, 10, 4, 0] as $t): ?>
              <option value="<?= $t ?>" <?= $pctIvaVal == $t ? 'selected' : '' ?>><?= $t ?>%</option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-6">
            <label class="form-label">IRPF %</label>
            <select name="pct_irpf" class="form-select" id="pctIrpf">
              <?php foreach ([0, 1, 2, 7, 15, 19] as $t): ?>
              <option value="<?= $t ?>" <?= $pctIrpfVal == $t ? 'selected' : '' ?>><?= $t ?>%</option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
      </div>
    </div>
  </div>

  <!-- Líneas corregidas -->
  <div class="col-lg-7">
    <div class="card h-100">
      <div class="card-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-list-ul me-2"></i>Factura corregida</span>
        <button type="button" class="btn btn-sm btn-outline-light" id="btnAddLinea">
          <i class="bi bi-plus-lg me-1"></i>Añadir línea
        </button>
      </div>
      <div class="card-body p-0">
        <table class="table lineas-table mb-0" id="tablaLineas">
          <thead>
            <tr>
              <th style="width:70px">Cant.</th>
              <th>Descripción / Concepto</th>
              <th style="width:110px" class="text-end">Precio</th>
              <th style="width:100px" class="text-end">Total</th>
              <th style="width:36px"></th>
            </tr>
          </thead>
          <tbody id="lineasBody">
            <?php foreach ($lineasInit as $l): ?>
            <tr class="linea-row">
              <?php $cantEntera = (float)$l['cantidad'] == floor((float)$l['cantidad']); ?>
              <td><input type="number" name="cantidad[]" class="linea-cant" value="<?= e($l['cantidad']) ?>" step="<?= $cantEntera ? '1' : '0.001' ?>"></td>
              <td><input type="text" name="descripcion[]" class="linea-desc" value="<?= e($l['descripcion']) ?>" placeholder="Descripción"></td>
              <td><input type="number" name="precio[]" class="linea-precio text-end" value="<?= e($l['precio']) ?>" step="0.0001"></td>
              <td class="text-end fw-semibold linea-total"><?= money($l['total']) ?></td>
              <td><button type="button" class="btn btn-sm btn-remove btn-outline-danger"><i class="bi bi-x"></i></button></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <!-- Comparativa y diferencia -->
  <div class="col-12">
    <div class="card">
      <div class="card-header"><i class="bi bi-calculator me-2"></i>Resultado de la rectificación</div>
      <div class="card-body">
        <div class="table-responsive">
          <table class="table table-sm align-middle mb-0" style="max-width:620px">
            <thead>
              <tr>
                <th></th>
                <th class="text-end">Original</th>
                <th class="text-end">Corregida</th>
                <th class="text-end">Diferencia (rectificativa)</th>
              </tr>
            </thead>
            <tbody>
              <tr>
                <td class="text-muted">Base imponible</td>
                <td class="text-end"><?= money($original['base_imponible']) ?></td>
                <td class="text-end" id="resBaseCorr">—</td>
                <td class="text-end fw-semibold" id="resBaseDif">—</td>
              </tr>
              <tr>
                <td class="text-muted">IVA</td>
                <td class="text-end"><?= money($original['cuota_iva']) ?></td>
                <td class="text-end" id="resIvaCorr">—</td>
                <td class="text-end fw-semibold" id="resIvaDif">—</td>
              </tr>
              <tr>
                <td class="text-muted">Retención IRPF</td>
                <td class="text-end"><?= money($original['cuota_irpf']) ?></td>
                <td class="text-end" id="resIrpfCorr">—</td>
                <td class="text-end fw-semibold" id="resIrpfDif">—</td>
              </tr>
              <tr class="fw-bold">
                <td>TOTAL</td>
                <td class="text-end"><?= money($original['total']) ?></td>
                <td class="text-end" id="resTotalCorr">—</td>
                <td class="text-end" id="resTotalDif">—</td>
              </tr>
            </tbody>
          </table>
        </div>
        <div class="form-text mt-2">
          La rectificativa se emite por la <strong>diferencia</strong>. Si la diferencia es negativa,
          será una factura de abono.
        </div>
      </div>
    </div>
  </div>

  <div class="col-12 pb-4">
    <button type="submit" class="btn btn-gold px-4" id="btnSubmit">
      <span class="spinner-border spinner-border-sm d-none me-1" id="submitSpinner"></span>
      <i class="bi bi-check-circle me-1"></i>Emitir rectificativa
    </button>
    <a href="/facturas/ver.php?id=<?= $id ?>" class="btn btn-outline-secondary ms-2">Cancelar</a>
  </div>

</div>
</form>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const ORIG = {
        base: <?= json_encode((float)$original['base_imponible']) ?>,
        iva:  <?= json_encode((float)$original['cuota_iva']) ?>,
        irpf: <?= json_encode((float)$original['cuota_irpf']) ?>
    };

    const fmt = v => v.toLocaleString('es-ES', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' €';

    function recalc() {
        let base = 0;
        document.querySelectorAll('.linea-row').forEach(row => {
            const cant   = parseFloat(row.querySelector('.linea-cant').value)   || 0;
            const precio = parseFloat(row.querySelector('.linea-precio').value) || 0;
            const total  = Math.round(cant * precio * 100) / 100;
            row.querySelector('.linea-total').textContent = total !== 0 ? fmt(total) : '—';
            base += total;
        });

        const pctIva  = parseFloat(document.getElementById('pctIva').value) || 0;
        const pctIrpf = parseFloat(document.getElementById('pctIrpf').value) || 0;
        const iva     = Math.round(base * pctIva / 100 * 100) / 100;
        const irpf    = Math.round(base * pctIrpf / 100 * 100) / 100;
        const total   = base + iva;

        // Diferencia (lo que llevará la rectificativa)
        const dBase  = Math.round((base - ORIG.base) * 100) / 100;
        const dIva   = Math.round((iva  - ORIG.iva)  * 100) / 100;
        const dIrpf  = Math.round((irpf - ORIG.irpf) * 100) / 100;
        const dTotal = Math.round((dBase + dIva) * 100) / 100;

        document.getElementById('resBaseCorr').textContent = fmt(base);
        document.getElementById('resIvaCorr').textContent  = fmt(iva);
        document.getElementById('resIrpfCorr').textContent = fmt(irpf);
        document.getElementById('resTotalCorr').textContent = fmt(total);

        document.getElementById('resBaseDif').textContent  = fmt(dBase);
        document.getElementById('resIvaDif').textContent   = fmt(dIva);
        document.getElementById('resIrpfDif').textContent  = fmt(dIrpf);
        document.getElementById('resTotalDif').textContent = fmt(dTotal);
    }

    document.getElementById('tablaLineas').addEventListener('input', recalc);
    document.getElementById('pctIva').addEventListener('change', recalc);
    document.getElementById('pctIrpf').addEventListener('change', recalc);

    document.getElementById('btnAddLinea').addEventListener('click', function() {
        const tr = document.createElement('tr');
        tr.className = 'linea-row';
        tr.innerHTML = `
            <td><input type="number" name="cantidad[]" class="linea-cant" value="1" step="1"></td>
            <td><input type="text" name="descripcion[]" class="linea-desc" placeholder="Descripción"></td>
            <td><input type="number" name="precio[]" class="linea-precio text-end" step="0.0001" placeholder="0.00"></td>
            <td class="text-end fw-semibold linea-total">—</td>
            <td><button type="button" class="btn btn-sm btn-remove btn-outline-danger"><i class="bi bi-x"></i></button></td>
        `;
        document.getElementById('lineasBody').appendChild(tr);
        tr.querySelector('.linea-desc').focus();
    });

    document.getElementById('lineasBody').addEventListener('click', function(e) {
        if (e.target.closest('.btn-remove')) {
            e.target.closest('tr').remove();
            recalc();
        }
    });

    // Cliente
    document.getElementById('selectCliente').addEventListener('change', function() {
        const opt = this.options[this.selectedIndex];
        document.getElementById('clienteNif').value = opt.dataset.nif || '';
        document.getElementById('clienteNifRow').style.display = this.value ? '' : 'none';
        document.getElementById('clienteLibreRow').style.display = this.value ? 'none' : '';
    });

    // Confirmación y spinner
    document.getElementById('formRectificativa').addEventListener('submit', function(e) {
        if (!confirm('¿Emitir la factura rectificativa?\n\nSe le asignará un número definitivo y no podrá modificarse.')) {
            e.preventDefault();
            return;
        }
        document.getElementById('btnSubmit').disabled = true;
        document.getElementById('submitSpinner').classList.remove('d-none');
    });

    recalc();
});
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
