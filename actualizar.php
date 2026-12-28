<?php
/**
 * Actualizador autónomo.
 *
 * A propósito NO carga includes/header.php: si una actualización deja la
 * cabecera rota, esta página debe seguir abriéndose para poder recuperar la
 * aplicación. Usa los mismos pasos reales que ajustes/update_process.php.
 */
session_start();
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/auth.php';
requireAdmin();
require_once __DIR__ . '/includes/updater.php';

// Fuerza una comprobación nueva (ignora la caché de 24 h).
if (($_GET['force_check'] ?? '') === '1') {
    setConfig('last_update_check', 0);
    unset($_SESSION['update_available'], $_SESSION['update_error'], $_SESSION['update_dismissed_version']);
    try { checkForUpdates(); } catch (Throwable $e) { error_log('[actualizar] ' . $e->getMessage()); }
    redirect('actualizar.php');
}

try {
    checkForUpdates();
} catch (Throwable $e) {
    error_log('[actualizar] checkForUpdates: ' . $e->getMessage());
}

$update      = $_SESSION['update_available'] ?? null;
$updateError = $_SESSION['update_error'] ?? null;
$currentVer  = defined('APP_VERSION') ? APP_VERSION : '—';
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= csrfToken() ?>">
<title>Actualización del sistema — Libro Contable</title>
<link rel="icon" type="image/x-icon" href="/assets/logoApp.ico">
<style>
  :root {
    --bg: #f4f6fb;
    --surface: #ffffff;
    --surface-2: #f8fafc;
    --border: #e2e8f0;
    --text: #0f172a;
    --muted: #64748b;
    --brand: #4338CA;
    --brand-soft: #eef2ff;
    --ok: #059669;
    --ok-soft: #ecfdf5;
    --warn: #b45309;
    --warn-soft: #fffbeb;
    --danger: #b91c1c;
    --danger-soft: #fef2f2;
    --shadow: 0 10px 40px rgba(15, 23, 42, .08);
  }
  @media (prefers-color-scheme: dark) {
    :root {
      --bg: #0b1020;
      --surface: #121a2e;
      --surface-2: #0f172a;
      --border: #23304a;
      --text: #e2e8f0;
      --muted: #94a3b8;
      --brand: #818cf8;
      --brand-soft: #1e1b4b;
      --ok: #34d399;
      --ok-soft: #052e2b;
      --warn: #fbbf24;
      --warn-soft: #2a1f05;
      --danger: #f87171;
      --danger-soft: #2a0f0f;
      --shadow: 0 10px 40px rgba(0, 0, 0, .45);
    }
  }
  * { box-sizing: border-box; }
  body {
    margin: 0; min-height: 100vh; background: var(--bg); color: var(--text);
    font-family: Inter, system-ui, -apple-system, "Segoe UI", sans-serif;
    display: flex; justify-content: center; padding: 2rem 1rem 3rem;
  }
  .wrap { width: 100%; max-width: 820px; }
  .top { display: flex; align-items: center; justify-content: space-between; gap: 1rem; margin-bottom: 1.5rem; flex-wrap: wrap; }
  .brand { display: flex; align-items: center; gap: .75rem; }
  .brand .logo {
    width: 44px; height: 44px; border-radius: 13px; background: linear-gradient(135deg, #4338CA, #6366F1);
    color: #fff; display: flex; align-items: center; justify-content: center; font-size: 1.3rem; font-weight: 800;
  }
  .brand h1 { font-size: 1.15rem; margin: 0; }
  .brand p { margin: .1rem 0 0; font-size: .78rem; color: var(--muted); }
  .back {
    color: var(--muted); text-decoration: none; font-size: .85rem; font-weight: 600;
    border: 1px solid var(--border); padding: .5rem .9rem; border-radius: 999px; background: var(--surface);
  }
  .back:hover { color: var(--brand); border-color: var(--brand); }
  .card {
    background: var(--surface); border: 1px solid var(--border); border-radius: 18px;
    box-shadow: var(--shadow); padding: 1.6rem; margin-bottom: 1rem;
  }
  .card h2 { margin: 0 0 .35rem; font-size: 1rem; }
  .card p.lead { margin: 0 0 1.1rem; color: var(--muted); font-size: .85rem; line-height: 1.55; }
  .vers {
    display: flex; align-items: center; gap: .75rem; flex-wrap: wrap;
    background: var(--surface-2); border: 1px solid var(--border); border-radius: 12px;
    padding: .85rem 1rem; font-weight: 700; font-size: .95rem; margin-bottom: 1rem;
  }
  .vers .arrow { color: var(--muted); font-weight: 400; }
  .vers .new { color: var(--brand); }
  .chip { display: inline-flex; align-items: center; gap: .35rem; border-radius: 999px; padding: .2rem .6rem; font-size: .72rem; font-weight: 700; }
  .chip.ok { background: var(--ok-soft); color: var(--ok); }
  .chip.warn { background: var(--warn-soft); color: var(--warn); }
  .chip.danger { background: var(--danger-soft); color: var(--danger); }
  .notes {
    background: var(--surface-2); border: 1px solid var(--border); border-radius: 12px;
    padding: .9rem 1rem; font-size: .84rem; line-height: 1.6; color: var(--text);
    max-height: 260px; overflow: auto; white-space: pre-wrap; margin-bottom: 1.1rem;
  }
  .notes:empty { display: none; }
  .warnbox {
    background: var(--warn-soft); border: 1px solid color-mix(in srgb, var(--warn) 35%, transparent);
    color: var(--text); border-radius: 12px; padding: .9rem 1rem; font-size: .82rem; line-height: 1.55; margin-bottom: 1rem;
  }
  .warnbox a { color: var(--warn); font-weight: 700; }
  label.check { display: flex; gap: .6rem; align-items: flex-start; font-size: .84rem; color: var(--text); cursor: pointer; margin-bottom: 1rem; }
  label.check input { margin-top: .2rem; width: 16px; height: 16px; accent-color: var(--brand); }
  .btn {
    appearance: none; border: 0; cursor: pointer; font: inherit; font-weight: 700; font-size: .92rem;
    padding: .8rem 1.2rem; border-radius: 12px; display: inline-flex; align-items: center; justify-content: center; gap: .5rem;
  }
  .btn.primary { background: linear-gradient(135deg, #4338CA, #6366F1); color: #fff; width: 100%; }
  .btn.primary:disabled { opacity: .5; cursor: not-allowed; }
  .btn.ghost { background: var(--surface); color: var(--text); border: 1px solid var(--border); }
  .btn.success { background: var(--ok); color: #fff; width: 100%; }
  .phases { list-style: none; padding: 0; margin: 0 0 1rem; }
  .phases li {
    display: flex; align-items: center; gap: .7rem; padding: .55rem .2rem;
    font-size: .88rem; color: var(--muted); border-bottom: 1px dashed var(--border);
  }
  .phases li:last-child { border-bottom: 0; }
  .phases .dot {
    width: 22px; height: 22px; border-radius: 50%; flex: none; display: flex; align-items: center; justify-content: center;
    border: 2px solid var(--border); font-size: .7rem; font-weight: 800; color: var(--muted); background: var(--surface);
  }
  .phases li.active { color: var(--text); font-weight: 600; }
  .phases li.active .dot { border-color: var(--brand); color: var(--brand); }
  .phases li.done { color: var(--text); }
  .phases li.done .dot { background: var(--ok); border-color: var(--ok); color: #fff; }
  .phases li.error { color: var(--danger); font-weight: 600; }
  .phases li.error .dot { background: var(--danger); border-color: var(--danger); color: #fff; }
  .bar { height: 10px; border-radius: 999px; background: var(--surface-2); border: 1px solid var(--border); overflow: hidden; margin-bottom: .4rem; }
  .bar span { display: block; height: 100%; width: 0; background: linear-gradient(90deg, #4338CA, #818cf8); transition: width .35s ease; }
  .pct { font-size: .74rem; color: var(--muted); text-align: right; margin-bottom: 1rem; }
  .msg { border-radius: 12px; padding: .9rem 1rem; font-size: .85rem; line-height: 1.55; margin-bottom: 1rem; }
  .msg.error { background: var(--danger-soft); border: 1px solid color-mix(in srgb, var(--danger) 35%, transparent); color: var(--text); }
  .msg.ok { background: var(--ok-soft); border: 1px solid color-mix(in srgb, var(--ok) 35%, transparent); color: var(--text); }
  .msg code, .detail code { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: .78rem; }
  .detail { background: var(--surface-2); border: 1px solid var(--border); border-radius: 12px; padding: .8rem 1rem; font-size: .78rem; color: var(--muted); margin-top: .6rem; max-height: 220px; overflow: auto; }
  .detail pre { margin: 0; white-space: pre-wrap; word-break: break-word; }
  .hidden { display: none !important; }
  .actions { display: flex; gap: .6rem; flex-wrap: wrap; margin-top: .9rem; }
  .toggle { background: none; border: 0; color: var(--muted); font-size: .76rem; cursor: pointer; text-decoration: underline; padding: 0; }
</style>
</head>
<body>
<div class="wrap">

  <div class="top">
    <div class="brand">
      <div class="logo">LC</div>
      <div>
        <h1>Actualización del sistema</h1>
        <p>Versión instalada: <strong>v<?= e($currentVer) ?></strong></p>
      </div>
    </div>
    <a class="back" href="/index.php">← Volver a la aplicación</a>
  </div>

<?php if ($update): ?>
  <div class="card">
    <h2>Nueva versión disponible</h2>
    <p class="lead">Revisa los cambios y actualiza. El proceso hace una copia de seguridad de la base de datos y de los archivos que va a sustituir; si algo falla, se restauran los archivos anteriores.</p>

    <div class="vers">
      <span>v<?= e($currentVer) ?></span>
      <span class="arrow">→</span>
      <span class="new"><?= e($update['version']) ?></span>
      <span class="chip ok">Disponible</span>
    </div>

    <div class="notes"><?= e(trim((string)($update['notes'] ?? ''))) !== '' ? nl2br(e($update['notes'])) : 'Esta versión no incluye notas de cambios.' ?></div>

    <div class="warnbox">
      <strong>Antes de empezar:</strong> se guardará una copia de la base de datos en <code>backups/</code>.
      Si quieres una copia manual adicional, <a href="/libros/exportar.php?backup=1">descarga el backup SQL</a>.
    </div>

    <label class="check">
      <input type="checkbox" id="checkTerms">
      <span>Entiendo que es un proceso crítico y que ya tengo una copia de seguridad.</span>
    </label>

    <button class="btn primary" id="btnUpdate" disabled>COMENZAR ACTUALIZACIÓN</button>
  </div>
<?php else: ?>
  <div class="card">
    <h2>El sistema está al día</h2>
    <p class="lead">No hay versiones nuevas en GitHub para la versión instalada (v<?= e($currentVer) ?>).</p>
    <?php if ($updateError): ?>
      <div class="msg error"><strong>Última comprobación:</strong> <?= e($updateError) ?></div>
    <?php endif; ?>
    <a class="btn ghost" href="/actualizar.php?force_check=1">Buscar de nuevo ahora</a>
  </div>
<?php endif; ?>

  <!-- Proceso -->
  <div class="card hidden" id="panelProcess">
    <h2 id="procTitle">Actualizando…</h2>
    <ul class="phases" id="phases">
      <li data-step="backup"><span class="dot">1</span> Copia de seguridad de la base de datos</li>
      <li data-step="download"><span class="dot">2</span> Descarga de la nueva versión</li>
      <li data-step="prepare"><span class="dot">3</span> Extracción y verificación del paquete</li>
      <li data-step="install"><span class="dot">4</span> Sustitución de archivos y migraciones</li>
      <li data-step="finalize"><span class="dot">5</span> Verificación final y limpieza</li>
    </ul>
    <div class="bar"><span id="barFill"></span></div>
    <div class="pct" id="pctText">0 %</div>

    <div class="msg ok hidden" id="okMsg"></div>
    <div class="msg error hidden" id="errMsg"></div>

    <div id="detailBox" class="hidden">
      <button class="toggle" type="button" id="toggleDetail">Ocultar detalles técnicos</button>
      <div class="detail" id="detailContent"><pre></pre></div>
    </div>

    <div class="actions hidden" id="actionsBox">
      <button class="btn success" id="btnFinish" type="button">FINALIZAR Y VOLVER</button>
      <button class="btn ghost" id="btnRetry" type="button">Reintentar desde el paso que falló</button>
    </div>
  </div>

</div>

<script>
(function () {
  const STEPS = [
    { id: 'backup',   label: 'Copia de seguridad de la base de datos' },
    { id: 'download', label: 'Descarga de la nueva versión' },
    { id: 'prepare',  label: 'Extracción y verificación del paquete' },
    { id: 'install',  label: 'Sustitución de archivos y migraciones' },
    { id: 'finalize', label: 'Verificación final y limpieza' }
  ];

  const $ = (id) => document.getElementById(id);
  const panel    = $('panelProcess');
  const list     = $('phases');
  const fill     = $('barFill');
  const pctText  = $('pctText');
  const okMsg    = $('okMsg');
  const errMsg   = $('errMsg');
  const actBox   = $('actionsBox');
  const btnRetry = $('btnRetry');
  const btnFinish= $('btnFinish');
  const detailBox= $('detailBox');
  const detailPre= document.querySelector('#detailContent pre');
  const toggle   = $('toggleDetail');

  let failedIndex = -1;
  let lastPayload = null;

  function setPhase(i, state) {
    const li = list.querySelector('[data-step="' + STEPS[i].id + '"]');
    if (!li) return;
    li.classList.remove('active', 'done', 'error');
    if (state) li.classList.add(state);
    if (state === 'done') li.querySelector('.dot').textContent = '✓';
    else if (state === 'error') li.querySelector('.dot').textContent = '!';
    else li.querySelector('.dot').textContent = String(i + 1);
  }

  function progress(i) {
    const pct = Math.round((i / STEPS.length) * 100);
    fill.style.width = pct + '%';
    pctText.textContent = pct + ' %';
  }

  function showDetail(title, text) {
    detailBox.classList.remove('hidden');
    detailPre.textContent = (title ? title + '\n\n' : '') + (text || '');
  }

  toggle.addEventListener('click', function () {
    const d = $('detailContent');
    const hidden = d.classList.toggle('hidden');
    toggle.textContent = hidden ? 'Ver detalles técnicos' : 'Ocultar detalles técnicos';
  });

  function renderInstall(data) {
    const lines = [];
    if (data.files) {
      lines.push('Archivos copiados: ' + data.files.copied + (data.files.failed ? ' · fallos: ' + data.files.failed : ''));
      if (data.files.failed_list && data.files.failed_list.length) {
        lines.push('No se pudieron copiar:\n  ' + data.files.failed_list.join('\n  '));
      }
    }
    if (data.migrations) {
      const m = data.migrations;
      if (m.applied && m.applied.length) lines.push('Migraciones aplicadas:\n  ' + m.applied.join('\n  '));
      if (m.skipped && m.skipped.length) lines.push('Migraciones ya aplicadas: ' + m.skipped.length);
      if (m.errors && m.errors.length) lines.push('ERRORES de migración:\n  ' + m.errors.join('\n  '));
    }
    if (data.smoke) {
      lines.push('Comprobación posterior: ' + (data.smoke.ok ? 'correcta' : 'FALLÓ') +
                 (data.smoke.http ? ' (HTTP ' + data.smoke.http + ')' : ''));
      if (data.smoke.error) lines.push('Detalle: ' + data.smoke.error);
    }
    if (lines.length) showDetail('Resultado del paso de instalación', lines.join('\n'));
    return lines;
  }

  async function runFrom(startIndex) {
    panel.classList.remove('hidden');
    okMsg.classList.add('hidden');
    errMsg.classList.add('hidden');
    actBox.classList.add('hidden');
    btnRetry.classList.add('hidden');
    failedIndex = -1;
    lastPayload = null;

    for (let i = 0; i < STEPS.length; i++) setPhase(i, null);

    try {
      for (let i = startIndex; i < STEPS.length; i++) {
        setPhase(i, 'active');
        progress(i);

        const res = await fetch('/ajustes/update_process.php?step=' + STEPS[i].id, {
          cache: 'no-store',
          headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        });

        let data;
        try {
          data = await res.json();
        } catch (e) {
          throw new Error('El servidor no devolvió JSON válido en el paso «' + STEPS[i].label + '» (HTTP ' + res.status + ').');
        }

        if (!data.ok) {
          failedIndex = i;
          setPhase(i, 'error');
          throw new Error(data.error || ('Fallo en el paso «' + STEPS[i].label + '».'));
        }

        if (STEPS[i].id === 'install') {
          lastPayload = data;
          renderInstall(data);
        }

        if (STEPS[i].id === 'finalize' && data.version) {
          okMsg.textContent = 'Actualización completada. Versión instalada: ' + data.version + '.';
        }

        setPhase(i, 'done');
        progress(i + 1);
      }

      okMsg.classList.remove('hidden');
      if (!okMsg.textContent) okMsg.textContent = 'Actualización completada.';
      btnFinish.classList.remove('hidden');
      actBox.classList.remove('hidden');
      $('procTitle').textContent = 'Actualización completada';

    } catch (err) {
      errMsg.textContent = err.message || 'Se ha producido un error inesperado.';
      errMsg.classList.remove('hidden');
      $('procTitle').textContent = 'La actualización no terminó';
      btnRetry.classList.remove('hidden');
      actBox.classList.remove('hidden');
    }
  }

  const check = document.getElementById('checkTerms');
  const btn   = document.getElementById('btnUpdate');
  if (check && btn) {
    check.addEventListener('change', function () { btn.disabled = !this.checked; });
    btn.addEventListener('click', function () { runFrom(0); });
  }

  if (btnRetry) {
    btnRetry.addEventListener('click', function () {
      runFrom(failedIndex >= 0 ? failedIndex : 0);
    });
  }
  if (btnFinish) {
    btnFinish.addEventListener('click', function () { location.href = '/index.php'; });
  }
})();
</script>
</body>
</html>
