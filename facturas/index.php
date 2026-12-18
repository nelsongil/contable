<?php
$pageTitle = 'Facturas emitidas';
require_once __DIR__ . '/../includes/header.php';

$anio = (int)get('anio', date('Y'));
$trim = (int)get('trim', 0);

$vista = get('vista', 'todas');   // todas | facturas | borradores | proformas
if (!in_array($vista, ['todas', 'facturas', 'borradores', 'proformas'], true)) {
    $vista = 'todas';
}

$facturasTodas = getFacturasEmitidas($anio, $trim, true);

// Contadores del periodo (para el selector y la cabecera)
$numBorradores = 0;
$numProformas  = 0;
foreach ($facturasTodas as $f) {
    if (($f['tipo_factura'] ?? 'normal') === 'proforma') { $numProformas++; continue; }
    if ($f['estado'] === 'borrador') { $numBorradores++; continue; }
}
$numFacturas = count($facturasTodas) - $numBorradores - $numProformas;

// Filtrar la vista
$facturas = array_values(array_filter($facturasTodas, function ($f) use ($vista) {
    $esProforma = ($f['tipo_factura'] ?? 'normal') === 'proforma';
    $esBorrador = $f['estado'] === 'borrador';
    return match ($vista) {
        'facturas'   => !$esProforma && !$esBorrador,
        'borradores' => $esBorrador,
        'proformas'  => $esProforma,
        default      => true,
    };
}));

// Totales fiscales del periodo (KPI): siempre facturas, sin borradores ni proformas.
$kpiBase = $kpiIva = $kpiTotal = 0;
foreach ($facturasTodas as $f) {
    if (($f['tipo_factura'] ?? 'normal') === 'proforma') continue;
    if ($f['estado'] === 'borrador' || $f['estado'] === 'cancelada') continue;
    $kpiBase  += (float)$f['base_imponible'];
    $kpiIva   += (float)$f['cuota_iva'];
    $kpiTotal += (float)$f['total'];
}

// Totales de la tabla: en las vistas de borradores/proformas se suman esos
// documentos (informativos); en el resto, solo facturas fiscales.
$incluirNoFiscales = in_array($vista, ['borradores', 'proformas'], true);
$totBase = $totIva = $totTotal = 0;
foreach ($facturas as $f) {
    if (!$incluirNoFiscales && (($f['tipo_factura'] ?? 'normal') === 'proforma' || $f['estado'] === 'borrador')) {
        continue;
    }
    if ($f['estado'] === 'cancelada') continue;
    $totBase  += (float)$f['base_imponible'];
    $totIva   += (float)$f['cuota_iva'];
    $totTotal += (float)$f['total'];
}

$tituloLista = match ($vista) {
    'facturas'   => $numFacturas . ' factura' . ($numFacturas === 1 ? '' : 's'),
    'borradores' => $numBorradores . ' borrador' . ($numBorradores === 1 ? '' : 'es'),
    'proformas'  => $numProformas . ' proforma' . ($numProformas === 1 ? '' : 's'),
    default      => $numFacturas . ' factura' . ($numFacturas === 1 ? '' : 's')
        . ($numBorradores ? ' · ' . $numBorradores . ' borrador' . ($numBorradores === 1 ? '' : 'es') : '')
        . ($numProformas ? ' · ' . $numProformas . ' proforma' . ($numProformas === 1 ? '' : 's') : ''),
};
$notaLista = match ($vista) {
    'facturas'   => 'Solo facturas fiscales (normales y rectificativas)',
    'borradores' => 'Los borradores no computan en libros ni modelos',
    'proformas'  => 'Documento no fiscal: no computa en libros ni modelos',
    default      => ($numBorradores || $numProformas) ? 'Borradores y proformas no se incluyen en los totales' : '',
};
$etiquetaTotal = match ($vista) {
    'borradores' => 'TOTAL BORRADORES',
    'proformas'  => 'TOTAL PROFORMAS',
    default      => 'TOTAL',
};
$textoVacio = match ($vista) {
    'borradores' => 'Sin borradores en este periodo.',
    'proformas'  => 'Sin proformas en este periodo.',
    'facturas'   => 'Sin facturas en este periodo.',
    default      => 'Sin resultados en este periodo.',
};
?>

