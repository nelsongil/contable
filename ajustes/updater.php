<?php
/**
 * Compatibilidad: la pantalla de actualización vive ahora en /actualizar.php,
 * que no carga la cabecera y funciona aunque la aplicación esté rota.
 */
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';
requireAdmin();

header('Location: /actualizar.php', true, 302);
exit;
