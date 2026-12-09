<?php
if (session_status() === PHP_SESSION_NONE) session_start();

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/ia.php';

requireAdmin();

$config = iaConfig();
$error = '';

// ── Acciones AJAX ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $accion = post('accion');

    if ($accion === 'probar' || $accion === 'modelos') {
        csrfVerify(true);
        header('Content-Type: application/json; charset=utf-8');

        $configTemporal = $config;
        if (post('url_base') !== '') {
            $configTemporal['url_base'] = rtrim(post('url_base'), '/');
        }
        if (post('modelo') !== '') {
            $configTemporal['modelo'] = post('modelo');
        }
        if (post('api_key') !== '') {
            $configTemporal['api_key'] = post('api_key');
        }
        if (post('borrar_key') === '1') {
            $configTemporal['api_key'] = '';
        }

        if ($accion === 'probar') {
            echo json_encode(iaProbarConexion($configTemporal), JSON_UNESCAPED_UNICODE);
        } else {
            echo json_encode(iaListarModelos($configTemporal), JSON_UNESCAPED_UNICODE);
        }
        exit;
    }

    if ($accion === 'guardar') {
        csrfVerify();

        $apiKey = null;
        if (post('borrar_key') === '1') {
            $apiKey = '';
        } elseif (post('api_key') !== '') {
            $apiKey = post('api_key');
        }

        try {
            iaGuardarConfig([
                'url_base'         => post('url_base', IA_URL_POR_DEFECTO),
                'modelo'           => post('modelo', IA_MODELO_POR_DEFECTO),
                'umbral_confianza' => post('umbral_confianza', '0.60'),
                'activo'           => post('activo') === '1',
            ], $apiKey);
            flash('Configuración de escaneo guardada.');
            redirect('/ajustes/ia.php');
        } catch (Throwable $e) {
            $error = 'No se pudo guardar la API key: ' . $e->getMessage();
            $config = iaConfig();
        }
    }
}

$config = iaConfig();
$publica = iaConfigPublica($config);

$pageTitle = 'Escaneo con IA';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="topbar">
  <h1><i class="bi bi-camera me-2"></i>Escaneo con IA</h1>
  <a href="/compras/nueva.php?escanear=1" class="btn btn-sm btn-gold">
    <i class="bi bi-camera me-1"></i>Probar escaneo
  </a>
</div>

<?= showFlash() ?>

<?php if (!empty($error)): ?>
<div class="alert alert-danger"><?= e($error) ?></div>
<?php endif; ?>

