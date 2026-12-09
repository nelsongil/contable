<?php
/**
 * Escaneo de facturas de compra con IA (Ollama Cloud).
 *
 * No almacena documentos: recibe la imagen, la procesa y la descarta.
 * Solo se guardan los datos extraídos cuando el usuario confirma el
 * formulario normal de compras.
 */

require_once __DIR__ . '/functions.php';

const IA_MODELO_POR_DEFECTO = 'deepseek-v4.1-flash:cloud';
const IA_URL_POR_DEFECTO    = 'https://ollama.com/api';
const IA_MAX_BYTES          = 10 * 1024 * 1024;
const IA_TIMEOUT_SEGUNDOS   = 75;
const IA_MAX_ANALISIS_HORA  = 30;

// ─── Configuración ───────────────────────────────────────────
function iaConfig(): array
{
    $config = [
        'activo'            => (bool) getConfig('ia_activo', false),
        'url_base'          => (string) getConfig('ia_url_base', IA_URL_POR_DEFECTO),
        'modelo'            => (string) getConfig('ia_modelo', IA_MODELO_POR_DEFECTO),
        'umbral_confianza'  => (float) getConfig('ia_umbral_confianza', 0.60),
        'api_key'           => '',
    ];

    $cifrada = (string) getConfig('ia_api_key_cifrada', '');
    if ($cifrada !== '') {
        $clave = descifrarCredencial($cifrada);
        if (is_string($clave) && $clave !== '') {
            $config['api_key'] = $clave;
        }
    }

    return $config;
}

function iaConfigPublica(array $config): array
{
    $key = (string) ($config['api_key'] ?? '');

    return [
        'activo'             => (bool) ($config['activo'] ?? false),
        'url_base'           => (string) ($config['url_base'] ?? IA_URL_POR_DEFECTO),
        'modelo'             => (string) ($config['modelo'] ?? IA_MODELO_POR_DEFECTO),
        'umbral_confianza'   => (float) ($config['umbral_confianza'] ?? 0.60),
        'api_key_configurada' => $key !== '',
        'api_key_mascara'    => $key !== '' ? str_repeat('•', 8) . substr($key, -4) : '',
        'configurada'        => iaEstaConfigurada($config),
    ];
}

/**
 * Guarda la configuración. Si $apiKey es null conserva la existente;
 * si es cadena vacía la borra.
 */
function iaGuardarConfig(array $datos, ?string $apiKey = null): void
{
    $actual = iaConfig();

    $url = rtrim(trim((string) ($datos['url_base'] ?? $actual['url_base'])), '/');
    if ($url === '' || !preg_match('#^https?://#i', $url)) {
        $url = IA_URL_POR_DEFECTO;
    }

    $modelo = trim((string) ($datos['modelo'] ?? $actual['modelo']));
    if ($modelo === '') {
        $modelo = IA_MODELO_POR_DEFECTO;
    }

    $umbral = (float) ($datos['umbral_confianza'] ?? $actual['umbral_confianza']);
    if ($umbral < 0 || $umbral > 1) {
        $umbral = 0.60;
    }

    $activo = array_key_exists('activo', $datos)
        ? (!empty($datos['activo']) ? '1' : '0')
        : ((bool) $actual['activo'] ? '1' : '0');

    // Cifrar antes de escribir para no dejar una configuración a medias.
    $cifrada = null;
    if ($apiKey !== null) {
        $cifrada = $apiKey === '' ? '' : cifrarCredencial($apiKey);
    }

    setConfig('ia_url_base', $url);
    setConfig('ia_modelo', $modelo);
    setConfig('ia_umbral_confianza', number_format($umbral, 2, '.', ''));
    setConfig('ia_activo', $activo);

    if ($cifrada !== null) {
        setConfig('ia_api_key_cifrada', $cifrada);
    }
}

function iaEstaConfigurada(array $config): bool
{
    $url    = (string) ($config['url_base'] ?? '');
    $esNube = stripos($url, 'ollama.com') !== false;

    if ($esNube) {
        return (string) ($config['api_key'] ?? '') !== '';
    }

    return $url !== '';
}

// ─── Cifrado de la API key ───────────────────────────────────
function iaClaveCifrado(): string
{
    if (!defined('SECRET_KEY') || SECRET_KEY === '') {
        throw new RuntimeException('Falta SECRET_KEY en config/database.php.');
    }

    return hash_hkdf('sha256', (string) SECRET_KEY, 32, 'contable-ia-v1');
}

function cifrarCredencial(string $texto): string
{
    $metodos = openssl_get_cipher_methods();
    if (!in_array('aes-256-gcm', $metodos, true)) {
        throw new RuntimeException('Este servidor no soporta AES-256-GCM.');
    }

    $iv     = random_bytes(12);
    $tag    = '';
    $cifrado = openssl_encrypt($texto, 'aes-256-gcm', iaClaveCifrado(), OPENSSL_RAW_DATA, $iv, $tag);
    if ($cifrado === false) {
        throw new RuntimeException('No se pudo cifrar la credencial.');
    }

    return base64_encode($iv . $tag . $cifrado);
}