<div class="topbar fade-in-up">
  <h1><i class="bi bi-receipt me-2"></i>Facturas emitidas</h1>
  <div class="d-flex gap-2 flex-wrap align-items-center">
    <!-- Buscador -->
    <div class="position-relative">
        <i class="bi bi-search position-absolute top-50 start-0 translate-middle-y ms-2 text-muted" style="font-size: 0.8rem;"></i>
        <input type="text" id="facturaSearch" class="form-control form-control-sm ps-4" placeholder="Buscar factura..." style="width: 180px;">
    </div>
    <!-- Filtro año -->
    <select class="form-select form-select-sm" style="width:90px" onchange="location.href='?anio='+this.value+'&trim=<?= $trim ?>&vista=<?= $vista ?>'">
      <?php foreach ([date('Y'), date('Y')-1, date('Y')-2] as $y): ?>
      <option value="<?= $y ?>" <?= $y == $anio ? 'selected' : '' ?>><?= $y ?></option>
      <?php endforeach; ?>
    </select>
    <!-- Filtro trimestre -->
    <select class="form-select form-select-sm" style="width:90px" onchange="location.href='?anio=<?= $anio ?>&trim='+this.value+'&vista=<?= $vista ?>'">
      <option value="0" <?= !$trim ? 'selected' : '' ?>>Todos</option>
      <?php for ($t=1;$t<=4;$t++): ?>
      <option value="<?= $t ?>" <?= $trim==$t ? 'selected' : '' ?>>T<?= $t ?></option>
      <?php endfor; ?>
    </select>
    <!-- Filtro de vista -->
    <select class="form-select form-select-sm" style="width:145px" title="Mostrar facturas, borradores o proformas" onchange="location.href='?anio=<?= $anio ?>&trim=<?= $trim ?>&vista='+this.value">
      <option value="todas" <?= $vista === 'todas' ? 'selected' : '' ?>>Todo (<?= count($facturasTodas) ?>)</option>
      <option value="facturas" <?= $vista === 'facturas' ? 'selected' : '' ?>>Facturas (<?= $numFacturas ?>)</option>
      <option value="borradores" <?= $vista === 'borradores' ? 'selected' : '' ?>>Borradores (<?= $numBorradores ?>)</option>
      <option value="proformas" <?= $vista === 'proformas' ? 'selected' : '' ?>>Proformas (<?= $numProformas ?>)</option>
    </select>
    <?php if ($vista === 'todas' || $vista === 'facturas'): ?>
    <button class="btn btn-sm btn-outline-success" data-bs-toggle="modal" data-bs-target="#modalExportar">
      <i class="bi bi-file-earmark-arrow-down me-1"></i>Exportar CSV
    </button>
    <?php endif; ?>
    <a href="nueva.php" class="btn btn-gold btn-sm"><i class="bi bi-plus-lg me-1"></i>Nueva factura</a>
  </div>
</div>

<!-- Totales rápidos -->
<div class="row g-2 mb-3">
  <div class="col-sm-4"><div class="kpi py-2"><div class="label">Base imponible</div><div class="value" style="font-size:1.2rem"><?= money($kpiBase) ?></div></div></div>
  <div class="col-sm-4"><div class="kpi py-2"><div class="label">IVA repercutido</div><div class="value" style="font-size:1.2rem"><?= money($kpiIva) ?></div></div></div>
  <div class="col-sm-4"><div class="kpi kpi-gold py-2"><div class="label">Total facturado</div><div class="value" style="font-size:1.2rem"><?= money($kpiTotal) ?></div></div></div>
</div>

