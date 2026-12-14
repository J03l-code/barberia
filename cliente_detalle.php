<?php
/**
 * KORTZEN - Detalle Completo de Cliente (Panel Admin)
 * Diseño de alto contraste con tarjetas oscuras legibles e impecables
 */
require_once 'config.php';
requireLogin();
$currentUser = getCurrentUser();

if (isBarbero()) {
    header('Location: barber-dashboard.php?error=' . urlencode('Solo el administrador puede ver el perfil completo del cliente.'));
    exit;
}

$cliente_id = intval($_GET['id'] ?? 0);

if ($cliente_id <= 0) {
    header('Location: clientes.php');
    exit;
}

$pdo = getConnection();

// Asegurar columnas de control (puntos, bloqueo, cancelaciones, incidencias)
try {
    $pdo->exec("ALTER TABLE clientes ADD COLUMN puntos INT DEFAULT 0 AFTER telefono");
} catch (Exception $e) {}
asegurarColumnasControlClientes($pdo);

// Obtener datos del cliente
$stmtC = $pdo->prepare("SELECT * FROM clientes WHERE id = ?");
$stmtC->execute([$cliente_id]);
$cliente = $stmtC->fetch(PDO::FETCH_ASSOC);

if (!$cliente) {
    header('Location: clientes.php?error=Cliente no encontrado');
    exit;
}

