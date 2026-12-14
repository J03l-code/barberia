<?php
session_start();
require_once '../config.php';

// Verificar login
if (!isClienteLoggedIn()) {
    header('Location: ../cliente-login.php');
    exit;
}

// Verificar método POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../mis-citas.php');
    exit;
}

$citaId = intval($_POST['cita_id'] ?? 0);
$cliente = getCurrentCliente();

if (!$citaId) {
    header('Location: ../mis-citas.php?error=' . urlencode('ID de cita inválido'));
    exit;
}

try {
    $pdo = getConnection();

    asegurarColumnasControlClientes($pdo);

    // 1. Verificar que la cita pertenece al cliente
    $stmt = $pdo->prepare("
        SELECT c.id, c.barbero_id, c.sucursal_id, c.fecha_hora, c.estado, COALESCE(s.nombre, 'Servicio') AS servicio_nombre
        FROM citas c
        LEFT JOIN servicios s ON s.id = c.servicio_id
        WHERE c.id = ? AND c.cliente_id = ?
    ");
    $stmt->execute([$citaId, $cliente['id']]);
    $cita = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$cita) {
        throw new Exception('Cita no encontrada o no tienes permiso.');
    }

    if (($cita['estado'] ?? '') === 'cancelada') {
        throw new Exception('Esta cita ya se encuentra cancelada.');
    }

    // 2. Verificar si ya pasó la fecha o incumple el límite mínimo de cancelación (por defecto 1 hora)
    $tsCita = strtotime($cita['fecha_hora']);
    if ($tsCita < time()) {
        throw new Exception('No puedes cancelar una cita pasada.');
    }

    $politicas = obtenerPoliticasReservaCancelacion($pdo);
    $horasLimite = (int) ($politicas['horas_limite_cancelacion'] ?? 1);
    if ($horasLimite > 0 && ($tsCita - time()) < ($horasLimite * 3600)) {
        $labelH = $horasLimite === 1 ? '1 hora' : "{$horasLimite} horas";
        throw new Exception("Las citas solo se pueden cancelar con al menos {$labelH} de anticipación. Por favor contacta directamente a la barbería.");
    }

    // 3. Cancelar guardando trazabilidad de quién canceló
    $cName = trim((string) ($cliente['nombre'] ?? 'Cliente'));
    $cTel = trim((string) ($cliente['telefono'] ?? ''));
    $canceladoPor = 'Cliente: ' . $cName;
    $stmtUpdate = $pdo->prepare("UPDATE citas SET estado = 'cancelada', cancelado_por = ?, fecha_cancelacion = ? WHERE id = ?");
    $stmtUpdate->execute([$canceladoPor, date('Y-m-d H:i:s'), $citaId]);

    // 4. Notificar al barbero y a los administradores con nombre, teléfono y hora
    $fechaFmt = date('d/m/Y', $tsCita);
    $horaFmt = date('H:i', $tsCita);
    $srvNombre = (string) ($cita['servicio_nombre'] ?? 'Servicio');
    try {
        require_once __DIR__ . '/../includes/webpush_helper.php';
        notificarBarbero($pdo, (int) ($cita['barbero_id'] ?? 0), $citaId, 'cita_cancelada', [
            'cliente' => $cName,
            'telefono' => $cTel,
            'servicio' => $srvNombre,
            'fecha' => $fechaFmt,
            'hora' => $horaFmt
        ]);
        if (function_exists('notificarAdminsCancelacion')) {
            $telTxt = $cTel !== '' ? " ({$cTel})" : '';
            notificarAdminsCancelacion(
                $pdo,
                (int) ($cita['sucursal_id'] ?? 0),
                $citaId,
                'Cita Cancelada por Cliente',
                "CANCELADA por {$cName}{$telTxt} - {$srvNombre} del {$fechaFmt} a las {$horaFmt}."
            );
        }
    } catch (Exception $eNotif) {}

    // 5. Log para admins
    if (function_exists('registrarLog')) {
        $telLog = $cTel !== '' ? " ($cTel)" : '';
        registrarLog('CANCELAR', 'citas', $citaId, "El cliente '$cName'$telLog canceló su cita #$citaId ($fechaFmt $horaFmt).");
    }

    header('Location: ../mis-citas.php?success=' . urlencode('Cita cancelada correctamente.'));

} catch (Exception $e) {
    header('Location: ../mis-citas.php?error=' . urlencode($e->getMessage()));
}
