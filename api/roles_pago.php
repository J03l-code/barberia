<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/roles_pago.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

try {
    if (!isLoggedIn()) {
        http_response_code(401);
        throw new InvalidArgumentException('Inicia sesión para consultar los roles de pago.');
    }
    $pdo = getConnection();
    $usuario = getOperadorVenta($pdo, (int) $_SESSION['user_id']);
    $roles = obtenerRolesPagoBarberos($pdo, $usuario, $_GET);
    echo json_encode(['success' => true, 'roles' => $roles]);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('Roles de pago API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'No se pudieron calcular los roles de pago.']);
}