<div class="row g-3" style="max-width:900px">
  <div class="col-lg-7">
    <div class="card">
      <div class="card-header"><i class="bi bi-sliders me-2"></i>Configuración de Ollama</div>
      <div class="card-body p-4">
        <form method="post" id="formIA">
          <?= csrfField() ?>
          <input type="hidden" name="accion" value="guardar">

          <div class="form-check form-switch mb-3">
            <input class="form-check-input" type="checkbox" role="switch" id="iaActivo" name="activo" value="1"
                   <?= $publica['activo'] ? 'checked' : '' ?>>
            <label class="form-check-label" for="iaActivo">
              Escaneo de facturas con IA activado
            </label>
          </div>

          <div class="mb-3">
            <label class="form-label">URL base de Ollama</label>
            <input type="url" name="url_base" id="iaUrl" class="form-control"
                   value="<?= e($publica['url_base']) ?>" placeholder="https://ollama.com/api">
            <div class="form-text">Para Ollama Cloud: <code>https://ollama.com/api</code>.</div>
          </div>

          <div class="mb-3">
            <label class="form-label d-flex justify-content-between align-items-center">
              <span>Modelo con visión</span>
              <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" id="btnModelos">
                <i class="bi bi-arrow-repeat me-1"></i>Recargar modelos
              </button>
            </label>
            <input type="text" name="modelo" id="iaModelo" class="form-control"
                   list="iaModelosLista" value="<?= e($publica['modelo']) ?>">
            <datalist id="iaModelosLista">
              <option value="<?= e($publica['modelo']) ?>"></option>
            </datalist>
            <div class="form-text" id="modelosInfo">Pulsa “Recargar modelos” para ver los modelos con visión de tu cuenta.</div>
          </div>

          <div class="mb-3">
            <label class="form-label">API key de Ollama</label>
            <div class="input-group">
              <input type="password" name="api_key" id="iaApiKey" class="form-control"
                     autocomplete="new-password"
                     placeholder="<?= $publica['api_key_configurada'] ? e($publica['api_key_mascara']) : 'Introduce la API key' ?>">
              <button type="button" class="btn btn-outline-secondary" id="btnVerKey" title="Mostrar u ocultar">
                <i class="bi bi-eye"></i>
              </button>
            </div>
            <div class="form-text">
              <?php if ($publica['api_key_configurada']): ?>
                Ya hay una key guardada (<?= e($publica['api_key_mascara']) ?>). Déjalo vacío para conservarla.
              <?php else: ?>
                La key se guarda cifrada en el servidor y nunca se envía al navegador.
              <?php endif; ?>
            </div>
            <?php if ($publica['api_key_configurada']): ?>
            <div class="form-check mt-2">
              <input class="form-check-input" type="checkbox" name="borrar_key" value="1" id="iaBorrarKey">
              <label class="form-check-label text-danger" for="iaBorrarKey" style="font-size:.85rem">
                Borrar la API key guardada
              </label>
            </div>
            <?php endif; ?>
          </div>

          <div class="row g-3 align-items-end">
            <div class="col-sm-5">
              <label class="form-label">Confianza mínima</label>
              <input type="number" name="umbral_confianza" class="form-control" min="0" max="1" step="0.05"
                     value="<?= number_format($publica['umbral_confianza'], 2, '.', '') ?>">
              <div class="form-text">Solo informativo: el formulario siempre se revisa.</div>
            </div>
            <div class="col-sm-7 text-end">
              <button type="button" class="btn btn-outline-secondary" id="btnProbar">
                <span class="spinner-border spinner-border-sm d-none me-1" id="spinnerProbar"></span>
                <i class="bi bi-plug me-1" id="iconProbar"></i>Probar conexión
              </button>
              <button type="submit" class="btn btn-gold px-4">
                <i class="bi bi-check-lg me-1"></i>Guardar
              </button>
            </div>
          </div>

          <div id="resultadoPrueba" class="mt-3"></div>
        </form>
      </div>
    </div>
  </div>

  <div class="col-lg-5">
    <div class="card mb-3">
      <div class="card-header"><i class="bi bi-info-circle me-2"></i>Estado</div>
      <div class="card-body" style="font-size:.9rem">
        <div class="d-flex justify-content-between mb-2">
          <span class="text-muted">Escaneo</span>
          <span class="badge <?= $publica['activo'] ? 'bg-success' : 'bg-secondary' ?>">
            <?= $publica['activo'] ? 'Activado' : 'Desactivado' ?>
          </span>
        </div>
        <div class="d-flex justify-content-between mb-2">
          <span class="text-muted">API key</span>
          <span class="badge <?= $publica['api_key_configurada'] ? 'bg-success' : 'bg-warning text-dark' ?>">
            <?= $publica['api_key_configurada'] ? 'Configurada' : 'Sin configurar' ?>
          </span>
        </div>
        <div class="d-flex justify-content-between">
          <span class="text-muted">Modelo</span>
          <span class="text-end" style="max-width:65%;word-break:break-all"><?= e($publica['modelo']) ?></span>
        </div>
      </div>
    </div>

    <div class="card">
      <div class="card-header"><i class="bi bi-shield-lock me-2"></i>Privacidad y uso</div>
      <div class="card-body" style="font-size:.85rem;color:var(--text-2)">
        <p class="mb-2">
          La foto o el PDF se envía a <strong>Ollama Cloud</strong> con la cuenta del cliente.
          <strong>No se guarda el documento</strong> en el servidor: solo se leen los datos y se
          descartan al terminar la petición.
        </p>
        <p class="mb-2">
          La imagen se comprime en el móvil antes de subirse, lo que elimina los metadatos
          EXIF (GPS, dispositivo).
        </p>
        <p class="mb-0">
          Límite: <?= IA_MAX_ANALISIS_HORA ?> análisis por usuario y hora. Cada análisis consume
          saldo de tu cuenta de Ollama.
        </p>
      </div>
    </div>
  </div>