function descifrarCredencial(string $codificado): ?string
{
    $binario = base64_decode($codificado, true);
    if ($binario === false || strlen($binario) < 28) {
        return null;
    }

    $iv        = substr($binario, 0, 12);
    $tag       = substr($binario, 12, 16);
    $cifrado   = substr($binario, 28);
    $texto     = openssl_decrypt($cifrado, 'aes-256-gcm', iaClaveCifrado(), OPENSSL_RAW_DATA, $iv, $tag);

    return is_string($texto) ? $texto : null;
}

// ─── Prompt y llamada a Ollama ───────────────────────────────
function iaPrompt(): string
{
    $empresa = (string) getConfig('empresa_sociedad', defined('EMPRESA_SOCIEDAD') ? EMPRESA_SOCIEDAD : '');
    $cif     = (string) getConfig('empresa_cif', defined('EMPRESA_CIF') ? EMPRESA_CIF : '');

    return <<<PROMPT
Eres un experto en digitalización de facturas de compra españolas.
Analiza la imagen y extrae los datos de la factura emitida por el proveedor.

MUY IMPORTANTE: el proveedor es la empresa que EMITE la factura (vendedor).
No confundas al proveedor con el destinatario o cliente. Estos son los datos
de la empresa destinataria; NUNCA los uses como proveedor:
- Nombre destinatario: {$empresa}
- NIF destinatario: {$cif}

Devuelve SOLO un objeto JSON válido, sin texto adicional, sin markdown y sin
explicaciones, con exactamente esta forma:
{
  "proveedor": "razón social del emisor o null",
  "proveedor_nif": "NIF/CIF del emisor o null",
  "proveedor_direccion": "dirección del emisor o null",
  "proveedor_ciudad": "ciudad o null",
  "proveedor_cp": "código postal o null",
  "proveedor_provincia": "provincia o null",
  "numero_factura": "número de la factura o null",
  "fecha": "YYYY-MM-DD o null",
  "base_imponible": 0.00,
  "porcentaje_iva": 21,
  "cuota_iva": 0.00,
  "porcentaje_irpf": 0,
  "cuota_irpf": 0.00,
  "total": 0.00,
  "descripcion": "concepto corto de la factura",
  "lineas": [
    {
      "descripcion": "concepto de la línea",
      "cantidad": 0.00,
      "precio_unitario": 0.00,
      "importe": 0.00
    }
  ]
}

Reglas:
- "base_imponible" es la suma de las bases sin IVA.
- "cuota_iva" es la suma de las cuotas de IVA.
- "porcentaje_iva" es el tipo dominante (0, 4, 10 o 21). Si hay varios tipos,
  usa el principal e incluye además "tipos_iva": [{"porcentaje": 21, "base": 0.00, "cuota": 0.00}].
- "cuota_irpf" y "porcentaje_irpf" solo si la factura tiene retención.
- "total" es el importe final a pagar: base + IVA - IRPF.
- Usa punto como separador decimal en los números.
- Si un dato no aparece o no se lee con seguridad, usa null. No inventes.
- Incluye todas las líneas de artículos que puedas leer.
PROMPT;
}

/**
 * Llama a Ollama (cloud o local) con un prompt y, opcionalmente, una imagen.
 */
function iaLlamarOllama(string $prompt, ?string $imagenB64, array $config): array
{
    if (!function_exists('curl_init')) {
        return [
            'status' => 0, 'cuerpo' => '', 'contenido' => '',
            'latencia_ms' => 0, 'tokens_prompt' => null, 'tokens_respuesta' => null,
            'error' => 'La extensión cURL no está disponible en el servidor.',
        ];
    }

    $url = rtrim((string) $config['url_base'], '/');
    if (!preg_match('#/chat$#i', $url)) {
        $url .= '/chat';
    }

    $mensaje = ['role' => 'user', 'content' => $prompt];
    if ($imagenB64 !== null && $imagenB64 !== '') {
        $mensaje['images'] = [$imagenB64];
    }

    $payload = [
        'model'    => (string) $config['modelo'],
        'messages' => [$mensaje],
        'stream'   => false,
        'options'  => ['temperature' => 0],
    ];

    $cabeceras = [
        'Content-Type: application/json',
        'Accept: application/json',
    ];
    if ((string) ($config['api_key'] ?? '') !== '') {
        $cabeceras[] = 'Authorization: Bearer ' . $config['api_key'];
    }

    $ch = curl_init($url);
    if ($ch === false) {
        return [
            'status' => 0, 'cuerpo' => '', 'contenido' => '',
            'latencia_ms' => 0, 'tokens_prompt' => null, 'tokens_respuesta' => null,
            'error' => 'No se pudo inicializar cURL.',
        ];
    }

    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER     => $cabeceras,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT        => IA_TIMEOUT_SEGUNDOS,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);

    $inicio = microtime(true);
    $cuerpo = curl_exec($ch);
    $latencia = (int) round((microtime(true) - $inicio) * 1000);
    $status   = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error    = (string) curl_error($ch);

    $contenido = '';
    $tokensPrompt = null;
    $tokensRespuesta = null;
    if (is_string($cuerpo) && $cuerpo !== '') {
        $json = json_decode($cuerpo, true);
        if (is_array($json)) {
            $contenido = (string) ($json['message']['content'] ?? '');
            $tokensPrompt = isset($json['prompt_eval_count']) ? (int) $json['prompt_eval_count'] : null;
            $tokensRespuesta = isset($json['eval_count']) ? (int) $json['eval_count'] : null;
            if ($contenido === '' && isset($json['error'])) {
                $error = (string) $json['error'];
            }
        } else {
            $contenido = $cuerpo;
        }
    }

    return [
        'status'           => $status,
        'cuerpo'           => is_string($cuerpo) ? $cuerpo : '',
        'contenido'        => $contenido,
        'latencia_ms'      => $latencia,
        'tokens_prompt'    => $tokensPrompt,
        'tokens_respuesta' => $tokensRespuesta,
        'error'            => $error,
    ];
}

