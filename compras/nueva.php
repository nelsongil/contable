<?php
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';

$id              = (int)get('id');
$isEdit          = (bool)$id;
$proveedores     = getProveedores();
$categorias_gasto = getCategoriasGasto();

// Índice JS: {id: {pct_iva, pct_irpf}} para autocompletar sin petición AJAX
$cats_js = [];
foreach ($categorias_gasto as $cg) {
    $cats_js[$cg['id']] = [
        'pct_iva'  => (float)$cg['pct_iva_deducible'],
        'pct_irpf' => (float)$cg['pct_irpf_deducible'],
    ];
}

$fr = null;
if ($isEdit) {
    $st = getDB()->prepare("SELECT * FROM facturas_recibidas WHERE id=?");
    $st->execute([$id]); $fr = $st->fetch();
}
$lineas = $isEdit ? getLineasFacturaRecibida($id) : [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = post('action');

    if ($action === 'import_pdf_save') {
        // AJAX: CSRF en modo JSON, transacción para proveedor + factura
        csrfVerify(true);
        $provId    = (int)post('proveedor_id');
        $crearProv = post('crear_prov') === 'true';
        $db = getDB();
        try {
            $db->beginTransaction();

            if (!$provId && $crearProv) {
                $nombre = post('prov_nombre');
                $nif    = post('prov_nif');
                $dir    = post('prov_dir');
                $db->prepare("INSERT INTO proveedores (nombre, nif, direccion, activo) VALUES (?, ?, ?, 1)")
                   ->execute([$nombre, $nif, $dir]);
                $provId = (int)$db->lastInsertId();
            }

            $fecha      = post('fecha') ?: date('Y-m-d');
            $numero     = post('numero');
            $base       = (float)post('base_imponible');
            $pct_iva    = (float)post('pct_iva', 21);
            $cuota_iva  = round($base * $pct_iva / 100, 2);
            $total      = $base + $cuota_iva;
            $descripcion= post('descripcion');
            $trim       = trimestre($fecha);

            $st = $db->prepare("SELECT nombre, nif FROM proveedores WHERE id = ?");
            $st->execute([$provId]);
            $p = $st->fetch();

            $data = [$fecha, $provId ?: null, $p['nombre'] ?? 'Desconocido', $p['nif'] ?? '',
                     $base, $pct_iva, $cuota_iva, $total, $descripcion, '', $trim, $numero];

            $db->prepare("INSERT INTO facturas_recibidas
                          (fecha,proveedor_id,proveedor_nombre,proveedor_nif,base_imponible,porcentaje_iva,cuota_iva,total,descripcion,notas,trimestre,numero)
                          VALUES (?,?,?,?,?,?,?,?,?,?,?,?)")->execute($data);
            $fid = (int)$db->lastInsertId();

            $db->commit();
            auditLog('facturas_recibidas', $fid, 'importar', null, [
                'numero' => $numero, 'base_imponible' => $base, 'total' => $total, 'fecha' => $fecha,
            ]);
            flash('Factura importada y guardada correctamente.');
            echo json_encode(['ok' => true]);
        } catch (PDOException $e) {
            if ($db->inTransaction()) $db->rollBack();
            echo json_encode(['ok' => false, 'error' => 'Error al guardar la factura. Inténtalo de nuevo.']);
        }
        exit;
    }

    // ── Formulario normal ────────────────────────────────
    csrfVerify();
    $provId          = (int)post('proveedor_id');
    $proveedor       = $provId ? getProveedor($provId) : null;
    $fecha           = post('fecha') ?: date('Y-m-d');
    $numero          = post('numero');
    $categoria       = post('categoria', 'general');
    $cat_gasto_id    = (int)post('categoria_gasto_id') ?: null;
    $base            = (float)str_replace(',', '.', post('base_imponible'));
    $pct_iva         = (float)post('pct_iva', 21);
    $cuota_iva       = round($base * $pct_iva / 100, 2);
    $pct_irpf        = (float)post('pct_irpf', 0);
    $cuota_irpf      = round($base * $pct_irpf / 100, 2);
    $total           = $base + $cuota_iva;
    $descripcion     = post('descripcion');
    $notas           = post('notas');
    $trimManual      = post('trimestre_manual') === '' ? null : (int)post('trimestre_manual');
    $trimNatural     = trimestre($fecha);
    $trim            = $trimManual ?? $trimNatural;
    $pct_iva_ded     = min(100, max(0, (float)str_replace(',', '.', post('pct_iva_deducible',  '100'))));
    $pct_irpf_ded    = min(100, max(0, (float)str_replace(',', '.', post('pct_irpf_deducible', '100'))));
    $origen          = in_array(post('origen'), ['manual', 'pdf', 'ia'], true) ? post('origen') : 'manual';
    $confianzaRaw    = str_replace(',', '.', post('confianza'));
    $confianza       = $confianzaRaw === '' ? null : min(1, max(0, (float)$confianzaRaw));
    $modelo_ia       = mb_substr(post('modelo_ia'), 0, 100);

    // Líneas de la factura (detalle opcional)
    $lineas_post  = [];
    $cantidades   = $_POST['linea_cantidad'] ?? [];
    $descripciones = $_POST['linea_descripcion'] ?? [];
    $precios      = $_POST['linea_precio'] ?? [];
    if (is_array($cantidades) && is_array($descripciones) && is_array($precios)) {
        $totalFilas = max(count($cantidades), count($descripciones), count($precios));
        for ($i = 0; $i < $totalFilas; $i++) {
            $descLinea = trim((string)($descripciones[$i] ?? ''));
            $cantLinea = (float)str_replace(',', '.', (string)($cantidades[$i] ?? '1'));
            $precioLinea = (float)str_replace(',', '.', (string)($precios[$i] ?? '0'));
            $totalLinea = round($cantLinea * $precioLinea, 2);
            if ($descLinea === '' && $precioLinea == 0.0 && $totalLinea == 0.0) {
                continue;
            }
            $lineas_post[] = [
                'descripcion' => mb_substr($descLinea, 0, 300),
                'cantidad'    => $cantLinea,
                'precio'      => $precioLinea,
                'total'       => $totalLinea,
            ];
        }
    }

    // Año fiscal efectivo. El formulario lo envía según el trimestre elegido;
    // si no llega, se usa el año natural de la fecha (comportamiento anterior).
    $anioFecha      = (int)date('Y', strtotime($fecha));
    $anioFiscalPost = (int)post('anio_fiscal');
    $anioFiscal     = ($anioFiscalPost >= 2000 && $anioFiscalPost <= 2100)
        ? $anioFiscalPost
        : $anioFecha;

    // Validar trimestre cerrado
    $valTrimestre = validarTrimestreEditable($anioFiscal, $trim);
    if (!$valTrimestre['ok']) {
        $error = $valTrimestre['error'];
    }

    if (!$numero) { $error = 'El número de factura es obligatorio.'; }
    elseif (!$base) { $error = 'La base imponible no puede ser cero.'; }
    elseif (isset($valTrimestre) && !$valTrimestre['ok']) {
        // Error ya establecido por trimestre cerrado
    } else {
        $db = getDB();
        $data = [$fecha, $provId ?: null,
                 $proveedor['nombre'] ?? post('proveedor_nombre'),
                 $proveedor['nif'] ?? post('proveedor_nif'),
                 $base, $pct_iva, $cuota_iva, $pct_iva_ded, $pct_irpf, $cuota_irpf, $pct_irpf_ded,
                 $total, $descripcion, $notas, $trimNatural, $trimManual, $anioFiscal,
                 $numero, $categoria, $cat_gasto_id, $origen, $confianza, $modelo_ia];
        try {
            $db->beginTransaction();
            if ($isEdit) {
                $antes = [
                    'base_imponible'    => $fr['base_imponible'],
                    'cuota_iva'         => $fr['cuota_iva'],
                    'total'             => $fr['total'],
                    'fecha'             => $fr['fecha'],
                    'categoria'         => $fr['categoria'],
                    'pct_iva_deducible' => $fr['pct_iva_deducible'] ?? 100,
                    'trimestre_manual'  => $fr['trimestre_manual'] ?? null,
                ];
                $db->prepare(
                    "UPDATE facturas_recibidas
                     SET fecha=?,proveedor_id=?,proveedor_nombre=?,proveedor_nif=?,
                         base_imponible=?,porcentaje_iva=?,cuota_iva=?,pct_iva_deducible=?,
                         porcentaje_irpf=?,cuota_irpf=?,pct_irpf_deducible=?,total=?,
                         descripcion=?,notas=?,trimestre=?,trimestre_manual=?,anio_fiscal=?,numero=?,categoria=?,categoria_gasto_id=?,
                         origen=?,confianza=?,modelo_ia=?
                     WHERE id=?"
                )->execute([...$data, $id]);
                guardarLineasFacturaRecibida($id, $lineas_post);
                $db->commit();
                auditLog('facturas_recibidas', $id, 'editar', $antes, [
                    'base_imponible'    => $base,   'cuota_iva'         => $cuota_iva,
                    'total'             => $total,  'fecha'             => $fecha,
                    'categoria'         => $categoria, 'pct_iva_deducible' => $pct_iva_ded,
                ]);
                flash('Factura actualizada.');
            } else {
                $db->prepare(
                    "INSERT INTO facturas_recibidas
                     (fecha,proveedor_id,proveedor_nombre,proveedor_nif,
                      base_imponible,porcentaje_iva,cuota_iva,pct_iva_deducible,
                      porcentaje_irpf,cuota_irpf,pct_irpf_deducible,total,
                      descripcion,notas,trimestre,trimestre_manual,anio_fiscal,numero,categoria,categoria_gasto_id,
                      origen,confianza,modelo_ia)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)"
                )->execute($data);
                $fid = (int)$db->lastInsertId();
                guardarLineasFacturaRecibida($fid, $lineas_post);
                $db->commit();
                auditLog('facturas_recibidas', $fid, 'crear', null, [
                    'numero'            => $numero, 'base_imponible'    => $base,
                    'total'             => $total,  'fecha'             => $fecha,
                    'categoria'         => $categoria, 'pct_iva_deducible' => $pct_iva_ded,
                ]);
                flash('Factura de compra registrada.');
            }
            redirect('/compras/');
        } catch (PDOException $e) {
            if ($db->inTransaction()) $db->rollBack();
            $error = 'Error al guardar la factura. Inténtalo de nuevo.';
        }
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

$pageTitle = 'Nueva factura recibida';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="topbar">
  <h1><i class="bi bi-bag me-2"></i><?= $isEdit ? 'Editar factura recibida' : 'Nueva factura recibida' ?></h1>
  <a href="/compras/" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Volver</a>
</div>

<?php if (!empty($error)): ?>
<div class="alert alert-danger"><?= e($error) ?></div>
<?php endif; ?>

<?php if (!$isEdit): ?>
<!-- ═══ PANEL ESCANEAR / IMPORTAR FACTURA ═══ -->
<div class="card mb-3" id="scanCard" style="max-width:700px">
  <div class="card-header d-flex justify-content-between align-items-center" style="cursor:pointer" onclick="toggleScanPanel()">
    <span><i class="bi bi-camera me-2"></i>Escanear o importar factura <small class="text-warning ms-2" style="font-size:.72rem;font-weight:400">IA</small></span>
    <i class="bi bi-chevron-down" id="scanChevron"></i>
  </div>
  <div id="scanPanel" style="display:none">
    <div class="card-body">
      <p class="text-muted mb-3" style="font-size:.85rem">
        Haz una foto con el móvil o sube un PDF/imagen. La IA rellenará el formulario y tú podrás revisarlo antes de guardar.
        El documento no se almacena en el servidor.
      </p>

      <input type="file" id="scanCameraInput" accept="image/*" capture="environment" style="display:none">
      <input type="file" id="scanFileInput" accept="image/*,application/pdf" style="display:none">

      <div class="row g-2">
        <div class="col-6">
          <button type="button" class="btn btn-gold w-100" id="btnScanCamera" style="min-height:54px">
            <i class="bi bi-camera me-1"></i>Hacer foto
          </button>
        </div>
        <div class="col-6">
          <button type="button" class="btn btn-outline-secondary w-100" id="btnScanFile" style="min-height:54px">
            <i class="bi bi-upload me-1"></i>Subir PDF o imagen
          </button>
        </div>
      </div>

      <div id="scanDropzone"
           class="text-center text-muted mt-2"
           style="border:2px dashed var(--verde-a);border-radius:12px;padding:1rem;font-size:.8rem;cursor:pointer;background:#f8fbf9">
        <i class="bi bi-cloud-upload me-1"></i>También puedes arrastrar un PDF o imagen aquí
      </div>

      <div id="scanPreview" class="mt-3" style="display:none">
        <img id="scanPreviewImg" alt="Vista previa" style="max-width:100%;max-height:220px;border-radius:10px;border:1px solid var(--border,#e5e7eb)">
        <div class="mt-2">
          <button type="button" class="btn btn-sm btn-outline-secondary" id="btnScanReset">
            <i class="bi bi-arrow-counterclockwise me-1"></i>Usar otro documento
          </button>
        </div>
      </div>

      <div id="scanStatus" class="mt-3" style="display:none">
        <div class="d-flex align-items-center gap-2 mb-2">
          <div class="spinner-border spinner-border-sm text-success" id="scanSpinner"></div>
          <span id="scanStatusText" style="font-size:.87rem">Procesando…</span>
        </div>
        <div class="progress" style="height:6px">
          <div class="progress-bar bg-success" id="scanProgress" style="width:0%;transition:width .25s"></div>
        </div>
      </div>

      <div id="scanResult" class="mt-3" style="display:none"></div>
    </div>
  </div>
</div>
<?php endif; ?>

<!-- ═══ FORMULARIO ═══ -->
<div class="card" style="max-width:700px">
  <div class="card-body p-4">
    <form method="post" id="formCompra">
      <?= csrfField() ?>
      <input type="hidden" name="origen" id="inputOrigen" value="<?= e($fr['origen'] ?? 'manual') ?>">
      <input type="hidden" name="confianza" id="inputConfianza" value="<?= isset($fr['confianza']) && $fr['confianza'] !== null ? e($fr['confianza']) : '' ?>">
      <input type="hidden" name="modelo_ia" id="inputModeloIa" value="<?= e($fr['modelo_ia'] ?? '') ?>">
      <input type="hidden" name="proveedor_nombre" id="inputProveedorNombre" value="<?= e($fr['proveedor_nombre'] ?? '') ?>">
      <input type="hidden" name="proveedor_nif" id="inputProveedorNif" value="<?= e($fr['proveedor_nif'] ?? '') ?>">
      <input type="hidden" name="anio_fiscal" id="inputAnioFiscal" value="<?= (int)($fr['anio_fiscal'] ?? date('Y', strtotime($fr['fecha'] ?? date('Y-m-d')))) ?>">
      <div class="row g-3">
        <div class="col-md-8">
          <label class="form-label">Proveedor</label>
          <select name="proveedor_id" id="selectProveedor" class="form-select">
            <option value="">— Selecciona o escribe —</option>
            <?php foreach ($proveedores as $p): ?>
            <option value="<?= $p['id'] ?>" <?= ($fr['proveedor_id'] ?? 0) == $p['id'] ? 'selected' : '' ?>>
              <?= e($p['nombre']) ?> <?= $p['nif'] ? '— ' . e($p['nif']) : '' ?>
            </option>
            <?php endforeach; ?>
          </select>
          <div class="mt-2">
            <button type="button" class="btn btn-sm" style="color:var(--verde-a);border:1.5px solid var(--verde-a);border-radius:6px" data-bs-toggle="modal" data-bs-target="#modalNuevoProveedor">
              <i class="bi bi-truck me-1"></i>Nuevo proveedor
            </button>
          </div>
        </div>
        <div class="col-md-4">
          <div class="form-floating">
            <input type="text" name="numero" id="inputNumero" class="form-control" placeholder="Nº Factura" required value="<?= e($fr['numero'] ?? '') ?>">
            <label for="inputNumero">Nº Factura proveedor *</label>
          </div>
        </div>
        <div class="col-md-4">
          <label class="form-label">Tipo fiscal</label>
          <select name="categoria" id="selectCategoria" class="form-select" onchange="onCategoriaChange()">
            <?php
            $cats = ['general'=>'General','arrendamiento'=>'Arrendamiento (alquiler)','servicios'=>'Servicios profesionales','herramientas'=>'Herramientas / Software','suministros'=>'Suministros (luz, agua…)','otros'=>'Otros'];
            foreach ($cats as $v => $l): ?>
            <option value="<?= $v ?>" <?= ($fr['categoria'] ?? 'general') === $v ? 'selected' : '' ?>><?= $l ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-8">
          <label class="form-label d-flex justify-content-between">
            <span>Categoría de gasto</span>
            <a href="/ajustes/categorias_gasto.php" target="_blank"
               class="text-muted" style="font-size:.75rem" title="Gestionar categorías">
              <i class="bi bi-gear"></i>
            </a>
          </label>
          <select name="categoria_gasto_id" id="selectCategoriaGasto" class="form-select"
                  onchange="onCategoriaGastoChange()">
            <option value="">— Sin categorizar —</option>
            <?php foreach ($categorias_gasto as $cg): ?>
            <option value="<?= $cg['id'] ?>"
                    data-pct-iva="<?= (float)$cg['pct_iva_deducible'] ?>"
                    data-pct-irpf="<?= (float)$cg['pct_irpf_deducible'] ?>"
                    <?= ($fr['categoria_gasto_id'] ?? null) == $cg['id'] ? 'selected' : '' ?>>
              <?= e($cg['nombre']) ?>
            </option>
            <?php endforeach; ?>
          </select>
        </div>

        <!-- Deducibilidad: oculto por defecto, visible si algún % < 100 -->
        <div class="col-12" id="rowDeducibilidad" style="display:none">
          <div class="p-3 rounded border border-warning-subtle bg-warning-subtle" style="font-size:.85rem">
            <div class="d-flex align-items-center gap-1 mb-2" style="color:#856404;font-weight:600;font-size:.78rem">
              <i class="bi bi-info-circle me-1"></i>
              Deducibilidad parcial — ajusta si este gasto concreto difiere de la categoría
            </div>
            <div class="row g-2">
              <div class="col-sm-6">
                <label class="form-label mb-1" style="font-size:.78rem">% IVA deducible</label>
                <div class="input-group input-group-sm">
                  <input type="number" name="pct_iva_deducible" id="inputPctIvaDed"
                         class="form-control" step="0.01" min="0" max="100"
                         value="<?= number_format((float)($fr['pct_iva_deducible'] ?? 100), 2, '.', '') ?>">
                  <span class="input-group-text">%</span>
                </div>
              </div>
              <div class="col-sm-6">
                <label class="form-label mb-1" style="font-size:.78rem">% IRPF deducible</label>
                <div class="input-group input-group-sm">
                  <input type="number" name="pct_irpf_deducible" id="inputPctIrpfDed"
                         class="form-control" step="0.01" min="0" max="100"
                         value="<?= number_format((float)($fr['pct_irpf_deducible'] ?? 100), 2, '.', '') ?>">
                  <span class="input-group-text">%</span>
                </div>
              </div>
            </div>
          </div>
        </div>

        <div class="col-md-4">
          <div class="form-floating">
            <input type="date" name="fecha" id="inputFecha" class="form-control" placeholder="Fecha" required value="<?= e($fr['fecha'] ?? date('Y-m-d')) ?>">
            <label for="inputFecha">Fecha *</label>
          </div>
        </div>
        <!-- Trimestre manual -->
        <div class="col-md-4">
          <label class="form-label">
            <i class="bi bi-calendar3 me-1"></i>Trimestre
            <i class="bi bi-info-circle-fill ms-1" style="font-size:.75rem;color:var(--verde-a)"
               data-bs-toggle="tooltip" data-bs-placement="top"
               title="El trimestre natural se calcula desde la fecha. Usa este selector para asignar manualmente un trimestre diferente."></i>
          </label>
          <div class="d-flex align-items-center gap-2">
            <select name="trimestre_manual" id="trimestreManual" class="form-select">
              <option value="">Automático (según fecha)</option>
              <?php
              $trimNatural = trimestre($fr['fecha'] ?? date('Y-m-d'));
              $anioActual = (int)date('Y');
              $anioFecha = (int)date('Y', strtotime($fr['fecha'] ?? date('Y-m-d')));

              // Determinar trimestre y año a seleccionar (año fiscal efectivo)
              $trimActual     = ($isEdit && $fr['trimestre_manual']) ? $fr['trimestre_manual'] : $trimNatural;
              $anioActualTrim = (int)($fr['anio_fiscal'] ?? $anioFecha);

              // Calcular trimestre y año actual (hoy)
              $trimHoy = trimestre(date('Y-m-d'));
              $anioHoy = (int)date('Y');

              // Determinar qué años mostrar: año anterior, año actual, y año siguiente SOLO si estamos en T4
              $aniosAMostrar = [$anioHoy - 1, $anioHoy];
              if ($trimHoy === 4) {
                  $aniosAMostrar[] = $anioHoy + 1;
              }
              // Mantener visible el año fiscal guardado aunque sea más antiguo.
              if ($isEdit && !empty($fr['anio_fiscal']) && !in_array((int)$fr['anio_fiscal'], $aniosAMostrar, true)) {
                  $aniosAMostrar[] = (int)$fr['anio_fiscal'];
                  sort($aniosAMostrar);
              }

              // Encontrar el último trimestre cerrado (el más reciente)
              $ultimoCerrado = null;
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
                  // En facturas nuevas dejamos "Automático" para que el trimestre
                  // siga a la fecha. Solo se marca una opción si hay trimestre manual.
                  $isSelected = $isEdit && !empty($fr['trimestre_manual'])
                      && $anioTrim == $anioActualTrim && $t == $trimActual;
                ?>
                <option value="<?= $t ?>" data-anio="<?= $anioTrim ?>" <?= $isSelected ? 'selected' : '' ?> <?= $disabled ?>><?= $label ?><?= $disabled ? ' (cerrado)' : '' ?></option>
                <?php endfor; ?>
              <?php endforeach; ?>
            </select>
            <span id="trimestreInfo" class="badge" style="font-size:.75rem;white-space:nowrap"></span>
          </div>
          <small id="trimestreNaturalText" class="text-muted" style="font-size:.75rem">
            Trimestre natural: <strong>T<?= trimestre($fr['fecha'] ?? date('Y-m-d')) ?></strong>
          </small>
          <!-- Contenedor de alertas dinámicas para validación de trimestre -->
          <div id="trimestreAlertContainer" class="mt-2"></div>
        </div>
        <div class="col-md-4">
          <div class="form-floating">
            <input type="number" name="base_imponible" class="form-control" step="0.01" min="0" required
                   id="baseInput" value="<?= moneyInput($fr['base_imponible'] ?? 0) ?>" oninput="recalcCompra()" placeholder="Base">
            <label for="baseInput">Base imponible *</label>
          </div>
        </div>
        <div class="col-md-3">
          <label class="form-label">IVA %</label>
          <select name="pct_iva" class="form-select" id="pctIvaCompra" onchange="recalcCompra()">
            <?php
              $defIva = (int)getConfig('empresa_iva_def', 21);
              foreach ([21, 10, 4, 0] as $t):
            ?>
            <option value="<?= $t ?>" <?= ($fr['porcentaje_iva'] ?? $defIva) == $t ? 'selected' : '' ?>><?= $t ?>%</option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-3">
          <label class="form-label">Cuota IVA</label>
          <div class="input-group">
            <input type="text" class="form-control" id="cuotaIvaDisplay" readonly>
            <span class="input-group-text">€</span>
          </div>
        </div>
        <!-- IRPF (arrendamientos) -->
        <div class="col-md-3" id="rowIrpf" style="display:none">
          <label class="form-label">Ret. IRPF %</label>
          <select name="pct_irpf" class="form-select" id="pctIrpfCompra" onchange="recalcCompra()">
            <?php foreach ([19, 15, 7] as $t): ?>
            <option value="<?= $t ?>" <?= ($fr['porcentaje_irpf'] ?? 0) == $t ? 'selected' : '' ?>><?= $t ?>%</option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-3" id="rowCuotaIrpf" style="display:none">
          <label class="form-label">Cuota retención</label>
          <div class="input-group">
            <input type="text" class="form-control" id="cuotaIrpfDisplay" readonly>
            <span class="input-group-text">€</span>
          </div>
        </div>
        <div class="col-md-4">
          <label class="form-label">Total factura</label>
          <div class="input-group">
            <input type="text" class="form-control fw-bold" id="totalDisplay" readonly>
            <span class="input-group-text">€</span>
          </div>
        </div>
        <div class="col-12">
          <div class="form-floating">
            <input type="text" name="descripcion" id="inputDescripcion" class="form-control" value="<?= e($fr['descripcion'] ?? '') ?>" placeholder="Concepto">
            <label for="inputDescripcion">Descripción / Concepto</label>
          </div>
        </div>

        <!-- Líneas de la factura (detalle opcional) -->
        <div class="col-12">
          <div class="border rounded p-3" style="background:var(--surface-2,#f8fafc)">
            <div class="d-flex justify-content-between align-items-center mb-2">
              <div>
                <strong style="font-size:.88rem"><i class="bi bi-list-ul me-1"></i>Líneas de la factura</strong>
                <span class="text-muted" style="font-size:.75rem"> (opcional)</span>
              </div>
              <button type="button" class="btn btn-sm btn-outline-secondary" id="btnAddLineaCompra">
                <i class="bi bi-plus-lg me-1"></i>Añadir línea
              </button>
            </div>
            <div class="table-responsive">
              <table class="table table-sm align-middle mb-2" id="tablaLineasCompra">
                <thead>
                  <tr>
                    <th style="width:80px">Cant.</th>
                    <th>Descripción</th>
                    <th style="width:110px" class="text-end">Precio</th>
                    <th style="width:100px" class="text-end">Total</th>
                    <th style="width:36px"></th>
                  </tr>
                </thead>
                <tbody id="lineasCompraBody">
                  <?php foreach ($lineas as $l): ?>
                  <tr class="linea-compra-row">
                    <?php $cantEntera = (float)$l['cantidad'] == floor((float)$l['cantidad']); ?>
                    <td><input type="number" name="linea_cantidad[]" class="form-control form-control-sm linea-cant" step="<?= $cantEntera ? '1' : '0.001' ?>" value="<?= e($l['cantidad']) ?>"></td>
                    <td><input type="text" name="linea_descripcion[]" class="form-control form-control-sm linea-desc" value="<?= e($l['descripcion']) ?>" placeholder="Concepto"></td>
                    <td><input type="number" name="linea_precio[]" class="form-control form-control-sm linea-precio text-end" step="0.0001" value="<?= number_format((float)$l['precio'], 4, '.', '') ?>" placeholder="0.00"></td>
                    <td class="text-end fw-semibold linea-total"><?= money((float)$l['total']) ?></td>
                    <td><button type="button" class="btn btn-sm btn-outline-danger btn-remove-linea"><i class="bi bi-x"></i></button></td>
                  </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
            <div class="d-flex justify-content-between align-items-center" style="font-size:.78rem">
              <span class="text-muted" id="lineasSumaInfo">Sin líneas</span>
              <button type="button" class="btn btn-sm btn-link p-0 d-none" id="btnUsarBaseLineas">Usar como base imponible</button>
            </div>
          </div>
        </div>

        <div class="col-12">
          <label class="form-label">Notas internas</label>
          <textarea name="notas" class="form-control" rows="2"><?= e($fr['notas'] ?? '') ?></textarea>
        </div>
        <div class="col-12 pt-2">
          <button type="submit" class="btn btn-gold px-4" id="btnSubmit">
            <span class="spinner-border spinner-border-sm d-none me-1" id="submitSpinner"></span>
            <i class="bi bi-check-lg me-1" id="submitIcon"></i>
            <span id="submitText"><?= $isEdit ? 'Guardar cambios' : 'Registrar factura' ?></span>
          </button>
        </div>
      </div>
    </form>
  </div>
</div>

<style>
#scanDropzone.drag-over { background: #e8f4f0 !important; border-color: var(--verde) !important; }
#scanCard .card-header { background: var(--verde-m); }
#formCompra.form-ia-highlight { box-shadow: 0 0 0 3px rgba(201,168,76,.35); border-radius: 12px; transition: box-shadow .3s; }

/* ── Resultado del escaneo IA ───────────────────────────── */
#scanResult .ia-result {
  display: flex; align-items: flex-start; gap: .85rem;
  background: var(--surface-2);
  border: 1px solid var(--border);
  border-left: 4px solid var(--ia-color);
  border-radius: 12px;
  padding: .9rem 1rem;
  animation: iaResultIn .28s ease-out;
}
#scanResult .ia-result--high { --ia-color: var(--clr-success); --ia-tint: rgba(5,150,105,.12); }
#scanResult .ia-result--mid  { --ia-color: var(--clr-warning); --ia-tint: rgba(217,119,6,.14); }
#scanResult .ia-result--low  { --ia-color: var(--clr-danger);  --ia-tint: rgba(220,38,38,.12); }
#scanResult .ia-result--neutral { --ia-color: var(--verde-a);  --ia-tint: rgba(99,102,241,.12); }
#scanResult .ia-result-icon {
  flex: 0 0 auto; width: 38px; height: 38px;
  display: grid; place-items: center;
  border-radius: 10px;
  background: var(--ia-tint); color: var(--ia-color);
  font-size: 1.15rem;
}
#scanResult .ia-result-body { flex: 1 1 auto; min-width: 0; }
#scanResult .ia-result-title {
  display: flex; flex-wrap: wrap; align-items: center; gap: .45rem;
  font-size: .92rem; font-weight: 600; line-height: 1.35; color: var(--text);
}
#scanResult .ia-conf {
  display: inline-flex; align-items: center; gap: .38rem;
  padding: .12rem .55rem; border-radius: 999px;
  background: var(--ia-tint); color: var(--ia-color);
  font-size: .75rem; font-weight: 600; white-space: nowrap;
}
#scanResult .ia-result-meta {
  display: flex; flex-wrap: wrap; gap: .2rem .9rem;
  margin-top: .2rem; font-size: .82rem; color: var(--text-2);
}
#scanResult .ia-result-meta span { overflow-wrap: anywhere; }
#scanResult .ia-result-notes {
  list-style: none; margin: .55rem 0 0; padding: 0;
  font-size: .85rem; color: var(--text-2);
}
#scanResult .ia-result-notes li {
  display: flex; align-items: flex-start; gap: .45rem;
  margin-top: .25rem;
}
#scanResult .ia-result-notes li > i { color: var(--ia-color); margin-top: .12rem; }
#scanResult .ia-result-notes strong { color: var(--text); font-weight: 600; }
#scanResult .ia-result-notes a { font-weight: 600; }
#scanResult .ia-result-cta {
  display: flex; align-items: flex-start; gap: .45rem;
  margin-top: .65rem; padding-top: .6rem;
  border-top: 1px dashed var(--border);
  font-size: .82rem; color: var(--text-2);
}
#scanResult .ia-result-cta i { color: var(--verde-a); margin-top: .1rem; }
@keyframes iaResultIn {
  from { opacity: 0; transform: translateY(-4px); }
  to   { opacity: 1; transform: none; }
}
</style>

