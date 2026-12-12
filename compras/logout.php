<?php
require 'config.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="es"><meta charset="utf-8"><body style="font-family:sans-serif;padding:2rem;"><h3>Método no permitido (405)</h3><p>El cierre de sesión requiere una petición POST autorizada.</p><p><a href="index.php">Volver</a></p></body></html>';
    exit;
}

requireCsrf(false);
destroyAuthSession();
header('Location: login.php');
exit;