// Historial completo de citas
$stmtH = $pdo->prepare("
    SELECT c.*, s.nombre as servicio_nombre, CASE WHEN c.reasignacion_pendiente=1 THEN 'Sin barbero asignado' ELSE b.nombre END as barbero_nombre, suc.nombre as sucursal_nombre
    FROM citas c
    LEFT JOIN servicios s ON c.servicio_id = s.id
    LEFT JOIN usuarios b ON c.barbero_id = b.id
    LEFT JOIN sucursales suc ON c.sucursal_id = suc.id
    WHERE c.cliente_id = ?
    ORDER BY c.fecha_hora DESC
");
$stmtH->execute([$cliente_id]);
$historialCitas = $stmtH->fetchAll(PDO::FETCH_ASSOC);

// Estadísticas del cliente
$totalCitas = count($historialCitas);
$citasCompletadas = 0;
$citasCanceladas = 0;
$citasNoAsistio = 0;
$citasProximas = 0;
$totalGastado = 0;
$ahoraStr = date('Y-m-d H:i:s');
$resumenBarberosCli = [];

foreach ($historialCitas as $h) {
    $bNom = $h['barbero_nombre'] ?? 'Por asignar';
    if (!isset($resumenBarberosCli[$bNom])) {
        $resumenBarberosCli[$bNom] = ['total' => 0, 'completadas' => 0, 'canceladas' => 0, 'no_asistio' => 0];
    }
    $resumenBarberosCli[$bNom]['total']++;
    if ($h['estado'] === 'completada') {
        $citasCompletadas++;
        $resumenBarberosCli[$bNom]['completadas']++;
        $totalGastado += floatval($h['precio_final'] ?? 0);
    } elseif ($h['estado'] === 'cancelada') {
        $citasCanceladas++;
        $resumenBarberosCli[$bNom]['canceladas']++;
    } elseif ($h['estado'] === 'no_asistio') {
        $citasNoAsistio++;
        $resumenBarberosCli[$bNom]['no_asistio']++;
    } elseif (in_array($h['estado'], ['pendiente', 'confirmada', 'en_atencion'], true) && ($h['fecha_hora'] ?? '') >= $ahoraStr) {
        $citasProximas++;
    }
}
$cerradasCli = $citasCompletadas + $citasCanceladas + $citasNoAsistio;
$baseTasaCli = $cerradasCli > 0 ? $cerradasCli : ($totalCitas > 0 ? $totalCitas : 1);
$pctCompCli = $totalCitas > 0 ? round(($citasCompletadas / $baseTasaCli) * 100, 1) : 0;
$pctCancCli = $totalCitas > 0 ? round(($citasCanceladas / $baseTasaCli) * 100, 1) : 0;
$pctNoAsCli = $totalCitas > 0 ? round(($citasNoAsistio / $baseTasaCli) * 100, 1) : 0;
$esBloqueadoCli = intval($cliente['bloqueado'] ?? 0) === 1;
$csrfCliDet = htmlspecialchars(generateCSRFToken(), ENT_QUOTES, 'UTF-8');

$pageTitle = 'Detalle de Cliente: ' . htmlspecialchars($cliente['nombre']);
include 'includes/header.php';
?>

<?php 
$backUrl = isBarbero() ? 'barber-dashboard.php' : 'clientes.php';
$backText = isBarbero() ? 'Volver a mi Panel' : 'Volver a Clientes';
?>
<div class="page-header" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 14px; margin-bottom: 24px;">
    <div>
        <a href="<?php echo $backUrl; ?>" style="color: #6B7280; text-decoration: none; font-size: 0.84rem; font-weight: 700; display: inline-flex; align-items: center; gap: 6px; transition: color 0.2s;">
            <i class="fas fa-arrow-left"></i> <?php echo $backText; ?>
        </a>
        <h1 class="page-title" style="margin: 6px 0 0 0; color: #111827; font-weight: 900; font-size: 1.75rem; letter-spacing: -0.02em;"><?php echo htmlspecialchars($cliente['nombre']); ?></h1>
    </div>
    <?php if (!isBarbero()): ?>
    <div style="display: flex; gap: 10px;">
        <a href="clientes_editar.php?id=<?php echo $cliente['id']; ?>" class="btn btn-secondary" style="background: #FFFFFF; color: #111827; border: 1px solid #D1D5DB; padding: 9px 16px; border-radius: 8px; font-weight: 700; font-size: 0.82rem; text-decoration: none; display: inline-flex; align-items: center; gap: 7px; box-shadow: 0 1px 2px rgba(0,0,0,0.04);">
            <i class="fas fa-user-edit" style="color: #4B5563;"></i> EDITAR DATOS
        </a>
    </div>
    <?php endif; ?>
</div>

<?php if (isset($_GET['success'])): ?>
    <div class="alert alert-success" style="padding: 12px 16px; background: #ECFDF5; color: #065F46; border: 1px solid #A7F3D0; border-left: 3px solid #059669; border-radius: 8px; margin-bottom: 20px; font-weight: 700; font-size: 0.88rem; display: flex; align-items: center; gap: 10px;">
        <i class="fas fa-check-circle" style="color: #059669; font-size: 1rem;"></i> <?php echo htmlspecialchars($_GET['success']); ?>
    </div>
<?php endif; ?>

<!-- Grid de Información General -->
<div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 18px; margin-bottom: 20px; align-items: stretch;">
    
    <!-- Tarjeta de Datos Personales -->
    <div style="background: #FFFFFF; border: 1px solid #E5E7EB; border-radius: 10px; padding: 22px 24px; color: #111827; box-shadow: 0 1px 3px rgba(0,0,0,0.04); display: flex; flex-direction: column; justify-content: space-between; box-sizing: border-box;">
        <div>
            <h3 style="font-size: 0.96rem; font-weight: 800; color: #111827; margin: 0 0 16px 0; border-bottom: 1px solid #F3F4F6; padding-bottom: 12px; display: flex; align-items: center; gap: 9px; letter-spacing: 0.01em;">
                <i class="fas fa-address-card" style="color: #6B7280;"></i> Datos de Contacto y Cuenta
            </h3>
            
            <div style="display: flex; flex-direction: column; gap: 12px; font-size: 0.88rem;">
                <div style="display: flex; justify-content: space-between; align-items: center; gap: 12px; border-bottom: 1px solid #F3F4F6; padding-bottom: 10px;">
                    <span style="color: #6B7280; font-weight: 600;">Email</span>
                    <strong style="color: #111827; font-weight: 700; word-break: break-word; text-align: right;"><?php echo $cliente['email'] ? htmlspecialchars($cliente['email']) : 'Sin registrar'; ?></strong>
                </div>
                <?php if (!isBarbero()): ?>
                <div style="display: flex; justify-content: space-between; align-items: center; gap: 12px; border-bottom: 1px solid #F3F4F6; padding-bottom: 10px;">
                    <span style="color: #6B7280; font-weight: 600;">Teléfono</span>
                    <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap; justify-content: flex-end;">
                        <strong style="color: #111827; font-weight: 700;"><?php echo $cliente['telefono'] ? htmlspecialchars(formatPhoneDisplay($cliente['telefono'])) : 'Sin registrar'; ?></strong>
                        <?php if (!empty($cliente['telefono'])): 
                            $wa_phone = formatPhoneForWhatsapp($cliente['telefono']);
                        ?>
                            <a href="https://wa.me/<?php echo $wa_phone; ?>" target="_blank" rel="noopener noreferrer" style="background: #16A34A; color: #FFFFFF; padding: 5px 11px; border-radius: 6px; text-decoration: none; font-weight: 700; font-size: 0.76rem; display: inline-flex; align-items: center; gap: 5px;">
                                <i class="fab fa-whatsapp" style="font-size: 0.88rem;"></i> WhatsApp
                            </a>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endif; ?>
                <div style="display: flex; justify-content: space-between; align-items: center; gap: 12px; padding-bottom: 4px;">
                    <span style="color: #6B7280; font-weight: 600;">Fecha de Registro</span>
                    <strong style="color: #111827; font-weight: 700;"><?php echo date('d/m/Y H:i', strtotime($cliente['fecha_creacion'])); ?></strong>
                </div>
            </div>
        </div>

        <?php if (!empty($cliente['notas'])): ?>
            <div style="background: #F9FAFB; padding: 12px 14px; border-radius: 8px; margin-top: 14px; border: 1px solid #E5E7EB;">
                <span style="color: #6B7280; font-weight: 800; display: block; margin-bottom: 4px; font-size: 0.72rem; text-transform: uppercase; letter-spacing: 0.04em;">Notas del Barbero / Admin</span>
                <p style="margin: 0; color: #374151; font-size: 0.85rem; line-height: 1.45;"><?php echo nl2br(htmlspecialchars($cliente['notas'])); ?></p>
            </div>
        <?php endif; ?>
    </div>

    <!-- Tarjeta de Gestión de Puntos KORTZEN -->
    <div style="background: #FFFFFF; border: 1px solid #E5E7EB; border-top: 3px solid #C0A062; border-radius: 10px; padding: 22px 24px; color: #111827; display: flex; flex-direction: column; justify-content: space-between; box-shadow: 0 1px 3px rgba(0,0,0,0.04); box-sizing: border-box;">
        <div>
            <div style="display: flex; justify-content: space-between; align-items: center; gap: 10px; margin-bottom: 14px; border-bottom: 1px solid #F3F4F6; padding-bottom: 12px;">
                <h3 style="font-size: 0.96rem; font-weight: 800; color: #111827; margin: 0; display: flex; align-items: center; gap: 9px; letter-spacing: 0.01em;">
                    <i class="fas fa-award" style="color: #B48A3E;"></i> Puntos KORTZEN (Fidelidad)
                </h3>
                <span style="background: #FEF9EC; color: #92702A; border: 1px solid #E8D5A3; padding: 3px 10px; border-radius: 999px; font-weight: 700; font-size: 0.74rem; display: inline-flex; align-items: center; gap: 5px; white-space: nowrap;">
                    <?php 
                        $pts = intval($cliente['puntos'] ?? 0);
                        if ($pts >= 1500) echo '<i class="fas fa-crown"></i> Nivel Oro';
                        elseif ($pts >= 500) echo '<i class="fas fa-medal"></i> Nivel Plata';
                        else echo '<i class="fas fa-medal"></i> Nivel Bronce';
                    ?>
                </span>
            </div>

            <div style="font-size: 2.3rem; font-weight: 900; color: #111827; margin-bottom: 6px; line-height: 1.05;">
                <?php echo number_format(intval($cliente['puntos'] ?? 0)); ?> <span style="font-size: 1rem; color: #B48A3E; font-weight: 700;">pts</span>
            </div>
            
            <p style="font-size: 0.82rem; color: #6B7280; margin: 0 0 16px 0; line-height: 1.45;">
                Los puntos se acumulan automáticamente por cada cita finalizada (+100 pts) o pueden ser ajustados manualmente desde aquí.
            </p>
        </div>

        <!-- Formulario Alineado para Modificar Puntos -->
        <form method="POST" action="api/clientes_action.php" style="background: #F9FAFB; padding: 12px 14px; border-radius: 8px; border: 1px solid #E5E7EB; display: flex; gap: 10px; align-items: flex-end; flex-wrap: wrap;">
            <input type="hidden" name="action" value="update_puntos">
            <input type="hidden" name="id" value="<?php echo $cliente['id']; ?>">
            <input type="hidden" name="redirect_to" value="cliente_detalle.php?id=<?php echo $cliente['id']; ?>">
            
            <div style="flex: 1; min-width: 140px;">
                <label style="font-size: 0.7rem; color: #6B7280; font-weight: 700; display: block; margin-bottom: 5px; text-transform: uppercase; letter-spacing: 0.05em;">Editar Puntos Totales</label>
                <input type="number" name="puntos" value="<?php echo intval($cliente['puntos'] ?? 0); ?>" required min="0" 
                       style="width: 100%; height: 40px; padding: 0 12px; background: #FFFFFF; border: 1px solid #D1D5DB; color: #111827; border-radius: 6px; font-weight: 700; font-size: 0.95rem; box-sizing: border-box; outline: none;">
            </div>
            
            <button type="submit" style="height: 40px; padding: 0 16px; background: #111111; color: #FFFFFF; border: none; border-radius: 6px; font-weight: 700; cursor: pointer; text-transform: uppercase; font-size: 0.76rem; letter-spacing: 0.04em; display: inline-flex; align-items: center; justify-content: center; gap: 7px; box-sizing: border-box; white-space: nowrap;">
                <i class="fas fa-save"></i> Guardar Puntos
            </button>
        </form>
    </div>

</div>

<!-- Alertas de Conducta y Bloqueo (Exclusivo Admin) -->
<?php if ($esBloqueadoCli || $citasCanceladas >= 2 || $citasNoAsistio > 0): ?>
<div style="display:flex;flex-direction:column;gap:10px;margin-bottom:18px;">
    <?php if ($esBloqueadoCli): ?>
        <div style="background:#FEF2F2;border:1px solid #FECACA;border-left:3px solid #DC2626;color:#991B1B;padding:12px 16px;border-radius:8px;font-weight:700;font-size:0.85rem;display:flex;align-items:center;gap:10px;">
            <i class="fas fa-lock" style="color:#DC2626;"></i>
            <span>Este cliente está bloqueado para reservas en línea.<?php echo !empty($cliente['motivo_bloqueo']) ? ' Motivo: ' . htmlspecialchars($cliente['motivo_bloqueo']) : ''; ?></span>
        </div>
    <?php endif; ?>
    <?php if ($citasCanceladas >= 2 || $citasNoAsistio > 0): ?>
        <div style="background:#FFFBEB;border:1px solid #FDE68A;border-left:3px solid #D97706;color:#92400E;padding:12px 16px;border-radius:8px;font-weight:700;font-size:0.85rem;display:flex;align-items:center;gap:10px;">
            <i class="fas fa-exclamation-triangle" style="color:#D97706;"></i>
            <span>Alerta de reincidencia:
            <?php if ($citasCanceladas >= 2) echo "Este cliente ya ha cancelado {$citasCanceladas} citas antes. "; ?>
            <?php if ($citasNoAsistio > 0) echo "No asistió {$citasNoAsistio} " . ($citasNoAsistio === 1 ? 'vez' : 'veces') . "."; ?></span>
        </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<!-- Control de Bloqueo y Notas Internas -->
<div style="background:#FFFFFF;border:1px solid #E5E7EB;border-radius:10px;padding:18px 20px;margin-bottom:18px;box-shadow:0 1px 3px rgba(0,0,0,0.04);display:flex;flex-wrap:wrap;gap:16px;align-items:flex-end;justify-content:space-between;">
    <div style="flex:1;min-width:260px;">
        <label style="display:flex;align-items:center;gap:7px;font-size:0.72rem;color:#6B7280;font-weight:800;text-transform:uppercase;letter-spacing:0.05em;margin-bottom:8px;"><i class="fas fa-sticky-note" style="color:#6B7280;"></i> Notas / Incidencias del Cliente (Solo Admin)</label>
        <div style="display:flex;gap:8px;align-items:stretch;">
            <textarea id="cliDetNotas" rows="2" placeholder="Ej: No vino y no contestó, vino pero no pagó..." style="flex:1;background:#FFFFFF;border:1px solid #D1D5DB;color:#111827;border-radius:6px;padding:8px 10px;font-size:0.85rem;font-family:inherit;outline:none;resize:vertical;"><?php echo htmlspecialchars($cliente['notas'] ?? ''); ?></textarea>
            <button type="button" onclick="guardarNotasClienteDet()" style="background:#111111;color:#FFFFFF;border:none;border-radius:6px;padding:10px 16px;font-weight:700;font-size:0.78rem;cursor:pointer;white-space:nowrap;">Guardar Nota</button>
        </div>
    </div>
    <div style="display:flex;flex-direction:column;gap:8px;align-items:flex-end;">
        <button type="button" id="btnToggleBloqDet" onclick="toggleBloqueoClienteDet(<?php echo $esBloqueadoCli ? '0' : '1'; ?>)" style="padding:10px 16px;border-radius:6px;font-weight:700;font-size:0.78rem;cursor:pointer;display:inline-flex;align-items:center;gap:7px;letter-spacing:0.03em;white-space:nowrap;<?php echo $esBloqueadoCli ? 'background:#ECFDF5;color:#047857;border:1px solid #A7F3D0;' : 'background:#FEF2F2;color:#B91C1C;border:1px solid #FECACA;'; ?>">
            <?php echo $esBloqueadoCli ? '<i class="fas fa-unlock"></i> DESBLOQUEAR CLIENTE' : '<i class="fas fa-lock"></i> BLOQUEAR PARA RESERVAS'; ?>
        </button>
    </div>
</div>

<!-- KPIs del Cliente -->
<div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(145px, 1fr)); gap: 12px; margin-bottom: 18px;">
    <div style="background: #FFFFFF; border: 1px solid #E5E7EB; border-top: 3px solid #374151; padding: 16px; border-radius: 8px; text-align: center; box-shadow: 0 1px 2px rgba(0,0,0,0.03);">
        <div style="font-size: 0.7rem; color: #6B7280; font-weight: 700; letter-spacing: 0.05em; text-transform: uppercase;">TOTAL AGENDADAS</div>
        <div style="font-size: 1.75rem; font-weight: 900; color: #111827; margin-top: 4px;"><?php echo $totalCitas; ?></div>
    </div>
    <div style="background: #FFFFFF; border: 1px solid #E5E7EB; border-top: 3px solid #059669; padding: 16px; border-radius: 8px; text-align: center; box-shadow: 0 1px 2px rgba(0,0,0,0.03);">
        <div style="font-size: 0.7rem; color: #6B7280; font-weight: 700; letter-spacing: 0.05em; text-transform: uppercase;">FINALIZADAS</div>
        <div style="font-size: 1.75rem; font-weight: 900; color: #059669; margin-top: 4px;"><?php echo $citasCompletadas; ?></div>
    </div>
    <div style="background: #FFFFFF; border: 1px solid #E5E7EB; border-top: 3px solid #DC2626; padding: 16px; border-radius: 8px; text-align: center; box-shadow: 0 1px 2px rgba(0,0,0,0.03);">
        <div style="font-size: 0.7rem; color: #6B7280; font-weight: 700; letter-spacing: 0.05em; text-transform: uppercase;">CANCELADAS</div>
        <div style="font-size: 1.75rem; font-weight: 900; color: #DC2626; margin-top: 4px;"><?php echo $citasCanceladas; ?></div>
    </div>
    <div style="background: #FFFFFF; border: 1px solid #E5E7EB; border-top: 3px solid #D97706; padding: 16px; border-radius: 8px; text-align: center; box-shadow: 0 1px 2px rgba(0,0,0,0.03);">
        <div style="font-size: 0.7rem; color: #6B7280; font-weight: 700; letter-spacing: 0.05em; text-transform: uppercase;">NO ASISTIÓ</div>
        <div style="font-size: 1.75rem; font-weight: 900; color: #D97706; margin-top: 4px;"><?php echo $citasNoAsistio; ?></div>
    </div>
    <div style="background: #FFFFFF; border: 1px solid #E5E7EB; border-top: 3px solid #2563EB; padding: 16px; border-radius: 8px; text-align: center; box-shadow: 0 1px 2px rgba(0,0,0,0.03);">
        <div style="font-size: 0.7rem; color: #6B7280; font-weight: 700; letter-spacing: 0.05em; text-transform: uppercase;">PRÓXIMAS</div>
        <div style="font-size: 1.75rem; font-weight: 900; color: #2563EB; margin-top: 4px;"><?php echo $citasProximas; ?></div>
    </div>
    <div style="background: #111111; border: 1px solid #111111; border-top: 3px solid #C0A062; padding: 16px; border-radius: 8px; text-align: center; box-shadow: 0 1px 3px rgba(0,0,0,0.08);">
        <div style="font-size: 0.7rem; color: #9CA3AF; font-weight: 700; letter-spacing: 0.05em; text-transform: uppercase;">TOTAL INVERTIDO</div>
        <div style="font-size: 1.65rem; font-weight: 900; color: #C0A062; margin-top: 4px;">$<?php echo number_format($totalGastado, 2); ?></div>
    </div>
