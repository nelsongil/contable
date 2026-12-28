<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/env.php';
require_once __DIR__ . '/verifactu_xml.php';
require_once __DIR__ . '/error_handler.php';
loadEnv();
contableInstalarManejadorErrores();

// ─── Configuración ──────────────────────────────────────────
function getConfig(string $key, $default = null) {
    static $cache = [];
    if (isset($cache[$key])) return $cache[$key];

    try {
        $db = getDB();
        $stmt = $db->prepare("SELECT valor FROM configuracion WHERE clave = ?");
        $stmt->execute([$key]);
        $row = $stmt->fetch();
        
        $value = $row ? $row['valor'] : $default;
        
        // Conversión manual de tipos básicos
        if ($value === 'true' || $value === '1' || $value === true)  $value = true;
        elseif ($value === 'false' || $value === '0' || $value === false) $value = false;
        
        $cache[$key] = $value;
        return $value;
    } catch (Exception $e) {
        return $default;
    }
}

function setConfig(string $key, $value): bool {
    if (is_bool($value)) $value = $value ? 'true' : 'false';
    try {
        $db = getDB();
        $stmt = $db->prepare("INSERT INTO configuracion (clave, valor) VALUES (?, ?) 
                              ON DUPLICATE KEY UPDATE valor = VALUES(valor)");
        return $stmt->execute([$key, $value]);
    } catch (Exception $e) {
        return false;
    }
}

function getThemeCSS(): string {
    $colors = [
        '--verde'    => getConfig('theme_color_primary', '#1A2E2A'),
        '--verde-m'  => getConfig('theme_color_medium',  '#2D5245'),
        '--verde-a'  => getConfig('theme_color_accent',  '#3E7B64'),
        '--gold'     => getConfig('theme_color_gold',    '#C9A84C'),
        '--bg'       => getConfig('theme_color_bg',      '#F4F7F5'),
    ];
    
    $css = "\n<style>\n:root {\n";
    foreach ($colors as $var => $val) {
        $css .= "  $var: $val !important;\n";
    }
    $css .= "}\n</style>\n";
    return $css;
}

// ─── Seguridad básica ────────────────────────────────────────
function e(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}
function post(string $k, $default = ''): string {
    return isset($_POST[$k]) ? trim($_POST[$k]) : $default;
}
function get(string $k, $default = ''): string {
    return isset($_GET[$k]) ? trim($_GET[$k]) : $default;
}

// ─── Formato moneda ──────────────────────────────────────────
function money(float $v): string {
    return number_format($v, 2, ',', '.') . ' €';
}
function moneyInput(float $v): string {
    return number_format($v, 2, '.', '');
}

// ─── Trimestre de una fecha ──────────────────────────────────
function trimestre(string $fecha): int {
    $m = (int)date('n', strtotime($fecha));
    return (int)ceil($m / 3);
}

// ─── Trimestre efectivo (manual o natural) ───────────────────
/**
 * Devuelve el trimestre efectivo de una factura.
 * Si tiene trimestre_manual asignado, lo usa; si no, calcula desde la fecha.
 */
function trimestreEfectivo(?int $trimestreManual, string $fecha): int {
    return $trimestreManual ?? trimestre($fecha);
}

// ─── Estado de trimestre fiscal ──────────────────────────────
/**
 * Devuelve el estado de un trimestre fiscal ('abierto' o 'cerrado').
 * Si no existe registro, se asume 'abierto'.
 */
function estadoTrimestre(int $anio, int $trimestre): string {
    try {
        $db = getDB();
        $stmt = $db->prepare("SELECT estado FROM trimestres_fiscales WHERE anio=? AND trimestre=?");
        $stmt->execute([$anio, $trimestre]);
        $row = $stmt->fetch();
        return $row ? $row['estado'] : 'abierto';
    } catch (Exception) {
        return 'abierto'; // Fallback seguro si la tabla no existe aún
    }
}

/**
 * Comprueba si un trimestre está cerrado (presentado a AEAT).
 */
function trimestreCerrado(int $anio, int $trimestre): bool {
    return estadoTrimestre($anio, $trimestre) === 'cerrado';
}

/**
 * Lista todos los trimestres fiscales con su estado.
 */
function listarTrimestresFiscales(?int $anio = null, ?string $estado = null): array {
    try {
        $db = getDB();
        $where = ["1=1"];
        $params = [];
        if ($anio !== null) { $where[] = "anio=?"; $params[] = $anio; }
        if ($estado !== null) { $where[] = "estado=?"; $params[] = $estado; }
        $sql = "SELECT * FROM trimestres_fiscales WHERE " . implode(' AND ', $where) . " ORDER BY anio DESC, trimestre DESC";
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    } catch (Exception) {
        return []; // Fallback si la tabla no existe
    }
}

/**
 * Cierra un trimestre fiscal (lo marca como presentado).
 */
function cerrarTrimestre(int $anio, int $trimestre, ?string $notas = null): bool {
    try {
        $db = getDB();
        $usuarioId = $_SESSION['usuario_id'] ?? null;
        $db->prepare(
            "UPDATE trimestres_fiscales
             SET estado='cerrado', fecha_cierre=CURDATE(), usuario_cierre=?, notas_cierre=?
             WHERE anio=? AND trimestre=?"
        )->execute([$usuarioId, $notas, $anio, $trimestre]);

        // Auditoría
        $db->prepare(
            "INSERT INTO auditoria_trimestres (anio, trimestre, accion, usuario_id, notas)
             VALUES (?, ?, 'cerrar', ?, ?)"
        )->execute([$anio, $trimestre, $usuarioId, $notas]);

        return true;
    } catch (Exception) {
        return false;
    }
}

/**
 * Abre un trimestre fiscal (lo marca como no presentado).
 */
function abrirTrimestre(int $anio, int $trimestre, ?string $notas = null): bool {
    try {
        $db = getDB();
        $usuarioId = $_SESSION['usuario_id'] ?? null;
        $db->prepare(
            "UPDATE trimestres_fiscales
             SET estado='abierto', fecha_cierre=NULL, usuario_cierre=NULL, notas_cierre=NULL
             WHERE anio=? AND trimestre=?"
        )->execute([$anio, $trimestre]);

        // Auditoría
        $db->prepare(
            "INSERT INTO auditoria_trimestres (anio, trimestre, accion, usuario_id, notas)
             VALUES (?, ?, 'abrir', ?, ?)"
        )->execute([$anio, $trimestre, $usuarioId, $notas]);

        return true;
    } catch (Exception) {
        return false;
    }
}

/**
 * Valida si se puede modificar/crear una factura en un trimestre.
 * Devuelve ['ok' => bool, 'error' => ?string]
 */
function validarTrimestreEditable(int $anio, int $trimestre): array {
    if (trimestreCerrado($anio, $trimestre)) {
        return ['ok' => false, 'error' => "El trimestre $trimestre/$anio está cerrado (presentado a la AEAT). No se pueden modificar facturas."];
    }
    return ['ok' => true];
}

// ─── Siguiente número de factura ─────────────────────────────
// Usa LAST_INSERT_ID(expr) para un incremento atómico sin race condition.
// Compatible con instalaciones existentes: inicializa numeracion.ultimo
// a partir del máximo real en facturas_emitidas para evitar desincronías.
function siguienteNumeroFactura(): string {
    $pref    = getConfig('factura_prefijo', 'F');
    $usaAnio = getConfig('factura_usa_anio', true);
    $digitos = (int)getConfig('factura_digitos', 5);
    $anio    = (int)date('Y');
    $db      = getDB();

    // Calcular el máximo número real emitido este año desde facturas_emitidas
    // Esto evita desincronías si numeracion.ultimo queda desfasado
    $anioStr = $usaAnio ? (string)$anio : '';
    $patron  = $pref . $anioStr . '%';
    $stmt = $db->prepare(
        "SELECT COALESCE(MAX(CAST(SUBSTRING(numero, ?) AS UNSIGNED)), 0)
         FROM facturas_emitidas
         WHERE numero LIKE ?"
    );
    $offset = strlen($pref . $anioStr) + 1; // posición donde empieza el número
    $stmt->execute([$offset, $patron]);
    $maxReal = (int)$stmt->fetchColumn();

    // Sincronizar numeracion.ultimo si está por debajo del máximo real
    $db->prepare("INSERT IGNORE INTO numeracion (anio, ultimo) VALUES (?, ?)")
       ->execute([$anio, $maxReal]);
    $db->prepare(
        "UPDATE numeracion SET ultimo = ? WHERE anio = ? AND ultimo < ?"
    )->execute([$maxReal, $anio, $maxReal]);

    // Incremento atómico — LAST_INSERT_ID(expr) es scoped a la conexión
    $db->prepare("UPDATE numeracion SET ultimo = LAST_INSERT_ID(ultimo + 1) WHERE anio = ?")
       ->execute([$anio]);
    $ultimo = (int)$db->query("SELECT LAST_INSERT_ID()")->fetchColumn();

    $numeroStr = str_pad($ultimo, $digitos, '0', STR_PAD_LEFT);
    return $pref . $anioStr . $numeroStr;
}

// ─── Siguiente número de proforma ────────────────────────────
// Serie independiente de la fiscal. Una proforma no es una factura y no
// debe consumir números de la serie de facturas.
function siguienteNumeroProforma(): string {
    $pref    = getConfig('proforma_prefijo', 'P');
    $usaAnio = getConfig('factura_usa_anio', true);
    $digitos = (int)getConfig('factura_digitos', 5);
    $anio    = (int)date('Y');
    $db      = getDB();

    if ($pref === '') $pref = 'P';
    $anioStr = $usaAnio ? (string)$anio : '';
    $patron  = $pref . $anioStr . '%';
    $offset  = strlen($pref . $anioStr) + 1;

    // Sincronizar con el máximo real de proformas por si la tabla de
    // numeración quedó desfasada.
    $stmt = $db->prepare(
        "SELECT COALESCE(MAX(CAST(SUBSTRING(numero, ?) AS UNSIGNED)), 0)
         FROM facturas_emitidas
         WHERE tipo_factura='proforma' AND numero LIKE ?"
    );
    $stmt->execute([$offset, $patron]);
    $maxReal = (int)$stmt->fetchColumn();

    $db->prepare("INSERT IGNORE INTO numeracion_proforma (anio, ultimo) VALUES (?, ?)")
       ->execute([$anio, $maxReal]);
    $db->prepare("UPDATE numeracion_proforma SET ultimo = ? WHERE anio = ? AND ultimo < ?")
       ->execute([$maxReal, $anio, $maxReal]);
    $db->prepare("UPDATE numeracion_proforma SET ultimo = LAST_INSERT_ID(ultimo + 1) WHERE anio = ?")
       ->execute([$anio]);
    $ultimo = (int)$db->query("SELECT LAST_INSERT_ID()")->fetchColumn();

    return $pref . $anioStr . str_pad($ultimo, $digitos, '0', STR_PAD_LEFT);
}

// ─── Emitir un borrador ──────────────────────────────────────
// Asigna el número definitivo y bloquea la factura. Solo actúa sobre
// borradores: una factura ya emitida no se modifica, se rectifica.
// El FOR UPDATE evita que dos peticiones emitan el mismo borrador.
function emitirFactura(int $id): array {
    $db = getDB();
    try {
        $db->beginTransaction();

        $st = $db->prepare("SELECT id, numero, estado, fecha, cliente_id, cliente_nombre, cliente_nif,
                                   cliente_direccion, cliente_cp, cliente_ciudad, cliente_provincia,
                                   base_imponible, porcentaje_iva, cuota_iva, porcentaje_irpf, cuota_irpf,
                                   total, liquido, notas, tipo_factura, rectifica_a, motivo_rectificacion,
                                   trimestre, trimestre_manual
                            FROM facturas_emitidas WHERE id=? FOR UPDATE");
        $st->execute([$id]);
        $f = $st->fetch();
        if (!$f) {
            $db->rollBack();
            return ['ok' => false, 'error' => 'La factura no existe.'];
        }
        if ($f['estado'] !== 'borrador') {
            $db->rollBack();
            return ['ok' => false, 'error' => 'Solo se pueden emitir borradores.'];
        }

        // Revalidar el trimestre en el momento de emitir: el borrador puede
        // haberse guardado antes de que ese trimestre se cerrara. Se usa el
        // mismo periodo que los informes de ventas: YEAR(fecha) y el
        // trimestre efectivo (manual o natural).
        $anioFiscal  = (int)date('Y', strtotime($f['fecha']));
        $trimNatural = (int)$f['trimestre'];
        $trimFiscal  = (int)($f['trimestre_manual'] ?? $trimNatural);
        $valTrimestre = validarTrimestreEditable($anioFiscal, $trimFiscal);
        if (!$valTrimestre['ok']) {
            $db->rollBack();
            return ['ok' => false, 'error' => $valTrimestre['error']];
        }

        $numero = siguienteNumeroFactura();

        // Refrescar los datos fiscales del cliente en el momento de emitir.
        // Si el cliente ya no existe, se conserva el snapshot del borrador.
        $cli = !empty($f['cliente_id']) ? getCliente((int)$f['cliente_id']) : null;

        // Registro Veri*Factu dentro de la misma transacción: si la huella o
        // el XML fallan, no se emite la factura ni se consume el número.
        $facturaReg = array_merge($f, [
            'id'                 => $id,
            'numero'             => $numero,
            'cliente_nombre'     => ($cli['nombre'] ?? '') ?: $f['cliente_nombre'],
            'cliente_nif'        => ($cli['nif'] ?? '') ?: $f['cliente_nif'],
            'cliente_direccion'  => ($cli['direccion'] ?? '') ?: $f['cliente_direccion'],
            'cliente_cp'         => ($cli['cp'] ?? '') ?: $f['cliente_cp'],
            'cliente_ciudad'     => ($cli['ciudad'] ?? '') ?: $f['cliente_ciudad'],
            'cliente_provincia'  => ($cli['provincia'] ?? '') ?: $f['cliente_provincia'],
            'tipo_factura'       => $f['tipo_factura'] ?: 'normal',
        ]);

        $errorDestinatario = verifactuValidarDestinatario(
            $facturaReg['cliente_nif'],
            $facturaReg['cliente_nombre'],
            $facturaReg['cliente_direccion'],
            $facturaReg['cliente_cp'],
            $facturaReg['cliente_ciudad'],
            $facturaReg['cliente_provincia']
        );
        if ($errorDestinatario !== null) {
            throw new InvalidArgumentException($errorDestinatario);
        }
        $stLineas = $db->prepare("SELECT descripcion FROM facturas_emitidas_lineas
                                  WHERE factura_id=? ORDER BY orden, id");
        $stLineas->execute([$id]);
        $lineasReg = $stLineas->fetchAll(PDO::FETCH_ASSOC);
        $registro  = verifactuRegistrarAlta($db, $facturaReg, $lineasReg, 'alta');

        $stSellar = $db->prepare("UPDATE facturas_emitidas
                      SET numero=?, estado='emitida', emitida_en=NOW(),
                          cliente_nombre=COALESCE(?, cliente_nombre),
                          cliente_nif=COALESCE(?, cliente_nif),
                          cliente_direccion=COALESCE(?, cliente_direccion),
                          cliente_cp=COALESCE(?, cliente_cp),
                          cliente_ciudad=COALESCE(?, cliente_ciudad),
                          cliente_provincia=COALESCE(?, cliente_provincia),
                          huella=?, registro_alta_id=?
                      WHERE id=? AND estado='borrador'");
        $stSellar->execute([
               $numero,
               ($cli['nombre'] ?? '') ?: null,
               ($cli['nif'] ?? '') ?: null,
               ($cli['direccion'] ?? '') ?: null,
               ($cli['cp'] ?? '') ?: null,
               ($cli['ciudad'] ?? '') ?: null,
               ($cli['provincia'] ?? '') ?: null,
               $registro['huella'],
               $registro['registro_id'],
               $id,
           ]);
        if ($stSellar->rowCount() !== 1) {
            throw new RuntimeException('La factura cambió de estado antes de sellar el registro Veri*Factu.');
        }
        $db->commit();

        auditLog('facturas_emitidas', $id, 'emitir',
                 ['estado' => 'borrador', 'numero' => null],
                 ['estado' => 'emitida', 'numero' => $numero]);

        return ['ok' => true, 'numero' => $numero];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('Error al emitir factura ' . $id . ': ' . $e->getMessage());
        $error = $e instanceof InvalidArgumentException
            ? $e->getMessage()
            : 'No se pudo emitir la factura ni su registro Veri*Factu. Inténtalo de nuevo.';
        return ['ok' => false, 'error' => $error];
    }
}

// ─── Eliminar un borrador ────────────────────────────────────
// Un borrador no es una factura, así que se borra físicamente. Solo se
// permite sobre borradores; las líneas se eliminan en CASCADE.
function eliminarBorrador(int $id): array {
    $db = getDB();
    try {
        $db->beginTransaction();

        $st = $db->prepare("SELECT id, estado, numero, cliente_nombre, total
                            FROM facturas_emitidas WHERE id=? FOR UPDATE");
        $st->execute([$id]);
        $f = $st->fetch();
        if (!$f) {
            $db->rollBack();
            return ['ok' => false, 'error' => 'El borrador no existe.'];
        }
        if ($f['estado'] !== 'borrador') {
            $db->rollBack();
            return ['ok' => false, 'error' => 'Solo se pueden eliminar borradores.'];
        }

        $del = $db->prepare("DELETE FROM facturas_emitidas WHERE id=? AND estado='borrador'");
        $del->execute([$id]);
        if ($del->rowCount() !== 1) {
            $db->rollBack();
            return ['ok' => false, 'error' => 'El borrador ya no está disponible.'];
        }
        $db->commit();

        auditLog('facturas_emitidas', $id, 'eliminar', $f, null);

        return ['ok' => true];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('Error al eliminar borrador ' . $id . ': ' . $e->getMessage());
        return ['ok' => false, 'error' => 'No se pudo eliminar el borrador. Inténtalo de nuevo.'];
    }
}

// ─── Rectificativas ──────────────────────────────────────────
// Devuelve las rectificativas que corrigen una factura, de la más
// antigua a la más reciente.
function getRectificativasDe(int $facturaId): array {
    try {
        $st = getDB()->prepare(
            "SELECT id, numero, fecha, total, estado, motivo_rectificacion
             FROM facturas_emitidas
             WHERE rectifica_a=? AND tipo_factura='rectificativa'
             ORDER BY fecha, id"
        );
        $st->execute([$facturaId]);
        return $st->fetchAll();
    } catch (PDOException) {
        // Migración de rectificativas aún no aplicada: la vista sigue funcionando.
        return [];
    }
}

// ─── Proformas ───────────────────────────────────────────────
// Una proforma es un documento no fiscal: no computa en libros ni modelos
// y no se rectifica. Se convierte en un borrador de factura y se conserva
// como histórico.

// Factura creada a partir de una proforma (NULL si aún no se convirtió).
function getFacturaDeProforma(int $proformaId): array|false {
    try {
        $st = getDB()->prepare(
            "SELECT id, numero, estado, fecha, total
             FROM facturas_emitidas
             WHERE proforma_origen_id=? AND estado <> 'cancelada'
             ORDER BY id DESC LIMIT 1"
        );
        $st->execute([$proformaId]);
        return $st->fetch();
    } catch (PDOException) {
        // Migración de proformas aún no aplicada.
        return false;
    }
}

// Convierte una proforma en un borrador normal, copiando datos y líneas.
// La proforma se mantiene intacta (solo queda vinculada por la nueva factura).
function convertirProformaEnBorrador(int $proformaId): array {
    $db = getDB();
    try {
        $db->beginTransaction();

        $st = $db->prepare("SELECT * FROM facturas_emitidas WHERE id=? FOR UPDATE");
        $st->execute([$proformaId]);
        $p = $st->fetch();
        if (!$p) {
            $db->rollBack();
            return ['ok' => false, 'error' => 'La proforma no existe.'];
        }
        if (($p['tipo_factura'] ?? 'normal') !== 'proforma') {
            $db->rollBack();
            return ['ok' => false, 'error' => 'El documento no es una proforma.'];
        }

        $existente = getFacturaDeProforma($proformaId);
        if ($existente) {
            $db->rollBack();
            $ref = $existente['numero'] ?: ('borrador #' . $existente['id']);
            return ['ok' => false,
                    'error' => "Esta proforma ya se convirtió en la factura {$ref}.",
                    'factura_id' => (int)$existente['id']];
        }

        $hoy   = date('Y-m-d');
        $notas = trim((string)($p['notas'] ?? ''));
        $notas = ($notas !== '' ? $notas . "\n\n" : '')
               . "Creada desde la proforma {$p['numero']}.";

        $db->prepare(
            "INSERT INTO facturas_emitidas
             (numero,fecha,fecha_vencimiento,cliente_id,cliente_nombre,cliente_nif,
              cliente_direccion,cliente_cp,cliente_ciudad,cliente_provincia,
              base_imponible,porcentaje_iva,cuota_iva,porcentaje_irpf,cuota_irpf,
              total,liquido,notas,estado,emitida_en,tipo_factura,proforma_origen_id,
              trimestre,trimestre_manual)
             VALUES (NULL,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'borrador',NULL,'normal',?,?,NULL)"
        )->execute([
            $hoy, $p['fecha_vencimiento'] ?: null, $p['cliente_id'],
            $p['cliente_nombre'], $p['cliente_nif'],
            $p['cliente_direccion'] ?? null, $p['cliente_cp'] ?? null,
            $p['cliente_ciudad'] ?? null, $p['cliente_provincia'] ?? null,
            $p['base_imponible'], $p['porcentaje_iva'], $p['cuota_iva'],
            $p['porcentaje_irpf'], $p['cuota_irpf'], $p['total'], $p['liquido'],
            $notas, $proformaId, trimestre($hoy),
        ]);
        $nuevoId = (int)$db->lastInsertId();

        $db->prepare(
            "INSERT INTO facturas_emitidas_lineas
             (factura_id,orden,cantidad,descripcion,precio,total)
             SELECT ?, orden, cantidad, descripcion, precio, total
             FROM facturas_emitidas_lineas WHERE factura_id=? ORDER BY orden"
        )->execute([$nuevoId, $proformaId]);

        $db->commit();

        auditLog('facturas_emitidas', $nuevoId, 'convertir_proforma',
                 ['proforma_id' => $proformaId, 'numero' => $p['numero']],
                 ['factura_id' => $nuevoId, 'estado' => 'borrador']);

        return ['ok' => true, 'id' => $nuevoId];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('Error al convertir proforma ' . $proformaId . ': ' . $e->getMessage());
        return ['ok' => false, 'error' => 'No se pudo convertir la proforma. Inténtalo de nuevo.'];
    }
}

// Elimina una proforma no convertida (documento no fiscal).
function eliminarProforma(int $id): array {
    $db = getDB();
    try {
        $db->beginTransaction();

        $st = $db->prepare("SELECT id, tipo_factura, numero, cliente_nombre, total
                            FROM facturas_emitidas WHERE id=? FOR UPDATE");
        $st->execute([$id]);
        $p = $st->fetch();
        if (!$p) {
            $db->rollBack();
            return ['ok' => false, 'error' => 'La proforma no existe.'];
        }
        if (($p['tipo_factura'] ?? 'normal') !== 'proforma') {
            $db->rollBack();
            return ['ok' => false, 'error' => 'Solo se pueden eliminar proformas.'];
        }
        if (getFacturaDeProforma($id)) {
            $db->rollBack();
            return ['ok' => false, 'error' => 'La proforma ya se convirtió en factura y no se puede eliminar.'];
        }

        $del = $db->prepare("DELETE FROM facturas_emitidas WHERE id=? AND tipo_factura='proforma'");
        $del->execute([$id]);
        if ($del->rowCount() !== 1) {
            $db->rollBack();
            return ['ok' => false, 'error' => 'La proforma ya no está disponible.'];
        }
        $db->commit();

        auditLog('facturas_emitidas', $id, 'eliminar_proforma', $p, null);

        return ['ok' => true];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('Error al eliminar proforma ' . $id . ': ' . $e->getMessage());
        return ['ok' => false, 'error' => 'No se pudo eliminar la proforma. Inténtalo de nuevo.'];
    }
}

// ─── CSRF ────────────────────────────────────────────────────
function csrfToken(): string {
    if (session_status() === PHP_SESSION_NONE) session_start();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrfField(): string {
    return '<input type="hidden" name="csrf_token" value="' . csrfToken() . '">';
}

// $ajaxMode=true: devuelve JSON de error en lugar de redirigir (para endpoints AJAX)
function csrfVerify(bool $ajaxMode = false): void {
    $provided = $_POST['csrf_token'] ?? '';
    if (hash_equals(csrfToken(), $provided)) return;

    if ($ajaxMode) {
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'error' => 'La sesión se ha cerrado por inactividad.']);
        exit;
    }
    flash('Petición inválida. Vuelve a intentarlo.', 'error');
    $back = $_SERVER['HTTP_REFERER'] ?? '/';
    header('Location: ' . $back);
    exit;
}

// ─── Audit trail ─────────────────────────────────────────────
// Registra operaciones financieras. Nunca lanza excepción — el audit
// no debe interrumpir la operación principal.
function auditLog(
    string  $tabla,
    ?int    $registroId,
    string  $accion,
    ?array  $antes    = null,
    ?array  $despues  = null
): void {
    try {
        $db = getDB();
        $db->prepare(
            "INSERT INTO auditoria
             (tabla, registro_id, accion, datos_antes, datos_despues, usuario, usuario_id, ip)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
        )->execute([
            $tabla,
            $registroId,
            $accion,
            $antes   !== null ? json_encode($antes,   JSON_UNESCAPED_UNICODE) : null,
            $despues !== null ? json_encode($despues, JSON_UNESCAPED_UNICODE) : null,
            $_SESSION['usuario_nombre'] ?? 'sistema',
            $_SESSION['usuario_id']     ?? null,
            $_SERVER['REMOTE_ADDR']     ?? null,
        ]);
    } catch (Exception) {
        // Silencioso: el audit nunca debe romper la operación contable
    }
}

// ─── CRUD helpers ────────────────────────────────────────────
function getClientes(bool $soloActivos = true): array {
    $db  = getDB();
    $sql = "SELECT * FROM clientes" . ($soloActivos ? " WHERE activo=1" : "") . " ORDER BY nombre";
    return $db->query($sql)->fetchAll();
}
function getCliente(int $id): array|false {
    $st = getDB()->prepare("SELECT * FROM clientes WHERE id=?");
    $st->execute([$id]);
    return $st->fetch();
}
function getProveedores(bool $soloActivos = true): array {
    $db  = getDB();
    $sql = "SELECT * FROM proveedores" . ($soloActivos ? " WHERE activo=1" : "") . " ORDER BY nombre";
    return $db->query($sql)->fetchAll();
}
function getProveedor(int $id): array|false {
    $st = getDB()->prepare("SELECT * FROM proveedores WHERE id=?");
    $st->execute([$id]);
    return $st->fetch();
}

// ─── Facturas ────────────────────────────────────────────────
/**
 * Obtiene facturas emitidas filtradas por año y trimestre.
 * Usa el trimestre efectivo (COALESCE(trimestre_manual, trimestre)).
 * Por defecto excluye borradores y proformas: no son facturas fiscales.
 */
function getFacturasEmitidas(int $anio = 0, int $trim = 0, bool $incluirBorradores = false): array {
    $db   = getDB();
    $where = ["1=1"];
    $params = [];
    if (!$incluirBorradores) {
        $where[] = "fe.estado <> 'borrador'";
        $where[] = "COALESCE(fe.tipo_factura,'normal') <> 'proforma'";
    }
    if ($anio) { $where[] = "YEAR(fecha)=?"; $params[] = $anio; }
    if ($trim) { $where[] = "COALESCE(trimestre_manual, trimestre)=?"; $params[] = $trim; }
    $sql = "SELECT fe.*, c.nombre AS cliente_nombre_actual
            FROM facturas_emitidas fe
            LEFT JOIN clientes c ON c.id = fe.cliente_id
            WHERE " . implode(' AND ', $where) . "
            ORDER BY fecha DESC, COALESCE(fe.numero,'') DESC";
    $st = $db->prepare($sql);
    $st->execute($params);
    return $st->fetchAll();
}
function getFacturaEmitida(int $id): array|false {
    $st = getDB()->prepare(
        "SELECT fe.*, c.nombre AS cliente_nombre_actual, c.nif AS cliente_nif_actual
         FROM facturas_emitidas fe
         LEFT JOIN clientes c ON c.id = fe.cliente_id
         WHERE fe.id=?"
    );
    $st->execute([$id]);
    return $st->fetch();
}
function getLineasFactura(int $facturaId): array {
    $st = getDB()->prepare("SELECT * FROM facturas_emitidas_lineas WHERE factura_id=? ORDER BY orden");
    $st->execute([$facturaId]);
    return $st->fetchAll();
}
/**
 * Obtiene facturas recibidas filtradas por año, trimestre y categoría.
 * Usa el trimestre efectivo (COALESCE(trimestre_manual, trimestre)).
 */
function getFacturasRecibidas(int $anio = 0, int $trim = 0, string $categoria = ''): array {
    $db     = getDB();
    $where  = ["1=1"];
    $params = [];
    if ($anio)      { $where[] = "COALESCE(fr.anio_fiscal, YEAR(fr.fecha))=?";  $params[] = $anio; }
    if ($trim)      { $where[] = "COALESCE(fr.trimestre_manual, fr.trimestre)=?"; $params[] = $trim; }
    if ($categoria) { $where[] = "fr.categoria=?";    $params[] = $categoria; }
    $sql = "SELECT fr.*, p.nombre AS proveedor_nombre_actual,
                   COALESCE(fr.trimestre_manual, fr.trimestre) AS trimestre_efectivo,
                   COALESCE(fr.anio_fiscal, YEAR(fr.fecha))    AS anio_fiscal_efectivo
            FROM facturas_recibidas fr
            LEFT JOIN proveedores p ON p.id = fr.proveedor_id
            WHERE " . implode(' AND ', $where) . "
            ORDER BY fr.fecha DESC";
    $st = $db->prepare($sql);
    $st->execute($params);
    return $st->fetchAll();
}

/**
 * Obtiene las líneas de una factura recibida.
 */
function getLineasFacturaRecibida(int $facturaId): array {
    try {
        $st = getDB()->prepare(
            "SELECT id, orden, cantidad, descripcion, precio, total
             FROM facturas_recibidas_lineas
             WHERE factura_id = ?
             ORDER BY orden, id"
        );
        $st->execute([$facturaId]);
        return $st->fetchAll();
    } catch (PDOException) {
        // La migración aún no se ha aplicado en esta instalación.
        return [];
    }
}

/**
 * Reemplaza las líneas de una factura recibida.
 * Ignora filas completamente vacías.
 */
function guardarLineasFacturaRecibida(int $facturaId, array $lineas): void {
    $db = getDB();
    $db->prepare("DELETE FROM facturas_recibidas_lineas WHERE factura_id = ?")
       ->execute([$facturaId]);

    $orden = 0;
    foreach ($lineas as $linea) {
        $descripcion = trim((string)($linea['descripcion'] ?? ''));
        $cantidad    = (float)($linea['cantidad'] ?? 1);
        $precio      = (float)($linea['precio'] ?? 0);
        $total       = isset($linea['total'])
            ? (float)$linea['total']
            : round($cantidad * $precio, 2);

        if ($descripcion === '' && $precio == 0.0 && $total == 0.0) {
            continue;
        }

        $db->prepare(
            "INSERT INTO facturas_recibidas_lineas
             (factura_id, orden, cantidad, descripcion, precio, total)
             VALUES (?, ?, ?, ?, ?, ?)"
        )->execute([
            $facturaId,
            $orden++,
            $cantidad,
            mb_substr($descripcion !== '' ? $descripcion : 'Sin concepto', 0, 300),
            $precio,
            $total,
        ]);
    }
}

// ─── Resumen fiscal ──────────────────────────────────────────
function resumenTrimestral(int $anio, int $trim): array {
    $db = getDB();

    // ── Ventas: totales + desglose por tipo IVA ──────────────────────────────
    // Usa trimestre efectivo: COALESCE(trimestre_manual, trimestre)
    $ve = $db->prepare(
        "SELECT
            COALESCE(SUM(base_imponible),0)                                              base,
            COALESCE(SUM(cuota_iva),0)                                                   iva,
            COALESCE(SUM(cuota_irpf),0)                                                  irpf,
            COALESCE(SUM(CASE WHEN porcentaje_iva=21 THEN base_imponible ELSE 0 END),0)  base_21,
            COALESCE(SUM(CASE WHEN porcentaje_iva=21 THEN cuota_iva      ELSE 0 END),0)  iva_21,
            COALESCE(SUM(CASE WHEN porcentaje_iva=10 THEN base_imponible ELSE 0 END),0)  base_10,
            COALESCE(SUM(CASE WHEN porcentaje_iva=10 THEN cuota_iva      ELSE 0 END),0)  iva_10,
            COALESCE(SUM(CASE WHEN porcentaje_iva=4  THEN base_imponible ELSE 0 END),0)  base_4,
            COALESCE(SUM(CASE WHEN porcentaje_iva=4  THEN cuota_iva      ELSE 0 END),0)  iva_4
         FROM facturas_emitidas
         WHERE YEAR(fecha)=? AND COALESCE(trimestre_manual, trimestre)=? AND estado NOT IN ('borrador','cancelada')
           AND COALESCE(tipo_factura,'normal') <> 'proforma'"
    );
    $ve->execute([$anio, $trim]);
    $ventas = $ve->fetch();

    // ── Compras: totales bruto/deducible + desglose por tipo IVA ─────────────
    // IVA deducible efectivo = cuota_iva * (pct_iva_deducible / 100)
    // Usa trimestre efectivo: COALESCE(trimestre_manual, trimestre)
    $co = $db->prepare(
        "SELECT
            COALESCE(SUM(base_imponible),0)                                                           base,
            COALESCE(SUM(cuota_iva),0)                                                                iva_bruto,
            COALESCE(SUM(cuota_iva * pct_iva_deducible / 100),0)                                      iva_deducible,
            COALESCE(SUM(CASE WHEN porcentaje_iva=21 THEN base_imponible                ELSE 0 END),0) base_21,
            COALESCE(SUM(CASE WHEN porcentaje_iva=21 THEN cuota_iva*pct_iva_deducible/100 ELSE 0 END),0) iva_21,
            COALESCE(SUM(CASE WHEN porcentaje_iva=10 THEN base_imponible                ELSE 0 END),0) base_10,
            COALESCE(SUM(CASE WHEN porcentaje_iva=10 THEN cuota_iva*pct_iva_deducible/100 ELSE 0 END),0) iva_10,
            COALESCE(SUM(CASE WHEN porcentaje_iva=4  THEN base_imponible                ELSE 0 END),0) base_4,
            COALESCE(SUM(CASE WHEN porcentaje_iva=4  THEN cuota_iva*pct_iva_deducible/100 ELSE 0 END),0) iva_4
         FROM facturas_recibidas
         WHERE COALESCE(anio_fiscal, YEAR(fecha))=? AND COALESCE(trimestre_manual, trimestre)=?"
    );
    $co->execute([$anio, $trim]);
    $compras = $co->fetch();

    // Costes de personal — solo si el módulo está activo y las tablas existen
    $mesInicio = ($trim - 1) * 3 + 1;
    $mesFin    = $mesInicio + 2;
    $sueldos = $ss_empresa = $cuota_autonomo = 0.0;

    if (getConfig('modulo_empleados', false)) {
        try {
            $em = $db->prepare(
                "SELECT COALESCE(SUM(salario_pagado),0) sueldos,
                        COALESCE(SUM(ss_empresa),0)     ss_empresa
                 FROM retenciones_empleados WHERE anio=? AND mes BETWEEN ? AND ?"
            );
            $em->execute([$anio, $mesInicio, $mesFin]);
            $personal   = $em->fetch();
            $sueldos    = (float)$personal['sueldos'];
            $ss_empresa = (float)$personal['ss_empresa'];
        } catch (PDOException) { /* tabla aún no migrada */ }

        try {
            $au = $db->prepare(
                "SELECT COALESCE(SUM(importe),0) cuota
                 FROM cuotas_autonomo WHERE anio=? AND mes BETWEEN ? AND ?"
            );
            $au->execute([$anio, $mesInicio, $mesFin]);
            $cuota_autonomo = (float)$au->fetchColumn();
        } catch (PDOException) { /* tabla aún no migrada */ }
    }

    $total_gastos  = (float)$compras['base'] + $sueldos + $ss_empresa + $cuota_autonomo;
    $iva_deducible = (float)$compras['iva_deducible'];
    $iva_resultado = (float)$ventas['iva'] - $iva_deducible;

    return [
        // ── Existentes (compatibilidad total con código consumidor) ──
        'ventas_base'    => (float)$ventas['base'],
        'ventas_iva'     => (float)$ventas['iva'],
        'ventas_irpf'    => (float)$ventas['irpf'],
        'compras_base'   => (float)$compras['base'],
        'compras_iva'    => $iva_deducible,          // CORREGIDO: ahora es el deducible efectivo
        'sueldos'        => $sueldos,
        'ss_empresa'     => $ss_empresa,
        'cuota_autonomo' => $cuota_autonomo,
        'total_gastos'   => $total_gastos,
        'iva_resultado'  => $iva_resultado,          // CORREGIDO: usa deducible efectivo
        'rendimiento'    => (float)$ventas['base'] - $total_gastos,

        // ── Nuevos: IVA bruto (informativo) ──
        'compras_iva_bruto' => (float)$compras['iva_bruto'],

        // ── Nuevos: ventas desglosadas por tipo (→ Modelo 303 casillas 01-09) ──
        'ventas_base_21' => (float)$ventas['base_21'],
        'ventas_iva_21'  => (float)$ventas['iva_21'],
        'ventas_base_10' => (float)$ventas['base_10'],
        'ventas_iva_10'  => (float)$ventas['iva_10'],
        'ventas_base_4'  => (float)$ventas['base_4'],
        'ventas_iva_4'   => (float)$ventas['iva_4'],

        // ── Nuevos: compras deducibles desglosadas por tipo (→ Modelo 303 casilla 29) ──
        'compras_base_21' => (float)$compras['base_21'],
        'compras_iva_21'  => (float)$compras['iva_21'],
        'compras_base_10' => (float)$compras['base_10'],
        'compras_iva_10'  => (float)$compras['iva_10'],
        'compras_base_4'  => (float)$compras['base_4'],
        'compras_iva_4'   => (float)$compras['iva_4'],
    ];
}

// ─── Flash messages ──────────────────────────────────────────
function flash(string $msg, string $type = 'success'): void {
    $_SESSION['flash'] = ['msg' => $msg, 'type' => $type];
}
function showFlash(): string {
    if (!isset($_SESSION['flash'])) return '';
    $f   = $_SESSION['flash'];
    unset($_SESSION['flash']);
    $cls = $f['type'] === 'success' ? 'alert-success' : 'alert-danger';
    return '<div class="alert ' . $cls . ' alert-dismissible fade show" role="alert">'
         . e($f['msg'])
         . '<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>';
}

// ─── Redirect ────────────────────────────────────────────────
function redirect(string $url): void {
    header('Location: ' . $url);
    exit;
}

// ─── Backup completo (ZIP: database.sql + assets/logo.png) ──────────────
function generateBackupZip(string $targetPath): void {
    if (!class_exists('ZipArchive')) {
        throw new Exception('La extensión ZipArchive no está disponible en este servidor.');
    }

    $zip = new ZipArchive();
    if ($zip->open($targetPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new Exception('No se pudo crear el archivo ZIP en ' . basename($targetPath) . '.');
    }

    // Volcado completo de BD
    $zip->addFromString('database.sql', generateSQLDump());

    // Logo de empresa (archivo user-specific, no está en el repositorio)
    $logo = __DIR__ . '/../assets/logo.png';
    if (file_exists($logo)) {
        $zip->addFile($logo, 'assets/logo.png');
    }

    if ($zip->close() === false) {
        throw new Exception('Error al finalizar el archivo ZIP.');
    }
}

// ─── Volcado SQL (Backup) ─────────────────────────────────────
function generateSQLDump(): string {
    $db = getDB();
    $tables = [];
    $res = $db->query("SHOW TABLES");
    while ($r = $res->fetch(PDO::FETCH_NUM)) {
        if ($r[0] !== 'sessions') $tables[] = $r[0];
    }

    $out  = "-- Backup Libro Contable — v" . (defined('APP_VERSION') ? APP_VERSION : '?') . " — " . date('Y-m-d H:i:s') . "\n";
    $out .= "SET FOREIGN_KEY_CHECKS=0;\n\n";

    foreach ($tables as $t) {
        $create = $db->query("SHOW CREATE TABLE `$t`")->fetch(PDO::FETCH_NUM);
        $out .= "DROP TABLE IF EXISTS `$t`;\n" . $create[1] . ";\n\n";

        $rows = $db->query("SELECT * FROM `$t`")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $cols = implode("`, `", array_keys($row));
            $vals = array_map(fn($v) => $v === null ? 'NULL' : $db->quote($v), array_values($row));
            $out .= "INSERT INTO `$t` (`$cols`) VALUES (" . implode(", ", $vals) . ");\n";
        }
        $out .= "\n";
    }

    // Datos de empresa desde constantes PHP (INSERT IGNORE: solo si no existen ya en configuracion).
    // Garantiza que el backup siempre contiene los datos de empresa aunque el usuario
    // no los haya guardado nunca desde ajustes/empresa.php.
    $empresaConst = [
        'empresa_nombre'   => defined('EMPRESA_NOMBRE')   ? EMPRESA_NOMBRE   : '',
        'empresa_sociedad' => defined('EMPRESA_SOCIEDAD') ? EMPRESA_SOCIEDAD : '',
        'empresa_cif'      => defined('EMPRESA_CIF')      ? EMPRESA_CIF      : '',
        'empresa_dir1'     => defined('EMPRESA_DIR1')     ? EMPRESA_DIR1     : '',
        'empresa_dir2'     => defined('EMPRESA_DIR2')     ? EMPRESA_DIR2     : '',
        'empresa_tel'      => defined('EMPRESA_TEL')      ? EMPRESA_TEL      : '',
        'empresa_email'    => defined('EMPRESA_EMAIL')    ? EMPRESA_EMAIL    : '',
        'empresa_web'      => defined('EMPRESA_WEB')      ? EMPRESA_WEB      : '',
        'empresa_banco'    => defined('EMPRESA_BANCO')    ? EMPRESA_BANCO    : '',
        'empresa_iban'     => defined('EMPRESA_IBAN')     ? EMPRESA_IBAN     : '',
        'empresa_iva_def'  => defined('EMPRESA_IVA')      ? EMPRESA_IVA      : '',
        'empresa_irpf_def' => defined('EMPRESA_IRPF')     ? EMPRESA_IRPF     : '',
    ];
    $out .= "-- Datos de empresa (fallback desde config/database.php)\n";
    foreach ($empresaConst as $clave => $valor) {
        if ($valor !== '') {
            $out .= "INSERT IGNORE INTO `configuracion` (`clave`, `valor`) VALUES ("
                  . $db->quote($clave) . ", " . $db->quote((string)$valor) . ");\n";
        }
    }
    $out .= "\n";

    $out .= "SET FOREIGN_KEY_CHECKS=1;\n";
    return $out;
}

// ─── Categorías de gasto ─────────────────────────────────────
function getCategoriasGasto(bool $soloActivas = true): array {
    $db  = getDB();
    $sql = "SELECT id, nombre, pct_iva_deducible, pct_irpf_deducible, codigo_aeat, activa
            FROM categorias_gasto"
         . ($soloActivas ? " WHERE activa = 1" : "")
         . " ORDER BY nombre";
    return $db->query($sql)->fetchAll();
}

function getCategoriaGasto(int $id): array|false {
    $st = getDB()->prepare(
        "SELECT id, nombre, pct_iva_deducible, pct_irpf_deducible, codigo_aeat, activa
         FROM categorias_gasto WHERE id = ?"
    );
    $st->execute([$id]);
    return $st->fetch();
}

// ─── Ayuda contextual ────────────────────────────────────────
/**
 * Devuelve un icono de interrogación con tooltip Bootstrap 5.
 * Los tooltips se inicializan globalmente en footer.php.
 */
function helpTip(string $tip, string $placement = 'top'): string {
    return ' <i class="bi bi-info-circle-fill help-tip"'
         . ' data-bs-toggle="tooltip"'
         . ' data-bs-placement="' . $placement . '"'
         . ' data-bs-title="' . htmlspecialchars($tip, ENT_QUOTES, 'UTF-8') . '"></i>';
}

// ─── Empleados ────────────────────────────────────────────────
function getEmpleados(bool $soloActivos = true): array {
    $db  = getDB();
    $sql = "SELECT id, nombre, nif, puesto, salario_mensual, porcentaje_irpf,
                   porcentaje_ss_empresa, porcentaje_ss_empleado, fecha_alta, activo
            FROM empleados" . ($soloActivos ? " WHERE activo=1" : "") . " ORDER BY nombre";
    return $db->query($sql)->fetchAll();
}
function getEmpleado(int $id): array|false {
    $st = getDB()->prepare(
        "SELECT id, nombre, nif, puesto, salario_mensual, porcentaje_irpf,
                porcentaje_ss_empresa, porcentaje_ss_empleado, fecha_alta, activo
         FROM empleados WHERE id=?"
    );
    $st->execute([$id]);
    return $st->fetch();
}
function resumenModelo111(int $anio, int $trim): array {
    $mesInicio = ($trim - 1) * 3 + 1;
    $mesFin    = $mesInicio + 2;
    $st = getDB()->prepare(
        "SELECT COUNT(DISTINCT empleado_id) AS perceptores,
                COALESCE(SUM(salario_pagado), 0) AS base,
                COALESCE(SUM(retencion_irpf), 0) AS retenciones
         FROM retenciones_empleados
         WHERE anio=? AND mes BETWEEN ? AND ?"
    );
    $st->execute([$anio, $mesInicio, $mesFin]);
    return $st->fetch() ?: ['perceptores' => 0, 'base' => 0.0, 'retenciones' => 0.0];
}
