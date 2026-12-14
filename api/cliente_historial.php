<?php
/**
 * KORTZEN - API de Dashboard Visual de Historial de Cliente, Notas e Incidencias y Bloqueo
 * Acceso estrictamente exclusivo para administradores.
 */
require_once __DIR__ . '/../config.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

try {
    if (!isLoggedIn()) {
        http_response_code(401);
        throw new InvalidArgumentException('Inicia sesión para continuar.');
    }

    $pdo = getConnection();
    $operador = getOperadorVenta($pdo, (int) $_SESSION['user_id']);
    if (!esAdministradorCaja($operador)) {
        http_response_code(403);
        throw new InvalidArgumentException('Solo el administrador puede ver o gestionar el historial de clientes.');
    }

    asegurarColumnasControlClientes($pdo);

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!is_string($_POST['csrf_token'] ?? null) || !verifyCSRFToken($_POST['csrf_token'])) {
            http_response_code(400);
            throw new InvalidArgumentException('La sesión del formulario expiró. Actualiza la página e intenta nuevamente.');
        }

        $action = (string) ($_POST['action'] ?? '');

        if ($action === 'toggle_bloqueo') {
            $clienteId = intval($_POST['cliente_id'] ?? 0);
            $bloquear = intval($_POST['bloqueado'] ?? 0) === 1 ? 1 : 0;
            $motivo = mb_substr(trim((string) ($_POST['motivo_bloqueo'] ?? '')), 0, 255);
            if ($clienteId <= 0) {
                throw new InvalidArgumentException('ID de cliente inválido.');
            }
            $stmtCli = $pdo->prepare('SELECT id, nombre FROM clientes WHERE id = ? LIMIT 1');
            $stmtCli->execute([$clienteId]);
            $cli = $stmtCli->fetch(PDO::FETCH_ASSOC);
            if (!$cli) {
                throw new InvalidArgumentException('Cliente no encontrado.');
            }

            $stmtUpd = $pdo->prepare('UPDATE clientes SET bloqueado = ?, motivo_bloqueo = ? WHERE id = ?');
            $stmtUpd->execute([$bloquear, $bloquear ? ($motivo !== '' ? $motivo : 'Bloqueado por inasistencias/cancelaciones reiteradas') : null, $clienteId]);

            registrarLog(
                $bloquear ? 'BLOQUEAR_CLIENTE' : 'DESBLOQUEAR_CLIENTE',
                'clientes',
                $clienteId,
                ($bloquear ? 'Cliente bloqueado para reservas: ' : 'Cliente desbloqueado: ') . $cli['nombre'] . ($bloquear && $motivo !== '' ? " ($motivo)" : '')
            );

            echo json_encode([
                'success' => true,
                'message' => $bloquear ? 'Cliente bloqueado. Ya no podrá agendar en línea.' : 'Cliente desbloqueado correctamente.',
                'dashboard' => obtenerDashboardClienteAdmin($pdo, $clienteId),
            ]);
            exit;
        }

        if ($action === 'guardar_notas_cliente') {
            $clienteId = intval($_POST['cliente_id'] ?? 0);
            $notas = mb_substr(trim((string) ($_POST['notas'] ?? '')), 0, 1500);
            if ($clienteId <= 0) {
                throw new InvalidArgumentException('ID de cliente inválido.');
            }
            $stmtUpd = $pdo->prepare('UPDATE clientes SET notas = ? WHERE id = ?');
            $stmtUpd->execute([$notas !== '' ? $notas : null, $clienteId]);

            registrarLog('EDITAR_NOTAS_CLIENTE', 'clientes', $clienteId, 'Notas internas actualizadas para cliente #' . $clienteId);

            echo json_encode([
                'success' => true,
                'message' => 'Notas del cliente guardadas.',
                'dashboard' => obtenerDashboardClienteAdmin($pdo, $clienteId),
            ]);
            exit;
        }

        if ($action === 'guardar_nota_cita') {
            $citaId = intval($_POST['cita_id'] ?? 0);
            $clienteId = intval($_POST['cliente_id'] ?? 0);
            $nota = mb_substr(trim((string) ($_POST['notas_incidencia'] ?? '')), 0, 255);
            if ($citaId <= 0 || $clienteId <= 0) {
                throw new InvalidArgumentException('Cita o cliente inválido.');
            }
            $stmtUpd = $pdo->prepare('UPDATE citas SET notas_incidencia = ? WHERE id = ? AND cliente_id = ?');
            $stmtUpd->execute([$nota !== '' ? $nota : null, $citaId, $clienteId]);

            registrarLog('NOTA_INCIDENCIA_CITA', 'citas', $citaId, 'Incidencia registrada en cita #' . $citaId . ': ' . ($nota !== '' ? $nota : '(vacío)'));

            echo json_encode([
                'success' => true,
                'message' => 'Incidencia de la cita guardada.',
                'dashboard' => obtenerDashboardClienteAdmin($pdo, $clienteId),
            ]);
            exit;
        }

        throw new InvalidArgumentException('Acción no válida.');
    }

    $clienteId = intval($_GET['cliente_id'] ?? 0);
    if ($clienteId <= 0) {
        throw new InvalidArgumentException('Especifica un cliente válido.');
    }

    echo json_encode([
        'success' => true,
        'dashboard' => obtenerDashboardClienteAdmin($pdo, $clienteId),
    ]);
} catch (InvalidArgumentException $e) {
    if (http_response_code() === 200) {
        http_response_code(400);
    }
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('API cliente_historial error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'No se pudo cargar el historial del cliente.']);
}