<div class="card">
  <div class="card-header">
    <i class="bi bi-list me-2"></i><?= e($tituloLista) ?>
    <?php if ($notaLista): ?><small class="text-muted ms-2"><?= e($notaLista) ?></small><?php endif; ?>
  </div>
  <div class="card-body p-0">
    <table class="table table-hover mb-0" id="facturasTable">
      <thead>
        <tr>
          <th class="sortable">Nº Factura</th>
          <th class="sortable">Fecha</th>
          <th class="sortable">T</th>
          <th class="sortable">Cliente</th>
          <th class="text-end sortable">Base</th>
          <th class="text-end sortable">IVA</th>
          <th class="text-end sortable">Total</th>
          <th class="sortable">Estado</th>
          <th style="width:100px"></th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($facturas as $f): ?>
        <tr>
          <td>
            <a href="ver.php?id=<?= $f['id'] ?>" class="fw-semibold text-decoration-none">
              <?= $f['numero'] ? e($f['numero']) : '<span class="text-muted">Sin numerar</span>' ?>
            </a>
            <?php if (($f['tipo_factura'] ?? 'normal') === 'rectificativa'): ?>
            <span class="badge bg-warning text-dark ms-1" title="Factura rectificativa">R</span>
            <?php elseif (($f['tipo_factura'] ?? 'normal') === 'proforma'): ?>
            <span class="badge bg-info text-dark ms-1" title="Documento no fiscal">Proforma</span>
            <?php endif; ?>
          </td>
          <td><?= date('d/m/Y', strtotime($f['fecha'])) ?></td>
          <td><span class="badge-trim">T<?= $f['trimestre'] ?></span></td>
          <td class="text-truncate" style="max-width:160px"><?= e($f['cliente_nombre'] ?: $f['cliente_nombre_actual'] ?: '—') ?></td>
          <td class="text-end"><?= money($f['base_imponible']) ?></td>
          <td class="text-end"><?= money($f['cuota_iva']) ?></td>
          <td class="text-end fw-semibold"><?= money($f['total']) ?></td>
          <td>
            <?php if (($f['tipo_factura'] ?? 'normal') === 'proforma'): ?>
            <span class="badge bg-info text-dark">Proforma</span>
            <?php else: ?>
            <?php $bs=['borrador'=>'secondary','emitida'=>'primary','pagada'=>'success','cancelada'=>'danger']; ?>
            <span class="badge bg-<?= $bs[$f['estado']] ?? 'secondary' ?>"><?= e($f['estado']) ?></span>
            <?php endif; ?>
          </td>
          <td>
            <div class="actions">
              <a href="ver.php?id=<?= $f['id'] ?>" class="btn btn-sm btn-outline-secondary me-1" title="Ver/PDF"><i class="bi bi-eye"></i></a>
              <?php if ($f['estado'] === 'borrador' || ($f['tipo_factura'] ?? 'normal') === 'proforma'): ?>
              <a href="nueva.php?id=<?= $f['id'] ?>" class="btn btn-sm btn-outline-primary" title="<?= ($f['tipo_factura'] ?? 'normal') === 'proforma' ? 'Editar proforma' : 'Editar borrador' ?>"><i class="bi bi-pencil"></i></a>
              <?php endif; ?>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (!$facturas): ?>
        <tr><td colspan="9" class="text-center text-muted py-4"><?= e($textoVacio) ?> <a href="nueva.php">Crear una</a></td></tr>
        <?php endif; ?>
      </tbody>
      <?php if ($facturas): ?>
      <tfoot>
        <tr class="fw-bold" style="background:var(--surface-2)">
          <td colspan="4"><?= e($etiquetaTotal) ?></td>
          <td class="text-end"><?= money($totBase) ?></td>
          <td class="text-end"><?= money($totIva) ?></td>
          <td class="text-end"><?= money($totTotal) ?></td>
          <td colspan="2"></td>
        </tr>
      </tfoot>
      <?php endif; ?>
    </table>
  </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    filterTable('facturaSearch', 'facturasTable');
    makeSortable(document.getElementById('facturasTable'));
    initExportModal('emitidas');
});
</script>

<!-- Modal exportar CSV -->
<div class="modal fade" id="modalExportar" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title"><i class="bi bi-file-earmark-arrow-down me-2"></i>Exportar facturas emitidas</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <?php include __DIR__ . '/../libros/_exportar_modal.php'; ?>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
        <button type="button" class="btn btn-gold" onclick="descargarCsv('emitidas')">
          <i class="bi bi-download me-1"></i>Descargar CSV
        </button>
      </div>
    </div>
  </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
