<?php
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';   // también protege el modo PDF (?pdf=1)
require_once __DIR__ . '/../includes/verifactu_qr.php';

$id      = (int)get('id');
$factura = $id ? getFacturaEmitida($id) : null;
if (!$factura) { header('Location: /facturas/'); exit; }

$esBorrador     = $factura['estado'] === 'borrador';
$esProforma      = ($factura['tipo_factura'] ?? 'normal') === 'proforma';
$esRectificativa = !$esProforma && ($factura['tipo_factura'] ?? 'normal') === 'rectificativa';
$tieneIrpf       = (float)$factura['porcentaje_irpf'] > 0 || (float)$factura['cuota_irpf'] != 0;
$rectificativas  = $esProforma ? [] : getRectificativasDe($id);
$facturaDeProforma = $esProforma ? getFacturaDeProforma($id) : false;
$original = !empty($factura['rectifica_a']) ? getFacturaEmitida((int)$factura['rectifica_a']) : null;

// ── Acciones sobre la factura ────────────────────────────
// Emitir y eliminar solo están permitidos sobre borradores.
// Las proformas se convierten en factura o se eliminan aparte.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrfVerify();
    $accion = post('accion');

    if ($accion === 'emitir') {
        $r = emitirFactura($id);
        flash($r['ok']
              ? 'Factura ' . $r['numero'] . ' emitida correctamente. Ya no se puede modificar.'
              : $r['error'],
              $r['ok'] ? 'success' : 'error');
        redirect('/facturas/ver.php?id=' . $id);
    }

    if ($accion === 'eliminar') {
        $r = eliminarBorrador($id);
        flash($r['ok'] ? 'Borrador eliminado.' : $r['error'], $r['ok'] ? 'success' : 'error');
        redirect($r['ok'] ? '/facturas/' : '/facturas/ver.php?id=' . $id);
    }

    if ($accion === 'eliminar_proforma') {
        $r = eliminarProforma($id);
        flash($r['ok'] ? 'Proforma eliminada.' : $r['error'], $r['ok'] ? 'success' : 'error');
        redirect($r['ok'] ? '/facturas/' : '/facturas/ver.php?id=' . $id);
    }

    if ($accion === 'convertir') {
        $r = convertirProformaEnBorrador($id);
        if ($r['ok']) {
            flash('Proforma convertida en borrador. Revisa los datos y emite la factura cuando esté lista.');
            redirect('/facturas/nueva.php?id=' . $r['id']);
        }
        flash($r['error'], 'error');
        redirect('/facturas/ver.php?id=' . $id);
    }

    if (!$esProforma && $accion === 'pagada' && $factura['estado'] === 'emitida') {
        getDB()->prepare("UPDATE facturas_emitidas SET estado='pagada' WHERE id=? AND estado='emitida'")
               ->execute([$id]);
        flash('Factura marcada como pagada.');
        redirect('/facturas/ver.php?id=' . $id);
    }

    if (!$esProforma && $accion === 'anular' && $factura['estado'] === 'emitida' && !$rectificativas) {
        $db = getDB();
        try {
            $db->beginTransaction();

            $st = $db->prepare("SELECT id, numero, fecha, tipo_factura, estado
                                FROM facturas_emitidas WHERE id=? FOR UPDATE");
            $st->execute([$id]);
            $fAnular = $st->fetch();
            if (!$fAnular || $fAnular['estado'] !== 'emitida') {
                $db->rollBack();
                flash('La factura ya no se puede anular.', 'error');
                redirect('/facturas/ver.php?id=' . $id);
            }

            // Una factura con rectificativa viva no se puede anular: dejaría
            // la corrección apuntando a una factura anulada.
            $st = $db->prepare("SELECT id FROM facturas_emitidas
                                WHERE rectifica_a=? AND estado <> 'cancelada' LIMIT 1");
            $st->execute([$id]);
            if ($st->fetch()) {
                throw new InvalidArgumentException('La factura tiene una rectificativa; no se puede anular.');
            }

            // Registro de anulación en la misma transacción que el cambio
            // de estado: si falla la huella, la factura no se anula.
            verifactuRegistrarAnulacion($db, $fAnular);
            $db->prepare("UPDATE facturas_emitidas SET estado='cancelada' WHERE id=? AND estado='emitida'")
               ->execute([$id]);
            $db->commit();

            auditLog('facturas_emitidas', $id, 'anular',
                     ['estado' => 'emitida'], ['estado' => 'cancelada']);
            flash('Factura anulada. El número se conserva; para corregir datos o importes usa una rectificativa.');
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('Error al anular factura ' . $id . ': ' . $e->getMessage());
            flash($e instanceof InvalidArgumentException
                ? $e->getMessage()
                : 'No se pudo anular la factura ni su registro Veri*Factu. Inténtalo de nuevo.', 'error');
        }
        redirect('/facturas/ver.php?id=' . $id);
    }
}

$lineas  = getLineasFactura($id);
$pdf     = get('pdf') === '1';

// QR Veri*Factu: solo en documentos fiscales (no en borradores ni proformas).
// El entorno se controla desde %LOCALAPPDATA%\Contable\.env. Por defecto se
// usa producción: si el .env falta, una factura real nunca lleva un QR de pruebas.
$verifactuQr      = '';
$verifactuQrError = '';
if (!$esBorrador && !$esProforma && !empty($factura['numero'])) {
    try {
        $entornoQr   = getenv('VERIFACTU_ENTORNO') ?: 'produccion';
        $verifactuQr = verifactuQrSvg(verifactuQrPayload($factura, $entornoQr));
        if ($verifactuQr === '') {
            throw new RuntimeException('El generador de QR devolvió un SVG vacío.');
        }
    } catch (Throwable $e) {
        error_log('Error al generar el QR Veri*Factu de la factura ' . $id . ': ' . $e->getMessage());
        $verifactuQrError = 'No se pudo generar el QR de verificación. Revisa el registro de errores antes de imprimir.';
    }
}

if ($pdf) {
    // Modo impresión / PDF → sin sidebar
    ?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($esBorrador ? 'BORRADOR' : ($esProforma ? 'PROFORMA ' . $factura['numero'] : preg_replace('/^[A-Za-z]+/', '', $factura['numero']))) ?> - <?= e($factura['cliente_nombre']) ?></title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;600;700&family=Roboto:wght@300;400;700&family=Open+Sans:wght@300;400;600;700&display=swap" rel="stylesheet">
<style>
* { box-sizing: border-box; margin: 0; padding: 0; }
body { 
    font-family: <?= getConfig('invoice_font', "'Inter', sans-serif") ?>; 
    font-size: 10pt; 
    color: <?= getConfig('invoice_color_text', '#1a1a1a') ?>; 
    background: #fff; 
}
@page { margin: 0; size: A4; }
@media print {
  .no-print { display: none !important; }
  body { padding: 15mm 18mm; }
  .invoice { margin: 0 auto; }
}

.invoice { max-width: 780px; margin: 12px auto; padding: 20px; position: relative; z-index: 1; }

/* Marca de agua de borrador */
.watermark {
  position: fixed; top: 50%; left: 50%;
  transform: translate(-50%, -50%) rotate(-35deg);
  font-size: 110pt; font-weight: 700; letter-spacing: 10px;
  color: rgba(220, 38, 38, .10);
  z-index: 0; pointer-events: none; white-space: nowrap;
  user-select: none;
}
.watermark.proforma { color: rgba(37, 99, 235, .10); font-size: 100pt; }

/* Header */
.inv-header { display: flex; justify-content: space-between; align-items: flex-end; margin-bottom: 25px; padding-bottom: 20px; border-bottom: 3px solid <?= getConfig('invoice_color_accent', '#C9A84C') ?>; }
.inv-logo-area .logo-img { max-height: 95px; max-width: 250px; display: block; }
.inv-title-area { text-align: right; }
.inv-title-area .factura-label { font-size: 28pt; font-weight: 700; color: <?= getConfig('invoice_color_primary', '#1A2E2A') ?>; line-height: 1; margin-bottom: 5px; }
.inv-title-area .numero { font-size: 14pt; font-weight: 600; color: #444; }
.inv-title-area .fecha  { font-size: 9.5pt; color: #666; margin-top: 4px; }
.inv-title-flex { display: flex; align-items: center; justify-content: flex-end; gap: 14px; }
.inv-title-text { text-align: right; }
.qr-verifactu { flex: 0 0 auto; text-align: center; }
.qr-verifactu svg { width: 110px; height: 110px; display: block; }
.qr-verifactu span { display: block; margin-top: 3px; font-size: 6.5pt; color: #777; letter-spacing: .3px; }
.qr-error { max-width: 130px; font-size: 7pt; line-height: 1.3; color: #b91c1c; text-align: center; }

/* Section 2: Client */
.client-block { margin-bottom: 40px; padding: 10px 0; }
.client-label { font-size: 8pt; font-weight: 700; color: #999; text-transform: uppercase; letter-spacing: 1px; margin-bottom: 8px; }
.client-name  { font-size: 13pt; font-weight: 700; color: <?= getConfig('invoice_color_primary', '#1A2E2A') ?>; margin-bottom: 4px; }
.client-details { font-size: 10pt; color: #444; line-height: 1.5; }

/* Lines table */
.lines-table { width: 100%; border-collapse: collapse; margin-bottom: 25px; }
.lines-table thead tr { background: <?= getConfig('invoice_color_primary', '#1A2E2A') ?>; color: #fff; }
.lines-table thead th { padding: 10px; font-size: 8.5pt; font-weight: 600; text-transform: uppercase; text-align: left; }
.lines-table tbody tr:nth-child(even) { background: #f9f9f9; }
.lines-table tbody td { padding: 12px 10px; font-size: 10pt; border-bottom: 1px solid #eee; }
.lines-table .text-right { text-align: right; }

/* Totals */
.totals-wrap { display: flex; justify-content: flex-end; margin-bottom: 50px; }
.totals { width: 300px; }
.totals-row { display: flex; justify-content: space-between; padding: 6px 0; font-size: 10pt; border-bottom: 1px solid #efefef; }
.totals-row.grand { font-size: 14pt; font-weight: 700; color: <?= getConfig('invoice_color_primary', '#1A2E2A') ?>; border-top: 2px solid <?= getConfig('invoice_color_primary', '#1A2E2A') ?>; border-bottom: none; padding-top: 10px; margin-top: 5px; }
.totals-row.irpf { color: #d32f2f; }

/* Footer table */
.footer-table { width: 100%; border-collapse: collapse; margin-top: 40px; border-top: 2px solid #eee; padding-top: 0; }
.footer-table td { width: 50%; vertical-align: top; padding-top: 24px; }
.footer-table td:last-child { text-align: right; }
.footer-table h4 { font-size: 8.5pt; text-transform: uppercase; letter-spacing: 1px; color: #999; margin-bottom: 12px; }
.footer-table p { font-size: 9pt; line-height: 1.6; color: #444; }


/* Invoice page footer */
.invoice-footer {
  margin-top: 28px; padding-top: 12px;
  border-top: 1px solid #e8e8e8;
  display: flex; align-items: center; justify-content: center; gap: 32px;
  font-size: 8pt; color: #888;
}
.invoice-footer a { color: #888; text-decoration: none; }
.invoice-footer .sep { color: #ddd; }

/* Utility */
.mb-2 { margin-bottom: 0.5rem; }
.mt-2 { margin-top: 0.5rem; }

/* Print-only Volver */
.no-print { position: fixed; top: 20px; right: 20px; display: flex; gap: 8px; z-index: 1000; }

/* ── Responsive para previsualización en móvil ── */
@media (max-width: 600px) {
  .invoice { margin: 10px; padding: 10px; }
  .inv-header { flex-direction: column; align-items: flex-start; gap: 1rem; }
  .inv-title-area { text-align: left; }
  .inv-title-flex { justify-content: flex-start; }
  .footer-table td { display: block; width: 100%; text-align: left !important; }
  .totals-wrap { justify-content: stretch; }
  .totals { width: 100%; }
  .no-print { position: relative; top: auto; right: auto; padding: 10px; flex-wrap: wrap; gap: 6px; }
  .lines-table { font-size: 9pt; }
}
.btn-print { background: #1A2E2A; color: #fff; border: none; padding: 10px 20px; border-radius: 8px; cursor: pointer; font-family: Inter; font-size: 13px; font-weight: 600; }
.btn-back  { background: #fff; color: #1A2E2A; border: 2px solid #1A2E2A; padding: 10px 20px; border-radius: 8px; cursor: pointer; font-family: Inter; font-size: 13px; font-weight: 600; text-decoration: none; }
</style>
</head>
<body>

<?php if ($esBorrador): ?>
<div class="watermark">BORRADOR</div>
<?php elseif ($esProforma): ?>
<div class="watermark proforma">PROFORMA</div>
<?php endif; ?>

<div class="invoice">
  <!-- SECCIÓN 1: CABECERA -->
  <div class="inv-header">
    <div class="inv-logo-area" style="display:flex;align-items:center;gap:16px;">
      <?php if ($logo = getConfig('invoice_logo', '/assets/logo.png')): ?>
      <img src="<?= $logo ?>?t=<?= time() ?>" class="logo-img" alt="Logo">
      <?php endif; ?>
      <div>
        <div style="font-size:11pt;font-weight:700;color:<?= getConfig('invoice_color_primary', '#1A2E2A') ?>;line-height:1.2;"><?= e(getConfig('empresa_sociedad', defined('EMPRESA_SOCIEDAD') ? EMPRESA_SOCIEDAD : '')) ?></div>
        <div style="font-size:8.5pt;color:#666;margin-top:3px;"><?= e(getConfig('empresa_nombre', defined('EMPRESA_NOMBRE') ? EMPRESA_NOMBRE : '')) ?></div>
        <div style="font-size:8pt;color:#888;">CIF: <?= e(getConfig('empresa_cif', defined('EMPRESA_CIF') ? EMPRESA_CIF : '')) ?></div>
      </div>
    </div>
    <div class="inv-title-area">
      <div class="inv-title-flex">
        <div class="inv-title-text">
          <div class="factura-label"<?= ($esRectificativa || $esProforma) ? ' style="font-size:19pt"' : '' ?>><?= $esBorrador ? 'BORRADOR' : ($esProforma ? 'PROFORMA' : ($esRectificativa ? 'FACTURA RECTIFICATIVA' : 'FACTURA')) ?></div>
          <div class="numero"><?= $esBorrador ? 'Sin numerar' : 'Nº ' . e($factura['numero']) ?></div>
          <div class="fecha">Fecha: <?= date('d/m/Y', strtotime($factura['fecha'])) ?></div>
          <?php if ($factura['fecha_vencimiento']): ?>
          <div class="fecha">Vencimiento: <?= date('d/m/Y', strtotime($factura['fecha_vencimiento'])) ?></div>
          <?php endif; ?>
        </div>
        <?php if ($verifactuQr): ?>
        <div class="qr-verifactu">
          <?= $verifactuQr ?>
          <span>Veri*Factu</span>
        </div>
        <?php elseif ($verifactuQrError): ?>
        <div class="qr-verifactu qr-error"><?= e($verifactuQrError) ?></div>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <?php if ($esProforma): ?>
  <!-- Aviso: documento no fiscal -->
  <div style="margin:-12px 0 26px;padding:10px 14px;border-left:3px solid #2563eb;background:#eff6ff;font-size:9pt;line-height:1.6;color:#1e3a8a;">
    <strong>Documento no válido como factura.</strong>
    Esta proforma no computa a efectos fiscales. Para que sea válida, conviértela en factura.
  </div>
  <?php endif; ?>

  <!-- SECCIÓN 2: DATOS CLIENTE -->
  <?php
    // El nombre, NIF y dirección se congelan con la factura. El cliente
    // actual solo se usa como respaldo para facturas antiguas sin snapshot.
    $cli = $factura['cliente_id'] ? getCliente($factura['cliente_id']) : null;
    $clienteNombre = $factura['cliente_nombre'] ?: ($cli ? $cli['nombre'] : '');
    $clienteNif    = $factura['cliente_nif']    ?: ($cli ? $cli['nif']    : '');
    $clienteDireccion = $factura['cliente_direccion'] ?: ($cli['direccion'] ?? '');
    $clienteCp        = $factura['cliente_cp']        ?: ($cli['cp'] ?? '');
    $clienteCiudad    = $factura['cliente_ciudad']    ?: ($cli['ciudad'] ?? '');
    $clienteProvincia = $factura['cliente_provincia'] ?: ($cli['provincia'] ?? '');
  ?>
  <div class="client-block">
    <div class="client-label">Facturado a:</div>
    <div class="client-name"><?= e($clienteNombre) ?></div>
    <div class="client-details">
      <?php if ($clienteNif): ?>NIF/CIF: <?= e($clienteNif) ?><br><?php endif; ?>
      <?php if ($clienteDireccion): ?>
        <?= e($clienteDireccion) ?><br>
        <?= e(trim($clienteCp . ' ' . $clienteCiudad)) ?>
        <?php if ($clienteProvincia): ?><br><?= e($clienteProvincia) ?><?php endif; ?>
      <?php endif; ?>
    </div>
  </div>

  <?php if ($esRectificativa): ?>
  <!-- Referencia a la factura rectificada -->
  <div style="margin:-18px 0 26px;padding:10px 14px;border-left:3px solid #C9A84C;background:#faf7ef;font-size:9pt;line-height:1.6;">
    <strong>Rectifica a:</strong>
    <?= $original ? e($original['numero']) . ' de ' . date('d/m/Y', strtotime($original['fecha'])) : 'factura no disponible' ?><br>
    <?php if (!empty($factura['motivo_rectificacion'])): ?>
    <strong>Motivo:</strong> <?= e($factura['motivo_rectificacion']) ?>
    <?php endif; ?>
  </div>
  <?php endif; ?>

  <!-- SECCIÓN 3: TABLA DE LÍNEAS -->
  <table class="lines-table">
    <thead>
        <tr>
            <th style="width: 80px">Cant.</th>
            <th>Descripción</th>
            <th class="text-right" style="width: 120px">Precio unit.</th>
            <th class="text-right" style="width: 120px">Total</th>
        </tr>
    </thead>
    <tbody>
      <?php foreach ($lineas as $l): ?>
      <tr>
        <td><?= number_format($l['cantidad'], $l['cantidad'] == floor($l['cantidad']) ? 0 : 2, ',', '.') ?></td>
        <td><?= e($l['descripcion']) ?></td>
        <td class="text-right"><?= money($l['precio']) ?></td>
        <td class="text-right"><?= money($l['total']) ?></td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>

  <!-- SECCIÓN 4: TOTALES -->
  <div class="totals-wrap">
    <div class="totals">
      <div class="totals-row"><span>Base imponible</span><span><?= money($factura['base_imponible']) ?></span></div>
      <div class="totals-row"><span>IVA (<?= $factura['porcentaje_iva'] ?>%)</span><span><?= money($factura['cuota_iva']) ?></span></div>
      <?php if ($tieneIrpf): ?>
      <div class="totals-row irpf"><span>Retención IRPF (<?= $factura['porcentaje_irpf'] ?>%)</span><span><?= $esRectificativa ? money($factura['cuota_irpf']) : '-' . money($factura['cuota_irpf']) ?></span></div>
      <?php endif; ?>
      <div class="totals-row grand"><span>TOTAL</span><span><?= money($factura['total']) ?></span></div>
      <?php if ($tieneIrpf): ?>
      <div class="totals-row" style="font-size:9pt;color:#888;border-top:1px dashed #eee;margin-top:5px;padding-top:8px">
        <span>Líquido a percibir</span><span><?= money($factura['liquido']) ?></span>
      </div>
      <?php endif; ?>
    </div>
  </div>

  <?php if ($esRectificativa && $original): ?>
  <!-- Detalle de la rectificación: original + diferencia = corregido -->
  <?php
    $origBase  = (float)$original['base_imponible'];
    $origIva   = (float)$original['cuota_iva'];
    $origIrpf  = (float)$original['cuota_irpf'];
    $origTotal = (float)$original['total'];
    $dBase     = (float)$factura['base_imponible'];
    $dIva      = (float)$factura['cuota_iva'];
    $dIrpf     = (float)$factura['cuota_irpf'];
    $dTotalR   = (float)$factura['total'];
  ?>
  <div style="margin:-35px 0 35px;font-size:9pt;">
    <table style="width:100%;max-width:430px;margin-left:auto;border-collapse:collapse;">
      <thead>
        <tr style="color:#888;text-transform:uppercase;font-size:7.5pt;letter-spacing:.5px;">
          <th style="text-align:left;padding:4px 6px;">Detalle</th>
          <th style="text-align:right;padding:4px 6px;">Original</th>
          <th style="text-align:right;padding:4px 6px;">Rectificación</th>
          <th style="text-align:right;padding:4px 6px;">Corregido</th>
        </tr>
      </thead>
      <tbody>
        <tr>
          <td style="padding:4px 6px;border-top:1px solid #eee;">Base imponible</td>
          <td style="text-align:right;padding:4px 6px;border-top:1px solid #eee;"><?= money($origBase) ?></td>
          <td style="text-align:right;padding:4px 6px;border-top:1px solid #eee;"><?= money($dBase) ?></td>
          <td style="text-align:right;padding:4px 6px;border-top:1px solid #eee;"><?= money($origBase + $dBase) ?></td>
        </tr>
        <tr>
          <td style="padding:4px 6px;">IVA</td>
          <td style="text-align:right;padding:4px 6px;"><?= money($origIva) ?></td>
          <td style="text-align:right;padding:4px 6px;"><?= money($dIva) ?></td>
          <td style="text-align:right;padding:4px 6px;"><?= money($origIva + $dIva) ?></td>
        </tr>
        <?php if ($origIrpf != 0 || $dIrpf != 0): ?>
        <tr>
          <td style="padding:4px 6px;">Retención IRPF</td>
          <td style="text-align:right;padding:4px 6px;"><?= money($origIrpf) ?></td>
          <td style="text-align:right;padding:4px 6px;"><?= money($dIrpf) ?></td>
          <td style="text-align:right;padding:4px 6px;"><?= money($origIrpf + $dIrpf) ?></td>
        </tr>
        <?php endif; ?>
        <tr style="font-weight:700;">
          <td style="padding:6px;border-top:2px solid #ddd;">TOTAL</td>
          <td style="text-align:right;padding:6px;border-top:2px solid #ddd;"><?= money($origTotal) ?></td>
          <td style="text-align:right;padding:6px;border-top:2px solid #ddd;"><?= money($dTotalR) ?></td>
          <td style="text-align:right;padding:6px;border-top:2px solid #ddd;"><?= money($origTotal + $dTotalR) ?></td>
        </tr>
      </tbody>
    </table>
  </div>
  <?php endif; ?>

  <!-- SECCIÓN 5: PIE (2 COLUMNAS con tabla) -->
  <table class="footer-table">
    <tr>
      <td>
        <h4>Datos de pago</h4>
        <p>
          <strong>Beneficiario:</strong> <?= e(getConfig('empresa_nombre', EMPRESA_NOMBRE)) ?><br>
          <strong>Banco:</strong> <?= e(getConfig('empresa_banco', EMPRESA_BANCO)) ?><br>
          <strong>IBAN:</strong> <?= e(getConfig('empresa_iban', EMPRESA_IBAN)) ?><br>
          <strong>Referencia:</strong> <?= $esBorrador ? 'Borrador sin numerar' : ($esProforma ? 'Proforma ' . e($factura['numero']) : ($esRectificativa && $original ? 'Rectificativa de ' . e($original['numero']) : 'Factura ' . e($factura['numero']))) ?>
        </p>
      </td>
      <td>
        <h4>Datos del emisor</h4>
        <p style="font-size:8.5pt">
          <strong><?= e(getConfig('empresa_sociedad', defined('EMPRESA_SOCIEDAD') ? EMPRESA_SOCIEDAD : '')) ?></strong><br>
          <?= e(getConfig('empresa_nombre', defined('EMPRESA_NOMBRE') ? EMPRESA_NOMBRE : '')) ?><br>
          CIF: <?= e(getConfig('empresa_cif', defined('EMPRESA_CIF') ? EMPRESA_CIF : '')) ?><br>
          <?= e(getConfig('empresa_dir1', defined('EMPRESA_DIR1') ? EMPRESA_DIR1 : '')) ?><br>
          <?= e(trim(getConfig('empresa_dir2', defined('EMPRESA_DIR2') ? EMPRESA_DIR2 : ''))) ?>
        </p>
      </td>
    </tr>
    <?php if ($legal = getConfig('invoice_legal', '')): ?>
    <tr><td colspan="2" style="padding-top:14px;font-size:7pt;color:#aaa;line-height:1.4;text-align:justify;"><?= e($legal) ?></td></tr>
    <?php endif; ?>
  </table>

  <!-- PIE DE PÁGINA: email y web -->
  <?php
    $emailEmisor = getConfig('empresa_email', defined('EMPRESA_EMAIL') ? EMPRESA_EMAIL : '');
    $webEmisor   = getConfig('empresa_web',  defined('EMPRESA_WEB')   ? EMPRESA_WEB   : '');
  ?>
  <?php if ($emailEmisor || $webEmisor): ?>
  <div class="invoice-footer">
    <?php if ($emailEmisor): ?>
      <span><i>✉</i> <?= e($emailEmisor) ?></span>
    <?php endif; ?>
    <?php if ($emailEmisor && $webEmisor): ?><span class="sep">|</span><?php endif; ?>
    <?php if ($webEmisor): ?>
      <span>🌐 <?= e($webEmisor) ?></span>
    <?php endif; ?>
  </div>
  <?php endif; ?>

</div><!-- /invoice -->
</body>
</html>
<?php
    exit;
}

// ── Vista normal ──────────────────────────────────────
$pageTitle = $esBorrador
    ? 'Borrador #' . $id
    : ($esProforma ? 'Proforma ' . $factura['numero']
       : ($esRectificativa ? 'Rectificativa ' . $factura['numero'] : 'Factura ' . $factura['numero']));
require_once __DIR__ . '/../includes/header.php';
?>

<div class="topbar">
  <h1>
    <i class="bi bi-receipt me-2"></i>
    <?php if ($esBorrador): ?>
      <span class="badge bg-secondary align-middle me-1" style="font-size:.55em">Borrador</span>
    <?php else: ?>
      <?= e($factura['numero']) ?>
      <?php if ($esProforma): ?>
        <span class="badge bg-info text-dark align-middle ms-1" style="font-size:.5em">Proforma</span>
      <?php elseif ($esRectificativa): ?>
        <span class="badge bg-warning text-dark align-middle ms-1" style="font-size:.5em">Rectificativa</span>
      <?php endif; ?>
      —
    <?php endif; ?>
    <?= e($factura['cliente_nombre']) ?>
  </h1>
  <div class="d-flex gap-2 flex-wrap">
    <?php if ($esProforma): ?>
      <?php if ($facturaDeProforma): ?>
      <a href="ver.php?id=<?= (int)$facturaDeProforma['id'] ?>" class="btn btn-sm btn-outline-primary">
        <i class="bi bi-receipt me-1"></i>
        <?= $facturaDeProforma['numero'] ? 'Ver factura ' . e($facturaDeProforma['numero']) : 'Ver borrador #' . (int)$facturaDeProforma['id'] ?>
      </a>
      <?php else: ?>
      <form method="post" class="d-inline" data-confirm="Se creará un borrador de factura con los datos de esta proforma. ¿Continuar?">
        <?= csrfField() ?>
        <input type="hidden" name="accion" value="convertir">
        <button type="submit" class="btn btn-sm btn-gold"><i class="bi bi-arrow-right-circle me-1"></i>Convertir en factura</button>
      </form>
      <a href="nueva.php?id=<?= $id ?>" class="btn btn-sm btn-outline-primary"><i class="bi bi-pencil me-1"></i>Editar proforma</a>
      <form method="post" class="d-inline" data-confirm="¿Eliminar esta proforma? No se puede deshacer.">
        <?= csrfField() ?>
        <input type="hidden" name="accion" value="eliminar_proforma">
        <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash me-1"></i>Eliminar</button>
      </form>
      <?php endif; ?>
    <?php elseif ($esBorrador): ?>
      <form method="post" class="d-inline" data-confirm="Al emitir se asignará el número definitivo y la factura ya no podrá modificarse. ¿Continuar?">
        <?= csrfField() ?>
        <input type="hidden" name="accion" value="emitir">
        <button type="submit" class="btn btn-sm btn-gold"><i class="bi bi-check-circle me-1"></i>Emitir factura</button>
      </form>
      <a href="nueva.php?id=<?= $id ?>" class="btn btn-sm btn-outline-primary"><i class="bi bi-pencil me-1"></i>Editar</a>
      <form method="post" class="d-inline" data-confirm="¿Eliminar este borrador? No se puede deshacer.">
        <?= csrfField() ?>
        <input type="hidden" name="accion" value="eliminar">
        <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash me-1"></i>Eliminar</button>
      </form>
    <?php elseif ($factura['estado'] === 'emitida'): ?>
      <form method="post" class="d-inline" data-confirm="¿Marcar esta factura como pagada?">
        <?= csrfField() ?>
        <input type="hidden" name="accion" value="pagada">
        <button type="submit" class="btn btn-sm btn-success"><i class="bi bi-check-circle me-1"></i>Marcar pagada</button>
      </form>
      <?php if (!$rectificativas): ?>
      <form method="post" class="d-inline" data-confirm="¿Anular esta factura? El número se conserva y dejará de contar en libros y modelos. Para corregir datos o importes, emite una rectificativa.">
        <?= csrfField() ?>
        <input type="hidden" name="accion" value="anular">
        <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-x-circle me-1"></i>Anular</button>
      </form>
      <?php endif; ?>
    <?php endif; ?>

    <?php if (!$esProforma && in_array($factura['estado'], ['emitida', 'pagada'], true)): ?>
      <a href="rectificar.php?id=<?= $id ?>" class="btn btn-sm btn-outline-warning">
        <i class="bi bi-arrow-counterclockwise me-1"></i>Rectificar
      </a>
    <?php endif; ?>

    <!-- Botón PDF que abre el modal -->
    <button type="button" class="btn btn-gold btn-sm" data-bs-toggle="modal" data-bs-target="#pdfModal">
      <i class="bi bi-printer me-1"></i><?= ($esBorrador || $esProforma) ? 'Vista previa' : 'Ver / Imprimir PDF' ?>
    </button>

    <a href="/facturas/" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Volver</a>
  </div>
</div>

<?php if ($esProforma): ?>
<div class="alert alert-info d-flex align-items-start gap-2 py-2" style="font-size:.85rem">
  <i class="bi bi-info-circle-fill mt-1"></i>
  <div>
    <strong>Documento no fiscal.</strong> No computa en libros ni modelos.
    <?php if ($facturaDeProforma): ?>
      Convertida en <a href="ver.php?id=<?= (int)$facturaDeProforma['id'] ?>"><?= $facturaDeProforma['numero'] ? e($facturaDeProforma['numero']) : 'borrador #' . (int)$facturaDeProforma['id'] ?></a>.
    <?php else: ?>
      Conviértela en factura cuando el cliente la acepte.
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>

<div class="row g-3">
  <div class="col-lg-8">
    <div class="card">
      <div class="card-header"><i class="bi bi-list-ul me-2"></i><?= $esProforma ? 'Líneas de la proforma' : 'Líneas de factura' ?></div>
      <div class="card-body p-0">
        <table class="table mb-0">
          <thead><tr><th>Cant.</th><th>Descripción</th><th class="text-end" style="white-space:nowrap">Precio</th><th class="text-end" style="white-space:nowrap">Total</th></tr></thead>
          <tbody>
            <?php foreach ($lineas as $l): ?>
            <tr>
              <td><?= number_format((float)$l['cantidad'], (float)$l['cantidad'] == floor((float)$l['cantidad']) ? 0 : 2, ',', '.') ?></td>
              <td><?= e($l['descripcion']) ?></td>
              <td class="text-end" style="white-space:nowrap"><?= money($l['precio']) ?></td>
              <td class="text-end fw-semibold" style="white-space:nowrap"><?= money($l['total']) ?></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <div class="card-footer">
        <div class="row justify-content-end">
          <div class="col-12 col-md-7">
            <table class="table table-sm text-end mb-0" style="white-space:nowrap">
              <tr><td class="text-muted">Base imponible</td><td class="fw-semibold"><?= money($factura['base_imponible']) ?></td></tr>
              <tr><td class="text-muted">IVA (<?= $factura['porcentaje_iva'] ?>%)</td><td><?= money($factura['cuota_iva']) ?></td></tr>
              <?php if ($tieneIrpf): ?>
              <tr class="text-danger"><td>Ret. IRPF (<?= $factura['porcentaje_irpf'] ?>%)</td><td><?= $esRectificativa ? money($factura['cuota_irpf']) : '-' . money($factura['cuota_irpf']) ?></td></tr>
              <?php endif; ?>
              <tr class="fw-bold fs-5"><td>TOTAL</td><td><?= money($factura['total']) ?></td></tr>
              <?php if ($tieneIrpf): ?>
              <tr><td class="text-muted small">Líquido a cobrar</td><td class="small"><?= money($factura['liquido']) ?></td></tr>
              <?php endif; ?>
            </table>
          </div>
        </div>
      </div>
    </div>
  </div>
  <div class="col-lg-4">
    <div class="card">
      <div class="card-header"><i class="bi bi-info-circle me-2"></i>Detalles</div>
      <div class="card-body">
        <dl class="row mb-0" style="font-size:.87rem">
          <dt class="col-5 text-muted">Número</dt>      <dd class="col-7 fw-semibold"><?= $esBorrador ? '<span class="text-muted">Sin numerar</span>' : e($factura['numero']) ?></dd>
          <dt class="col-5 text-muted">Fecha</dt>       <dd class="col-7"><?= date('d/m/Y', strtotime($factura['fecha'])) ?></dd>
          <?php if (!empty($factura['emitida_en'])): ?>
          <dt class="col-5 text-muted">Emitida</dt>     <dd class="col-7"><?= date('d/m/Y H:i', strtotime($factura['emitida_en'])) ?></dd>
          <?php endif; ?>
          <?php if ($factura['fecha_vencimiento']): ?>
          <dt class="col-5 text-muted">Vencimiento</dt> <dd class="col-7"><?= date('d/m/Y', strtotime($factura['fecha_vencimiento'])) ?></dd>
          <?php endif; ?>
          <dt class="col-5 text-muted">Trimestre</dt>   <dd class="col-7"><span class="badge-trim">T<?= $factura['trimestre'] ?></span></dd>
          <dt class="col-5 text-muted">Estado</dt>      <dd class="col-7">
            <?php if ($esProforma): ?>
            <span class="badge bg-info text-dark">Proforma</span>
            <?php else: ?>
            <?php $bs=['borrador'=>'secondary','emitida'=>'primary','pagada'=>'success','cancelada'=>'danger']; ?>
            <span class="badge bg-<?= $bs[$factura['estado']] ?>"><?= e($factura['estado']) ?></span>
            <?php if ($esRectificativa): ?>
            <span class="badge bg-warning text-dark">Rectificativa</span>
            <?php endif; ?>
            <?php endif; ?>
          </dd>
          <?php if ($esProforma && $facturaDeProforma): ?>
          <dt class="col-5 text-muted">Convertida en</dt>
          <dd class="col-7">
            <a href="ver.php?id=<?= (int)$facturaDeProforma['id'] ?>">
              <?= $facturaDeProforma['numero'] ? e($facturaDeProforma['numero']) : 'Borrador #' . (int)$facturaDeProforma['id'] ?>
            </a>
            <span class="text-muted small"><?= e($facturaDeProforma['estado']) ?></span>
          </dd>
          <?php endif; ?>
          <?php if ($esRectificativa && $original): ?>
          <dt class="col-5 text-muted">Rectifica a</dt>
          <dd class="col-7">
            <a href="ver.php?id=<?= $original['id'] ?>"><?= e($original['numero']) ?></a>
            <span class="text-muted small">(<?= date('d/m/Y', strtotime($original['fecha'])) ?>)</span>
          </dd>
          <?php if (!empty($factura['motivo_rectificacion'])): ?>
          <dt class="col-5 text-muted">Motivo</dt>     <dd class="col-7"><?= e($factura['motivo_rectificacion']) ?></dd>
          <?php endif; ?>
          <?php endif; ?>
          <?php if ($rectificativas): ?>
          <dt class="col-5 text-muted">Rectificada por</dt>
          <dd class="col-7">
            <?php foreach ($rectificativas as $r): ?>
            <a href="ver.php?id=<?= $r['id'] ?>" class="d-block">
              <?= e($r['numero']) ?>
              <span class="text-muted small"><?= date('d/m/Y', strtotime($r['fecha'])) ?> · <?= money($r['total']) ?></span>
            </a>
            <?php endforeach; ?>
          </dd>
          <?php endif; ?>
          <dt class="col-5 text-muted">Cliente</dt>     <dd class="col-7"><?= e($factura['cliente_nombre']) ?></dd>
          <?php if ($factura['cliente_nif']): ?>
          <dt class="col-5 text-muted">NIF/CIF</dt>     <dd class="col-7"><?= e($factura['cliente_nif']) ?></dd>
          <?php endif; ?>
          <?php if ($factura['notas']): ?>
          <dt class="col-5 text-muted">Notas</dt>       <dd class="col-7"><?= nl2br(e($factura['notas'])) ?></dd>
          <?php endif; ?>
        </dl>
      </div>
    </div>
  </div>
</div>

<!-- ═══ MODAL PDF ═══ -->
<div class="modal fade" id="pdfModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-xl modal-dialog-centered modal-fullscreen-md-down" style="height: 90vh;">
    <div class="modal-content h-100">
      <div class="modal-header bg-verde text-white py-2">
        <h5 class="modal-title" style="font-size: 1.1rem"><i class="bi bi-file-earmark-pdf me-2"></i><?= $esBorrador ? 'Vista previa del borrador' : ($esProforma ? 'Vista previa de la proforma' : 'Vista previa de factura') ?></h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body p-0 bg-secondary bg-opacity-10 overflow-hidden d-flex flex-column">
        <div class="p-2 border-bottom bg-white d-flex justify-content-between align-items-center no-print">
            <span class="small text-muted"><?= $esBorrador ? 'Borrador sin numerar' : ($esProforma ? 'Proforma: <strong>' . e($factura['numero']) . '</strong>' : 'Factura: <strong>' . e($factura['numero']) . '</strong>') ?></span>
            <button onclick="
                var f = document.getElementById('pdfFrame');
                f.contentDocument.title = '<?= e($esBorrador ? 'BORRADOR' : ($esProforma ? 'PROFORMA ' . $factura['numero'] : preg_replace('/^[A-Za-z]+/', '', $factura['numero']))) ?> - <?= e($factura['cliente_nombre']) ?>';
                f.contentWindow.print();
            " class="btn btn-sm btn-gold px-3 fw-bold">
                <i class="bi bi-printer me-1"></i> Imprimir / Guardar
            </button>
        </div>
        <iframe id="pdfFrame" src="ver.php?id=<?= $id ?>&pdf=1" class="flex-grow-1 border-0" style="width:100%"></iframe>
      </div>
      <div class="modal-footer py-1">
        <button type="button" class="btn btn-sm btn-outline-secondary px-3" data-bs-dismiss="modal">Cerrar</button>
      </div>
    </div>
  </div>
</div>

<style>
.modal-xl { max-width: 900px; }
#pdfFrame { height: 100%; min-height: 500px; }
</style>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
