<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/roles_pago.php';
require_once __DIR__ . '/../includes/roles_pago_pdf.php';

if (!isLoggedIn()) {
    http_response_code(401);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Inicia sesión para descargar el rol de pago en PDF.';
    exit;
}

try {
    $pdo = getConnection();
    $usuario = getOperadorVenta($pdo, (int) $_SESSION['user_id']);
    $roles = obtenerRolesPagoBarberos($pdo, $usuario, $_GET);

    $logoPath = __DIR__ . '/../assets/icons/icon-192.png';
    if (!is_file($logoPath)) {
        $logoPath = __DIR__ . '/../assets/icons/favicon.png';
    }

    $pdfBytes = generarRolPagoPdf($roles, $logoPath);

    $nombreArchivo = 'Rol_Pago_KORTZEN_' . ($roles['desde'] ?? date('Y-m-d')) . '_al_' . ($roles['hasta'] ?? date('Y-m-d')) . '.pdf';
    if (!empty($_GET['barbero_id']) && count($roles['barberos']) === 1) {
        $slugBarb = preg_replace('/[^A-Za-z0-9_-]+/', '_', (string) $roles['barberos'][0]['nombre']);
        $slugBarb = trim($slugBarb, '_') ?: 'Barbero';
        $nombreArchivo = 'Rol_Pago_' . $slugBarb . '_' . ($roles['desde'] ?? date('Y-m-d')) . '.pdf';
    }

    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $nombreArchivo . '"');
    header('Content-Length: ' . strlen($pdfBytes));
    header('Cache-Control: private, no-store');
    echo $pdfBytes;
} catch (Throwable $e) {
    error_log('Error generando PDF rol de pago: ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'No se pudo generar el PDF del rol de pago.';
}
