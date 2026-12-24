<?php
/**
 * Cargador mínimo de variables de entorno para secretos locales.
 *
 * El archivo real no debe estar en la raíz del proyecto ni en el ZIP.
 * Por defecto se lee:
 *   - CONTABLE_ENV_FILE, si está definida; o
 *   - %LOCALAPPDATA%\Contable\.env en Windows.
 *
 * Formato: KEY=valor, una por línea. Admite comentarios con # y valores
 * entre comillas. Expande %VARIABLE% en los valores (rutas de Windows).
 * Nunca sobrescribe una variable ya presente en el entorno.
 */

function loadEnvFile(string $path): void {
    if (!is_file($path) || !is_readable($path)) return;

    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) return;

    foreach ($lines as $line) {
        // Tolerar BOM UTF-8 al inicio del archivo.
        if (str_starts_with($line, "\xEF\xBB\xBF")) {
            $line = substr($line, 3);
        }
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }

        [$key, $value] = explode('=', $line, 2);
        $key   = trim($key);
        $value = trim($value);

        if ($key === '' || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key)) {
            continue;
        }

        // Quitar comillas exteriores, conservando espacios interiores.
        if (strlen($value) >= 2) {
            $first = $value[0];
            $last  = $value[strlen($value) - 1];
            if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                $value = substr($value, 1, -1);
            }
        }

        // Expandir %LOCALAPPDATA%, %USERPROFILE%, etc.
        $value = preg_replace_callback('/%([A-Za-z_][A-Za-z0-9_]*)%/', function ($m) {
            $v = getenv($m[1]);
            return $v === false ? $m[0] : $v;
        }, $value);

        if (getenv($key) === false) {
            putenv($key . '=' . $value);
            $_ENV[$key]    = $value;
            $_SERVER[$key] = $value;
        }
    }
}

function loadEnv(): void {
    $path = getenv('CONTABLE_ENV_FILE') ?: '';

    if ($path === '') {
        $local = getenv('LOCALAPPDATA');
        if ($local !== false && $local !== '') {
            $path = rtrim($local, '\\/') . DIRECTORY_SEPARATOR . 'Contable' . DIRECTORY_SEPARATOR . '.env';
        }
    }

    if ($path !== '') {
        loadEnvFile($path);
    }
}
