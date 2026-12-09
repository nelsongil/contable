<?php
/**
 * Analiza una foto o PDF de factura de compra con IA.
 *
 * No guarda el documento ni la factura: solo devuelve los datos extraídos
 * para que el formulario de compras los muestre y el usuario los confirme.
 */

require_once __DIR__ . '/../includes/functions.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json; charset=utf-8');

function respuestaJson(array $cuerpo, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($cuerpo, JSON_UNESCAPED_UNICODE);
    exit;
}

if (empty($_SESSION['usuario_id'])) {
    respuestaJson([
        'ok'    => false,
        'error' => 'La sesión ha caducado. Vuelve a iniciar sesión.',
    ], 401);
}

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/ia.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    respuestaJson(['ok' => false, 'error' => 'Método no permitido.'], 405);
}

csrfVerify(true);

if (!iaRateLimitPermitido(currentUserId())) {
    respuestaJson([
        'ok'    => false,
        'error' => 'Has alcanzado el límite de ' . IA_MAX_ANALISIS_HORA . ' análisis por hora. Inténtalo más tarde.',
    ], 429);
}

$archivo = $_FILES['documento'] ?? null;
if (!is_array($archivo)) {
    respuestaJson(['ok' => false, 'error' => 'No se ha recibido ningún documento.'], 400);
}

$errorSubida = (int) ($archivo['error'] ?? UPLOAD_ERR_NO_FILE);
if ($errorSubida !== UPLOAD_ERR_OK) {
    $mensajes = [
        UPLOAD_ERR_INI_SIZE   => 'El archivo supera el tamaño permitido por el servidor.',
        UPLOAD_ERR_FORM_SIZE  => 'El archivo es demasiado grande.',
        UPLOAD_ERR_PARTIAL    => 'La subida se interrumpió. Inténtalo de nuevo.',
        UPLOAD_ERR_NO_FILE    => 'No se ha seleccionado ningún archivo.',
        UPLOAD_ERR_NO_TMP_DIR => 'El servidor no tiene directorio temporal.',
        UPLOAD_ERR_CANT_WRITE => 'No se pudo escribir el archivo en el servidor.',
    ];
    respuestaJson(['ok' => false, 'error' => $mensajes[$errorSubida] ?? 'No se pudo subir el archivo.'], 400);
}

$tmp    = (string) ($archivo['tmp_name'] ?? '');
$tamano = (int) ($archivo['size'] ?? 0);

if ($tmp === '' || !is_file($tmp) || $tamano <= 0) {
    respuestaJson(['ok' => false, 'error' => 'El archivo recibido no es válido.'], 400);
}
if ($tamano > IA_MAX_BYTES) {
    respuestaJson(['ok' => false, 'error' => 'El archivo supera los 10 MB permitidos.'], 413);
}

$mime = '';
if (class_exists('finfo')) {
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string) $finfo->file($tmp);
} elseif (function_exists('mime_content_type')) {
    $mime = (string) mime_content_type($tmp);
}

$permitidos = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];
if (!in_array($mime, $permitidos, true)) {
    respuestaJson([
        'ok'    => false,
        'error' => 'Formato no permitido. Usa JPG, PNG, WEBP o PDF.',
    ], 415);
}

$binario = file_get_contents($tmp);
if (!is_string($binario) || $binario === '') {
    respuestaJson(['ok' => false, 'error' => 'No se pudo leer el archivo.'], 400);
}

if ($mime === 'application/pdf') {
    $jpeg = iaPdfAJpeg($binario);
    if ($jpeg === null) {
        respuestaJson([
            'ok'    => false,
            'error' => 'Este servidor no puede convertir PDF. Envía una foto o convierte el PDF a imagen en el navegador.',
        ], 415);
    }
    $binario = $jpeg;
    $mime = 'image/jpeg';
}

$preparada = iaPrepararImagen($binario, $mime);
$imagenB64 = base64_encode($preparada['binario']);
unset($binario);

$config = iaConfig();
$usuarioId = currentUserId();

if (!$config['activo']) {
    respuestaJson([
        'ok'    => false,
        'error' => 'El escaneo con IA está desactivado. Actívalo en Ajustes → Escaneo con IA.',
    ], 503);
}

if (!iaEstaConfigurada($config)) {
    respuestaJson([
        'ok'    => false,
        'error' => 'La IA no está configurada. Añade la API key de Ollama en Ajustes → Escaneo con IA.',
    ], 503);
}

@set_time_limit(90);

$resultado = iaAnalizarFactura($imagenB64, $config);