// ─── Normalización y validación ──────────────────────────────
function iaLimpiarJson(string $texto): ?array
{
    $texto = trim($texto);
    $texto = preg_replace('/^\xEF\xBB\xBF/', '', $texto) ?? $texto;

    if (preg_match('/```(?:json)?\s*(.*?)```/is', $texto, $coincidencia)) {
        $texto = trim($coincidencia[1]);
    }

    $inicio = strpos($texto, '{');
    $fin    = strrpos($texto, '}');
    if ($inicio === false || $fin === false || $fin <= $inicio) {
        return null;
    }

    $json = substr($texto, $inicio, $fin - $inicio + 1);
    $datos = json_decode($json, true);

    return is_array($datos) ? $datos : null;
}

function iaNormalizarNumero($valor, int $decimales = 2): ?float
{
    if (is_int($valor) || is_float($valor)) {
        $numero = (float) $valor;
        return is_finite($numero) ? round($numero, $decimales) : null;
    }
    if (!is_string($valor)) {
        return null;
    }

    $s = trim($valor);
    $s = preg_replace('/[^\d,.\-]/u', '', $s) ?? '';
    if ($s === '' || $s === '-' || $s === '.' || $s === ',') {
        return null;
    }

    $tienePunto = strpos($s, '.') !== false;
    $tieneComa  = strpos($s, ',') !== false;

    if ($tienePunto && $tieneComa) {
        if (strrpos($s, ',') > strrpos($s, '.')) {
            $s = str_replace('.', '', $s);
            $s = str_replace(',', '.', $s);
        } else {
            $s = str_replace(',', '', $s);
        }
    } elseif ($tieneComa) {
        $partes = explode(',', $s);
        if (count($partes) > 2) {
            $s = implode('', $partes);
        } else {
            $s = str_replace(',', '.', $s);
        }
    } elseif ($tienePunto) {
        $partes = explode('.', $s);
        if (count($partes) > 2) {
            $ultimo = array_pop($partes);
            $s = implode('', $partes) . (strlen($ultimo) <= 2 ? '.' . $ultimo : $ultimo);
        }
    }

    $numero = (float) $s;
    return is_finite($numero) ? round($numero, $decimales) : null;
}

function iaNormalizarFecha($valor): ?string
{
    if (!is_string($valor)) {
        return null;
    }

    $s = trim($valor);
    if ($s === '') {
        return null;
    }

    $formatos = ['Y-m-d', 'd/m/Y', 'd-m-Y', 'd.m.Y', 'Y/m/d', 'd/m/y', 'd-m-y'];
    foreach ($formatos as $formato) {
        $fecha = DateTime::createFromFormat('!' . $formato, $s);
        $errores = DateTime::getLastErrors();
        $valida = $fecha !== false
            && (!$errores || ((int) $errores['warning_count'] === 0 && (int) $errores['error_count'] === 0));
        if ($valida) {
            return $fecha->format('Y-m-d');
        }
    }

    $timestamp = strtotime($s);
    return $timestamp !== false ? date('Y-m-d', $timestamp) : null;
}

function iaNormalizarTexto($valor, int $maximo = 255): ?string
{
    if (!is_string($valor)) {
        return null;
    }

    $texto = trim(preg_replace('/[\x00-\x1F\x7F]/u', ' ', $valor) ?? '');
    if ($texto === '') {
        return null;
    }

    return mb_substr($texto, 0, $maximo);
}

function iaNormalizarNif($valor): ?string
{
    $nif = iaNormalizarTexto($valor, 20);
    if ($nif === null) {
        return null;
    }

    $nif = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $nif) ?? '');
    if ($nif === '') {
        return null;
    }

    // Extraer un NIF/CIF/DNI válido aunque venga con etiquetas ("NIF: ...").
    if (preg_match('/(?:ES)?[A-Z]\d{7}[A-Z0-9]|\d{8}[A-Z]|[XYZ]\d{7}[A-Z]/', $nif, $m)) {
        return $m[0];
    }

    return $nif;
}

function iaSnapIva(float $pct): float
{
    foreach ([0, 4, 10, 21] as $tipo) {
        if (abs($pct - $tipo) <= 0.6) {
            return (float) $tipo;
        }
    }

    return round($pct, 2);
}

/**
 * Valida y normaliza el JSON devuelto por la IA.
 *
 * @return array{datos:array,confianza:array,confianza_global:float,faltan:array,avisos:array}
 */