</div>

<script>
(function () {
    const form = document.getElementById('formIA');
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const resultado = document.getElementById('resultadoPrueba');
    const btnProbar = document.getElementById('btnProbar');
    const spinner = document.getElementById('spinnerProbar');
    const icon = document.getElementById('iconProbar');
    const btnModelos = document.getElementById('btnModelos');
    const modelosInfo = document.getElementById('modelosInfo');
    const lista = document.getElementById('iaModelosLista');

    function mostrar(tipo, mensaje) {
        resultado.innerHTML = '<div class="alert alert-' + tipo + ' py-2 mb-0" style="font-size:.85rem">' + mensaje + '</div>';
    }

    function datosFormulario(accion) {
        const datos = new URLSearchParams();
        datos.set('accion', accion);
        datos.set('csrf_token', csrf);
        datos.set('url_base', document.getElementById('iaUrl').value);
        datos.set('modelo', document.getElementById('iaModelo').value);
        datos.set('api_key', document.getElementById('iaApiKey').value);
        const borrar = document.getElementById('iaBorrarKey');
        if (borrar && borrar.checked) datos.set('borrar_key', '1');
        return datos;
    }

    btnProbar.addEventListener('click', async function () {
        btnProbar.disabled = true;
        spinner.classList.remove('d-none');
        icon.classList.add('d-none');
        mostrar('info', 'Probando conexión con Ollama…');
        try {
            const resp = await fetch(location.href, {
                method: 'POST',
                body: datosFormulario('probar')
            });
            const data = await resp.json();
            if (data.ok) {
                mostrar('success', '<i class="bi bi-check-circle me-1"></i>' + data.mensaje +
                    (data.latencia_ms ? ' (' + data.latencia_ms + ' ms)' : ''));
            } else {
                mostrar('danger', '<i class="bi bi-exclamation-triangle me-1"></i>' + (data.mensaje || 'No se pudo conectar.'));
            }
        } catch (e) {
            mostrar('danger', 'Error de conexión al probar Ollama.');
        }
        btnProbar.disabled = false;
        spinner.classList.add('d-none');
        icon.classList.remove('d-none');
    });

    btnModelos.addEventListener('click', async function () {
        btnModelos.disabled = true;
        modelosInfo.textContent = 'Cargando modelos…';
        try {
            const resp = await fetch(location.href, {
                method: 'POST',
                body: datosFormulario('modelos')
            });
            const data = await resp.json();
            if (data.ok && Array.isArray(data.modelos)) {
                lista.innerHTML = '';
                data.modelos.forEach(function (m) {
                    const opt = document.createElement('option');
                    opt.value = m.nombre;
                    lista.appendChild(opt);
                });
                modelosInfo.textContent = data.modelos.length + ' modelos con visión disponibles.';
            } else {
                modelosInfo.textContent = data.error || 'No se pudieron cargar los modelos.';
            }
        } catch (e) {
            modelosInfo.textContent = 'Error de conexión al cargar modelos.';
        }
        btnModelos.disabled = false;
    });

    document.getElementById('btnVerKey').addEventListener('click', function () {
        const input = document.getElementById('iaApiKey');
        const ver = input.type === 'password';
        input.type = ver ? 'text' : 'password';
        this.querySelector('i').className = ver ? 'bi bi-eye-slash' : 'bi bi-eye';
    });
})();
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