if (!$resultado['ok']) {
    iaRegistrarUso(
        $usuarioId,
        (string) $config['modelo'],
        (int) ($resultado['latencia_ms'] ?? 0),
        null,
        null,
        'error'
    );

    $status = (int) ($resultado['status'] ?? 502);
    if ($status === 422) {
        $codigo = 422;
    } elseif ($status === 504) {
        $codigo = 504;
    } else {
        $codigo = 502;
    }

    respuestaJson(['ok' => false, 'error' => $resultado['error']], $codigo);
}

$datos = $resultado['datos'];

// Buscar el proveedor en la base de datos (por NIF y, si no, por nombre).
$proveedor = iaBuscarProveedor(
    $datos['proveedor_nif'] ?? null,
    $datos['proveedor'] ?? null
);

$proveedorId = null;
if ($proveedor) {
    $proveedorId = (int) $proveedor['id'];
    $datos['proveedor'] = $proveedor['nombre'];
    if (($datos['proveedor_nif'] ?? null) === null && !empty($proveedor['nif'])) {
        $datos['proveedor_nif'] = $proveedor['nif'];
    }
    foreach (['direccion' => 'proveedor_direccion', 'ciudad' => 'proveedor_ciudad', 'cp' => 'proveedor_cp', 'provincia' => 'proveedor_provincia'] as $origen => $destino) {
        if (($datos[$destino] ?? null) === null && !empty($proveedor[$origen])) {
            $datos[$destino] = $proveedor[$origen];
        }
    }
}

$duplicado = iaBuscarDuplicadoFactura(
    $proveedorId,
    $datos['proveedor_nif'] ?? null,
    $datos['numero_factura'] ?? null,
    $datos['fecha'] ?? null,
    isset($datos['total']) ? (float) $datos['total'] : null
);

$lineas = [];
foreach (($datos['lineas'] ?? []) as $linea) {
    $lineas[] = [
        'descripcion'     => (string) ($linea['descripcion'] ?? ''),
        'cantidad'        => isset($linea['cantidad']) ? (float) $linea['cantidad'] : null,
        'precio_unitario' => isset($linea['precio_unitario']) ? (float) $linea['precio_unitario'] : null,
        'importe'         => isset($linea['importe']) ? (float) $linea['importe'] : null,
    ];
}

iaRegistrarUso(
    $usuarioId,
    (string) $config['modelo'],
    (int) ($resultado['latencia_ms'] ?? 0),
    $resultado['tokens_prompt'] ?? null,
    $resultado['tokens_respuesta'] ?? null,
    'ok'
);

respuestaJson([
    'ok'                  => true,
    'proveedor_nombre'    => (string) ($datos['proveedor'] ?? ''),
    'proveedor_nif'       => (string) ($datos['proveedor_nif'] ?? ''),
    'proveedor_id'        => $proveedorId,
    'proveedor_direccion' => (string) ($datos['proveedor_direccion'] ?? ''),
    'proveedor_ciudad'    => (string) ($datos['proveedor_ciudad'] ?? ''),
    'proveedor_cp'        => (string) ($datos['proveedor_cp'] ?? ''),
    'proveedor_provincia' => (string) ($datos['proveedor_provincia'] ?? ''),
    'factura_numero'      => (string) ($datos['numero_factura'] ?? ''),
    'factura_fecha'       => (string) ($datos['fecha'] ?? ''),
    'base_imponible'      => (float) ($datos['base_imponible'] ?? 0),
    'porcentaje_iva'      => (float) ($datos['porcentaje_iva'] ?? 0),
    'cuota_iva'           => (float) ($datos['cuota_iva'] ?? 0),
    'porcentaje_irpf'     => (float) ($datos['porcentaje_irpf'] ?? 0),
    'cuota_irpf'          => (float) ($datos['cuota_irpf'] ?? 0),
    'total'               => (float) ($datos['total'] ?? 0),
    'descripcion'         => (string) ($datos['descripcion'] ?? ''),
    'lineas'              => $lineas,
    'confianza'           => $resultado['confianza'],
    'confianza_global'    => (float) $resultado['confianza_global'],
    'faltan'              => $resultado['faltan'],
    'avisos'              => $resultado['avisos'],
    'duplicado'           => $duplicado ? [
        'id'               => (int) $duplicado['id'],
        'numero'           => (string) $duplicado['numero'],
        'fecha'            => (string) $duplicado['fecha'],
        'total'            => (float) $duplicado['total'],
        'proveedor_nombre' => (string) ($duplicado['proveedor_nombre'] ?? ''),
    ] : null,
    'modelo'              => (string) $config['modelo'],
    'latencia_ms'         => (int) ($resultado['latencia_ms'] ?? 0),
]);