function iaValidarFactura(array $datos): array
{
    $avisos = [];

    $empresaCif = strtoupper(preg_replace(
        '/[^A-Za-z0-9]/',
        '',
        (string) getConfig('empresa_cif', defined('EMPRESA_CIF') ? EMPRESA_CIF : '')
    ) ?? '');
    $empresaCifSinEs = preg_replace('/^ES(?=[A-Z0-9]{9}$)/', '', $empresaCif) ?? $empresaCif;

    $proveedor = iaNormalizarTexto($datos['proveedor'] ?? null, 150);
    $nif       = iaNormalizarNif($datos['proveedor_nif'] ?? null);
    $nifSinEs  = $nif !== null ? (preg_replace('/^ES(?=[A-Z0-9]{9}$)/', '', $nif) ?? $nif) : null;

    $esNifPropio = $nif !== null && $empresaCif !== '' && (
        $nif === $empresaCif ||
        $nif === $empresaCifSinEs ||
        $nifSinEs === $empresaCif ||
        $nifSinEs === $empresaCifSinEs
    );

    if ($esNifPropio) {
        $nif = null;
        $avisos[] = 'El NIF detectado era el de tu propia empresa; se ha descartado.';
    }

    $empresaNombre = (string) getConfig('empresa_sociedad', defined('EMPRESA_SOCIEDAD') ? EMPRESA_SOCIEDAD : '');
    if ($proveedor !== null && $empresaNombre !== '') {
        $normalizarNombre = static function (string $texto): string {
            $texto = mb_strtoupper(trim($texto));
            $texto = preg_replace('/[^A-Z0-9ÁÉÍÓÚÑ ]/u', ' ', $texto) ?? $texto;
            return trim(preg_replace('/\s+/', ' ', $texto) ?? $texto);
        };
        if ($normalizarNombre($proveedor) === $normalizarNombre($empresaNombre)) {
            $proveedor = null;
            $avisos[] = 'El proveedor detectado era tu propia empresa; se ha descartado.';
        }
    }

    $direccion  = iaNormalizarTexto($datos['proveedor_direccion'] ?? null, 200);
    $ciudad     = iaNormalizarTexto($datos['proveedor_ciudad'] ?? null, 100);
    $cp         = iaNormalizarTexto($datos['proveedor_cp'] ?? null, 10);
    $provincia  = iaNormalizarTexto($datos['proveedor_provincia'] ?? null, 80);

    $numero = iaNormalizarTexto($datos['numero_factura'] ?? null, 50);
    $fecha  = iaNormalizarFecha($datos['fecha'] ?? null);

    $base       = iaNormalizarNumero($datos['base_imponible'] ?? null, 2);
    $pctIva     = iaNormalizarNumero($datos['porcentaje_iva'] ?? null, 2);
    $cuotaIva   = iaNormalizarNumero($datos['cuota_iva'] ?? null, 2);
    $pctIrpf    = iaNormalizarNumero($datos['porcentaje_irpf'] ?? null, 2);
    $cuotaIrpf  = iaNormalizarNumero($datos['cuota_irpf'] ?? null, 2);
    $total      = iaNormalizarNumero($datos['total'] ?? null, 2);

    if ($pctIva !== null) {
        $pctIva = iaSnapIva($pctIva);
    }

    // Inferencias razonables entre base, cuota y total.
    if ($cuotaIva === null && $base !== null && $pctIva !== null) {
        $cuotaIva = round($base * $pctIva / 100, 2);
    }
    if ($base === null && $total !== null && $cuotaIva !== null) {
        $base = round($total - $cuotaIva + ($cuotaIrpf ?? 0), 2);
    }
    if ($cuotaIrpf === null && $base !== null && $pctIrpf !== null && $pctIrpf > 0) {
        $cuotaIrpf = round($base * $pctIrpf / 100, 2);
    }
    if ($total === null && $base !== null) {
        $total = round($base + ($cuotaIva ?? 0) - ($cuotaIrpf ?? 0), 2);
    }
    if ($pctIva === null && $base !== null && $base > 0 && $cuotaIva !== null) {
        $pctIva = iaSnapIva(round($cuotaIva / $base * 100, 2));
    }

    if ($pctIva !== null && !in_array((float) $pctIva, [0.0, 4.0, 10.0, 21.0], true)) {
        $avisos[] = 'El tipo de IVA detectado (' . $pctIva . ' %) no es habitual; revísalo.';
    }

    $tiposIva = $datos['tipos_iva'] ?? null;
    if (is_array($tiposIva) && count($tiposIva) > 1) {
        $avisos[] = 'La factura tiene varios tipos de IVA. El formulario solo admite uno; revisa base y cuota.';
    }

    if ($base !== null && $total !== null) {
        $esperado = round($base + ($cuotaIva ?? 0) - ($cuotaIrpf ?? 0), 2);
        if (abs($esperado - $total) > 0.06) {
            $avisos[] = 'La base + IVA - IRPF no cuadra con el total; revisa los importes.';
        }
    }
    if ($total !== null && $base !== null && $total < $base && ($cuotaIrpf ?? 0) <= 0) {
        $avisos[] = 'El total es menor que la base imponible; revisa los importes.';
    }
    if ($total !== null && $total > 1000000) {
        $avisos[] = 'El total parece demasiado alto; revisa que no se haya leído el número de factura.';
    }

    // Líneas
    $lineas = [];
    $sumaLineas = 0.0;
    $hayImportes = false;
    if (isset($datos['lineas']) && is_array($datos['lineas'])) {
        $contador = 0;
        foreach ($datos['lineas'] as $linea) {
            if (!is_array($linea) || ++$contador > 100) {
                continue;
            }
            $descripcion = iaNormalizarTexto($linea['descripcion'] ?? null, 300);
            if ($descripcion === null) {
                continue;
            }
            $cantidad = iaNormalizarNumero($linea['cantidad'] ?? null, 3);
            $precio    = iaNormalizarNumero($linea['precio_unitario'] ?? null, 4);
            $importe   = iaNormalizarNumero($linea['importe'] ?? null, 2);
            if ($importe === null && $cantidad !== null && $precio !== null) {
                $importe = round($cantidad * $precio, 2);
            }
            if ($importe !== null) {
                $sumaLineas += $importe;
                $hayImportes = true;
            }

            $lineas[] = [
                'descripcion'     => $descripcion,
                'cantidad'        => $cantidad ?? 1.0,
                'precio_unitario' => $precio,
                'importe'         => $importe,
            ];
        }
    }

    if ($hayImportes && $base !== null && $base > 0) {
        $tolerancia = max(0.06, $base * 0.02);
        if (abs($sumaLineas - $base) > $tolerancia) {
            $avisos[] = 'La suma de las líneas no coincide con la base imponible; revisa el desglose.';
        }
    }

    $faltan = [];
    if ($proveedor === null) {
        $faltan[] = 'proveedor';
    }
    if ($numero === null) {
        $faltan[] = 'numero';
    }
    if ($fecha === null) {
        $faltan[] = 'fecha';
    }
    if ($base === null && $total === null) {
        $faltan[] = 'importe';
    }

    if ($fecha !== null) {
        $anio = (int) substr($fecha, 0, 4);
        if ($anio < 2000 || $anio > (int) date('Y') + 1) {
            $avisos[] = 'La fecha parece fuera de rango.';
        }
    }

    // Confianza por campo (niveles que ya usa la interfaz del importador)
    $nivelNif = $nif !== null ? 'alta' : 'baja';
    $nivelNumero = $numero !== null ? 'alta' : 'baja';
    $nivelFecha = $fecha !== null ? 'alta' : 'baja';
    $nivelBase = 'baja';
    if ($base !== null && $base > 0) {
        $cuadra = $total !== null && abs(($base + ($cuotaIva ?? 0) - ($cuotaIrpf ?? 0)) - $total) <= 0.06;
        $nivelBase = $cuadra || $total === null ? 'alta' : 'media';
    }
    $nivelTotal = 'baja';
    if ($total !== null && $total > 0) {
        $cuadra = $base !== null && abs(($base + ($cuotaIva ?? 0) - ($cuotaIrpf ?? 0)) - $total) <= 0.06;
        $nivelTotal = $cuadra || $base === null ? 'alta' : 'media';
    }

    $confianza = [
        'nif'    => $nivelNif,
        'numero' => $nivelNumero,
        'base'   => $nivelBase,
        'total'  => $nivelTotal,
        'fecha'  => $nivelFecha,
    ];

    $pesos = [
        'proveedor' => 0.25,
        'nif'       => 0.10,
        'numero'    => 0.20,
        'fecha'     => 0.10,
        'base'      => 0.15,
        'total'     => 0.20,
    ];
    $puntos = 0.0;
    if ($proveedor !== null) { $puntos += $pesos['proveedor']; }
    if ($nif !== null)       { $puntos += $pesos['nif']; }
    if ($numero !== null)    { $puntos += $pesos['numero']; }
    if ($fecha !== null)     { $puntos += $pesos['fecha']; }
    if ($base !== null && $base > 0)   { $puntos += $pesos['base']; }
    if ($total !== null && $total > 0) { $puntos += $pesos['total']; }
    $confianzaGlobal = round(min(1.0, $puntos), 3);

    return [
        'datos' => [
            'proveedor'            => $proveedor,
            'proveedor_nif'        => $nif,
            'proveedor_direccion'  => $direccion,
            'proveedor_ciudad'     => $ciudad,
            'proveedor_cp'         => $cp,
            'proveedor_provincia'  => $provincia,
            'numero_factura'       => $numero,
            'fecha'                => $fecha,
            'base_imponible'       => $base,
            'porcentaje_iva'       => $pctIva,
            'cuota_iva'            => $cuotaIva,
            'porcentaje_irpf'      => $pctIrpf,
            'cuota_irpf'           => $cuotaIrpf,
            'total'                => $total,
            'descripcion'          => iaNormalizarTexto($datos['descripcion'] ?? null, 200),
            'lineas'               => $lineas,
        ],
        'confianza'        => $confianza,
        'confianza_global' => $confianzaGlobal,
        'faltan'           => $faltan,
        'avisos'           => $avisos,
    ];
}