<script>
// Token CSRF para peticiones AJAX desde esta página
const APP_CSRF = document.querySelector('meta[name="csrf-token"]')?.content || '';
const TRIMESTRES_CERRADOS = <?= json_encode($trimestresCerrados) ?>;
const TRIMESTRE_ACTIVO = <?= (int)trimestre(date('Y-m-d')) ?>;
const ANIO_ACTIVO = <?= (int)date('Y') ?>;
</script>
<?php if (!$isEdit): ?>
<script src="/vendor/pdfjs/pdf.min.js"></script>
<?php endif; ?>
<script>
(function () {
    'use strict';

    const panel = document.getElementById('scanPanel');

    const csrf        = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const cameraInput = document.getElementById('scanCameraInput');
    const fileInput   = document.getElementById('scanFileInput');
    const dropzone    = document.getElementById('scanDropzone');
    const preview     = document.getElementById('scanPreview');
    const previewImg  = document.getElementById('scanPreviewImg');
    const statusBox   = document.getElementById('scanStatus');
    const statusText  = document.getElementById('scanStatusText');
    const progress    = document.getElementById('scanProgress');
    const spinner     = document.getElementById('scanSpinner');
    const resultBox   = document.getElementById('scanResult');

    let ultimoBlob  = null;
    let ultimoNombre = 'factura.jpg';
    let previewUrl  = null;
    let avisoPdfPaginas = '';

    function escHtml(s) {
        return String(s || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    window.toggleScanPanel = function () {
        if (!panel) return;
        const oculto = panel.style.display === 'none';
        panel.style.display = oculto ? '' : 'none';
        const chevron = document.getElementById('scanChevron');
        if (chevron) chevron.className = oculto ? 'bi bi-chevron-up' : 'bi bi-chevron-down';
    };

    function setFase(texto, pct, indeterminada) {
        statusBox.style.display = '';
        statusText.textContent = texto;

        if (indeterminada) {
            progress.style.width = '100%';
            progress.classList.add('progress-bar-striped', 'progress-bar-animated');
        } else {
            progress.classList.remove('progress-bar-striped', 'progress-bar-animated');
            progress.style.width = Math.max(0, Math.min(100, pct)) + '%';
        }

        if (spinner) spinner.style.display = pct >= 100 ? 'none' : '';
    }

    function ocultarEstado() {
        statusBox.style.display = 'none';
        progress.classList.remove('progress-bar-striped', 'progress-bar-animated');
        progress.style.width = '0%';
    }

    function mostrarError(msg) {
        resultBox.style.display = '';
        resultBox.innerHTML =
            '<div class="alert alert-danger py-2 mb-0" style="font-size:.85rem">' +
            '<i class="bi bi-exclamation-triangle me-1"></i>' + escHtml(msg) +
            ' <button type="button" class="btn btn-sm btn-outline-danger ms-2" id="btnReintentarScan">Reintentar</button>' +
            '</div>';

        const btn = document.getElementById('btnReintentarScan');
        if (btn) {
            btn.addEventListener('click', function () {
                if (ultimoBlob) subirDocumento(ultimoBlob, ultimoNombre);
            });
        }
    }

    function limpiarResultado() {
        resultBox.style.display = 'none';
        resultBox.innerHTML = '';
    }

    function resetScan() {
        ultimoBlob = null;
        avisoPdfPaginas = '';
        if (previewUrl) {
            URL.revokeObjectURL(previewUrl);
            previewUrl = null;
        }
        preview.style.display = 'none';
        previewImg.removeAttribute('src');
        cameraInput.value = '';
        fileInput.value = '';
        ocultarEstado();
        limpiarResultado();
    }

    function cargarImagen(file) {
        return new Promise(function (resolve, reject) {
            const img = new Image();
            const url = URL.createObjectURL(file);
            img.onload = function () {
                URL.revokeObjectURL(url);
                resolve(img);
            };
            img.onerror = function () {
                URL.revokeObjectURL(url);
                reject(new Error('No se pudo leer la imagen.'));
            };
            img.src = url;
        });
    }

    async function comprimirImagen(file) {
        let origen;
        if (window.createImageBitmap) {
            try {
                origen = await createImageBitmap(file);
            } catch (e) {
                origen = await cargarImagen(file);
            }
        } else {
            origen = await cargarImagen(file);
        }

        const anchoOrig = origen.width || origen.naturalWidth;
        const altoOrig  = origen.height || origen.naturalHeight;
        const maximo    = 2000;
        const escala    = Math.min(1, maximo / Math.max(anchoOrig, altoOrig));
        const ancho     = Math.max(1, Math.round(anchoOrig * escala));
        const alto      = Math.max(1, Math.round(altoOrig * escala));

        const canvas = document.createElement('canvas');
        canvas.width = ancho;
        canvas.height = alto;
        const ctx = canvas.getContext('2d');
        ctx.fillStyle = '#fff';
        ctx.fillRect(0, 0, ancho, alto);
        ctx.drawImage(origen, 0, 0, ancho, alto);
        if (origen.close) origen.close();

        const blob = await new Promise(function (resolve) {
            canvas.toBlob(resolve, 'image/jpeg', 0.82);
        });

        if (!blob) throw new Error('No se pudo preparar la imagen.');
        return blob;
    }

    async function pdfAPrimeraPagina(file) {
        if (!window.pdfjsLib) {
            throw new Error('No se pudo cargar el lector de PDF. Prueba con una foto.');
        }

        window.pdfjsLib.GlobalWorkerOptions.workerSrc = '/vendor/pdfjs/pdf.worker.min.js';
        const datos = new Uint8Array(await file.arrayBuffer());
        const pdf = await window.pdfjsLib.getDocument({ data: datos }).promise;
        avisoPdfPaginas = pdf.numPages > 1
            ? 'El PDF tiene ' + pdf.numPages + ' páginas; solo se procesa la primera.'
            : '';
        const pagina = await pdf.getPage(1);
        const base = pagina.getViewport({ scale: 1 });
        const maximo = 2000;
        const escala = Math.min(maximo / base.width, maximo / base.height);
        const viewport = pagina.getViewport({ scale: escala });

        const canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.ceil(viewport.width));
        canvas.height = Math.max(1, Math.ceil(viewport.height));
        const ctx = canvas.getContext('2d');
        ctx.fillStyle = '#fff';
        ctx.fillRect(0, 0, canvas.width, canvas.height);

        await pagina.render({ canvasContext: ctx, viewport: viewport }).promise;

        const blob = await new Promise(function (resolve) {
            canvas.toBlob(resolve, 'image/jpeg', 0.85);
        });

        if (!blob) throw new Error('No se pudo convertir el PDF.');
        return blob;
    }

    async function prepararYSubir(file) {
        if (!file) return;

        limpiarResultado();

        if (file.size > 20 * 1024 * 1024) {
            mostrarError('El archivo supera los 20 MB.');
            return;
        }

        setFase('Preparando imagen…', 0, true);

        try {
            const esPdf = file.type === 'application/pdf' || /\.pdf$/i.test(file.name || '');
            const blob = esPdf ? await pdfAPrimeraPagina(file) : await comprimirImagen(file);

            ultimoBlob = blob;
            ultimoNombre = 'factura.jpg';

            if (previewUrl) URL.revokeObjectURL(previewUrl);
            previewUrl = URL.createObjectURL(blob);
            previewImg.src = previewUrl;
            preview.style.display = '';

            subirDocumento(blob, ultimoNombre);
        } catch (e) {
            ocultarEstado();
            mostrarError(e.message || 'No se pudo preparar el documento.');
        }
    }

    function subirDocumento(blob, nombre) {
        if (!blob) return;

        setFase('Subiendo documento… 0%', 0, false);

        const form = new FormData();
        form.append('documento', blob, nombre);
        form.append('csrf_token', csrf);

        const xhr = new XMLHttpRequest();
        xhr.open('POST', 'analizar_ia.php');
        xhr.timeout = 120000;

        xhr.upload.onprogress = function (ev) {
            if (ev.lengthComputable) {
                const pct = Math.max(1, Math.min(99, Math.round(ev.loaded / ev.total * 100)));
                setFase('Subiendo documento… ' + pct + '%', pct, false);
            }
        };

        xhr.onreadystatechange = function () {
            if (xhr.readyState === 2) setFase('Analizando con IA…', 0, true);
        };

        xhr.onload = function () {
            let data = null;
            try {
                data = JSON.parse(xhr.responseText);
            } catch (e) {
                data = null;
            }

            if (xhr.status === 401 || (data && typeof data.error === 'string' && data.error.toLowerCase().includes('sesión'))) {
                window.location.href = '/login.php?reason=timeout';
                return;
            }

            if (!data) {
                ocultarEstado();
                mostrarError('El servidor devolvió una respuesta no válida. Inténtalo de nuevo.');
                return;
            }

            if (xhr.status === 200 && data.ok) {
                setFase('Validando datos…', 0, true);
                aplicarDatosExtraidos(data);
                setFase('Listo', 100, false);
                setTimeout(ocultarEstado, 900);
                return;
            }

            ocultarEstado();
            mostrarError(data.error || 'No se pudo analizar la factura.');
        };

        xhr.onerror = function () {
            ocultarEstado();
            mostrarError('Error de conexión al subir la factura.');
        };

        xhr.ontimeout = function () {
            ocultarEstado();
            mostrarError('La operación ha tardado demasiado. Inténtalo de nuevo.');
        };

        xhr.send(form);
    }

    function setSelectValor(id, valor) {
        const sel = document.getElementById(id);
        if (!sel) return;

        const val = String(valor);
        if (!Array.from(sel.options).some(function (o) { return o.value === val; })) {
            const opt = document.createElement('option');
            opt.value = val;
            opt.textContent = val + '%';
            sel.appendChild(opt);
        }
        sel.value = val;
    }

    function addLineaCompra(linea) {
        const tbody = document.getElementById('lineasCompraBody');
        if (!tbody) return null;

        const tr = document.createElement('tr');
        tr.className = 'linea-compra-row';

        const tdCant = document.createElement('td');
        const inpCant = document.createElement('input');
        inpCant.type = 'number';
        inpCant.name = 'linea_cantidad[]';
        inpCant.className = 'form-control form-control-sm linea-cant';
        inpCant.value = linea && linea.cantidad != null ? linea.cantidad : 1;
        // Las cantidades son enteras salvo datos antiguos/importados con decimales.
        inpCant.step = Number(inpCant.value) === Math.floor(Number(inpCant.value)) ? '1' : '0.001';
        tdCant.appendChild(inpCant);

        const tdDesc = document.createElement('td');
        const inpDesc = document.createElement('input');
        inpDesc.type = 'text';
        inpDesc.name = 'linea_descripcion[]';
        inpDesc.className = 'form-control form-control-sm linea-desc';
        inpDesc.placeholder = 'Concepto';
        inpDesc.value = linea && linea.descripcion ? linea.descripcion : '';
        tdDesc.appendChild(inpDesc);

        const tdPrecio = document.createElement('td');
        const inpPrecio = document.createElement('input');
        inpPrecio.type = 'number';
        inpPrecio.name = 'linea_precio[]';
        inpPrecio.className = 'form-control form-control-sm linea-precio text-end';
        inpPrecio.step = '0.0001';
        inpPrecio.placeholder = '0.00';
        let precio = '';
        if (linea) {
            if (linea.precio_unitario != null) {
                precio = linea.precio_unitario;
            } else if (linea.precio != null) {
                precio = linea.precio;
            } else if (linea.importe != null && Number(linea.cantidad) > 0) {
                precio = (Number(linea.importe) / Number(linea.cantidad)).toFixed(4);
            }
        }
        inpPrecio.value = precio;
        tdPrecio.appendChild(inpPrecio);

        const tdTotal = document.createElement('td');
        tdTotal.className = 'text-end fw-semibold linea-total';
        tdTotal.textContent = '—';

        const tdQuitar = document.createElement('td');
        const btnQuitar = document.createElement('button');
        btnQuitar.type = 'button';
        btnQuitar.className = 'btn btn-sm btn-outline-danger btn-remove-linea';
        btnQuitar.innerHTML = '<i class="bi bi-x"></i>';
        tdQuitar.appendChild(btnQuitar);

        tr.appendChild(tdCant);
        tr.appendChild(tdDesc);
        tr.appendChild(tdPrecio);
        tr.appendChild(tdTotal);
        tr.appendChild(tdQuitar);
        tbody.appendChild(tr);

        return tr;
    }

    function recalcLineasCompra() {
        let suma = 0;
        let n = 0;

        document.querySelectorAll('#lineasCompraBody .linea-compra-row').forEach(function (row) {
            const cant = parseFloat(row.querySelector('.linea-cant').value) || 0;
            const precio = parseFloat(row.querySelector('.linea-precio').value) || 0;
            const total = Math.round(cant * precio * 100) / 100;
            const celda = row.querySelector('.linea-total');

            celda.textContent = total !== 0
                ? total.toLocaleString('es-ES', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' €'
                : '—';

            suma += total;
            n++;
        });

        const info = document.getElementById('lineasSumaInfo');
        const btn = document.getElementById('btnUsarBaseLineas');
        if (!info || !btn) return;

        if (n === 0) {
            info.textContent = 'Sin líneas';
            btn.classList.add('d-none');
            return;
        }

        info.textContent = n + (n === 1 ? ' línea' : ' líneas') + ' · Suma: ' +
            suma.toLocaleString('es-ES', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' €';

        if (suma > 0) {
            btn.classList.remove('d-none');
        } else {
            btn.classList.add('d-none');
        }
    }

    function aplicarLineas(lineas) {
        const tbody = document.getElementById('lineasCompraBody');
        if (!tbody) return;

        tbody.innerHTML = '';
        (lineas || []).forEach(function (l) {
            addLineaCompra(l);
        });
        recalcLineasCompra();
    }

    function aplicarDatosExtraidos(data) {
        const ts = window._tomSelectProveedor;

        if (data.proveedor_id && ts) {
            const val = String(data.proveedor_id);
            if (!ts.options[val]) {
                ts.addOption({
                    value: val,
                    text: data.proveedor_nombre + (data.proveedor_nif ? ' — ' + data.proveedor_nif : ''),
                });
            }
            ts.setValue(val, true);
        } else if (data.proveedor_nombre || data.proveedor_nif) {
            if (typeof window.abrirModalProveedor === 'function') {
                window.abrirModalProveedor({
                    nombre: data.proveedor_nombre || '',
                    nif: data.proveedor_nif || '',
                    direccion: data.proveedor_direccion || '',
                    ciudad: data.proveedor_ciudad || '',
                    cp: data.proveedor_cp || '',
                    provincia: data.proveedor_provincia || '',
                });
            }
        }

        const set = function (id, valor) {
            const el = document.getElementById(id);
            if (el && valor !== undefined && valor !== null) el.value = valor;
        };

        set('inputNumero', data.factura_numero || '');
        set('inputFecha', data.factura_fecha || '');
        set('baseInput', (Number(data.base_imponible) || 0).toFixed(2));
        set('inputDescripcion', data.descripcion || '');
        setSelectValor('pctIvaCompra', Number(data.porcentaje_iva) || 0);

        if (Number(data.porcentaje_irpf) > 0) {
            const cat = document.getElementById('selectCategoria');
            if (cat) cat.value = 'arrendamiento';
            setSelectValor('pctIrpfCompra', Number(data.porcentaje_irpf));
            if (typeof window.onCategoriaChange === 'function') window.onCategoriaChange();
        }

        set('inputOrigen', 'ia');
        set('inputConfianza', data.confianza_global != null ? data.confianza_global : '');
        set('inputModeloIa', data.modelo || '');
        set('inputProveedorNombre', data.proveedor_nombre || '');
        set('inputProveedorNif', data.proveedor_nif || '');

        aplicarLineas(data.lineas || []);

        if (typeof window.recalcCompra === 'function') window.recalcCompra();

        const fechaEl = document.getElementById('inputFecha');
        if (fechaEl) fechaEl.dispatchEvent(new Event('change'));

        if (typeof window.preguntarTrimestreFactura === 'function') {
            window.preguntarTrimestreFactura(data.factura_fecha);
        }

        const conf = Math.round((Number(data.confianza_global) || 0) * 100);
        const tieneConf = data.confianza_global != null && data.confianza_global !== '';
        const nivel = !tieneConf ? 'neutral' : (conf >= 80 ? 'high' : (conf >= 55 ? 'mid' : 'low'));
        const nivelTexto = nivel === 'high' ? 'Confianza alta'
            : nivel === 'mid'  ? 'Confianza media'
            : nivel === 'low'  ? 'Confianza baja'
            : 'Confianza no estimada';
        const faltan = Array.isArray(data.faltan) ? data.faltan : [];
        const titulo = faltan.length
            ? 'Factura leída — faltan datos'
            : 'Factura leída y volcada al formulario';

        let html = '<div class="ia-result ia-result--' + nivel + '">';
        html += '<div class="ia-result-icon"><i class="bi bi-stars"></i></div>';
        html += '<div class="ia-result-body">';
        html += '<div class="ia-result-title">' + escHtml(titulo);
        html += '<span class="ia-conf"><i class="bi bi-circle-fill" style="font-size:.5rem"></i>';
        html += nivelTexto + (tieneConf ? ' · ' + conf + '%' : '') + '</span></div>';

        const meta = [];
        if (data.latencia_ms) {
            const seg = (Math.round(Number(data.latencia_ms) / 100) / 10).toFixed(1).replace('.', ',');
            meta.push('<span><i class="bi bi-stopwatch me-1"></i>' + seg + ' s</span>');
        }
        if (data.modelo) {
            meta.push('<span><i class="bi bi-cpu me-1"></i>' + escHtml(data.modelo) + '</span>');
        }
        if (meta.length) html += '<div class="ia-result-meta">' + meta.join('') + '</div>';

        const notas = [];
        if (avisoPdfPaginas) {
            notas.push('<li><i class="bi bi-files"></i><span>' + escHtml(avisoPdfPaginas) + '</span></li>');
        }
        if (faltan.length) {
            const etiquetas = { proveedor: 'proveedor', numero: 'número', fecha: 'fecha', importe: 'importe' };
            notas.push('<li><i class="bi bi-exclamation-circle"></i><span>Faltan: <strong>' +
                faltan.map(function (f) { return etiquetas[f] || escHtml(f); }).join(', ') +
                '</strong>. Complétalos en el formulario.</span></li>');
        }
        if (!data.proveedor_id && (data.proveedor_nombre || data.proveedor_nif)) {
            notas.push('<li><i class="bi bi-truck"></i><span>Proveedor no encontrado: se ha abierto la ventana para crearlo con los datos detectados.</span></li>');
        }
        if (data.duplicado) {
            notas.push('<li><i class="bi bi-exclamation-triangle-fill"></i><span><strong>Posible duplicado:</strong> ya existe la factura ' +
                '<a href="/compras/nueva.php?id=' + encodeURIComponent(data.duplicado.id) + '" target="_blank" rel="noopener">' +
                escHtml(data.duplicado.numero) + '</a> (' +
                escHtml(data.duplicado.proveedor_nombre || '') + ', ' +
                escHtml(data.duplicado.fecha || '') + ').</span></li>');
        }
        if (Array.isArray(data.avisos) && data.avisos.length) {
            data.avisos.forEach(function (a) {
                notas.push('<li><i class="bi bi-info-circle"></i><span>' + escHtml(a) + '</span></li>');
            });
        }
        if (notas.length) html += '<ul class="ia-result-notes">' + notas.join('') + '</ul>';

        const cta = faltan.length
            ? 'Completa los datos que faltan en el formulario antes de guardar.'
            : 'Revisa el proveedor y los importes en el formulario; después pulsa «Registrar factura».';
        html += '<div class="ia-result-cta"><i class="bi bi-check2-square"></i><span>' + cta + '</span></div>';

        html += '</div></div>';
        resultBox.style.display = '';
        resultBox.innerHTML = html;

        const form = document.getElementById('formCompra');
        if (form) {
            form.scrollIntoView({ behavior: 'smooth', block: 'start' });
            form.classList.add('form-ia-highlight');
            setTimeout(function () { form.classList.remove('form-ia-highlight'); }, 2200);
        }
    }

    // ── Eventos ──────────────────────────────────────────────
    document.getElementById('btnScanCamera')?.addEventListener('click', function () { cameraInput.click(); });
    document.getElementById('btnScanFile')?.addEventListener('click', function () { fileInput.click(); });
    document.getElementById('btnScanReset')?.addEventListener('click', resetScan);

    cameraInput?.addEventListener('change', function (e) {
        const f = e.target.files[0];
        e.target.value = '';
        if (f) prepararYSubir(f);
    });
    fileInput?.addEventListener('change', function (e) {
        const f = e.target.files[0];
        e.target.value = '';
        if (f) prepararYSubir(f);
    });

    dropzone?.addEventListener('click', function () { fileInput.click(); });
    dropzone?.addEventListener('dragover', function (e) {
        e.preventDefault();
        dropzone.classList.add('drag-over');
    });
    dropzone?.addEventListener('dragleave', function () {
        dropzone.classList.remove('drag-over');
    });
    dropzone?.addEventListener('drop', function (e) {
        e.preventDefault();
        dropzone.classList.remove('drag-over');
        if (e.dataTransfer.files[0]) prepararYSubir(e.dataTransfer.files[0]);
    });

    document.getElementById('btnAddLineaCompra')?.addEventListener('click', function () {
        const tr = addLineaCompra();
        if (tr) tr.querySelector('.linea-desc').focus();
        recalcLineasCompra();
    });

    document.getElementById('lineasCompraBody')?.addEventListener('input', recalcLineasCompra);
    document.getElementById('lineasCompraBody')?.addEventListener('click', function (e) {
        const btn = e.target.closest('.btn-remove-linea');
        if (btn) {
            btn.closest('tr').remove();
            recalcLineasCompra();
        }
    });

    document.getElementById('btnUsarBaseLineas')?.addEventListener('click', function () {
        let suma = 0;
        document.querySelectorAll('#lineasCompraBody .linea-compra-row').forEach(function (row) {
            const cant = parseFloat(row.querySelector('.linea-cant').value) || 0;
            const precio = parseFloat(row.querySelector('.linea-precio').value) || 0;
            suma += Math.round(cant * precio * 100) / 100;
        });

        const base = document.getElementById('baseInput');
        if (base) {
            base.value = suma.toFixed(2);
            if (typeof window.recalcCompra === 'function') window.recalcCompra();
        }
    });

    recalcLineasCompra();

    if (panel && new URLSearchParams(window.location.search).get('escanear') === '1') {
        panel.style.display = '';
        const chevron = document.getElementById('scanChevron');
        if (chevron) chevron.className = 'bi bi-chevron-up';
        setTimeout(function () {
            panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }, 200);
    }
})();
</script>

<script>
document.addEventListener('DOMContentLoaded', function() {
    // Script clásico (no módulo) para TomSelect y recalc
    if (typeof TomSelect !== 'undefined') {
        window._tomSelectProveedor = new TomSelect('#selectProveedor', { create: false, sortField: 'text' });
    }

    // ── Abrir modal de proveedor con datos pre-rellenados (escaneo IA) ──
    window.abrirModalProveedor = function (datos) {
        document.getElementById('mp_nombre').value    = datos.nombre || '';
        document.getElementById('mp_nif').value       = datos.nif || '';
        document.getElementById('mp_direccion').value = datos.direccion || '';
        document.getElementById('mp_ciudad').value    = datos.ciudad || '';
        document.getElementById('mp_cp').value        = datos.cp || '';
        document.getElementById('mp_provincia').value = datos.provincia || '';

        const el = document.getElementById('modalNuevoProveedor');
        const modal = bootstrap.Modal.getOrCreateInstance
            ? bootstrap.Modal.getOrCreateInstance(el)
            : new bootstrap.Modal(el);
        modal.show();
    };

    // ── Modal nuevo proveedor ──────────────────────────────
    document.getElementById('btnGuardarProveedor').addEventListener('click', async function() {
        const btn    = this;
        const nombre = document.getElementById('mp_nombre').value.trim();
        const errEl  = document.getElementById('modalProveedorError');
        if (!nombre) { errEl.textContent = 'El nombre es obligatorio.'; errEl.classList.remove('d-none'); return; }
        errEl.classList.add('d-none');
        btn.disabled = true;
        document.getElementById('spinnerMP').classList.remove('d-none');
        document.getElementById('iconMP').classList.add('d-none');
        const body = new URLSearchParams({
            nombre:     nombre,
            nif:        document.getElementById('mp_nif').value,
            direccion:  document.getElementById('mp_direccion').value,
            ciudad:     document.getElementById('mp_ciudad').value,
            cp:         document.getElementById('mp_cp').value,
            provincia:  document.getElementById('mp_provincia').value,
            telefono:   document.getElementById('mp_telefono').value,
            email:      document.getElementById('mp_email').value,
            notas:      '',
            csrf_token: APP_CSRF
        });
        try {
            const resp = await fetch('/proveedores/nuevo.php?inline=1', { method: 'POST', body });
            const data = await resp.json();
            if (data.ok) {
                const ts    = window._tomSelectProveedor;
                const label = data.nombre + (data.nif ? ' — ' + data.nif : '');
                ts.addOption({ value: String(data.id), text: label });
                ts.setValue(String(data.id), true);
                bootstrap.Modal.getInstance(document.getElementById('modalNuevoProveedor')).hide();
            } else {
                errEl.textContent = data.error || 'Error al crear el proveedor.';
                errEl.classList.remove('d-none');
            }
        } catch (e) {
            errEl.textContent = 'Error de conexión.';
            errEl.classList.remove('d-none');
        }
        btn.disabled = false;
        document.getElementById('spinnerMP').classList.add('d-none');
        document.getElementById('iconMP').classList.remove('d-none');
    });
    document.getElementById('mp_nombre').addEventListener('keydown', function(e) {
        if (e.key === 'Enter') { e.preventDefault(); document.getElementById('btnGuardarProveedor').click(); }
    });
    document.getElementById('modalNuevoProveedor').addEventListener('hidden.bs.modal', function() {
        document.getElementById('modalProveedorError').classList.add('d-none');
        ['mp_nombre','mp_nif','mp_direccion','mp_ciudad','mp_cp','mp_provincia','mp_telefono','mp_email'].forEach(id => {
            document.getElementById(id).value = '';
        });
    });
    document.getElementById('modalNuevoProveedor').addEventListener('shown.bs.modal', function() {
        document.getElementById('mp_nombre').focus();
    });

    window.fmt = function(v) { return v.toLocaleString('es-ES', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
    window.recalcCompra = function() {
        const base     = parseFloat(document.getElementById('baseInput').value)    || 0;
        const pctIva   = parseFloat(document.getElementById('pctIvaCompra').value) || 0;
        const cuotaIva = Math.round(base * pctIva / 100 * 100) / 100;
        document.getElementById('cuotaIvaDisplay').value = window.fmt(cuotaIva);

        const rowIrpf = document.getElementById('rowIrpf');
        if (rowIrpf && rowIrpf.style.display !== 'none') {
            const pctIrpf   = parseFloat(document.getElementById('pctIrpfCompra').value) || 0;
            const cuotaIrpf = Math.round(base * pctIrpf / 100 * 100) / 100;
            document.getElementById('cuotaIrpfDisplay').value = window.fmt(cuotaIrpf);
        }

        document.getElementById('totalDisplay').value = window.fmt(base + cuotaIva);
    }
    // Datos de categorías de gasto para autocompletar sin AJAX
    const CATS_GASTO = <?= json_encode($cats_js, JSON_UNESCAPED_UNICODE) ?>;

    window.onCategoriaChange = function() {
        const cat    = document.getElementById('selectCategoria').value;
        const show   = cat === 'arrendamiento';
        document.getElementById('rowIrpf').style.display      = show ? '' : 'none';
        document.getElementById('rowCuotaIrpf').style.display = show ? '' : 'none';
        if (!show) {
            const sel = document.getElementById('pctIrpfCompra');
            if (sel) sel.disabled = !show;
        }
        window.recalcCompra();
    }

    window.onCategoriaGastoChange = function() {
        const sel = document.getElementById('selectCategoriaGasto');
        const id  = parseInt(sel.value);
        if (!id || !CATS_GASTO[id]) {
            // Sin categoría — mantener valores manuales, no forzar nada
            syncDeducibilidadVisibility();
            return;
        }
        const cat = CATS_GASTO[id];
        document.getElementById('inputPctIvaDed').value   = cat.pct_iva.toFixed(2);
        document.getElementById('inputPctIrpfDed').value  = cat.pct_irpf.toFixed(2);
        syncDeducibilidadVisibility();
    }

    // Mostrar el bloque de deducibilidad solo si algún % < 100
    function syncDeducibilidadVisibility() {
        const iva  = parseFloat(document.getElementById('inputPctIvaDed').value)  || 100;
        const irpf = parseFloat(document.getElementById('inputPctIrpfDed').value) || 100;
        const mostrar = iva < 100 || irpf < 100;
        document.getElementById('rowDeducibilidad').style.display = mostrar ? '' : 'none';
    }

    // También detectar edición manual de los % para mostrar/ocultar
    document.getElementById('inputPctIvaDed')?.addEventListener('input',  syncDeducibilidadVisibility);
    document.getElementById('inputPctIrpfDed')?.addEventListener('input', syncDeducibilidadVisibility);

    // Inicializar en carga (relevante en modo edición)
    syncDeducibilidadVisibility();

    // ── Info de trimestre (natural vs manual) ─────────────
    function getTrimestreFromFecha(fechaStr) {
        if (!fechaStr) return null;
        const d = new Date(fechaStr + 'T00:00:00');
        const mes = d.getMonth() + 1;
        return Math.ceil(mes / 3);
    }
    function updateTrimestreInfo() {
        const fecha = document.getElementById('inputFecha').value;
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

    console.log('Inicializando validación de trimestres (compras)');
    var trimManualEl = document.getElementById('trimestreManual');
    console.log('trimestreManual existe:', !!trimManualEl);
    console.log('trimestresCerrados:', <?= json_encode($trimestresCerrados) ?>);

    // Variable para almacenar el valor anterior del dropdown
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

    if (trimManualEl) {
        trimManualEl.addEventListener('change', function(e) {
            var fecha = document.getElementById('inputFecha').value || new Date().toISOString().slice(0, 10);
            var trimNatural = getTrimestreFromFecha(fecha);
            var anioFecha = new Date(fecha).getFullYear();

            var trimManual = this.value ? parseInt(this.value) : null;
            var selectedOption = this.selectedOptions[0];
            var anioSeleccionado = (selectedOption && selectedOption.dataset && selectedOption.dataset.anio) ? parseInt(selectedOption.dataset.anio) : anioFecha;

            var anioFiscalInput = document.getElementById('inputAnioFiscal');
            if (anioFiscalInput) {
                anioFiscalInput.value = trimManual ? anioSeleccionado : anioFecha;
            }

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
                            var anioFiscalCancelar = document.getElementById('inputAnioFiscal');
                            if (anioFiscalCancelar) {
                                anioFiscalCancelar.value = trimManualPrevio ? anioPrevio : anioFecha;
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
    var fechaEl = document.getElementById('inputFecha');
    if (fechaEl) {
        fechaEl.addEventListener('change', function() {
            var trimNatural = getTrimestreFromFecha(this.value);
            var anioFecha = new Date(this.value).getFullYear();
            // Si el dropdown estaba en automático, el previo se resetea
            if (!trimManualEl || !trimManualEl.value) {
                trimManualPrevio = '';
                anioPrevio = anioFecha;
                var anioFiscalFecha = document.getElementById('inputAnioFiscal');
                if (anioFiscalFecha) anioFiscalFecha.value = anioFecha;
            }
            updateTrimestreInfo();
        });
    }

    // ── Pregunta de trimestre para facturas escaneadas ──
    function buscarOpcionTrimestre(trim, anio) {
        if (!trimManualEl) return null;
        for (var i = 0; i < trimManualEl.options.length; i++) {
            var opt = trimManualEl.options[i];
            if (Number(opt.value) === Number(trim) && Number(opt.dataset.anio) === Number(anio)) {
                return opt;
            }
        }
        return null;
    }

    function trimestreEstaCerrado(trim, anio) {
        return Array.isArray(TRIMESTRES_CERRADOS) && TRIMESTRES_CERRADOS.indexOf(anio + '-' + trim) !== -1;
    }

    function seleccionarTrimestreManual(trim, anio) {
        if (!trimManualEl) return;

        var anioFiscalInput = document.getElementById('inputAnioFiscal');

        if (trim === null) {
            trimManualEl.value = '';
            trimManualPrevio = '';
            anioPrevio = anio;
            if (anioFiscalInput) anioFiscalInput.value = anio;
        } else {
            var opt = buscarOpcionTrimestre(trim, anio);
            if (opt) {
                trimManualEl.selectedIndex = opt.index;
                trimManualPrevio = String(trim);
                anioPrevio = Number(anio);
                if (anioFiscalInput) anioFiscalInput.value = anio;
            }
        }
        updateTrimestreInfo();
    }

    window.preguntarTrimestreFactura = function (fecha) {
        if (!fecha) return;

        var fechaDate = new Date(fecha + 'T00:00:00');
        if (isNaN(fechaDate.getTime())) return;

        var modalEl = document.getElementById('modalTrimestreFactura');
        if (!modalEl) return;

        var trimNatural = getTrimestreFromFecha(fecha);
        var anioNatural = fechaDate.getFullYear();

        if (trimNatural === TRIMESTRE_ACTIVO && anioNatural === ANIO_ACTIVO) {
            return;
        }

        if (trimManualEl && trimManualEl.value) {
            return;
        }

        var opcionNatural  = buscarOpcionTrimestre(trimNatural, anioNatural);
        var opcionActiva   = buscarOpcionTrimestre(TRIMESTRE_ACTIVO, ANIO_ACTIVO);
        var naturalCerrado = trimestreEstaCerrado(trimNatural, anioNatural);
        var activoCerrado  = trimestreEstaCerrado(TRIMESTRE_ACTIVO, ANIO_ACTIVO);
        var naturalDisponible = !!opcionNatural && !opcionNatural.disabled;
        var activoDisponible  = !!opcionActiva && !opcionActiva.disabled;

        document.getElementById('mtfFecha').textContent = fechaDate.toLocaleDateString('es-ES');
        document.getElementById('mtfNatural').textContent = 'T' + trimNatural + '/' + anioNatural;
        document.getElementById('mtfActivo').textContent = 'T' + TRIMESTRE_ACTIVO + '/' + ANIO_ACTIVO;

        var notas = [];
        if (naturalCerrado) {
            notas.push('El trimestre natural está cerrado: no se puede registrar ahí.');
        }
        if (!naturalDisponible) {
            notas.push('El trimestre natural no está disponible en el selector.');
        }
        if (activoCerrado) {
            notas.push('El trimestre activo está cerrado: elige otro trimestre abierto.');
        }
        if (!activoDisponible) {
            notas.push('El trimestre activo no está disponible en el selector.');
        }
        document.getElementById('mtfNota').textContent = notas.join(' ');

        var btnNatural = document.getElementById('btnMtfNatural');
        var btnActivo  = document.getElementById('btnMtfActivo');
        btnNatural.disabled = naturalCerrado || !naturalDisponible;
        btnActivo.disabled  = activoCerrado || !activoDisponible;

        btnNatural.onclick = function () {
            seleccionarTrimestreManual(null, anioNatural);
            bootstrap.Modal.getInstance(modalEl).hide();
        };
        btnActivo.onclick = function () {
            seleccionarTrimestreManual(TRIMESTRE_ACTIVO, ANIO_ACTIVO);
            bootstrap.Modal.getInstance(modalEl).hide();
        };

        bootstrap.Modal.getOrCreateInstance(modalEl).show();
    };

    updateTrimestreInfo();

    window.onCategoriaChange();
    window.recalcCompra();

    // ── Spinner en submit ────────────────────────────────
    document.getElementById('formCompra').addEventListener('submit', function() {
        // Seguridad: sincronizar el año fiscal con el trimestre/ fecha elegidos.
        const anioFiscalEl = document.getElementById('inputAnioFiscal');
        const fechaValor   = document.getElementById('inputFecha')?.value;
        if (anioFiscalEl) {
            if (trimManualEl && trimManualEl.value) {
                const opt = trimManualEl.selectedOptions[0];
                if (opt && opt.dataset && opt.dataset.anio) {
                    anioFiscalEl.value = opt.dataset.anio;
                }
            } else if (fechaValor) {
                anioFiscalEl.value = new Date(fechaValor + 'T00:00:00').getFullYear();
            }
        }

        const btn = document.getElementById('btnSubmit');
        const spinner = document.getElementById('submitSpinner');
        const icon = document.getElementById('submitIcon');
        const text = document.getElementById('submitText');
        
        btn.disabled = true;
        spinner.classList.remove('d-none');
        icon.classList.add('d-none');
        text.textContent = 'Guardando...';
    });
});
</script>

<?php if (!$isEdit): ?>
<!-- ── Modal: trimestre de la factura escaneada ──────────────────────── -->
<div class="modal fade" id="modalTrimestreFactura" tabindex="-1" data-bs-backdrop="static" data-bs-keyboard="false">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header bg-warning text-dark">
        <h5 class="modal-title"><i class="bi bi-calendar3 me-2"></i>Trimestre de la factura</h5>
      </div>
      <div class="modal-body">
        <p class="mb-2">La factura tiene fecha <strong id="mtfFecha"></strong> y corresponde al <strong id="mtfNatural"></strong>.</p>
        <p class="mb-2">El trimestre activo ahora es <strong id="mtfActivo"></strong>.</p>
        <p class="text-muted mb-0" style="font-size:.85rem" id="mtfNota"></p>
      </div>
      <div class="modal-footer flex-column flex-sm-row gap-2">
        <button type="button" class="btn btn-outline-secondary" id="btnMtfNatural">Mantener en su trimestre natural</button>
        <button type="button" class="btn btn-gold" id="btnMtfActivo">Asignar al trimestre activo</button>
        <button type="button" class="btn btn-link" data-bs-dismiss="modal" id="btnMtfOtro">Elegir otro trimestre</button>
      </div>
    </div>
  </div>
</div>
<?php endif; ?>

<!-- ── Modal: Nuevo proveedor ────────────────────────────────────────── -->
<div class="modal fade" id="modalNuevoProveedor" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title"><i class="bi bi-truck me-2"></i>Nuevo proveedor</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <div id="modalProveedorError" class="alert alert-danger d-none py-2" style="font-size:.875rem"></div>
        <div class="row g-3">
          <div class="col-md-8">
            <label class="form-label">Nombre / Razón social *</label>
            <input type="text" id="mp_nombre" class="form-control" placeholder="Nombre o razón social">
          </div>
          <div class="col-md-4">
            <label class="form-label">NIF / CIF / DNI</label>
            <input type="text" id="mp_nif" class="form-control">
          </div>
          <div class="col-12">
            <label class="form-label">Dirección</label>
            <input type="text" id="mp_direccion" class="form-control">
          </div>
          <div class="col-md-5">
            <label class="form-label">Ciudad</label>
            <input type="text" id="mp_ciudad" class="form-control">
          </div>
          <div class="col-md-3">
            <label class="form-label">C.P.</label>
            <input type="text" id="mp_cp" class="form-control">
          </div>
          <div class="col-md-4">
            <label class="form-label">Provincia</label>
            <input type="text" id="mp_provincia" class="form-control">
          </div>
          <div class="col-md-6">
            <label class="form-label">Teléfono</label>
            <input type="text" id="mp_telefono" class="form-control">
          </div>
          <div class="col-md-6">
            <label class="form-label">Email</label>
            <input type="email" id="mp_email" class="form-control">
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
        <button type="button" class="btn btn-gold" id="btnGuardarProveedor">
          <span class="spinner-border spinner-border-sm d-none me-1" id="spinnerMP"></span>
          <i class="bi bi-truck me-1" id="iconMP"></i>Crear proveedor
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

