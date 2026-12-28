<?php
/**
 * Manejador global de errores fatales.
 *
 * Objetivo: que un error de PHP nunca deje la aplicación en blanco. Cuando
 * ocurre un fatal (función inexistente, parse error, excepción no capturada),
 * se muestra una tarjeta con la causa, el archivo y la línea, se registra en
 * el log del servidor y se ofrece un enlace al actualizador autónomo, que
 * funciona aunque la cabecera de la app esté rota.
 *
 * En peticiones AJAX/JSON devuelve JSON en lugar de HTML para que el
 * frontend pueda mostrar el mensaje en vez de "Unexpected token".
 *
 * Se instala desde includes/functions.php. Para desactivarlo en un script
 * concreto, definir CONTABLE_NO_ERROR_HANDLER antes de incluir functions.php.
 */

function contableErrorEsPeticionApi(): bool
{
    if (PHP_SAPI === 'cli') {
        return false;
    }

    $script = $_SERVER['SCRIPT_NAME'] ?? '';
    if (str_ends_with($script, '_process.php') || str_contains($script, 'update_process.php')) {
        return true;
    }

    if (strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest') {
        return true;
    }

    $accept = strtolower($_SERVER['HTTP_ACCEPT'] ?? '');
    return $accept !== '' && str_contains($accept, 'application/json') && !str_contains($accept, 'text/html');
}

/**
 * Extrae un mensaje legible y una ubicación de un fatal de PHP.
 */
function contableErrorDescribir(array $err): array
{
    $mensaje = trim((string)($err['message'] ?? ''));
    if ($mensaje === '') {
        $mensaje = 'La aplicación ha fallado por un error interno.';
    }
    return [
        'mensaje'  => $mensaje,
        'archivo'  => $err['file'] ?? null,
        'linea'    => isset($err['line']) ? (int)$err['line'] : null,
    ];
}

function contableErrorHtml(string $mensaje, ?string $archivo, ?int $linea): string
{
    $h = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $ubicacion = $archivo !== null && $archivo !== ''
        ? $archivo . ($linea !== null ? ':' . $linea : '')
        : '';

    $detalle = $ubicacion !== ''
        ? '<div style="font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:.8rem;'
          . 'background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:.75rem 1rem;'
          . 'margin:0 0 1rem;word-break:break-all;color:#334155">' . $h($ubicacion) . '</div>'
        : '';

    return <<<HTML
<div data-contable-error="1" role="alert" style="position:relative;z-index:2147483000;max-width:760px;margin:2rem auto;padding:1.5rem;border:1px solid #fecaca;border-radius:16px;background:#fff;box-shadow:0 12px 40px rgba(15,23,42,.15);font-family:Inter,system-ui,-apple-system,sans-serif;color:#0f172a;text-align:left">
  <div style="display:flex;align-items:center;gap:.75rem;margin-bottom:.75rem">
    <span style="width:42px;height:42px;border-radius:12px;background:#fee2e2;color:#b91c1c;display:flex;align-items:center;justify-content:center;font-size:1.4rem;flex:none">!</span>
    <div>
      <div style="font-weight:800;font-size:1.05rem;color:#b91c1c">La aplicación ha encontrado un error</div>
      <div style="font-size:.82rem;color:#64748b">El fallo se ha registrado en el log del servidor.</div>
    </div>
  </div>
  {$detalle}
  <p style="margin:0 0 1.25rem;font-size:.92rem;line-height:1.55;color:#1e293b">
    <strong>Causa:</strong> {$h($mensaje)}
  </p>
  <p style="margin:0 0 1.25rem;font-size:.82rem;line-height:1.55;color:#64748b">
    Si el error aparece en todas las páginas, lo más rápido es abrir el actualizador
    autónomo: funciona aunque el menú de la aplicación esté roto.
  </p>
  <div style="display:flex;flex-wrap:wrap;gap:.5rem">
    <a href="/actualizar.php" style="background:#4338CA;color:#fff;text-decoration:none;padding:.6rem 1.1rem;border-radius:10px;font-weight:700;font-size:.88rem">Abrir actualizador</a>
    <a href="javascript:location.reload()" style="background:#fff;color:#312E81;border:1px solid #c7d2fe;text-decoration:none;padding:.6rem 1.1rem;border-radius:10px;font-weight:700;font-size:.88rem">Recargar</a>
    <a href="/index.php" style="background:#fff;color:#475569;border:1px solid #cbd5e1;text-decoration:none;padding:.6rem 1.1rem;border-radius:10px;font-weight:700;font-size:.88rem">Ir al inicio</a>
  </div>
</div>
HTML;
}

function contableRenderizarErrorFatal(string $mensaje, ?string $archivo = null, ?int $linea = null): void
{
    static $yaRenderizado = false;
    if ($yaRenderizado) {
        return;
    }
    $yaRenderizado = true;

    $ubicacion = $archivo !== null && $archivo !== ''
        ? $archivo . ($linea !== null ? ':' . $linea : '')
        : '';
    error_log('[contable] Error fatal: ' . $mensaje . ($ubicacion !== '' ? ' en ' . $ubicacion : ''));

    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "Error fatal: {$mensaje}" . ($ubicacion !== '' ? " ({$ubicacion})" : '') . PHP_EOL);
        return;
    }

    if (contableErrorEsPeticionApi()) {
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode([
            'ok'      => false,
            'error'   => $mensaje,
            'archivo' => $archivo,
            'linea'   => $linea,
        ], JSON_UNESCAPED_UNICODE);
        return;
    }

    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/html; charset=utf-8');
    }
    echo contableErrorHtml($mensaje, $archivo, $linea);
}

function contableInstalarManejadorErrores(): void
{
    static $instalado = false;
    if ($instalado || defined('CONTABLE_NO_ERROR_HANDLER')) {
        return;
    }
    $instalado = true;

    set_exception_handler(static function (Throwable $e): void {
        contableRenderizarErrorFatal(
            $e->getMessage(),
            $e->getFile(),
            $e->getLine()
        );
    });

    register_shutdown_function(static function (): void {
        $err = error_get_last();
        if (!is_array($err)) {
            return;
        }
        $fatales = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR];
        if (!in_array((int)$err['type'], $fatales, true)) {
            return;
        }
        $desc = contableErrorDescribir($err);
        contableRenderizarErrorFatal($desc['mensaje'], $desc['archivo'], $desc['linea']);
    });
}