</div>

<!-- Barra visual de cumplimiento y resumen por barbero -->
<div style="background:#FFFFFF;border:1px solid #E5E7EB;border-radius:10px;padding:16px 20px;margin-bottom:18px;box-shadow:0 1px 3px rgba(0,0,0,0.04);color:#111827;">
    <div style="display:flex;justify-content:space-between;align-items:center;font-size:0.78rem;font-weight:700;margin-bottom:10px;flex-wrap:wrap;gap:8px;">
        <span style="text-transform:uppercase;letter-spacing:0.05em;color:#374151;">Indicador Visual de Cumplimiento</span>
        <span style="display:inline-flex;align-items:center;gap:12px;color:#4B5563;flex-wrap:wrap;">
            <span style="display:inline-flex;align-items:center;gap:5px;"><span style="display:inline-block;width:7px;height:7px;border-radius:50%;background:#059669;"></span><?php echo $pctCompCli; ?>% Finalizadas</span>
            <span style="display:inline-flex;align-items:center;gap:5px;"><span style="display:inline-block;width:7px;height:7px;border-radius:50%;background:#DC2626;"></span><?php echo $pctCancCli; ?>% Canceladas</span>
            <span style="display:inline-flex;align-items:center;gap:5px;"><span style="display:inline-block;width:7px;height:7px;border-radius:50%;background:#D97706;"></span><?php echo $pctNoAsCli; ?>% No asistió</span>
        </span>
    </div>
    <div style="height:8px;background:#E5E7EB;border-radius:999px;overflow:hidden;display:flex;">
        <div style="width:<?php echo $pctCompCli; ?>%;background:#059669;"></div>
        <div style="width:<?php echo $pctCancCli; ?>%;background:#DC2626;"></div>
        <div style="width:<?php echo $pctNoAsCli; ?>%;background:#D97706;"></div>
    </div>
    <?php if (!empty($resumenBarberosCli)): ?>
        <div style="display:flex;flex-wrap:wrap;gap:8px;margin-top:12px;">
            <?php foreach ($resumenBarberosCli as $bN => $bStats): ?>
                <span style="background:#F9FAFB;border:1px solid #E5E7EB;border-radius:6px;padding:5px 10px;font-size:0.76rem;color:#374151;display:inline-flex;align-items:center;gap:6px;">
                    <i class="fas fa-cut" style="font-size:0.68rem;color:#6B7280;"></i>
                    <strong style="color:#111827;"><?php echo htmlspecialchars($bN); ?></strong>: <?php echo (int) $bStats['total']; ?> citas (<span style="color:#059669;font-weight:700;"><?php echo (int) $bStats['completadas']; ?> fin.</span><?php if ($bStats['canceladas'] > 0) echo ', <span style="color:#DC2626;font-weight:700;">' . (int) $bStats['canceladas'] . ' canc.</span>'; ?><?php if ($bStats['no_asistio'] > 0) echo ', <span style="color:#D97706;font-weight:700;">' . (int) $bStats['no_asistio'] . ' no asistió</span>'; ?>)
                </span>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<!-- Tabla de Historial Completo de Citas -->
