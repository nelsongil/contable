<?php
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/verifactu_firma.php';
requireAdmin();

$certEstado = 'no_configurado';
$certError  = '';
try {
    $certEstado = verifactuCredenciales() !== null ? 'ok' : 'no_configurado';
} catch (Throwable $e) {
    $certEstado = 'error';
    $certError  = $e->getMessage();
}

$anio = date('Y');
$desde = $anio . '-01-01';
$hasta = date('Y-m-d');

$pageTitle = 'Registros Veri*Factu';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="topbar">
  <div>
    <h1><i class="bi bi-shield-check me-2"></i>Registros Veri*Factu</h1>
    <p class="mb-0 mt-1" style="font-size:.78rem;color:#6b7280;">
      Exportación oficial de los registros de facturación para conservación y requerimientos.
    </p>
  </div>
  <a href="/libros/" class="btn btn-sm btn-outline-secondary">
    <i class="bi bi-arrow-left me-1"></i>Volver
  </a>
</div>

<div class="row g-3">
  <div class="col-lg-7">
    <div class="card">
      <div class="card-header"><i class="bi bi-calendar-range me-2"></i>Periodo a exportar</div>
      <div class="card-body">
        <form method="post" action="verifactu_export_process.php" class="row g-3">
          <?= csrfField() ?>
          <div class="col-sm-5">
            <label class="form-label">Desde</label>
            <input type="date" name="desde" class="form-control" value="<?= e($desde) ?>" required>
          </div>
          <div class="col-sm-5">
            <label class="form-label">Hasta</label>
            <input type="date" name="hasta" class="form-control" value="<?= e($hasta) ?>" required>
          </div>
          <div class="col-sm-2 d-flex align-items-end">
            <button type="submit" class="btn btn-gold w-100" <?= $certEstado === 'error' ? 'disabled' : '' ?>>
              <i class="bi bi-download me-1"></i>ZIP
            </button>
          </div>
        </form>
        <div class="form-text mt-3">
          Se incluyen los registros de <strong>alta, anulación y rectificación</strong> cuya fecha
          de expedición esté dentro del periodo seleccionado. Los registros se empaquetan en un
          ZIP con un XML oficial por cada lote de hasta 1.000 registros.
        </div>
      </div>
    </div>
  </div>

  <div class="col-lg-5">
    <div class="card h-100">
      <div class="card-header"><i class="bi bi-info-circle me-2"></i>Qué contiene y qué no</div>
      <div class="card-body" style="font-size:.88rem;line-height:1.65;">
        <?php if ($certEstado === 'ok'): ?>
        <div class="alert alert-success py-2" style="font-size:.84rem;">
          <i class="bi bi-patch-check me-1"></i>Certificado configurado: los registros se firmarán con XAdES y se generará el evento de exportación.
        </div>
        <?php elseif ($certEstado === 'error'): ?>
        <div class="alert alert-danger py-2" style="font-size:.84rem;">
          <i class="bi bi-exclamation-triangle me-1"></i>Certificado configurado pero no se puede usar:
          <?= e($certError) ?>
        </div>
        <?php else: ?>
        <div class="alert alert-warning py-2" style="font-size:.84rem;">
          <i class="bi bi-shield-exclamation me-1"></i>Sin certificado: los registros se exportarán sin firmar y sin evento de exportación.
        </div>
        <?php endif; ?>

        <p class="mb-2"><strong>Incluye:</strong> un XML por registro
          (<code>RegistroAlta</code>/<code>RegistroAnulacion</code>), firmado con XAdES si hay
          certificado; el evento de exportación <code>08</code> cuando hay certificado; y los
          XML <code>RegFactuSistemaFacturacion</code> conjuntos
          (<code>SuministroLR.xsd</code>) como índice/envío.</p>
        <p class="mb-2"><strong>No incluye:</strong> eventos de detección de anomalías ni de restauración.</p>
        <p class="mb-0 text-muted" style="font-size:.8rem;">
          El certificado se lee de <code>%LOCALAPPDATA%\Contable\.env</code> y nunca se
          guarda en la app ni en el ZIP.
        </p>
      </div>
    </div>
  </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