/**
 * Analiza una imagen en base64: prompt, llamada, parseo, reintento y validación.
 */
function iaAnalizarFactura(string $imagenB64, array $config): array
{
    $prompt = iaPrompt();
    $respuesta = iaLlamarOllama($prompt, $imagenB64, $config);

    if ($respuesta['status'] !== 200 || $respuesta['contenido'] === '') {
        return [
            'ok'         => false,
            'status'     => $respuesta['status'],
            'latencia_ms'=> $respuesta['latencia_ms'],
            'error'      => iaErrorLegible($respuesta['status'], $respuesta['cuerpo'], $respuesta['error']),
        ];
    }

    $datos = iaLimpiarJson($respuesta['contenido']);
    if ($datos === null) {
        $reintento = iaLlamarOllama(
            $prompt . "\n\nTu respuesta anterior no era JSON válido. Devuelve únicamente el objeto JSON, sin markdown.",
            $imagenB64,
            $config
        );
        if ($reintento['status'] === 200) {
            $datos = iaLimpiarJson($reintento['contenido']);
            $respuesta['latencia_ms'] += $reintento['latencia_ms'];
            $respuesta['tokens_prompt'] = ($respuesta['tokens_prompt'] ?? 0) + ($reintento['tokens_prompt'] ?? 0);
            $respuesta['tokens_respuesta'] = ($respuesta['tokens_respuesta'] ?? 0) + ($reintento['tokens_respuesta'] ?? 0);
        }
    }

    if ($datos === null) {
        return [
            'ok'          => false,
            'status'      => 422,
            'latencia_ms' => $respuesta['latencia_ms'],
            'error'       => 'La IA no devolvió un JSON válido. Prueba con otra foto o introduce los datos a mano.',
        ];
    }

    $validado = iaValidarFactura($datos);

    return [
        'ok'               => true,
        'datos'            => $validado['datos'],
        'confianza'        => $validado['confianza'],
        'confianza_global' => $validado['confianza_global'],
        'faltan'           => $validado['faltan'],
        'avisos'           => $validado['avisos'],
        'latencia_ms'      => $respuesta['latencia_ms'],
        'tokens_prompt'    => $respuesta['tokens_prompt'],
        'tokens_respuesta' => $respuesta['tokens_respuesta'],
    ];
}