<div style="background: #FFFFFF; border: 1px solid #E5E7EB; padding: 20px 24px; border-radius: 10px; color: #111827; box-shadow: 0 1px 3px rgba(0,0,0,0.04);">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;margin-bottom:16px;">
        <h3 style="font-size: 0.98rem; font-weight: 800; margin: 0; color: #111827; display: flex; align-items: center; gap: 9px; letter-spacing: 0.01em;">
            <i class="fas fa-history" style="color: #6B7280;"></i> Historial Completo de Citas & Servicios
        </h3>
        <div style="display:flex;gap:6px;flex-wrap:wrap;">
            <button type="button" onclick="filtrarTablaCliDet('todas', this)" class="cli-det-tab" style="padding:6px 12px;border-radius:6px;border:1px solid #111111;background:#111111;color:#FFFFFF;font-weight:700;font-size:0.75rem;cursor:pointer;">Todas</button>
            <button type="button" onclick="filtrarTablaCliDet('completada', this)" class="cli-det-tab" style="padding:6px 12px;border-radius:6px;border:1px solid #D1D5DB;background:#FFFFFF;color:#374151;font-weight:700;font-size:0.75rem;cursor:pointer;">Finalizadas</button>
            <button type="button" onclick="filtrarTablaCliDet('cancelada', this)" class="cli-det-tab" style="padding:6px 12px;border-radius:6px;border:1px solid #D1D5DB;background:#FFFFFF;color:#374151;font-weight:700;font-size:0.75rem;cursor:pointer;">Canceladas</button>
            <button type="button" onclick="filtrarTablaCliDet('no_asistio', this)" class="cli-det-tab" style="padding:6px 12px;border-radius:6px;border:1px solid #D1D5DB;background:#FFFFFF;color:#374151;font-weight:700;font-size:0.75rem;cursor:pointer;">No asistió</button>
        </div>
    </div>

    <div style="overflow-x: auto;">
        <table class="table" style="width: 100%; text-align: left; border-collapse: collapse;">
            <thead>
                <tr style="border-bottom: 1px solid #E5E7EB; color: #6B7280; font-size: 0.72rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.05em;">
                    <th style="padding: 11px 12px; background: #F9FAFB;">FECHA Y HORA</th>
                    <th style="padding: 11px 12px; background: #F9FAFB;">SERVICIO</th>
                    <th style="padding: 11px 12px; background: #F9FAFB;">BARBERO</th>
                    <th style="padding: 11px 12px; background: #F9FAFB;">SUCURSAL</th>
                    <th style="padding: 11px 12px; background: #F9FAFB;">PRECIO</th>
                    <th style="padding: 11px 12px; background: #F9FAFB;">ESTADO / CANCELACIÓN</th>
                    <th style="padding: 11px 12px; background: #F9FAFB;">INCIDENCIA</th>
                </tr>
            </thead>
            <tbody>
                <?php if (count($historialCitas) > 0): ?>
                    <?php foreach ($historialCitas as $cita): 
                        $ts = strtotime($cita['fecha_hora']);
                        $estBg = '#F3F4F6'; $estTxt = '#374151'; $estBdr = '#E5E7EB';
                        if ($cita['estado'] === 'completada') { $estBg = '#ECFDF5'; $estTxt = '#047857'; $estBdr = '#A7F3D0'; }
                        elseif ($cita['estado'] === 'confirmada') { $estBg = '#EFF6FF'; $estTxt = '#1D4ED8'; $estBdr = '#BFDBFE'; }
                        elseif ($cita['estado'] === 'pendiente') { $estBg = '#FFFBEB'; $estTxt = '#B45309'; $estBdr = '#FDE68A'; }
                        elseif ($cita['estado'] === 'cancelada') { $estBg = '#FEF2F2'; $estTxt = '#B91C1C'; $estBdr = '#FECACA'; }
                        elseif ($cita['estado'] === 'no_asistio') { $estBg = '#FFF7ED'; $estTxt = '#C2410C'; $estBdr = '#FDBA74'; }
                    ?>
                        <tr class="cli-det-row" data-estado="<?php echo htmlspecialchars($cita['estado']); ?>" style="border-bottom: 1px solid #F3F4F6; color: #111827; font-size: 0.86rem;">
                            <td style="padding: 12px; white-space: nowrap;">
                                <strong style="color: #111827; display: block; font-weight: 700;"><?php echo date('d/m/Y', $ts); ?></strong>
                                <span style="color: #6B7280; font-size: 0.78rem; font-weight: 600;"><?php echo date('H:i', $ts); ?> hs</span>
                            </td>
                            <td style="padding: 12px; font-weight: 700; color: #111827;">
                                <?php echo htmlspecialchars($cita['servicio_nombre'] ?? 'Servicio Personalizado'); ?>
                            </td>
                            <td style="padding: 12px; color: #4B5563;">
                                <?php echo htmlspecialchars($cita['barbero_nombre'] ?? 'Por asignar'); ?>
                            </td>
                            <td style="padding: 12px; color: #4B5563;">
                                <?php echo htmlspecialchars($cita['sucursal_nombre'] ?? 'Llano Chico'); ?>
                            </td>
                            <td style="padding: 12px; font-weight: 800; color: #111827; white-space: nowrap;">
                                $<?php echo number_format(floatval($cita['precio_final'] ?? 0), 2); ?>
                            </td>
                            <td style="padding: 12px;">
                                <span style="display: inline-block; padding: 3px 9px; border-radius: 5px; font-size: 0.7rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.03em; background: <?php echo $estBg; ?>; color: <?php echo $estTxt; ?>; border: 1px solid <?php echo $estBdr; ?>;">
                                    <?php echo htmlspecialchars($cita['estado']); ?>
                                </span>
                                <?php if (!empty($cita['cancelado_por'])): ?>
                                    <div style="font-size:0.72rem;color:#B91C1C;margin-top:4px;font-weight:600;">Por: <?php echo htmlspecialchars($cita['cancelado_por']); ?></div>
                                <?php endif; ?>
                            </td>
                            <td style="padding: 12px;">
                                <div style="display:flex;gap:5px;align-items:center;">
                                    <input type="text" id="incidencia_cita_<?php echo (int) $cita['id']; ?>" value="<?php echo htmlspecialchars($cita['notas_incidencia'] ?? ''); ?>" placeholder="Ej: No contestó..." style="background:#FFFFFF;border:1px solid #D1D5DB;color:#111827;border-radius:6px;padding:5px 8px;font-size:0.78rem;width:145px;outline:none;">
                                    <button type="button" onclick="guardarIncidenciaCitaDet(<?php echo (int) $cita['id']; ?>)" title="Guardar incidencia" style="background:#111111;color:#FFFFFF;border:none;border-radius:6px;padding:6px 9px;font-size:0.74rem;font-weight:700;cursor:pointer;"><i class="fas fa-check"></i></button>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="7" style="text-align: center; padding: 36px; color: #6B7280; font-weight: 500; font-size: 0.9rem;">
                            El cliente no tiene citas ni servicios registrados aún.
                        </td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