function iaErrorLegible(int $status, string $cuerpo = '', string $errorCurl = ''): string
{
    if ($errorCurl !== '') {
        if (stripos($errorCurl, 'timed out') !== false) {
            return 'La IA ha tardado demasiado. Inténtalo de nuevo.';
        }
        return 'No se pudo conectar con Ollama: ' . $errorCurl;
    }

    switch ($status) {
        case 401:
            return 'La API key de Ollama no es válida o ha sido revocada. Revísala en Ajustes → Escaneo con IA.';
        case 402:
        case 403:
            return 'La cuenta de Ollama no tiene saldo o ha alcanzado su límite.';
        case 404:
            return 'El modelo configurado no está disponible en Ollama.';
        case 429:
            return 'Ollama está limitando las peticiones. Inténtalo en unos minutos.';
        case 500:
        case 502:
        case 503:
        case 504:
            return 'El servicio de IA no está disponible en este momento.';
        default:
            $detalle = trim(mb_substr($cuerpo, 0, 300));
            return $detalle !== ''
                ? 'Error de Ollama (' . $status . '): ' . $detalle
                : 'Error de Ollama (' . $status . ').';
    }
}

function iaProbarConexion(array $config): array
{
    if (!iaEstaConfigurada($config)) {
        return ['ok' => false, 'mensaje' => 'Falta la API key de Ollama.', 'status' => 0, 'latencia_ms' => 0];
    }

    $respuesta = iaLlamarOllama('Responde solo con la palabra ok.', null, $config);
    if ($respuesta['status'] === 200 && trim($respuesta['contenido']) !== '') {
        return [
            'ok'         => true,
            'mensaje'    => 'Conexión correcta con ' . $config['modelo'] . '.',
            'status'     => 200,
            'latencia_ms'=> $respuesta['latencia_ms'],
        ];
    }

    return [
        'ok'         => false,
        'mensaje'    => iaErrorLegible($respuesta['status'], $respuesta['cuerpo'], $respuesta['error']),
        'status'     => $respuesta['status'],
        'latencia_ms'=> $respuesta['latencia_ms'],
    ];
}

function iaListarModelos(array $config): array
{
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'modelos' => [], 'error' => 'cURL no disponible.'];
    }

    $url = rtrim((string) $config['url_base'], '/') . '/tags';
    $cabeceras = ['Accept: application/json'];
    if ((string) ($config['api_key'] ?? '') !== '') {
        $cabeceras[] = 'Authorization: Bearer ' . $config['api_key'];
    }

    $ch = curl_init($url);
    if ($ch === false) {
        return ['ok' => false, 'modelos' => [], 'error' => 'No se pudo inicializar cURL.'];
    }

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT        => 25,
        CURLOPT_HTTPHEADER     => $cabeceras,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);

    $cuerpo = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $errorCurl = (string) curl_error($ch);

    $modelos = [];
    if ($status === 200 && is_string($cuerpo)) {
        $json = json_decode($cuerpo, true);
        if (is_array($json) && isset($json['models']) && is_array($json['models'])) {
            foreach ($json['models'] as $modelo) {
                $nombre = (string) ($modelo['name'] ?? $modelo['model'] ?? '');
                if ($nombre === '') {
                    continue;
                }
                $capacidades = $modelo['capabilities'] ?? null;
                $tieneVision = !is_array($capacidades) || in_array('vision', $capacidades, true);
                if (!$tieneVision) {
                    continue;
                }
                $modelos[$nombre] = ['nombre' => $nombre, 'vision' => true];
            }
        }
    }

    $actual = (string) ($config['modelo'] ?? '');
    if ($actual !== '' && !isset($modelos[$actual])) {
        $modelos[$actual] = ['nombre' => $actual, 'vision' => true];
    }

    if (!$modelos) {
        foreach ([
            'deepseek-v4.1-flash:cloud',
            'glm-5.4:cloud',
            'minimax-m3:cloud',
            'kimi-k2.7-code:cloud',
            'mistral-large-4:cloud',
            'mimo-v2.6-flash:cloud',
        ] as $nombre) {
            $modelos[$nombre] = ['nombre' => $nombre, 'vision' => true];
        }
    }

    ksort($modelos);

    return [
        'ok'      => $status === 200,
        'modelos' => array_values($modelos),
        'error'   => $status === 200 ? '' : iaErrorLegible($status, is_string($cuerpo) ? $cuerpo : '', $errorCurl),
    ];
}

// ─── Imagen ─────────────────────────────────────────────────
/**
 * Reencodea una imagen a JPEG (máx. 2000 px) para quitar EXIF y limitar tamaño.
 */
function iaPrepararImagen(string $binario, string $mime): array
{
    if (!function_exists('imagecreatefromstring')) {
        return ['binario' => $binario, 'mime' => $mime];
    }

    $imagen = @imagecreatefromstring($binario);
    if ($imagen === false) {
        return ['binario' => $binario, 'mime' => $mime];
    }

    $ancho = imagesx($imagen);
    $alto  = imagesy($imagen);
    $maximo = 2000;

    if ($ancho > $maximo || $alto > $maximo) {
        $factor = min($maximo / $ancho, $maximo / $alto);
        $nuevoAncho = max(1, (int) round($ancho * $factor));
        $nuevoAlto  = max(1, (int) round($alto * $factor));
        $destino = imagecreatetruecolor($nuevoAncho, $nuevoAlto);
        $blanco = imagecolorallocate($destino, 255, 255, 255);
        imagefill($destino, 0, 0, $blanco);
        imagecopyresampled($destino, $imagen, 0, 0, 0, 0, $nuevoAncho, $nuevoAlto, $ancho, $alto);
        imagedestroy($imagen);
        $imagen = $destino;
    }

    ob_start();
    imagejpeg($imagen, null, 85);
    $jpeg = (string) ob_get_clean();
    imagedestroy($imagen);

    if ($jpeg === '') {
        return ['binario' => $binario, 'mime' => $mime];
    }

    return ['binario' => $jpeg, 'mime' => 'image/jpeg'];
}

/**
 * Convierte la primera página de un PDF a JPEG si Imagick está disponible.
 * El navegador ya convierte el PDF antes de subirlo; esto es un respaldo.
 */
function iaPdfAJpeg(string $binario): ?string
{
    if (!class_exists('Imagick')) {
        return null;
    }

    try {
        $imagick = new Imagick();
        $imagick->setResolution(200, 200);
        $imagick->readImageBlob($binario);
        $imagick->setIteratorIndex(0);
        $imagick->setImageBackgroundColor('white');
        $imagick->setImageAlphaChannel(Imagick::ALPHACHANNEL_REMOVE);
        $imagick->setImageFormat('jpeg');
        $imagick->setImageCompressionQuality(85);
        $jpeg = $imagick->getImageBlob();
        $imagick->clear();

        return is_string($jpeg) && $jpeg !== '' ? $jpeg : null;
    } catch (Throwable $e) {
        error_log('iaPdfAJpeg: ' . $e->getMessage());
        return null;
    }
}

// ─── Uso y límite de peticiones ─────────────────────────────
function iaRegistrarUso(
    ?int $usuarioId,
    string $modelo,
    int $latenciaMs,
    ?int $tokensPrompt,
    ?int $tokensRespuesta,
    string $estado
): void {
    try {
        $db = getDB();
        $db->prepare(
            "INSERT INTO ia_uso
             (usuario_id, modelo, latencia_ms, prompt_tokens, completion_tokens, estado)
             VALUES (?, ?, ?, ?, ?, ?)"
        )->execute([$usuarioId, $modelo, $latenciaMs, $tokensPrompt, $tokensRespuesta, $estado]);
    } catch (Throwable $e) {
        error_log('iaRegistrarUso: ' . $e->getMessage());
    }
}