const cliDetCsrf = "<?php echo $csrfCliDet; ?>";
const cliDetId = <?php echo (int) $cliente['id']; ?>;

function filtrarTablaCliDet(estado, btn) {
    document.querySelectorAll('.cli-det-tab').forEach(b => {
        b.style.background = '#FFFFFF';
        b.style.color = '#374151';
        b.style.borderColor = '#D1D5DB';
    });
    if (btn) {
        btn.style.background = '#111111';
        btn.style.color = '#FFFFFF';
        btn.style.borderColor = '#111111';
    }
    document.querySelectorAll('.cli-det-row').forEach(row => {
        row.style.display = (estado === 'todas' || row.dataset.estado === estado) ? '' : 'none';
    });
}

async function toggleBloqueoClienteDet(bloquear) {
    let motivo = '';
    if (bloquear === 1) {
        const resp = prompt('¿Bloquear este cliente para que no pueda agendar en línea?\nMotivo (opcional):', 'Cancelaciones / inasistencias reiteradas');
        if (resp === null) return;
        motivo = resp;
    } else if (!confirm('¿Desbloquear a este cliente para permitirle agendar nuevamente?')) {
        return;
    }
    const fd = new FormData();
    fd.set('action', 'toggle_bloqueo');
    fd.set('cliente_id', cliDetId);
    fd.set('bloqueado', bloquear);
    fd.set('motivo_bloqueo', motivo);
    fd.set('csrf_token', cliDetCsrf);
    const res = await (await fetch('api/cliente_historial.php', { method: 'POST', body: fd })).json();
    if (!res.success) { alert(res.message || 'No se pudo actualizar.'); return; }
    location.reload();
}

async function guardarNotasClienteDet() {
    const fd = new FormData();
    fd.set('action', 'guardar_notas_cliente');
    fd.set('cliente_id', cliDetId);
    fd.set('notas', document.getElementById('cliDetNotas').value);
    fd.set('csrf_token', cliDetCsrf);
    const res = await (await fetch('api/cliente_historial.php', { method: 'POST', body: fd })).json();
    if (!res.success) { alert(res.message || 'No se pudo guardar.'); return; }
    alert('Nota guardada correctamente.');
}

async function guardarIncidenciaCitaDet(citaId) {
    const inp = document.getElementById('incidencia_cita_' + citaId);
    const fd = new FormData();
    fd.set('action', 'guardar_nota_cita');
    fd.set('cliente_id', cliDetId);
    fd.set('cita_id', citaId);
    fd.set('notas_incidencia', inp ? inp.value : '');
    fd.set('csrf_token', cliDetCsrf);
    const res = await (await fetch('api/cliente_historial.php', { method: 'POST', body: fd })).json();
    if (!res.success) { alert(res.message || 'No se pudo guardar.'); return; }
    alert('Incidencia guardada.');
}
</script>

<?php include 'includes/footer.php'; ?>