function iaRateLimitPermitido(?int $usuarioId, int $maximo = IA_MAX_ANALISIS_HORA): bool
{
    if ($usuarioId === null) {
        return false;
    }

    try {
        $db = getDB();
        $st = $db->prepare(
            "SELECT COUNT(*) FROM ia_uso
             WHERE usuario_id = ? AND creado_en >= (NOW() - INTERVAL 1 HOUR)"
        );
        $st->execute([$usuarioId]);

        return (int) $st->fetchColumn() < $maximo;
    } catch (Throwable $e) {
        // Si la migración aún no se ha aplicado, no bloquear el escaneo.
        error_log('iaRateLimitPermitido: ' . $e->getMessage());
        return true;
    }
}

// ─── Proveedor y duplicados ─────────────────────────────────
function iaBuscarProveedor(?string $nif, ?string $nombre): ?array
{
    $db = getDB();

    if ($nif !== null && $nif !== '') {
        $nif = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $nif) ?? '');
        $sinEs = preg_replace('/^ES(?=[A-Z0-9]{9}$)/', '', $nif) ?? $nif;

        $st = $db->prepare(
            "SELECT id, nombre, nif, direccion, ciudad, cp, provincia
             FROM proveedores
             WHERE activo = 1
               AND UPPER(REPLACE(REPLACE(REPLACE(nif, ' ', ''), '-', ''), '.', '')) IN (?, ?)
             LIMIT 1"
        );
        $st->execute([$nif, $sinEs]);
        $prov = $st->fetch();
        if ($prov) {
            return $prov;
        }
    }

    if ($nombre === null || $nombre === '') {
        return null;
    }

    $normalizar = static function (string $texto): string {
        $texto = mb_strtoupper(trim($texto));
        $texto = preg_replace('/\b(S\.?L\.?U?|S\.?A\.?|SOCIEDAD|LIMITADA|UNIPERSONAL)\b/u', '', $texto) ?? $texto;
        $texto = preg_replace('/[^A-Z0-9ÁÉÍÓÚÑ ]/u', ' ', $texto) ?? $texto;
        return trim(preg_replace('/\s+/', ' ', $texto) ?? $texto);
    };

    $buscado = $normalizar($nombre);
    if ($buscado === '') {
        return null;
    }

    $candidatos = $db->query(
        "SELECT id, nombre, nif, direccion, ciudad, cp, provincia
         FROM proveedores WHERE activo = 1"
    )->fetchAll();

    $mejor = null;
    $mejorPuntos = 0.0;

    foreach ($candidatos as $prov) {
        $actual = $normalizar((string) $prov['nombre']);
        if ($actual === '') {
            continue;
        }

        $puntos = 0.0;
        if ($actual === $buscado) {
            $puntos = 1.0;
        } elseif (mb_strlen($actual) >= 5 && (str_contains($buscado, $actual) || str_contains($actual, $buscado))) {
            $puntos = 0.9;
        } else {
            similar_text($buscado, $actual, $porcentaje);
            $puntos = $porcentaje / 100;
        }

        if ($puntos > $mejorPuntos) {
            $mejorPuntos = $puntos;
            $mejor = $prov;
        }
    }

    return $mejorPuntos >= 0.78 ? $mejor : null;
}

function iaBuscarDuplicadoFactura(
    ?int $proveedorId,
    ?string $proveedorNif,
    ?string $numero,
    ?string $fecha,
    ?float $total
): ?array {
    if ($numero === null || trim($numero) === '') {
        return null;
    }

    $db = getDB();
    $numeroNormalizado = mb_strtoupper(trim($numero));

    $condiciones = ["UPPER(TRIM(numero)) = ?"];
    $params = [$numeroNormalizado];

    if ($proveedorId !== null && $proveedorId > 0) {
        $condiciones[] = "proveedor_id = ?";
        $params[] = $proveedorId;
    } elseif ($proveedorNif !== null && $proveedorNif !== '') {
        $condiciones[] = "UPPER(REPLACE(REPLACE(proveedor_nif, ' ', ''), '-', '')) = ?";
        $params[] = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $proveedorNif) ?? '');
    } else {
        // Sin proveedor identificado no basta el número: exigir fecha e importe.
        if ($fecha === null || $total === null) {
            return null;
        }
        $condiciones[] = "fecha = ?";
        $params[] = $fecha;
        $condiciones[] = "ABS(total - ?) <= 0.01";
        $params[] = $total;
    }

    $sql = "SELECT id, numero, fecha, total, proveedor_nombre
            FROM facturas_recibidas
            WHERE " . implode(' AND ', $condiciones) . "
            LIMIT 1";
    $st = $db->prepare($sql);
    $st->execute($params);
    $fila = $st->fetch();
    if ($fila) {
        return $fila;
    }

    // Respaldo: mismo número + fecha + total aunque el proveedor no coincida.
    if ($fecha !== null && $total !== null) {
        $st = $db->prepare(
            "SELECT id, numero, fecha, total, proveedor_nombre
             FROM facturas_recibidas
             WHERE UPPER(TRIM(numero)) = ? AND fecha = ? AND ABS(total - ?) <= 0.01
             LIMIT 1"
        );
        $st->execute([$numeroNormalizado, $fecha, $total]);
        $fila = $st->fetch();
        if ($fila) {
            return $fila;
        }
    }

    return null;
}
