<?php
require_once 'config.php';
requireLogin();
$currentUser = getCurrentUser();

// Filtros
$estado = $_GET['estado'] ?? '';
$sucursal_id = $_GET['sucursal_id'] ?? '';
$barbero_id = $_GET['barbero_id'] ?? '';

// Filtro de fecha: Por defecto mostrar directamente solo las citas de hoy con cada barbero
// Si el usuario especifica una fecha en GET (o '?fecha=' vacía para ver todas), se respeta
if (isset($_GET['fecha'])) {
    $fecha = trim($_GET['fecha']);
} elseif (isset($_GET['todas']) || isset($_GET['limpiar'])) {
    $fecha = '';
} else {
    $fecha = date('Y-m-d'); // Por defecto: Hoy
}
$es_hoy = ($fecha === date('Y-m-d'));

// Obtener inventario para el modal de terminar cita (de todas las sucursales)
$inventario = [];
try {
    $inventario = query("SELECT i.id, i.producto, i.cantidad, i.unidad, COALESCE(i.precio, 0.00) as precio, s.nombre as sucursal 
                         FROM inventario i 
                         JOIN sucursales s ON i.sucursal_id = s.id 
                         WHERE i.cantidad > 0 
                         ORDER BY i.producto ASC, s.nombre ASC");
} catch (Exception $e) {
    // Silencioso
}

// Obtener servicios activos para selector de adicionales al cobrar
$servicios_disponibles = [];
try {
    $servicios_disponibles = query("SELECT id, nombre, precio, duracion_minutos FROM servicios WHERE activo = 1 ORDER BY nombre ASC");
} catch (Exception $e) {
    // Silencioso
}

// Obtener sucursales permitidas para este usuario
$userSucursalesIds = getUsuarioSucursalesIds($currentUser['id']);
$sucursales_lista = [];
$barberos_lista = [];

try {
    if (isAdminTecnico()) {
        $sucursales_lista = query("SELECT id, nombre FROM sucursales WHERE activo = 1 ORDER BY nombre ASC");
        $barberos_lista = query("SELECT id, nombre FROM usuarios WHERE rol IN ('barbero', 'admin_local', 'admin') AND activo = 1 ORDER BY nombre ASC");
    } elseif ($currentUser['rol'] === 'admin_local') {
        $sucursales_lista = getUsuarioSucursales($currentUser['id']);
        if (!empty($userSucursalesIds)) {
            $inSucList = implode(',', array_map('intval', $userSucursalesIds));
            $barberos_lista = query("SELECT id, nombre FROM usuarios WHERE rol IN ('barbero', 'admin_local') AND activo = 1 AND (sucursal_id IN ($inSucList) OR id = ?) ORDER BY nombre ASC", [$currentUser['id']]);
        } else {
            $barberos_lista = query("SELECT id, nombre FROM usuarios WHERE id = ? AND activo = 1", [$currentUser['id']]);
        }
    } else {
        // Barbero
        $sucursales_lista = getUsuarioSucursales($currentUser['id']);
        $barberos_lista = query("SELECT id, nombre FROM usuarios WHERE id = ?", [$currentUser['id']]);
    }
} catch (Exception $e) {
    // Silencioso
}

// Obtener citas
try {
    $sql = "SELECT c.*, 
            cl.nombre as cliente_nombre,
            cl.telefono as cliente_telefono,
            COALESCE(cl.foto_perfil, '') as cliente_foto,
            s.nombre as servicio_nombre,
            COALESCE(s.precio, 0.00) as servicio_precio,
            CASE WHEN c.reasignacion_pendiente=1 THEN 'Sin barbero asignado' ELSE u.nombre END as barbero_nombre,
            CASE WHEN c.reasignacion_pendiente=1 THEN '' ELSE COALESCE(u.foto_url, '') END as barbero_foto,
            COALESCE(u.comision_porcentaje, 50.0) as barbero_comision,
            COALESCE(u.comision_fin_semana, 50.0) as barbero_comision_finde,
            su.nombre as sucursal_nombre,
            ref.codigo_usado as referido_codigo,
            ref.descuento_aplicado as referido_descuento,
            ref.referente_id,
            ref_cli.nombre as referente_nombre,
            COALESCE((SELECT SUM(vp.cantidad * vp.precio_unitario) FROM ventas_productos vp WHERE vp.cita_id = c.id), 0.00) as total_productos,
            COALESCE((SELECT GROUP_CONCAT(CONCAT(i.producto, ' (x', vp.cantidad, ')') SEPARATOR ', ') FROM ventas_productos vp JOIN inventario i ON vp.producto_id = i.id WHERE vp.cita_id = c.id), '') as productos_vendidos_txt
            FROM citas c
            INNER JOIN clientes cl ON c.cliente_id = cl.id
            INNER JOIN servicios s ON c.servicio_id = s.id
            LEFT JOIN usuarios u ON c.barbero_id = u.id
            INNER JOIN sucursales su ON c.sucursal_id = su.id
            LEFT JOIN referidos ref ON c.id = ref.cita_id
            LEFT JOIN clientes ref_cli ON ref.referente_id = ref_cli.id
            WHERE 1=1";

    $params = [];

    // SI ES BARBERO: Solo ver sus citas
    if ($currentUser['rol'] === 'barbero') {
        $sql .= " AND c.barbero_id = ? AND c.reasignacion_pendiente = 0";
        $params[] = $currentUser['id'];
    } elseif ($currentUser['rol'] === 'admin_local') {
        // Admin Local: Solo ver citas de sus sucursales asignadas
        if (!empty($sucursal_id) && in_array(intval($sucursal_id), $userSucursalesIds)) {
            $sql .= " AND c.sucursal_id = ?";
            $params[] = intval($sucursal_id);
        } else {
            $inSucList = !empty($userSucursalesIds) ? implode(',', array_map('intval', $userSucursalesIds)) : '0';
            $sql .= " AND c.sucursal_id IN ($inSucList)";
        }
        if (!empty($barbero_id)) {
            $sql .= " AND c.barbero_id = ?";
            $params[] = $barbero_id;
        }
    } else {
        // Admin Técnico
        if (!empty($barbero_id)) {
            $sql .= " AND c.barbero_id = ?";
            $params[] = $barbero_id;
        }
        if (!empty($sucursal_id)) {
            $sql .= " AND c.sucursal_id = ?";
            $params[] = $sucursal_id;
        }
    }

    if ($estado) {
        $sql .= " AND c.estado = ?";
        $params[] = $estado;
    }

    if ($fecha) {
        $sql .= " AND DATE(c.fecha_hora) = ?";
        $params[] = $fecha;
        // Orden cronológico para el día seleccionado (mañana a noche con cada barbero)
        $sql .= " ORDER BY c.fecha_hora ASC, u.nombre ASC";
    } else {
        $sql .= " ORDER BY c.fecha_hora DESC, c.id DESC";
    }

    $citas = query($sql, $params);
} catch (PDOException $e) {
    error_log("Error al obtener citas: " . $e->getMessage());
    $citas = [];
}

$pageTitle = 'Citas';
include 'includes/header.php';
?>

<div class="kortzen-aviso" style="margin-bottom: 16px;">
    <a href="citas.php?vista=calendario">Abrir calendario y gestionar citas sin barbero asignado</a> · <a href="caja.php">Cierre de Caja y Contabilidad</a>
</div>

<!-- Header con Título y Botón + Cita (Estilo idéntico a PWA y Web) -->
<div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 14px; flex-wrap: wrap; gap: 10px;">
    <div>
        <h2 style="font-size: 1.35rem; font-weight: 900; color: #111; margin: 0;">
            <?php echo $currentUser['rol'] === 'barbero' ? 'Mis Citas' : 'Gestión de Citas'; ?>
        </h2>
        <p style="font-size: 0.82rem; color: #64748B; margin: 3px 0 0;">Historial, cobros, estados y propinas</p>
    </div>
    <?php if ($currentUser['rol'] === 'admin' || $currentUser['rol'] === 'admin_local'): ?>
        <div style="display: flex; gap: 8px; flex-wrap: wrap;">
            <a href="citas_crear.php?walkin=1" class="btn" style="background: #059669; color: #fff; font-weight: 800; font-size: 0.78rem; padding: 8px 14px; border-radius: 10px; display: inline-flex; align-items: center; gap: 6px; text-decoration: none; box-shadow: 0 2px 6px rgba(5,150,105,0.25);">
                <i class="fas fa-bolt"></i> + CLIENTE AL PASO (WALK-IN)
            </a>
            <a href="citas_crear.php" class="btn" style="background: #111; color: #fff; font-weight: 800; font-size: 0.78rem; padding: 8px 14px; border-radius: 10px; display: inline-flex; align-items: center; gap: 6px; text-decoration: none; box-shadow: 0 2px 6px rgba(0,0,0,0.12);">
                <i class="fas fa-plus"></i> + AÑADIR CITA
            </a>
        </div>
    <?php endif; ?>
</div>

<!-- Filtros Idénticos a la PWA y Web (Tarjeta Blanca 2 Columnas) -->
<div class="pwa-item-card" style="margin-bottom: 16px; padding: 14px; background: #FFFFFF; border: 1px solid #E5E7EB; border-radius: 12px; box-shadow: 0 1px 3px rgba(0,0,0,0.02);">
    <!-- Buscador en tiempo real predictivo -->
    <div style="position: relative; margin-bottom: 10px;">
        <i class="fas fa-search" style="position: absolute; left: 12px; top: 12px; color: #9CA3AF; font-size: 0.85rem; pointer-events: none;"></i>
        <input type="text" 
               id="predictiveCitaSearch" 
               placeholder="Buscar cliente, teléfono o servicio..." 
               class="search-input"
               autocomplete="off"
               style="width: 100%; padding: 10px 10px 10px 34px; border-radius: 8px; border: 1.5px solid #E5E7EB; font-size: 0.85rem; font-weight: 600; box-sizing: border-box; background: #FFF; outline: none;">
        <div id="predictiveCitaDropdown" class="predictive-dropdown"></div>
    </div>

    <!-- Formulario de Selectores -->
    <form method="GET" id="filterForm" style="margin: 0;">
        <input type="hidden" name="vista" id="filtroVista" value="<?php echo htmlspecialchars($_GET['vista'] ?? 'lista'); ?>">
        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: 8px; margin-bottom: 8px;">
            <!-- Filtro Sucursal -->
            <select name="sucursal_id" class="filter-select" onchange="this.form.submit()" style="padding: 8px 10px; border-radius: 8px; border: 1.5px solid #E5E7EB; font-size: 0.78rem; font-weight: 700; background: #FFF; width: 100%; box-sizing: border-box;">
                <option value="">Todas las sucursales</option>
                <?php foreach ($sucursales_lista as $suc): ?>
                    <option value="<?php echo $suc['id']; ?>" <?php echo $sucursal_id == $suc['id'] ? 'selected' : ''; ?>>
                        <?php echo htmlspecialchars($suc['nombre']); ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <!-- Filtro Barbero -->
            <?php if ($currentUser['rol'] !== 'barbero'): ?>
                <select name="barbero_id" class="filter-select" onchange="this.form.submit()" style="padding: 8px 10px; border-radius: 8px; border: 1.5px solid #E5E7EB; font-size: 0.78rem; font-weight: 700; background: #FFF; width: 100%; box-sizing: border-box;">
                    <option value="">Todos los barberos</option>
                    <?php foreach ($barberos_lista as $barb): ?>
                        <option value="<?php echo $barb['id']; ?>" <?php echo $barbero_id == $barb['id'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($barb['nombre']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            <?php else: ?>
                <div style="padding: 8px 10px; border-radius: 8px; border: 1.5px solid #E5E7EB; font-size: 0.78rem; font-weight: 700; background: #F8FAFC; color: #475569; display: flex; align-items: center; box-sizing: border-box;">
                    <i class="fas fa-user-check" style="margin-right: 6px;"></i> Mis citas
                </div>
            <?php endif; ?>
        </div>

        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 8px; margin-bottom: 10px;">
            <!-- Filtro Estado -->
            <select name="estado" class="filter-select" onchange="this.form.submit()" style="padding: 8px 10px; border-radius: 8px; border: 1.5px solid #E5E7EB; font-size: 0.78rem; font-weight: 700; background: #FFF; width: 100%; box-sizing: border-box;">
                <option value="">Todos los estados</option>
                <option value="confirmada" <?php echo $estado == 'confirmada' ? 'selected' : ''; ?>>Confirmada</option>
                <option value="completada" <?php echo $estado == 'completada' ? 'selected' : ''; ?>>Completada</option>
                <option value="no_asistio" <?php echo $estado == 'no_asistio' ? 'selected' : ''; ?>>No Asistió</option>
                <option value="cancelada" <?php echo $estado == 'cancelada' ? 'selected' : ''; ?>>Cancelada</option>
            </select>

            <!-- Filtro Fecha (Por defecto HOY) -->
            <input type="date" name="fecha" id="filtroFecha" class="filter-date" value="<?php echo htmlspecialchars($fecha); ?>" onchange="this.form.submit()" style="padding: 8px 10px; border-radius: 8px; border: 1.5px solid #E5E7EB; font-size: 0.78rem; font-weight: 700; width: 100%; box-sizing: border-box; background: #FFF;">
        </div>

        <!-- Botones Rápidos: Citas de Hoy / Ver Todas / Limpiar -->
        <div style="display: flex; gap: 8px; align-items: center; justify-content: space-between; flex-wrap: wrap;">
            <button type="button" class="btn <?php echo $es_hoy ? 'btn-today-active' : 'btn-today'; ?>" onclick="toggleFiltroHoy()" style="font-size: 0.78rem; padding: 7px 12px; font-weight: 800; display: inline-flex; align-items: center; gap: 6px; border-radius: 8px; cursor: pointer; <?php echo $es_hoy ? 'background: #111 !important; color: #FFF !important; border: 1px solid #111;' : 'background: #FFF !important; color: #111 !important; border: 1.5px solid #E5E7EB;'; ?>">
                <i class="far fa-calendar"></i>
                <span><?php echo $es_hoy ? 'Viendo: Hoy' : 'Citas de Hoy'; ?></span>
            </button>
            <div style="display: flex; gap: 6px; align-items: center;">
                <?php if (!empty($fecha)): ?>
                    <a href="citas.php?fecha=<?php echo (!empty($sucursal_id) ? '&sucursal_id='.urlencode($sucursal_id) : '') . (!empty($barbero_id) ? '&barbero_id='.urlencode($barbero_id) : '') . (!empty($estado) ? '&estado='.urlencode($estado) : ''); ?>" class="btn" style="font-size: 0.75rem; padding: 7px 10px; color: #64748B; background: #F8FAFC; border: 1.5px solid #E2E8F0; border-radius: 8px; text-decoration: none; font-weight: 600;">Ver Todas las Fechas</a>
                <?php endif; ?>
                <?php if ($estado || $sucursal_id || $barbero_id || $fecha !== ''): ?>
                    <a href="citas.php?fecha=" class="btn" style="font-size: 0.75rem; padding: 7px 10px; color: #EF4444; background: #FEF2F2; border: 1.5px solid #FECACA; border-radius: 8px; text-decoration: none; font-weight: 600;">Limpiar</a>
                <?php endif; ?>
            </div>
        </div>
    </form>
</div>

<script src="js/ventas-vendedor.js" defer></script>
<script>
function toggleFiltroHoy() {
    const inputFecha = document.getElementById('filtroFecha');
    const form = document.getElementById('filterForm');
    const hoyStr = '<?php echo date('Y-m-d'); ?>';
    
    if (inputFecha.value === hoyStr) {
        inputFecha.value = '';
    } else {
        inputFecha.value = hoyStr;
    }
    form.submit();
}
</script>

<style>
    .predictive-dropdown {
        position: absolute;
        top: calc(100% + 6px);
        left: 0;
        right: 0;
        background: #FFFFFF;
        border: 1px solid #E5E7EB;
        border-radius: 12px;
        box-shadow: 0 12px 30px rgba(0, 0, 0, 0.12);
        max-height: 380px;
        overflow-y: auto;
        z-index: 1000;
        display: none;
    }

    .predictive-item {
        display: flex;
        align-items: center;
        gap: 12px;
        padding: 10px 14px;
        border-bottom: 1px solid #F3F4F6;
        cursor: pointer;
        transition: background 0.15s ease;
        text-decoration: none;
        color: inherit;
    }

    .predictive-item:last-child {
        border-bottom: none;
    }

    .predictive-item:hover {
        background: #F9FAFB;
    }

    .avatar-circle-sm {
        width: 34px;
        height: 34px;
        border-radius: 50%;
        object-fit: cover;
        flex-shrink: 0;
        background: #111827;
        color: #FFFFFF;
        display: flex;
        align-items: center;
        justify-content: center;
        font-weight: 800;
        font-size: 11px;
        border: 1.5px solid #E5E7EB;
    }
    .btn-today {
        padding: 9px 14px;
        background: #FFFFFF;
        border: 1px solid rgba(0, 0, 0, 0.2);
        border-radius: 6px;
        color: #111111;
        font-size: 13px;
        font-weight: 700;
        cursor: pointer;
        transition: all 0.2s ease;
        display: inline-flex;
        align-items: center;
        white-space: nowrap;
    }
    .btn-today:hover {
        background: #F3F4F6;
        border-color: #111111;
    }
    .btn-today-active {
        padding: 9px 14px;
        background: #111111;
        border: 1px solid #111111;
        border-radius: 6px;
        color: #FFFFFF;
        font-size: 13px;
        font-weight: 700;
        cursor: pointer;
        transition: all 0.2s ease;
        display: inline-flex;
        align-items: center;
        white-space: nowrap;
    }
    .btn-today-active:hover {
        background: #222222;
    }

    /* Estilos existentes + Modal styles */
    .page-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        margin-bottom: 32px;
    }

    .filter-select,
    .filter-date {
        padding: 10px 16px;
        background: #FFFFFF;
        border: 1px solid rgba(0, 0, 0, 0.15);
        border-radius: 6px;
        color: var(--text-primary);
        font-size: 14px;
        cursor: pointer;
    }

    .filter-select:focus,
    .filter-date:focus {
        outline: none;
        border-color: rgba(51, 51, 51, 0.5);
    }

    .btn-secondary {
        padding: 10px 20px;
        background: transparent;
        border: 1px solid rgba(0, 0, 0, 0.15);
        border-radius: 6px;
        color: var(--text-secondary);
        font-size: 13px;
        font-weight: 600;
        cursor: pointer;
        transition: all 0.3s ease;
        text-decoration: none;
        display: inline-block;
    }

    .btn-secondary:hover {
        background: rgba(0, 0, 0, 0.05);
    }

    .status-badge {
        padding: 6px 16px;
        border-radius: 4px;
        font-size: 11px;
        font-weight: 600;
        letter-spacing: 0.5px;
        text-transform: uppercase;
    }

    .status-pendiente {
        background: rgba(255, 184, 0, 0.12);
        color: #FFB800;
        border: 1px solid rgba(255, 184, 0, 0.3);
    }

    .status-confirmada {
        background: rgba(59, 130, 246, 0.12);
        color: #3B82F6;
        border: 1px solid rgba(59, 130, 246, 0.3);
    }

    .status-completada {
        background: rgba(46, 204, 113, 0.12);
        color: #2ECC71;
        border: 1px solid rgba(46, 204, 113, 0.3);
    }

    .status-cancelada {
        background: rgba(231, 76, 60, 0.12);
        color: #E74C3C;
        border: 1px solid rgba(231, 76, 60, 0.3);
    }

    .status-no_asistio {
        background: rgba(239, 68, 68, 0.15);
        color: #DC2626;
        border: 1px solid rgba(239, 68, 68, 0.35);
    }

    .btn-action {
        padding: 8px 18px;
        background: transparent;
        border: 1px solid #333333;
        border-radius: 4px;
        color: #333333;
        font-size: 11px;
        font-weight: 600;
        letter-spacing: 0.5px;
        text-transform: uppercase;
        cursor: pointer;
        transition: all 0.3s ease;
        text-decoration: none;
        display: inline-block;
    }

    .btn-action:hover {
        background: #333333;
        color: #1A1A1A;
    }

    .btn-delete {
        border-color: #E74C3C;
        color: #E74C3C;
    }

    .btn-delete:hover {
        background: #E74C3C;
        color: #FFFFFF;
    }

    .btn-complete {
        border-color: #2ECC71;
        color: #2ECC71;
    }

    .btn-complete:hover {
        background: #2ECC71;
        color: #000;
    }

    .actions-cell {
        display: flex;
        gap: 10px;
        align-items: center;
        flex-wrap: wrap;
    }

    .table th {
        font-size: 10px;
        color: var(--text-muted);
        font-weight: 600;
    }

    .table td {
        vertical-align: middle;
    }

    /* Modal */
    .modal-overlay {
        display: none;
        position: fixed;
        top: 0;
        left: 0;
        width: 100%;
        height: 100%;
        background: rgba(0, 0, 0, 0.8);
        z-index: 1000;
        justify-content: center;
        align-items: center;
    }

    .modal-content {
        background: #FFFFFF;
        padding: 30px;
        border-radius: 12px;
        border: 1px solid rgba(0, 0, 0, 0.1);
        box-shadow: 0 20px 60px rgba(0, 0, 0, 0.2);
        width: 500px;
        max-width: 90%;
    }

    .material-row {
        display: flex;
        gap: 8px;
        margin-bottom: 8px;
        align-items: center;
        width: 100%;
        box-sizing: border-box;
    }
    .material-row select {
        flex: 1 1 0% !important;
        min-width: 0 !important;
        width: 0 !important;
        text-overflow: ellipsis;
        white-space: nowrap;
        overflow: hidden;
    }

    @media (max-width: 768px) {
        .page-header {
            flex-direction: column !important;
            align-items: stretch !important;
            gap: 12px !important;
            margin-bottom: 16px !important;
        }
        #filterForm select,
        #filterForm input {
            font-size: 13px !important;
        }
        #predictiveCitaSearch {
            font-size: 13px !important;
            padding: 10px 14px 10px 36px !important;
        }
    }
</style>

<?php include 'includes/calendario_citas.php'; ?>
<div class="table-container" id="citasVistaLista">
    <table class="table">
        <thead>
            <tr>
                <th>FECHA/HORA</th>
                <th>CLIENTE</th>
                <th>SERVICIO</th>
                <?php if ($currentUser['rol'] === 'admin' || $currentUser['rol'] === 'admin_local'): ?>
                    <th>BARBERO</th>
                <?php endif; ?>
                <th>PROPINA</th>
                <th>ESTADO</th>
                <th>ACCIONES</th>
            </tr>
        </thead>
        <tbody>
            <?php
            $conductaClientes = [];
            if (count($citas) > 0 && function_exists('obtenerResumenConductaClientes')) {
                try {
                    $conductaClientes = obtenerResumenConductaClientes(getConnection(), array_column($citas, 'cliente_id'));
                } catch (Throwable $eCond) {}
            }
            $esAdminCitas = esAdministradorCaja($currentUser);
            ?>
            <?php if (count($citas) > 0): ?>
                <?php foreach ($citas as $cita): 
                    $cliInit = strtoupper(mb_substr($cita['cliente_nombre'] ?? 'C', 0, 1, 'UTF-8'));
                    $barbInit = strtoupper(mb_substr($cita['barbero_nombre'] ?? 'B', 0, 1, 'UTF-8'));
                    $searchData = strtolower($cita['cliente_nombre'] . ' ' . ($cita['cliente_telefono'] ?? '') . ' ' . $cita['servicio_nombre'] . ' ' . $cita['barbero_nombre'] . ' ' . $cita['sucursal_nombre'] . ' ' . $cita['estado'] . ' ' . date('d/m/Y', strtotime($cita['fecha_hora'])));
                    $condCli = $conductaClientes[(int) ($cita['cliente_id'] ?? 0)] ?? null;
                ?>
                    <tr class="cita-row" id="cita-row-<?php echo $cita['id']; ?>" data-search="<?php echo htmlspecialchars($searchData); ?>">
                        <td>
                            <strong><?php echo date('d/m/Y', strtotime($cita['fecha_hora'])); ?></strong><br>
                            <span style="color: var(--text-muted); font-size: 13px;">
                                <?php echo date('H:i', strtotime($cita['fecha_hora'])); ?>
                            </span>
                        </td>
                        <td>
                            <div style="display: flex; align-items: center; gap: 10px;">
                                <?php if (!empty($cita['cliente_foto'])): ?>
                                    <img src="<?php echo htmlspecialchars($cita['cliente_foto']); ?>" 
                                         class="avatar-circle-sm" 
                                         alt="<?php echo htmlspecialchars($cita['cliente_nombre']); ?>"
                                         onerror="this.onerror=null; this.style.display='none'; this.nextElementSibling.style.display='flex';">
                                    <div class="avatar-circle-sm" style="display: none;"><?php echo $cliInit; ?></div>
                                <?php else: ?>
                                    <div class="avatar-circle-sm"><?php echo $cliInit; ?></div>
                                <?php endif; ?>
                                <div>
                                    <div style="display: flex; align-items: center; gap: 6px; flex-wrap: wrap;">
                                        <?php if ($esAdminCitas && !empty($cita['cliente_id'])): ?>
                                            <button type="button" onclick="abrirDashboardClienteAdmin(<?php echo (int) $cita['cliente_id']; ?>)" style="background:none;border:none;padding:0;font-weight:800;color:#111827;cursor:pointer;text-align:left;text-decoration:underline;text-decoration-color:#CBD5E1;font-size:0.9rem;" title="Ver dashboard e historial completo del cliente">
                                                <?php echo htmlspecialchars($cita['cliente_nombre']); ?>
                                            </button>
                                            <button type="button" onclick="abrirDashboardClienteAdmin(<?php echo (int) $cita['cliente_id']; ?>)" style="background:#FFFFFF;color:#374151;border:1px solid #D1D5DB;border-radius:4px;padding:2px 7px;font-size:10px;font-weight:700;cursor:pointer;display:inline-flex;align-items:center;gap:4px;white-space:nowrap;" title="Abrir historial visual del cliente">
                                                <i class="fas fa-history" style="font-size:9px;color:#6B7280;"></i> Historial
                                            </button>
                                        <?php else: ?>
                                            <div style="font-weight: 700; color: #111827;"><?php echo htmlspecialchars($cita['cliente_nombre']); ?></div>
                                        <?php endif; ?>
                                    </div>
                                    <?php if ($condCli && (!empty($condCli['alerta_cancelaciones']) || !empty($condCli['no_asistio']) || !empty($condCli['bloqueado']))): ?>
                                        <div style="display: flex; flex-wrap: wrap; gap: 4px; margin-top: 4px;">
                                            <?php if (!empty($condCli['alerta_cancelaciones'])): ?>
                                                <span style="background:#FFFBEB;color:#92400E;border:1px solid #FCD34D;border-radius:4px;padding:1px 6px;font-size:10px;font-weight:700;display:inline-flex;align-items:center;gap:4px;" title="Este cliente ya ha cancelado más de una vez antes">
                                                    <i class="fas fa-exclamation-triangle" style="font-size:9px;"></i> Canceló <?php echo (int) $condCli['canceladas']; ?> veces antes
                                                </span>
                                            <?php endif; ?>
                                            <?php if (!empty($condCli['no_asistio'])): ?>
                                                <span style="background:#FFF7ED;color:#C2410C;border:1px solid #FDBA74;border-radius:4px;padding:1px 6px;font-size:10px;font-weight:700;display:inline-flex;align-items:center;gap:4px;">
                                                    <i class="fas fa-user-times" style="font-size:9px;"></i> No asistió (<?php echo (int) $condCli['no_asistio']; ?>)
                                                </span>
                                            <?php endif; ?>
                                            <?php if (!empty($condCli['bloqueado'])): ?>
                                                <span style="background:#FEF2F2;color:#B91C1C;border:1px solid #FCA5A5;border-radius:4px;padding:1px 6px;font-size:10px;font-weight:800;display:inline-flex;align-items:center;gap:4px;">
                                                    <i class="fas fa-lock" style="font-size:9px;"></i> Bloqueado
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>
                                    <?php if (($currentUser['rol'] === 'admin' || $currentUser['rol'] === 'admin_local') && !empty($cita['cliente_telefono'])):
                                        $wa_phone = formatPhoneForWhatsapp($cita['cliente_telefono']);
                                        $wa_msg = urlencode("Hola " . explode(' ', $cita['cliente_nombre'])[0] . ", te escribo de Kortzen sobre tu cita.");
                                        ?>
                                        <div style="font-size: 11px; margin-top: 2px; display: flex; gap: 8px; align-items: center;">
                                            <span style="color:#888;"><?php echo htmlspecialchars(formatPhoneDisplay($cita['cliente_telefono'])); ?></span>

                                            <!-- WA Button -->
                                            <a href="https://wa.me/<?php echo $wa_phone; ?>?text=<?php echo $wa_msg; ?>" target="_blank"
                                                title="WhatsApp" style="color: #25D366; text-decoration: none;">
                                                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24"
                                                    fill="currentColor">
                                                    <path
                                                        d="M.057 24l1.687-6.163c-1.041-1.804-1.588-3.849-1.587-5.946.003-6.556 5.338-11.891 11.893-11.891 3.181.001 6.167 1.24 8.413 3.488 2.245 2.248 3.481 5.236 3.48 8.414-.003 6.557-5.338 11.892-11.893 11.892-1.99-.001-3.951-.5-5.688-1.448l-6.305 1.654zm6.597-3.807c1.676.995 3.276 1.591 5.392 1.592 5.448 0 9.886-4.434 9.889-9.885.002-5.462-4.415-9.89-9.881-9.892-5.452 0-9.887 4.434-9.889 9.884-.001 2.225.651 3.891 1.746 5.634l-.999 3.648 3.742-.981zm11.387-5.464c-.074-.124-.272-.198-.57-.347-.297-.149-1.758-.868-2.031-.967-.272-.099-.47-.149-.669.149-.198.297-.768.967-.941 1.165-.173.198-.347.223-.644.074-.297-.149-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.297-.347.446-.521.151-.172.2-.296.3-.495.099-.198.05-.372-.025-.521-.075-.148-.669-1.611-.916-2.206-.242-.579-.487-.501-.669-.51l-.57-.01c-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.095 3.2 5.076 4.487.709.306 1.263.489 1.694.626.712.226 1.36.194 1.872.118.571-.085 1.758-.719 2.006-1.413.248-.695.248-1.29.173-1.414z" />
                                                </svg>
                                            </a>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </td>
                        <td>
                            <div style="font-weight: 700; color: #111111; font-size: 13.5px;">
                                <?php echo htmlspecialchars($cita['servicio_nombre']); ?>
                            </div>
                            <?php if (!empty($cita['servicios_adicionales_txt'])): ?>
                                <div style="margin-top: 3px; font-size: 11.5px; color: #0284C7; font-weight: 700; display: flex; align-items: center; gap: 4px;">
                                    <i class="fas fa-plus-circle" style="font-size: 10px;"></i> <?php echo htmlspecialchars($cita['servicios_adicionales_txt']); ?>
                                </div>
                            <?php endif; ?>
                            <?php if (!empty($cita['productos_vendidos_txt'])): ?>
                                <div style="margin-top: 3px; font-size: 11.5px; color: #166534; font-weight: 700; display: flex; align-items: center; gap: 4px;">
                                    <i class="fas fa-boxes" style="font-size: 10px;"></i> <?php echo htmlspecialchars($cita['productos_vendidos_txt']); ?> (+$<?php echo number_format(floatval($cita['total_productos']), 2); ?>)
                                </div>
                            <?php endif; ?>
                            <?php 
                                $srvMonto = floatval($cita['precio_final'] > 0 ? $cita['precio_final'] : $cita['servicio_precio']);
                                $prodMonto = floatval($cita['total_productos'] ?? 0);
                                $totalMontoCita = $srvMonto + $prodMonto;
                            ?>
                            <div style="font-size: 12px; color: #4B5563; font-weight: 700; margin-top: 3px;">
                                Total: <span style="color: #10B981; font-weight: 800;">$<?php echo number_format($totalMontoCita, 2); ?></span>
                                <?php if ($prodMonto > 0): ?>
                                    <span style="font-size: 11px; color: #6B7280; font-weight: 600;">(Servicio: $<?php echo number_format($srvMonto, 2); ?> | Prod: $<?php echo number_format($prodMonto, 2); ?>)</span>
                                <?php endif; ?>
                            </div>
                            <?php if (!empty($cita['referido_descuento']) && floatval($cita['referido_descuento']) > 0): ?>
                                <div style="margin-top: 5px; display: flex; flex-direction: column; gap: 2px;">
                                    <span style="display: inline-flex; align-items: center; gap: 5px; font-size: 11px; font-weight: 700; color: #047857; background: #ECFDF5; border: 1px solid #A7F3D0; padding: 2px 7px; border-radius: 4px; width: fit-content;">
                                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink: 0;"><path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"></path><line x1="7" y1="7" x2="7.01" y2="7"></line></svg>
                                        Reservado con código de referido<?php echo !empty($cita['referido_codigo']) ? ' (' . htmlspecialchars($cita['referido_codigo']) . ')' : ''; ?>
                                    </span>
                                    <span style="font-size: 11px; color: #059669; font-weight: 600;">
                                        Descuento aplicado por referido: -$<?php echo number_format(floatval($cita['referido_descuento']), 2); ?>
                                    </span>
                                </div>
                            <?php elseif (!empty($cita['referido_codigo'])): ?>
                                <div style="margin-top: 5px;">
                                    <span style="display: inline-flex; align-items: center; gap: 5px; font-size: 11px; font-weight: 700; color: #047857; background: #ECFDF5; border: 1px solid #A7F3D0; padding: 2px 7px; border-radius: 4px; width: fit-content;">
                                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink: 0;"><path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"></path><line x1="7" y1="7" x2="7.01" y2="7"></line></svg>
                                        Reservado con código: <?php echo htmlspecialchars($cita['referido_codigo']); ?>
                                    </span>
                                </div>
                            <?php endif; ?>
                        </td>

                        <?php if ($currentUser['rol'] === 'admin' || $currentUser['rol'] === 'admin_local'): ?>
                            <td>
                                <div style="display: flex; align-items: center; gap: 8px;">
                                    <?php if (!empty($cita['barbero_foto'])): ?>
                                        <img src="<?php echo htmlspecialchars($cita['barbero_foto']); ?>" 
                                             class="avatar-circle-sm" 
                                             style="width: 28px; height: 28px; font-size: 10px;"
                                             alt="<?php echo htmlspecialchars($cita['barbero_nombre']); ?>"
                                             onerror="this.onerror=null; this.style.display='none'; this.nextElementSibling.style.display='flex';">
                                        <div class="avatar-circle-sm" style="display: none; width: 28px; height: 28px; font-size: 10px; background: #374151;"><?php echo $barbInit; ?></div>
                                    <?php else: ?>
                                        <div class="avatar-circle-sm" style="width: 28px; height: 28px; font-size: 10px; background: #374151;"><?php echo $barbInit; ?></div>
                                    <?php endif; ?>
                                    <span style="font-weight: 600; font-size: 13px;"><?php echo htmlspecialchars($cita['barbero_nombre']); ?></span>
                                </div>
                            </td>
                        <?php endif; ?>

                        <td>
                            <?php if (floatval($cita['propina'] ?? 0) > 0): ?>
                                <strong style="color: #10B981; font-weight: 800;">+$<?php echo number_format($cita['propina'], 2); ?></strong>
                            <?php else: ?>
                                <span style="color: #888888;">$0.00</span>
                            <?php endif; ?>
                        </td>

                        <td>
                            <?php if ($currentUser['rol'] === 'admin' || $currentUser['rol'] === 'admin_local'): ?>
                                <div style="display: flex; gap: 8px; align-items: center;">
                                    <select id="select_estado_citas_<?php echo $cita['id']; ?>" onchange="prepararGuardarEstadoCitas(<?php echo $cita['id']; ?>)" style="padding: 6px 10px; border-radius: 6px; font-weight: 700; font-size: 11px; cursor: pointer; border: 1px solid currentColor; outline: none; background: <?php echo ($cita['estado'] === 'completada' ? 'rgba(46, 204, 113, 0.15)' : ($cita['estado'] === 'confirmada' ? 'rgba(241, 196, 15, 0.15)' : ($cita['estado'] === 'no_asistio' ? 'rgba(239, 68, 68, 0.15)' : ($cita['estado'] === 'cancelada' ? 'rgba(231, 76, 60, 0.15)' : 'rgba(149, 165, 166, 0.15)')))); ?>; color: <?php echo ($cita['estado'] === 'completada' ? '#27ae60' : ($cita['estado'] === 'confirmada' ? '#d35400' : ($cita['estado'] === 'no_asistio' ? '#dc2626' : ($cita['estado'] === 'cancelada' ? '#c0392b' : '#7f8c8d')))); ?>;">
                                        <option value="confirmada" <?php echo $cita['estado'] === 'confirmada' ? 'selected' : ''; ?>>Confirmada</option>
                                        <option value="completada" <?php echo $cita['estado'] === 'completada' ? 'selected' : ''; ?>>Completada</option>
                                        <option value="no_asistio" <?php echo $cita['estado'] === 'no_asistio' ? 'selected' : ''; ?>>No Asistió</option>
                                        <option value="cancelada" <?php echo $cita['estado'] === 'cancelada' ? 'selected' : ''; ?>>Cancelada</option>
                                    </select>
                                    <button type="button" id="btn_guardar_citas_<?php echo $cita['id']; ?>" onclick="guardarEstadoDirectoCitas(<?php echo $cita['id']; ?>, '<?php echo htmlspecialchars(addslashes($cita['cliente_nombre'])); ?>')" style="padding: 6px 14px; border-radius: 6px; background: #111111; color: #FFFFFF; border: 1px solid rgba(255,255,255,0.15); font-weight: 800; font-size: 11px; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; box-shadow: 0 2px 6px rgba(0,0,0,0.1); transition: all 0.2s;" title="Guardar cambio de estado en toda la plataforma">
                                        <i class="fas fa-check-circle" style="font-size: 11px; color: var(--primary-gold);"></i> Guardar
                                    </button>
                                </div>
                            <?php else: ?>
                                <span class="status-badge status-<?php echo $cita['estado']; ?>">
                                    <?php echo ($cita['estado'] === 'no_asistio') ? 'NO ASISTIÓ' : strtoupper($cita['estado']); ?>
                                </span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="actions-cell">
                                <?php if ($currentUser['rol'] === 'admin' || $currentUser['rol'] === 'admin_local'): ?>
                                    <!-- ACCIONES ADMIN -->
                                    <?php if (!empty($cita['cliente_telefono'])): 
                                        $waPhone = formatPhoneForWhatsapp($cita['cliente_telefono']);
                                        $waMsg = urlencode("Hola " . explode(' ', $cita['cliente_nombre'])[0] . ", te saludamos de Kortzen Barbería respecto a tu cita agendada.");
                                    ?>
                                        <a href="https://wa.me/<?php echo $waPhone; ?>?text=<?php echo $waMsg; ?>" 
                                           target="_blank" 
                                           class="btn-action" 
                                           style="background: #25D366; color: #FFFFFF; font-weight: 800; text-decoration: none; display: inline-flex; align-items: center; gap: 4px;">
                                            <i class="fab fa-whatsapp"></i> WHATSAPP CLIENTE
                                        </a>
                                    <?php endif; ?>
                                    <?php if ($cita['estado'] !== 'completada' && $cita['estado'] !== 'cancelada'): 
                                        $cJsonData = json_encode([
                                            'id' => $cita['id'],
                                            'cliente_nombre' => $cita['cliente_nombre'],
                                            'cliente_telefono' => $cita['cliente_telefono'] ?? '',
                                            'servicio_nombre' => $cita['servicio_nombre'],
                                            'servicio_precio' => floatval($cita['servicio_precio'] ?? 0),
                                            'precio_final' => floatval($cita['precio_final'] ?? 0),
                                            'barbero_nombre' => $cita['barbero_nombre'],
                                            'barbero_id' => $cita['barbero_id'] ?? 0,
                                            'barbero_comision' => floatval($cita['barbero_comision'] ?? 50.0),
                                            'barbero_comision_finde' => floatval($cita['barbero_comision_finde'] ?? 50.0),
                                            'fecha_hora' => $cita['fecha_hora']
                                        ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
                                    ?>
                                        <button data-cita-id="<?php echo $cita['id']; ?>"
                                            data-cita-data="<?php echo htmlspecialchars($cJsonData, ENT_QUOTES, 'UTF-8'); ?>"
                                            onclick="abrirModalTerminar(<?php echo htmlspecialchars($cJsonData, ENT_QUOTES, 'UTF-8'); ?>)"
                                            class="btn-action btn-complete" style="background: #10B981; color: #FFFFFF; font-weight: 800; display: inline-flex; align-items: center; gap: 4px;">
                                            <i class="fas fa-check-double"></i> FINALIZAR Y PROPINA
                                        </button>
                                        <button type="button"
                                            onclick="abrirModalReasignar(<?php echo htmlspecialchars($cJsonData, ENT_QUOTES, 'UTF-8'); ?>)"
                                            class="btn-action" style="background: #EFF6FF; color: #1D4ED8; border: 1px solid #BFDBFE; font-weight: 800; display: inline-flex; align-items: center; gap: 4px;"
                                            title="Asignar cita a otro barbero sin perder datos">
                                            <i class="fas fa-exchange-alt"></i> REASIGNAR
                                        </button>
                                    <?php elseif ($cita['estado'] === 'completada'): ?>
                                        <button onclick="abrirModalRecibo(<?php echo $cita['id']; ?>)"
                                            class="btn-action" style="background: #ECFDF5; color: #047857; border: 1px solid #A7F3D0; font-weight: 800; display: inline-flex; align-items: center; gap: 4px;">
                                            <i class="fas fa-receipt"></i> RECIBO
                                        </button>
                                    <?php endif; ?>
                                    <a href="citas_editar.php?id=<?php echo $cita['id']; ?>" class="btn-action">EDITAR</a>
                                    <button onclick="confirmarEliminar(<?php echo $cita['id']; ?>)"
                                        class="btn-action btn-delete">ELIMINAR</button>
                                <?php else: ?>
                                    <!-- BARBERO SOLO LECTURA -->
                                    <span style="font-size:0.75rem; color:#888; font-weight: 700;">Controlado por Admin</span>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <tr>
                    <td colspan="7" style="text-align: center; padding: 40px; color: var(--text-muted);">
                        <div>No hay citas registradas<?php echo !empty($fecha) ? ' para el ' . htmlspecialchars(date('d/m/Y', strtotime($fecha))) : ''; ?>.</div>
                        <?php if (!empty($fecha)): ?>
                            <div style="margin-top: 10px;">
                                <a href="citas.php?fecha=<?php echo (!empty($sucursal_id) ? '&sucursal_id='.urlencode($sucursal_id) : '') . (!empty($barbero_id) ? '&barbero_id='.urlencode($barbero_id) : '') . (!empty($estado) ? '&estado='.urlencode($estado) : ''); ?>" class="btn" style="font-size: 0.78rem; padding: 7px 14px; color: #111827; background: #F8FAFC; border: 1.5px solid #CBD5E1; border-radius: 8px; text-decoration: none; font-weight: 700; display: inline-block;">
                                    Ver todas las fechas
                                </a>
                            </div>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endif; ?>
        </tbody>
    </table>
</div>

<!-- Modal Terminar Cita -->
<div id="modalTerminar" class="modal-overlay" style="display: none; z-index: 10000; align-items: center; justify-content: center;">
    <div class="modal-content" style="max-width: 540px; width: 95%; max-height: 90vh; overflow-y: auto; overflow-x: hidden; border-radius: 16px; padding: 24px; box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.25);">
        <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 14px;">
            <div>
                <h2 style="margin: 0; color: #111827; font-weight: 900; font-size: 1.3rem;">Finalizar Corte y Cobro</h2>
                <p id="subtituloTerminarCita" style="margin: 4px 0 0 0; color: #6B7280; font-size: 0.85rem;">Registra servicios adicionales, propina e insumos:</p>
            </div>
            <button type="button" onclick="cerrarModal()" style="background: #F3F4F6; border: none; width: 32px; height: 32px; border-radius: 50%; font-size: 1rem; cursor: pointer; color: #6B7280; display: flex; align-items: center; justify-content: center;">✕</button>
        </div>

        <form id="formTerminar" method="POST" action="api/citas_action.php" onsubmit="enviarFormTerminar(event)">
            <input type="hidden" name="action" value="completar">
            <input type="hidden" name="id" id="citaIdTerminar">
            <input type="hidden" name="precio_base" id="precioBaseTerminar" value="0.00">
            <input type="hidden" name="return_url" id="returnUrlTerminar" value="">
            <?php $vendedorSelectId = 'vendedorCobroWeb'; $vendedorEsCobro = true; include 'includes/vendedor_select.php'; ?>

            <!-- Resumen Servicio Principal -->
            <div style="background: #F9FAFB; border: 1.5px solid #E5E7EB; border-radius: 12px; padding: 12px 14px; margin-bottom: 14px; display: flex; justify-content: space-between; align-items: center;">
                <div>
                    <span style="font-size: 0.72rem; text-transform: uppercase; color: #6B7280; font-weight: 800; display: block; letter-spacing: 0.5px;">Servicio Agendado</span>
                    <strong id="modalServicioPrincipalNombre" style="color: #111827; font-size: 0.98rem;">-</strong>
                    <div id="modalBarberoAsignado" style="font-size: 0.78rem; color: #4B5563; margin-top: 2px;">-</div>
                </div>
                <div style="text-align: right;">
                    <span style="font-size: 0.72rem; text-transform: uppercase; color: #6B7280; font-weight: 800; display: block; letter-spacing: 0.5px;">Precio Base</span>
                    <strong id="modalServicioPrincipalPrecio" style="color: #111827; font-size: 1.15rem; font-weight: 900;">$0.00</strong>
                </div>
            </div>

            <!-- Sección Servicios Adicionales -->
            <div style="background: #F8FAFC; border: 1.5px dashed #CBD5E1; border-radius: 12px; padding: 14px; margin-bottom: 14px;">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
                    <label style="font-weight: 800; font-size: 0.78rem; color: #1E293B; text-transform: uppercase; letter-spacing: 0.5px; display: flex; align-items: center; gap: 5px;">
                        <i class="fas fa-plus-circle" style="color: #0284C7;"></i> + Añadir Servicio Adicional
                    </label>
                    <span style="font-size: 0.72rem; color: #64748B; font-weight: 600;">(Barba, Cejas, Mascarilla...)</span>
                </div>

                <div style="display: flex; gap: 8px; margin-bottom: 8px;">
                    <select id="selectServicioAdicional" class="filter-select" style="flex: 1; padding: 9px 10px; font-weight: 700; font-size: 0.85rem; border: 1.5px solid #CBD5E1; border-radius: 8px;">
                        <option value="">Seleccionar servicio para añadir...</option>
                        <?php foreach ($servicios_disponibles as $srvD): ?>
                            <option value="<?php echo $srvD['id']; ?>" data-nombre="<?php echo htmlspecialchars($srvD['nombre']); ?>" data-precio="<?php echo $srvD['precio']; ?>">
                                <?php echo htmlspecialchars($srvD['nombre']); ?> - $<?php echo number_format($srvD['precio'], 2); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <button type="button" onclick="agregarServicioAdicional()" class="btn-primary" style="background: #0284C7; color: #FFF; border: none; padding: 9px 14px; border-radius: 8px; font-weight: 800; font-size: 0.8rem; cursor: pointer; display: flex; align-items: center; gap: 4px;">
                        <i class="fas fa-plus"></i> Añadir
                    </button>
                </div>

                <!-- Lista dinámica de servicios adicionales -->
                <div id="listaServiciosAdicionales" style="display: flex; flex-direction: column; gap: 6px;"></div>
            </div>

            <!-- Desglose de Cobro en Tiempo Real -->
            <div style="background: #F0FDF4; border: 1.5px solid #86EFAC; border-radius: 12px; padding: 14px; margin-bottom: 14px;">
                <div style="font-size: 0.75rem; font-weight: 800; color: #166534; text-transform: uppercase; margin-bottom: 8px; display: flex; justify-content: space-between; align-items: center;">
                    <span><i class="fas fa-receipt"></i> Desglose de Cobro</span>
                    <span id="labelComisionBarbero" style="color: #047857; font-weight: 800; background: #DCFCE7; padding: 2px 8px; border-radius: 6px;">Comisión: $0.00</span>
                </div>
                <div style="display: flex; flex-direction: column; gap: 4px; font-size: 0.85rem;">
                    <div style="display: flex; justify-content: space-between; color: #374151;">
                        <span>Servicio Base:</span>
                        <span id="desgloseBase">$0.00</span>
                    </div>
                    <div id="desgloseAdicionalesRow" style="display: none; justify-content: space-between; color: #0369A1; font-weight: 700;">
                        <span>Servicios Adicionales (<span id="desgloseCantAdic">0</span>):</span>
                        <span id="desgloseAdicionales">+$0.00</span>
                    </div>
                    <div style="display: flex; justify-content: space-between; color: #15803D; font-weight: 800;">
                        <span>Total Servicios:</span>
                        <span id="desgloseTotalServicios">$0.00</span>
                    </div>
                    <div id="desgloseProductosRow" style="display: none; justify-content: space-between; color: #166534; font-weight: 700;">
                        <span>Productos / Insumos (<span id="desgloseCantProd">0</span>):</span>
                        <span id="desgloseProductos">+$0.00</span>
                    </div>
                    <div style="display: flex; justify-content: space-between; color: #4B5563;">
                        <span>Propina Barbero:</span>
                        <span id="desglosePropina">+$0.00</span>
                    </div>
                    <div style="border-top: 1.5px dashed #86EFAC; margin-top: 6px; padding-top: 6px; display: flex; justify-content: space-between; align-items: center;">
                        <strong style="color: #14532D; font-size: 0.95rem;">TOTAL A COBRAR:</strong>
                        <strong id="desgloseTotalCobrar" style="color: #15803D; font-size: 1.35rem; font-weight: 900;">$0.00</strong>
                    </div>
                </div>
            </div>

            <!-- Campo de Propina -->
            <div style="margin-bottom: 14px; background: #FFFBEB; border: 1.5px solid #FDE68A; border-radius: 12px; padding: 12px 14px;">
                <label style="display: block; font-weight: 800; font-size: 0.75rem; color: #92400E; text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 6px;">
                    Propina para el Barbero ($)
                </label>
                <div style="position: relative;">
                    <span style="position: absolute; left: 12px; top: 9px; font-weight: 900; color: #92400E;">$</span>
                    <input type="number" step="0.5" min="0" name="propina" id="inputPropinaTerminar" value="0.00" oninput="recalcularTotalesTerminar()" placeholder="0.00" style="width: 100%; padding: 8px 10px 8px 26px; border: 1.5px solid #FCD34D; border-radius: 8px; font-size: 1rem; font-weight: 800; color: #92400E; box-sizing: border-box;">
                </div>
                <span style="font-size: 0.72rem; color: #B45309; margin-top: 4px; display: block;">100% de la propina se transfiere al barbero en un rubro independiente.</span>
            </div>

            <!-- CASILLA 1: Producto Vendido al Cliente -->
            <div style="background: #F0FDF4; border: 1.5px solid #BBF7D0; border-radius: 12px; padding: 12px; margin-bottom: 12px;">
                <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px; margin-bottom: 6px; flex-wrap: nowrap;">
                    <p style="margin: 0; color: #166534; font-weight: 800; font-size: 0.76rem; text-transform: uppercase; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; display: flex; align-items: center; gap: 4px;">
                        <i class="fas fa-shopping-bag" style="color: #16A34A;"></i>
                        <span>1. Producto Vendido al Cliente (opcional):</span>
                    </p>
                    <span style="font-size: 0.68rem; color: #15803D; font-weight: 700; white-space: nowrap; flex-shrink: 0;">Suma ingresos y comisión</span>
                </div>
                <div id="materialesList" style="width: 100%;">
                    <div class="material-row" style="display: flex; gap: 8px; align-items: center; margin-bottom: 8px; width: 100%; box-sizing: border-box;">
                        <select name="materiales[]" class="filter-select" style="flex: 1 1 0%; min-width: 0; width: 0; text-overflow: ellipsis; padding: 9px 8px; font-size: 0.82rem;" onchange="actualizarPrecioMaterialFila(this)">
                            <option value="">Seleccionar producto para vender al cliente...</option>
                            <?php foreach ($inventario as $item): ?>
                                <option value="<?php echo $item['id']; ?>" data-precio="<?php echo $item['precio']; ?>">
                                    <?php echo htmlspecialchars($item['producto']) . ' - ' . htmlspecialchars($item['sucursal']) . ' ($' . number_format($item['precio'], 2) . ')'; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <input type="number" name="cantidades[]" placeholder="Cant." value="1" class="filter-select" style="width: 58px; min-width: 48px; flex: 0 0 58px; text-align: center; padding: 9px 4px; font-size: 0.82rem;" min="1" step="1" oninput="recalcularTotalesTerminar()">
                        <div style="position: relative; width: 92px; min-width: 82px; flex: 0 0 92px;">
                            <span style="position: absolute; left: 8px; top: 9px; font-size: 0.8rem; font-weight: 800; color: #10B981;">$</span>
                            <input type="number" step="0.01" min="0" name="precios_materiales[]" placeholder="Cobrado" class="filter-select" style="width: 100%; box-sizing: border-box; padding: 9px 6px 9px 18px; font-weight: 800; font-size: 0.82rem; color: #10B981; text-align: right;" title="Precio unitario cobrado (editable si aplicas descuento)" oninput="recalcularTotalesTerminar()">
                        </div>
                    </div>
                </div>
                <button type="button" onclick="agregarFilaMaterial()" class="btn-secondary" style="margin-top: 4px; width: 100%; font-size: 0.78rem; padding: 6px; background: #FFF;">+ Agregar otro producto vendido</button>
            </div>

            <!-- CASILLA 2: Insumo / Gasto Interno del Barbero -->
            <div style="background: #F8FAFC; border: 1.5px solid #CBD5E1; border-radius: 12px; padding: 12px; margin-bottom: 12px;">
                <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px; margin-bottom: 6px; flex-wrap: nowrap;">
                    <p style="margin: 0; color: #334155; font-weight: 800; font-size: 0.76rem; text-transform: uppercase; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; display: flex; align-items: center; gap: 4px;">
                        <i class="fas fa-tools" style="color: #64748B;"></i>
                        <span>2. Insumo / Gasto Interno (opcional):</span>
                    </p>
                    <span style="font-size: 0.68rem; color: #64748B; font-weight: 700; white-space: nowrap; flex-shrink: 0;">Sin cobro al cliente</span>
                </div>
                <div id="insumosInternosList" style="width: 100%;">
                    <div class="material-row" style="display: flex; gap: 8px; align-items: center; margin-bottom: 8px; width: 100%; box-sizing: border-box;">
                        <select name="insumos[]" class="filter-select" style="flex: 1 1 0%; min-width: 0; width: 0; text-overflow: ellipsis; padding: 9px 8px; font-size: 0.82rem;">
                            <option value="">Seleccionar insumo interno (cuchilla, toalla...)...</option>
                            <?php foreach ($inventario as $item): ?>
                                <option value="<?php echo $item['id']; ?>">
                                    <?php echo htmlspecialchars($item['producto']) . ' - ' . htmlspecialchars($item['sucursal']) . ' (Stock: ' . intval($item['cantidad']) . ')'; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <input type="number" name="cantidades_insumos[]" placeholder="Cant." value="1" class="filter-select" style="width: 68px; min-width: 58px; flex: 0 0 68px; text-align: center; padding: 9px 4px; font-size: 0.82rem;" min="1" step="1">
                    </div>
                </div>
                <button type="button" onclick="agregarFilaInsumo()" class="btn-secondary" style="margin-top: 4px; width: 100%; font-size: 0.78rem; padding: 6px; background: #FFF;">+ Agregar otro insumo interno</button>
            </div>

            <!-- CASILLA 3: Descontar producto al barbero (para su rol) -->
            <div style="margin-bottom: 10px;">
                <button type="button" onclick="toggleCompraBarberoEnCita()" style="width: 100%; background: #FFFBEB; color: #92400E; border: 1.5px dashed #F59E0B; border-radius: 10px; padding: 8px 12px; font-weight: 800; font-size: 0.78rem; cursor: pointer; text-align: left; display: flex; justify-content: space-between; align-items: center;">
                    <span>✂️ Descontar producto para el barbero (a su rol)</span>
                    <span id="compraBarberoCitaChevron">+ Abrir</span>
                </button>
                <div id="compraBarberoCitaBox" style="display: none; background: #FFFBEB; border: 1.5px solid #FDE68A; border-radius: 10px; padding: 10px; margin-top: 6px;">
                    <div style="font-size: 0.72rem; color: #92400E; font-weight: 700; margin-bottom: 6px;">Rebaja el stock y se carga al rol del barbero con su precio especial (no se cobra al cliente).</div>
                    <div style="display: flex; gap: 6px; flex-wrap: wrap;">
                        <select name="compra_barbero_producto_id" id="cbCitaProducto" onchange="actualizarPrecioCbCita(this)" class="filter-select" style="flex: 2; min-width: 150px; padding: 8px; font-size: 0.8rem;">
                            <option value="" data-precio="0">Ningún producto para barbero...</option>
                            <?php foreach ($inventario as $item): ?>
                                <option value="<?php echo $item['id']; ?>" data-precio="<?php echo $item['precio']; ?>">
                                    <?php echo htmlspecialchars($item['producto']) . ' - ' . htmlspecialchars($item['sucursal']) . ' (PVP $' . number_format($item['precio'], 2) . ')'; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <input type="number" name="compra_barbero_cantidad" value="1" min="1" step="1" class="filter-select" style="width: 60px; text-align: center; padding: 8px 4px; font-size: 0.8rem;" title="Cantidad">
                        <input type="number" step="0.01" min="0" name="compra_barbero_precio" id="cbCitaPrecio" placeholder="Precio $" class="filter-select" style="width: 90px; padding: 8px; font-weight: 800; color: #92400E; font-size: 0.8rem;" title="Precio especial de barbero">
                    </div>
                </div>
            </div>

            <div style="display: flex; gap: 10px; margin-top: 20px;">
                <button type="button" onclick="cerrarModal()" class="btn-secondary" style="flex: 1; padding: 11px;">Cancelar</button>
                <button type="submit" id="btnSubmitTerminar" class="btn-primary" style="flex: 2; padding: 11px; font-weight: 900; background: #10B981;">Confirmar y Terminar</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal Recibo Digital / Comprobante de Cobro -->
<div id="modalReciboCita" class="modal-overlay" style="display: none; z-index: 10001; align-items: center; justify-content: center;">
    <div class="modal-content" style="max-width: 440px; width: 95%; max-height: 92vh; overflow-y: auto; border-radius: 16px; padding: 24px; box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.35);">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px; border-bottom: 1px solid #E5E7EB; padding-bottom: 10px;">
            <div style="font-weight: 900; font-size: 1.15rem; color: #111827; display: flex; align-items: center; gap: 6px;">
                <i class="fas fa-receipt" style="color: #10B981;"></i> Recibo de Cobro
            </div>
            <button type="button" onclick="cerrarModalRecibo()" style="background: #F3F4F6; border: none; width: 30px; height: 30px; border-radius: 50%; font-size: 0.9rem; cursor: pointer; color: #6B7280;">✕</button>
        </div>

        <div id="reciboPrintArea" style="background: #FAFAFA; border: 1.5px solid #E5E7EB; border-radius: 12px; padding: 18px; font-family: monospace, monospace;">
            <div style="text-align: center; margin-bottom: 12px; border-bottom: 1px dashed #CBD5E1; padding-bottom: 10px;">
                <div style="font-size: 1.2rem; font-weight: 900; letter-spacing: 1px; color: #111;">KORTZEN BARBERÍA</div>
                <div id="reciboSucursal" style="font-size: 0.78rem; color: #6B7280;">Quito, Ecuador</div>
                <div id="reciboFechaHora" style="font-size: 0.75rem; color: #6B7280; margin-top: 2px;">-</div>
            </div>

            <div style="font-size: 0.8rem; line-height: 1.5; margin-bottom: 12px; border-bottom: 1px dashed #CBD5E1; padding-bottom: 10px;">
                <div><strong>Cita:</strong> #<span id="reciboCitaId">-</span></div>
                <div><strong>Cliente:</strong> <span id="reciboCliente">-</span></div>
                <div><strong>Barbero:</strong> <span id="reciboBarbero">-</span></div>
                <div><strong>Pago:</strong> <span id="reciboMetodoPago">-</span></div>
            </div>

            <div style="font-size: 0.82rem; margin-bottom: 12px; border-bottom: 1px dashed #CBD5E1; padding-bottom: 10px;">
                <div style="display: flex; justify-content: space-between; margin-bottom: 4px;">
                    <span id="reciboItemPrincipal">Servicio Principal</span>
                    <strong id="reciboPrecioPrincipal">$0.00</strong>
                </div>
                <div id="reciboItemsAdicionales"></div>
            </div>

            <!-- Desglose de Productos / Insumos -->
            <div id="reciboProductosSection" style="display: none; font-size: 0.82rem; margin-bottom: 12px; border-bottom: 1px dashed #CBD5E1; padding-bottom: 10px;">
                <div style="font-size: 0.75rem; font-weight: 800; color: #166534; text-transform: uppercase; margin-bottom: 4px; display: flex; align-items: center; gap: 4px;">
                    <i class="fas fa-boxes"></i> Productos / Insumos Comprados
                </div>
                <div id="reciboItemsProductos"></div>
                <div style="display: flex; justify-content: space-between; margin-top: 6px; font-weight: 800; color: #166534;">
                    <span>Subtotal Productos:</span>
                    <strong id="reciboSubtotalProductos">$0.00</strong>
                </div>
            </div>

            <div style="font-size: 0.85rem; line-height: 1.6;">
                <div style="display: flex; justify-content: space-between;">
                    <span>Subtotal Servicios:</span>
                    <strong id="reciboSubtotal">$0.00</strong>
                </div>
                <div id="reciboFilaSubtotalProd" style="display: none; justify-content: space-between; color: #166534; font-weight: 700;">
                    <span>Subtotal Productos:</span>
                    <strong id="reciboSubtotalProdResumen">+$0.00</strong>
                </div>
                <div style="display: flex; justify-content: space-between; color: #B45309;">
                    <span>Propina Barbero:</span>
                    <strong id="reciboPropina">+$0.00</strong>
                </div>
                <div style="border-top: 2px solid #111; margin-top: 6px; padding-top: 6px; display: flex; justify-content: space-between; font-size: 1.1rem;">
                    <strong>TOTAL PAGADO:</strong>
                    <strong id="reciboTotal" style="color: #10B981;">$0.00</strong>
                </div>
                <div style="margin-top: 8px; font-size: 0.72rem; color: #6B7280; border-top: 1px dotted #CBD5E1; padding-top: 6px; display: flex; justify-content: space-between;">
                    <span>Comisión Barbero Servicios (<span id="reciboComisionPct">50</span>%):</span>
                    <strong id="reciboComisionBarbero">$0.00</strong>
                </div>
            </div>

            <div style="text-align: center; margin-top: 14px; font-size: 0.72rem; color: #9CA3AF;">
                ¡Gracias por preferir Kortzen!
            </div>
        </div>

        <div style="display: flex; flex-direction: column; gap: 8px; margin-top: 16px;">
            <a id="btnPedirCalificacionWhatsApp" href="#" target="_blank" class="btn-primary" style="background: #F59E0B; color: #FFF; text-decoration: none; padding: 10px; border-radius: 8px; font-weight: 800; font-size: 0.85rem; text-align: center; display: flex; align-items: center; justify-content: center; gap: 6px; box-shadow: 0 2px 6px rgba(245, 158, 11, 0.3);">
                <i class="fas fa-star"></i> ⭐ Pedir Calificación (WhatsApp)
            </a>
            <a id="btnReciboWhatsApp" href="#" target="_blank" class="btn-primary" style="background: #25D366; color: #FFF; text-decoration: none; padding: 10px; border-radius: 8px; font-weight: 800; font-size: 0.85rem; text-align: center; display: flex; align-items: center; justify-content: center; gap: 6px;">
                <i class="fab fa-whatsapp"></i> Enviar Recibo por WhatsApp
            </a>
            <div style="display: flex; gap: 8px;">
                <button type="button" onclick="imprimirReciboTicket()" class="btn-secondary" style="flex: 1; padding: 10px; font-weight: 700; font-size: 0.85rem;">
                    <i class="fas fa-print"></i> Imprimir
                </button>
                <button type="button" onclick="cerrarModalReciboYRecargar()" class="btn-primary" style="flex: 1; background: #111; color: #FFF; padding: 10px; font-weight: 800; font-size: 0.85rem;">
                    Listo / Aceptar
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Modal Reasignar Cita a Nuevo Barbero -->
<div id="modalReasignarCita" style="display: none; position: fixed; inset: 0; background: rgba(15,23,42,0.58); z-index: 9999; align-items: center; justify-content: center; padding: 16px;">
    <div style="background: #FFFFFF; border-radius: 16px; max-width: 460px; width: 100%; padding: 24px; box-shadow: 0 25px 50px -12px rgba(0,0,0,0.25);">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 14px;">
            <h3 style="margin: 0; font-size: 1.12rem; font-weight: 900; color: #111827;"><i class="fas fa-exchange-alt" style="color: #1D4ED8;"></i> Reasignar Barbero</h3>
            <button type="button" onclick="cerrarModalReasignar()" style="background: transparent; border: none; font-size: 1.25rem; cursor: pointer; color: #6B7280;">✕</button>
        </div>
        <div id="reasignarResumenBox" style="background: #F8FAFC; border: 1px solid #E2E8F0; border-radius: 10px; padding: 12px; margin-bottom: 14px; font-size: 0.82rem; color: #334155; line-height: 1.45;"></div>
        <form id="formReasignarCita" onsubmit="guardarReasignarCita(event)" style="display: flex; flex-direction: column; gap: 12px;">
            <input type="hidden" id="reasignarCitaId" name="cita_id">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(generateCSRFToken(), ENT_QUOTES, 'UTF-8'); ?>">
            <div>
                <label style="display: block; font-size: 0.75rem; font-weight: 800; color: #334155; text-transform: uppercase; margin-bottom: 4px;">Nuevo Barbero Disponible</label>
                <select id="reasignarNuevoBarberoId" name="barbero_id" required class="filter-select" style="width: 100%; padding: 10px; border-radius: 8px; border: 1.5px solid #CBD5E1; font-weight: 700;">
                    <option value="">Seleccionar barbero...</option>
                    <?php foreach ($barberos_lista as $bOpt): ?>
                        <option value="<?php echo (int) $bOpt['id']; ?>"><?php echo htmlspecialchars($bOpt['nombre']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label style="display: block; font-size: 0.75rem; font-weight: 800; color: #334155; text-transform: uppercase; margin-bottom: 4px;">Motivo (Opcional)</label>
                <input type="text" id="reasignarMotivo" name="motivo" value="Barbero agendado no puede asistir" class="filter-select" style="width: 100%; padding: 10px; border-radius: 8px; border: 1.5px solid #CBD5E1; box-sizing: border-box;">
            </div>
            <p style="margin: 0; font-size: 0.74rem; color: #047857; font-weight: 700;">✓ Se conservan cliente, fecha/hora, servicio, precio, propina y adicionales confirmados.</p>
            <div style="display: flex; gap: 8px; justify-content: flex-end; margin-top: 6px;">
                <button type="button" onclick="cerrarModalReasignar()" class="btn-secondary" style="padding: 10px 16px;">Cancelar</button>
                <button type="submit" id="btnConfirmarReasignar" class="btn-primary" style="background: #1D4ED8; color: #FFF; border: none; padding: 10px 18px; border-radius: 8px; font-weight: 800; cursor: pointer;">Confirmar Reasignación</button>
            </div>
        </form>
    </div>
</div>

<script>
    function abrirModalReasignar(cita) {
        document.getElementById('reasignarCitaId').value = cita.id;
        const valor = parseFloat(cita.precio_final > 0 ? cita.precio_final : (cita.servicio_precio || 0)).toFixed(2);
        document.getElementById('reasignarResumenBox').innerHTML = `
            <div><strong>Cliente:</strong> ${cita.cliente_nombre || 'Cliente'}</div>
            <div><strong>Servicio:</strong> ${cita.servicio_nombre || ''} ($${valor})</div>
            <div><strong>Fecha y Hora:</strong> ${(cita.fecha_hora || '').slice(0, 16)}</div>
            <div><strong>Barbero actual:</strong> ${cita.barbero_nombre || 'Sin asignar'}</div>
        `;
        const sel = document.getElementById('reasignarNuevoBarberoId');
        sel.value = '';
        Array.from(sel.options).forEach(opt => {
            opt.disabled = (opt.value && Number(opt.value) === Number(cita.barbero_id));
        });
        document.getElementById('modalReasignarCita').style.display = 'flex';
    }

    function cerrarModalReasignar() {
        document.getElementById('modalReasignarCita').style.display = 'none';
    }

    async function guardarReasignarCita(e) {
        e.preventDefault();
        const btn = document.getElementById('btnConfirmarReasignar');
        btn.disabled = true;
        try {
            const fd = new FormData(document.getElementById('formReasignarCita'));
            const r = await fetch('api/reasignar_cita.php', { method: 'POST', body: fd });
            const res = await r.json();
            if (!res.success) throw new Error(res.message || 'No se pudo reasignar la cita.');
            cerrarModalReasignar();
            window.location.reload();
        } catch (err) {
            alert(err.message);
            btn.disabled = false;
        }
    }

    function confirmarEliminar(id) {
        if (confirm('¿Estás seguro de eliminar esta cita de la base de datos?')) {
            enviarAccion(id, 'delete');
        }
    }

    function confirmarCancelar(id) {
        if (confirm('¿Deseas cancelar esta cita?')) {
            enviarAccion(id, 'cancelar_barbero');
        }
    }

    function enviarAccion(id, action) {
        const formData = new FormData();
        formData.append('action', action);
        formData.append('id', id);
        formData.append('ajax', '1');
        formData.append('return_url', window.location.href);

        fetch('api/citas_action.php', {
            method: 'POST',
            body: formData,
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            }
        })
        .then(res => res.json())
        .then(data => {
            if (data.success) {
                window.location.reload();
            } else {
                alert('Error: ' + (data.error || data.message || 'No se pudo procesar la solicitud.'));
            }
        })
        .catch(err => {
            window.location.reload();
        });
    }

    // Modal Logic & Servicios Adicionales al Cobrar
    let citaActualTerminar = null;
    let serviciosAdicionalesSeleccionados = [];

    function escapeHtml(str) {
        if (!str) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    async function abrirModalTerminar(citaDataOrId) {
        document.getElementById('formTerminar').reset();
        let cita = null;
        if (typeof citaDataOrId === 'object' && citaDataOrId !== null) {
            cita = citaDataOrId;
        } else {
            const id = parseInt(citaDataOrId);
            // Buscar datos completos en tarjetas existentes
            const btnCobro = document.querySelector(`button[data-cita-id="${id}"]`);
            if (btnCobro && btnCobro.dataset.citaData) {
                try { cita = JSON.parse(btnCobro.dataset.citaData); } catch (e) {}
            }
            if (!cita) {
                try {
                    const resp = await fetch('api/citas_action.php?action=get_cita&id=' + id);
                    const resJson = await resp.json();
                    if (resJson.success && resJson.cita) {
                        cita = resJson.cita;
                    }
                } catch (eApi) {}
            }
            if (!cita) {
                cita = {
                    id: id,
                    cliente_nombre: 'Cliente',
                    cliente_telefono: '',
                    servicio_nombre: 'Servicio',
                    servicio_precio: 0,
                    precio_final: 0,
                    barbero_nombre: 'Barbero',
                    barbero_comision: 50,
                    barbero_comision_finde: 50,
                    fecha_hora: ''
                };
            }
        }

        citaActualTerminar = cita;
        serviciosAdicionalesSeleccionados = [];

        document.getElementById('citaIdTerminar').value = cita.id;
        document.getElementById('returnUrlTerminar').value = window.location.href;
        
        const precioBase = parseFloat(cita.servicio_precio > 0 ? cita.servicio_precio : (cita.precio_final || 0));
        document.getElementById('precioBaseTerminar').value = precioBase.toFixed(2);
        
        document.getElementById('subtituloTerminarCita').innerText = 'Cliente: ' + (cita.cliente_nombre || 'Cliente');
        document.getElementById('modalServicioPrincipalNombre').innerText = cita.servicio_nombre || 'Servicio';
        document.getElementById('modalServicioPrincipalPrecio').innerText = '$' + precioBase.toFixed(2);
        document.getElementById('modalBarberoAsignado').innerText = 'Barbero: ' + (cita.barbero_nombre || 'Asignado');

        const pInput = document.getElementById('inputPropinaTerminar');
        if (pInput) pInput.value = '0.00';

        const vSelect = document.getElementById('vendedorCobroWeb');
        if (vSelect) {
            vSelect.value = (cita && cita.barbero_id) ? String(cita.barbero_id) : '';
        }

        const sSelect = document.getElementById('selectServicioAdicional');
        if (sSelect) sSelect.value = '';

        renderizarListaServiciosAdicionales();
        recalcularTotalesTerminar();

        const submitBtn = document.getElementById('btnSubmitTerminar');
        if (submitBtn) {
            submitBtn.disabled = false;
        }
        document.getElementById('modalTerminar').style.display = 'flex';
    }

    function cerrarModal() {
        document.getElementById('modalTerminar').style.display = 'none';
    }

    function agregarServicioAdicional() {
        const select = document.getElementById('selectServicioAdicional');
        if (!select || !select.value) return;

        const opt = select.options[select.selectedIndex];
        const srvId = parseInt(select.value);
        const srvNombre = opt.getAttribute('data-nombre') || opt.text.split('-')[0].trim();
        const srvPrecio = parseFloat(opt.getAttribute('data-precio') || 0);

        serviciosAdicionalesSeleccionados.push({
            id: srvId,
            nombre: srvNombre,
            precio: srvPrecio
        });

        select.value = '';
        renderizarListaServiciosAdicionales();
        recalcularTotalesTerminar();
    }

    function quitarServicioAdicional(index) {
        if (index >= 0 && index < serviciosAdicionalesSeleccionados.length) {
            serviciosAdicionalesSeleccionados.splice(index, 1);
            renderizarListaServiciosAdicionales();
            recalcularTotalesTerminar();
        }
    }

    function renderizarListaServiciosAdicionales() {
        const cont = document.getElementById('listaServiciosAdicionales');
        if (!cont) return;

        if (serviciosAdicionalesSeleccionados.length === 0) {
            cont.innerHTML = '<span style="font-size: 0.75rem; color: #94A3B8; font-style: italic;">Sin servicios adicionales añadidos.</span>';
            return;
        }

        let html = '';
        serviciosAdicionalesSeleccionados.forEach((item, idx) => {
            html += `
                <div style="display: flex; justify-content: space-between; align-items: center; background: #FFFFFF; border: 1px solid #E2E8F0; padding: 6px 10px; border-radius: 8px;">
                    <div style="font-weight: 700; font-size: 0.82rem; color: #1E293B; display: flex; align-items: center; gap: 6px;">
                        <span style="color: #0284C7; font-weight: 900;">•</span> ${escapeHtml(item.nombre)}
                    </div>
                    <div style="display: flex; align-items: center; gap: 8px;">
                        <strong style="color: #0F172A; font-size: 0.85rem;">+$${item.precio.toFixed(2)}</strong>
                        <button type="button" onclick="quitarServicioAdicional(${idx})" style="background: #FEE2E2; color: #DC2626; border: none; width: 22px; height: 22px; border-radius: 50%; font-size: 0.7rem; font-weight: 800; cursor: pointer; display: flex; align-items: center; justify-content: center;" title="Quitar adicional">✕</button>
                    </div>
                </div>
            `;
        });
        cont.innerHTML = html;
    }

    function recalcularTotalesTerminar() {
        if (!citaActualTerminar) return;

        const precioBase = parseFloat(document.getElementById('precioBaseTerminar').value || 0);
        let sumaAdicionales = 0;
        serviciosAdicionalesSeleccionados.forEach(s => sumaAdicionales += s.precio);

        const totalServicios = precioBase + sumaAdicionales;

        // Calcular total productos/materiales
        let sumaProductos = 0;
        let cantProductos = 0;
        const rows = document.querySelectorAll('#materialesList .material-row');
        rows.forEach(r => {
            const sel = r.querySelector('select[name="materiales[]"]');
            const cantInp = r.querySelector('input[name="cantidades[]"]');
            const precInp = r.querySelector('input[name="precios_materiales[]"]');
            if (sel && sel.value) {
                const cant = parseFloat(cantInp ? cantInp.value : 1) || 1;
                const prec = parseFloat(precInp ? precInp.value : 0) || 0;
                sumaProductos += (cant * prec);
                cantProductos++;
            }
        });

        const pInput = document.getElementById('inputPropinaTerminar');
        const propina = parseFloat(pInput && pInput.value ? pInput.value : 0);
        const totalCobrar = totalServicios + sumaProductos + (isNaN(propina) ? 0 : propina);

        let esFinde = false;
        if (citaActualTerminar.fecha_hora) {
            const dt = new Date(citaActualTerminar.fecha_hora.replace(/-/g, '/'));
            const day = dt.getDay();
            esFinde = (day === 0 || day === 6);
        }
        const comPct = esFinde ? parseFloat(citaActualTerminar.barbero_comision_finde || 50) : parseFloat(citaActualTerminar.barbero_comision || 50);
        const comisionBarbero = (totalServicios * comPct / 100);

        document.getElementById('desgloseBase').innerText = '$' + precioBase.toFixed(2);
        
        const adicRow = document.getElementById('desgloseAdicionalesRow');
        if (adicRow) {
            if (serviciosAdicionalesSeleccionados.length > 0) {
                adicRow.style.display = 'flex';
                document.getElementById('desgloseCantAdic').innerText = serviciosAdicionalesSeleccionados.length;
                document.getElementById('desgloseAdicionales').innerText = '+$' + sumaAdicionales.toFixed(2);
            } else {
                adicRow.style.display = 'none';
            }
        }

        document.getElementById('desgloseTotalServicios').innerText = '$' + totalServicios.toFixed(2);

        const prodRow = document.getElementById('desgloseProductosRow');
        if (prodRow) {
            if (sumaProductos > 0) {
                prodRow.style.display = 'flex';
                document.getElementById('desgloseCantProd').innerText = cantProductos;
                document.getElementById('desgloseProductos').innerText = '+$' + sumaProductos.toFixed(2);
            } else {
                prodRow.style.display = 'none';
            }
        }

        document.getElementById('labelComisionBarbero').innerText = `Comisión (${comPct}%): $${comisionBarbero.toFixed(2)}`;
        document.getElementById('desglosePropina').innerText = '+$' + (isNaN(propina) ? 0 : propina).toFixed(2);
        document.getElementById('desgloseTotalCobrar').innerText = '$' + totalCobrar.toFixed(2);

        const submitBtn = document.getElementById('btnSubmitTerminar');
        if (submitBtn) {
            submitBtn.innerText = `Confirmar y Finalizar ($${totalCobrar.toFixed(2)})`;
        }
    }

    function enviarFormTerminar(e) {
        e.preventDefault();
        const form = document.getElementById('formTerminar');
        actualizarVendedorCobro(form);
        if (!form.reportValidity()) return;
        const submitBtn = document.getElementById('btnSubmitTerminar');
        const originalText = submitBtn ? submitBtn.innerHTML : 'Confirmar y Terminar';

        if (submitBtn) {
            submitBtn.disabled = true;
            submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Guardando...';
        }

        const formData = new FormData(form);
        formData.append('ajax', '1');
        formData.append('return_url', window.location.href);

        serviciosAdicionalesSeleccionados.forEach(item => {
            formData.append('servicios_adicionales[]', item.id);
        });

        fetch('api/citas_action.php', {
            method: 'POST',
            body: formData,
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            }
        })
        .then(res => res.json())
        .then(data => {
            if (data.success) {
                cerrarModal();
                if (data.recibo) {
                    mostrarReciboEnModal(data.recibo);
                } else {
                    window.location.reload();
                }
            } else {
                alert('Error al completar cita: ' + (data.error || data.message || 'Ocurrió un error en el servidor.'));
                if (submitBtn) {
                    submitBtn.disabled = false;
                    submitBtn.innerHTML = originalText;
                }
            }
        })
        .catch(err => {
            window.location.reload();
        });
    }

    function mostrarReciboEnModal(r) {
        document.getElementById('reciboCitaId').innerText = r.cita_id;
        document.getElementById('reciboSucursal').innerText = r.sucursal_nombre || 'Kortzen Barbería';
        document.getElementById('reciboFechaHora').innerText = r.fecha_hora_formateada || '';
        document.getElementById('reciboCliente').innerText = r.cliente_nombre || 'Cliente';
        document.getElementById('reciboBarbero').innerText = r.barbero_nombre || 'Barbero';
        document.getElementById('reciboMetodoPago').innerText = r.metodo_pago_label || 'Sin especificar';

        document.getElementById('reciboItemPrincipal').innerText = r.servicio_principal || 'Corte';
        document.getElementById('reciboPrecioPrincipal').innerText = '$' + parseFloat(r.precio_principal || 0).toFixed(2);

        const adicCont = document.getElementById('reciboItemsAdicionales');
        if (adicCont) {
            let adicHtml = '';
            if (r.servicios_adicionales && r.servicios_adicionales.length > 0) {
                r.servicios_adicionales.forEach(ad => {
                    adicHtml += `
                        <div style="display: flex; justify-content: space-between; margin-top: 3px; color: #0284C7;">
                            <span>+ ${escapeHtml(ad.nombre)}</span>
                            <strong>+$${parseFloat(ad.precio || 0).toFixed(2)}</strong>
                        </div>
                    `;
                });
            }
            adicCont.innerHTML = adicHtml;
        }

        const prodSec = document.getElementById('reciboProductosSection');
        const prodItemsCont = document.getElementById('reciboItemsProductos');
        const filaProdResumen = document.getElementById('reciboFilaSubtotalProd');

        if (r.productos && r.productos.length > 0) {
            let prodHtml = '';
            r.productos.forEach(p => {
                prodHtml += `
                    <div style="display: flex; justify-content: space-between; margin-top: 3px; color: #166534;">
                        <span>• ${escapeHtml(p.nombre)} (x${p.cantidad}${p.precio_unitario ? ` a $${parseFloat(p.precio_unitario).toFixed(2)}` : ''})</span>
                        <strong>+$${parseFloat(p.total).toFixed(2)}</strong>
                    </div>
                `;
            });
            if (prodItemsCont) prodItemsCont.innerHTML = prodHtml;
            if (prodSec) prodSec.style.display = 'block';
            if (filaProdResumen) filaProdResumen.style.display = 'flex';
            document.getElementById('reciboSubtotalProductos').innerText = '$' + parseFloat(r.total_productos || 0).toFixed(2);
            document.getElementById('reciboSubtotalProdResumen').innerText = '+$' + parseFloat(r.total_productos || 0).toFixed(2);
        } else {
            if (prodSec) prodSec.style.display = 'none';
            if (filaProdResumen) filaProdResumen.style.display = 'none';
        }

        document.getElementById('reciboSubtotal').innerText = '$' + parseFloat(r.total_servicios || 0).toFixed(2);
        document.getElementById('reciboPropina').innerText = '+$' + parseFloat(r.propina || 0).toFixed(2);
        document.getElementById('reciboTotal').innerText = '$' + parseFloat(r.total_a_cobrar || r.total_pagado || 0).toFixed(2);
        document.getElementById('reciboComisionPct').innerText = r.comision_porcentaje || 50;
        document.getElementById('reciboComisionBarbero').innerText = '$' + parseFloat(r.comision_barbero || 0).toFixed(2);

        const waBtn = document.getElementById('btnReciboWhatsApp');
        if (waBtn) {
            let telLimpio = (r.cliente_telefono || '').replace(/\D/g, '');
            if (telLimpio.startsWith('0')) telLimpio = '593' + telLimpio.substring(1);
            if (!telLimpio.startsWith('593') && telLimpio.length === 9) telLimpio = '593' + telLimpio;

            let msg = `*KORTZEN BARBERÍA - COMPROBANTE DE PAGO*\n`;
            msg += `Hola ${r.cliente_nombre ? r.cliente_nombre.split(' ')[0] : ''}, te compartimos el detalle de tu visita hoy:\n\n`;
            msg += `✂️ *Servicio Principal:* ${r.servicio_principal} ($${parseFloat(r.precio_principal || 0).toFixed(2)})\n`;
            if (r.servicios_adicionales && r.servicios_adicionales.length > 0) {
                r.servicios_adicionales.forEach(ad => {
                    msg += `➕ *Adicional:* ${ad.nombre} ($${parseFloat(ad.precio || 0).toFixed(2)})\n`;
                });
            }
            msg += `*Subtotal Servicios:* $${parseFloat(r.total_servicios || 0).toFixed(2)}\n`;

            if (r.productos && r.productos.length > 0) {
                msg += `\n🧴 *Productos / Insumos:* \n`;
                r.productos.forEach(p => {
                    msg += `• ${p.nombre} (x${p.cantidad}${p.precio_unitario ? ` a $${parseFloat(p.precio_unitario).toFixed(2)}` : ''}): $${parseFloat(p.total).toFixed(2)}\n`;
                });
                msg += `*Subtotal Productos:* $${parseFloat(r.total_productos || 0).toFixed(2)}\n`;
            }

            msg += `\n💈 *Barbero:* ${r.barbero_nombre}\n`;
            if (parseFloat(r.propina || 0) > 0) {
                msg += `🎁 *Propina:* $${parseFloat(r.propina).toFixed(2)}\n`;
            }
            msg += `\n💰 *TOTAL PAGADO:* $${parseFloat(r.total_a_cobrar || r.total_pagado || 0).toFixed(2)}\n\n`;
            const linkCalifReceipt = r.link_calificar || (window.location.origin + '/calificar.php?c=' + (r.cita_id || ''));
            msg += `⭐ *Califica tu experiencia con ${r.barbero_nombre}:*\n${linkCalifReceipt}\n\n`;
            msg += `¡Muchas gracias por tu preferencia! Te esperamos pronto en Kortzen.`;

            waBtn.href = telLimpio ? `https://wa.me/${telLimpio}?text=${encodeURIComponent(msg)}` : `https://wa.me/?text=${encodeURIComponent(msg)}`;
        }

        const calificarBtn = document.getElementById('btnPedirCalificacionWhatsApp');
        if (calificarBtn) {
            let telLimpioCal = (r.cliente_telefono || '').replace(/\D/g, '');
            if (telLimpioCal.startsWith('0')) telLimpioCal = '593' + telLimpioCal.substring(1);
            if (!telLimpioCal.startsWith('593') && telLimpioCal.length === 9) telLimpioCal = '593' + telLimpioCal;

            const linkCal = r.link_calificar || (window.location.origin + '/calificar.php?c=' + (r.cita_id || ''));
            const cliNom = r.cliente_nombre ? r.cliente_nombre.split(' ')[0] : 'Cliente';
            const barbNom = r.barbero_nombre || 'tu barbero';
            const msgCal = r.wa_msg_calificar || `¡Hola ${cliNom}! Gracias por visitarnos hoy en Kortzen. ¿Cómo calificarías tu corte con ${barbNom}? Déjanos tu calificación de 1 a 5 estrellas aquí: ${linkCal}`;

            calificarBtn.href = telLimpioCal ? `https://wa.me/${telLimpioCal}?text=${encodeURIComponent(msgCal)}` : `https://wa.me/?text=${encodeURIComponent(msgCal)}`;
        }

        document.getElementById('modalReciboCita').style.display = 'flex';
    }

    function abrirModalRecibo(citaId) {
        fetch('api/citas_action.php?action=get_recibo&id=' + citaId)
            .then(res => res.json())
            .then(data => {
                if (data.success && data.recibo) {
                    mostrarReciboEnModal(data.recibo);
                } else {
                    alert('No se pudo cargar el recibo: ' + (data.error || 'Cita no encontrada.'));
                }
            })
            .catch(err => {
                alert('Error al consultar el recibo.');
            });
    }

    function cerrarModalRecibo() {
        document.getElementById('modalReciboCita').style.display = 'none';
    }

    function cerrarModalReciboYRecargar() {
        cerrarModalRecibo();
        window.location.reload();
    }

    function imprimirReciboTicket() {
        const contenido = document.getElementById('reciboPrintArea').innerHTML;
        const ventana = window.open('', '', 'height=600,width=450');
        ventana.document.write('<html><head><title>Recibo Kortzen</title>');
        ventana.document.write('<style>body{font-family:monospace;padding:20px;color:#111;margin:0;} strong{font-weight:900;} div{margin-bottom:4px;}</style>');
        ventana.document.write('</head><body>');
        ventana.document.write(contenido);
        ventana.document.write('</body></html>');
        ventana.document.close();
        ventana.focus();
        setTimeout(() => {
            ventana.print();
            ventana.close();
        }, 300);
    }

    function actualizarPrecioMaterialFila(selectElem) {
        const row = selectElem.closest('.material-row');
        if (!row) return;
        const inputPrecio = row.querySelector('input[name="precios_materiales[]"]');
        if (!inputPrecio) return;
        const opt = selectElem.options[selectElem.selectedIndex];
        if (opt && opt.value) {
            const precio = parseFloat(opt.getAttribute('data-precio') || 0);
            inputPrecio.value = precio.toFixed(2);
        } else {
            inputPrecio.value = '';
        }
        recalcularTotalesTerminar();
    }

    function agregarFilaMaterial() {
        const div = document.createElement('div');
        div.className = 'material-row';
        div.style.cssText = 'display: flex; gap: 8px; align-items: center; margin-bottom: 8px; width: 100%; box-sizing: border-box;';
        div.innerHTML = `
            <select name="materiales[]" class="filter-select" style="flex: 1 1 0%; min-width: 0; width: 0; text-overflow: ellipsis; padding: 9px 8px; font-size: 0.82rem;" onchange="actualizarPrecioMaterialFila(this)">
                <option value="">Seleccionar producto / material...</option>
                <?php foreach ($inventario as $item): ?>
                    <option value="<?php echo $item['id']; ?>" data-precio="<?php echo $item['precio']; ?>">
                        <?php echo htmlspecialchars($item['producto']) . ' - ' . htmlspecialchars($item['sucursal']) . ' ($' . number_format($item['precio'], 2) . ')'; ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <input type="number" name="cantidades[]" placeholder="Cant." value="1" class="filter-select" style="width: 58px; min-width: 48px; flex: 0 0 58px; text-align: center; padding: 9px 4px; font-size: 0.82rem;" min="1" step="1" oninput="recalcularTotalesTerminar()">
            <div style="position: relative; width: 92px; min-width: 82px; flex: 0 0 92px;">
                <span style="position: absolute; left: 8px; top: 9px; font-size: 0.8rem; font-weight: 800; color: #10B981;">$</span>
                <input type="number" step="0.01" min="0" name="precios_materiales[]" placeholder="Cobrado" class="filter-select" style="width: 100%; box-sizing: border-box; padding: 9px 6px 9px 18px; font-weight: 800; font-size: 0.82rem; color: #10B981; text-align: right;" title="Precio unitario cobrado (editable si aplicas descuento)" oninput="recalcularTotalesTerminar()">
            </div>
            <button type="button" onclick="this.parentElement.remove(); recalcularTotalesTerminar(); actualizarVendedorCobro(document.getElementById('formTerminar'));" style="background: #FEE2E2; color: #DC2626; border: none; width: 26px; height: 26px; min-width: 26px; flex: 0 0 26px; border-radius: 50%; font-size: 0.75rem; font-weight: 800; cursor: pointer; display: flex; align-items: center; justify-content: center; padding: 0;">✕</button>
        `;
        document.getElementById('materialesList').appendChild(div);
    }

    function agregarFilaInsumo() {
        const div = document.createElement('div');
        div.className = 'material-row';
        div.style.cssText = 'display: flex; gap: 8px; align-items: center; margin-bottom: 8px; width: 100%; box-sizing: border-box;';
        div.innerHTML = `
            <select name="insumos[]" class="filter-select" style="flex: 1 1 0%; min-width: 0; width: 0; text-overflow: ellipsis; padding: 9px 8px; font-size: 0.82rem;">
                <option value="">Seleccionar insumo interno...</option>
                <?php foreach ($inventario as $item): ?>
                    <option value="<?php echo $item['id']; ?>">
                        <?php echo htmlspecialchars($item['producto']) . ' - ' . htmlspecialchars($item['sucursal']) . ' (Stock: ' . intval($item['cantidad']) . ')'; ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <input type="number" name="cantidades_insumos[]" placeholder="Cant." value="1" class="filter-select" style="width: 68px; min-width: 58px; flex: 0 0 68px; text-align: center; padding: 9px 4px; font-size: 0.82rem;" min="1" step="1">
            <button type="button" onclick="this.parentElement.remove()" style="background: #FEE2E2; color: #DC2626; border: none; width: 26px; height: 26px; min-width: 26px; flex: 0 0 26px; border-radius: 50%; font-size: 0.75rem; font-weight: 800; cursor: pointer; display: flex; align-items: center; justify-content: center; padding: 0;">✕</button>
        `;
        document.getElementById('insumosInternosList').appendChild(div);
    }

    function toggleCompraBarberoEnCita() {
        const box = document.getElementById('compraBarberoCitaBox');
        const chev = document.getElementById('compraBarberoCitaChevron');
        if (!box) return;
        const abrir = box.style.display === 'none';
        box.style.display = abrir ? 'block' : 'none';
        if (chev) chev.textContent = abrir ? '− Cerrar' : '+ Abrir';
    }

    function actualizarPrecioCbCita(sel) {
        const opt = sel.options[sel.selectedIndex];
        const pvp = parseFloat(opt?.dataset?.precio || '0') || 0;
        const inp = document.getElementById('cbCitaPrecio');
        if (inp) inp.value = pvp > 0 ? pvp.toFixed(2) : '';
    }

    function prepararGuardarEstadoCitas(id) {
        const select = document.getElementById('select_estado_citas_' + id);
        if (!select) return;
        const nuevoEstado = select.value;

        const bgMap = {
            'completada': 'rgba(46, 204, 113, 0.15)',
            'en_atencion': 'rgba(52, 152, 219, 0.15)',
            'confirmada': 'rgba(241, 196, 15, 0.15)',
            'cancelada': 'rgba(231, 76, 60, 0.15)',
            'pendiente': 'rgba(149, 165, 166, 0.15)'
        };
        const colorMap = {
            'completada': '#27ae60',
            'en_atencion': '#2980b9',
            'confirmada': '#d35400',
            'cancelada': '#c0392b',
            'pendiente': '#7f8c8d'
        };
        select.style.background = bgMap[nuevoEstado] || 'rgba(149, 165, 166, 0.15)';
        select.style.color = colorMap[nuevoEstado] || '#7f8c8d';
    }

    function guardarEstadoDirectoCitas(id, clienteNombre) {
        const select = document.getElementById('select_estado_citas_' + id);
        if (!select) return;
        const nuevoEstado = select.value;

        if (nuevoEstado === 'completada') {
            abrirModalTerminar(id);
        } else {
            const btn = document.getElementById('btn_guardar_citas_' + id);
            if (btn) {
                btn.disabled = true;
                btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Guardando...';
            }

            const formData = new FormData();
            formData.append('action', 'cambiar_estado');
            formData.append('id', id);
            formData.append('estado', nuevoEstado);
            formData.append('ajax', '1');

            fetch('api/citas_action.php', {
                method: 'POST',
                body: formData,
                headers: { 
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                }
            })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    window.location.reload();
                } else {
                    alert('Error al guardar: ' + (data.error || data.message || 'Ocurrió un error en el servidor.'));
                    if (btn) {
                        btn.disabled = false;
                        btn.innerHTML = '<i class="fas fa-check-circle"></i> Guardar';
                    }
                }
            })
            .catch(err => {
                window.location.reload();
            });
        }
    }

    // BUSCADOR PREDICTIVO CITAS
    const allCitasData = <?php echo json_encode(array_map(function($c) {
        return [
            'id' => $c['id'],
            'cliente_nombre' => $c['cliente_nombre'],
            'cliente_telefono' => !empty($c['cliente_telefono']) ? formatPhoneDisplay($c['cliente_telefono']) : '',
            'cliente_foto' => $c['cliente_foto'] ?? '',
            'servicio_nombre' => $c['servicio_nombre'],
            'barbero_nombre' => $c['barbero_nombre'],
            'barbero_foto' => $c['barbero_foto'] ?? '',
            'sucursal_nombre' => $c['sucursal_nombre'] ?? '',
            'fecha_hora' => date('d/m/Y H:i', strtotime($c['fecha_hora'])),
            'estado' => $c['estado']
        ];
    }, $citas)); ?>;

    const citaSearchInput = document.getElementById('predictiveCitaSearch');
    const citaSearchDropdown = document.getElementById('predictiveCitaDropdown');
    const citaRows = document.querySelectorAll('.cita-row');

    if (citaSearchInput && citaSearchDropdown) {
        citaSearchInput.addEventListener('input', function() {
            const q = this.value.toLowerCase().trim();

            // 1. Instant table row filtering
            citaRows.forEach(r => {
                const text = r.getAttribute('data-search') || '';
                if (!q || text.includes(q)) {
                    r.style.display = '';
                } else {
                    r.style.display = 'none';
                }
            });

            // 2. Dropdown predictive suggestions
            if (q.length === 0) {
                citaSearchDropdown.style.display = 'none';
                citaSearchDropdown.innerHTML = '';
                return;
            }

            // Clientes únicos
            const seenClients = new Set();
            const clientMatches = [];
            allCitasData.forEach(c => {
                const nom = (c.cliente_nombre || '').toLowerCase();
                const tel = (c.cliente_telefono || '').toLowerCase();
                if (nom.includes(q) || tel.includes(q)) {
                    const key = c.cliente_nombre.trim();
                    if (!seenClients.has(key)) {
                        seenClients.add(key);
                        clientMatches.push(c);
                    }
                }
            });

            // Servicios únicos
            const seenServices = new Set();
            const serviceMatches = [];
            allCitasData.forEach(c => {
                const serv = (c.servicio_nombre || '').toLowerCase();
                if (serv.includes(q)) {
                    const key = c.servicio_nombre.trim();
                    if (!seenServices.has(key)) {
                        seenServices.add(key);
                        serviceMatches.push(c);
                    }
                }
            });

            // Barberos únicos
            const seenBarbers = new Set();
            const barberMatches = [];
            allCitasData.forEach(c => {
                const barb = (c.barbero_nombre || '').toLowerCase();
                if (barb.includes(q)) {
                    const key = c.barbero_nombre.trim();
                    if (!seenBarbers.has(key)) {
                        seenBarbers.add(key);
                        barberMatches.push(c);
                    }
                }
            });

            if (clientMatches.length > 0 || serviceMatches.length > 0 || barberMatches.length > 0) {
                let html = '';

                // Clientes
                clientMatches.slice(0, 6).forEach(m => {
                    const cliInit = (m.cliente_nombre || 'C').charAt(0).toUpperCase();
                    const cliAvatar = m.cliente_foto 
                        ? `<img src="${m.cliente_foto}" class="avatar-circle-sm" onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';"><div class="avatar-circle-sm" style="display:none;">${cliInit}</div>` 
                        : `<div class="avatar-circle-sm">${cliInit}</div>`;

                    html += `
                        <div class="predictive-item" onclick="seleccionarFiltroTextoCita('${m.cliente_nombre.replace(/'/g, "\\'")}')">
                            ${cliAvatar}
                            <div style="flex-grow: 1; min-width: 0;">
                                <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px;">
                                    <div style="font-weight: 800; font-size: 0.88rem; color: #111827; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">
                                        ${m.cliente_nombre}
                                    </div>
                                    <span style="font-size: 10px; font-weight: 700; color: #4B5563; background: #F3F4F6; padding: 2px 7px; border-radius: 6px;">👤 Cliente</span>
                                </div>
                                <div style="font-size: 0.76rem; color: #6B7280; margin-top: 1px;">
                                    📞 ${m.cliente_telefono || 'Sin teléfono'}
                                </div>
                            </div>
                        </div>
                    `;
                });

                // Servicios
                serviceMatches.slice(0, 3).forEach(m => {
                    html += `
                        <div class="predictive-item" onclick="seleccionarFiltroTextoCita('${m.servicio_nombre.replace(/'/g, "\\'")}')">
                            <div class="avatar-circle-sm" style="background:#FEF3C7; color:#B45309;">✂️</div>
                            <div style="flex-grow: 1; min-width: 0;">
                                <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px;">
                                    <div style="font-weight: 800; font-size: 0.88rem; color: #111827;">
                                        ${m.servicio_nombre}
                                    </div>
                                    <span style="font-size: 10px; font-weight: 700; color: #B45309; background: #FEF3C7; padding: 2px 7px; border-radius: 6px;">Servicio</span>
                                </div>
                            </div>
                        </div>
                    `;
                });

                // Barberos
                barberMatches.slice(0, 3).forEach(m => {
                    const barbInit = (m.barbero_nombre || 'B').charAt(0).toUpperCase();
                    const barbAvatar = m.barbero_foto 
                        ? `<img src="${m.barbero_foto}" class="avatar-circle-sm" onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';"><div class="avatar-circle-sm" style="display:none; background:#374151;">${barbInit}</div>` 
                        : `<div class="avatar-circle-sm" style="background:#374151;">${barbInit}</div>`;

                    html += `
                        <div class="predictive-item" onclick="seleccionarFiltroTextoCita('${m.barbero_nombre.replace(/'/g, "\\'")}')">
                            ${barbAvatar}
                            <div style="flex-grow: 1; min-width: 0;">
                                <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px;">
                                    <div style="font-weight: 800; font-size: 0.88rem; color: #111827;">
                                        ${m.barbero_nombre}
                                    </div>
                                    <span style="font-size: 10px; font-weight: 700; color: #111; background: #E5E7EB; padding: 2px 7px; border-radius: 6px;">Barbero</span>
                                </div>
                            </div>
                        </div>
                    `;
                });

                citaSearchDropdown.innerHTML = html;
                citaSearchDropdown.style.display = 'block';
            } else {
                citaSearchDropdown.innerHTML = '<div style="padding: 12px; text-align: center; color: #9CA3AF; font-size: 0.85rem;">No se encontraron resultados</div>';
                citaSearchDropdown.style.display = 'block';
            }
        });

        document.addEventListener('click', function(e) {
            if (!citaSearchInput.contains(e.target) && !citaSearchDropdown.contains(e.target)) {
                citaSearchDropdown.style.display = 'none';
            }
        });
    }

    function seleccionarFiltroTextoCita(texto) {
        if (citaSearchInput) {
            citaSearchInput.value = texto;
            citaSearchInput.dispatchEvent(new Event('input'));
        }
        if (citaSearchDropdown) {
            citaSearchDropdown.style.display = 'none';
        }
    }

    function seleccionarCitaPredictiva(id) {
        citaSearchDropdown.style.display = 'none';
        const row = document.getElementById('cita-row-' + id);
        if (row) {
            citaRows.forEach(r => r.style.display = 'none');
            row.style.display = '';
            row.scrollIntoView({ behavior: 'smooth', block: 'center' });
            row.style.background = '#FEF3C7';
            setTimeout(() => {
                row.style.background = '';
            }, 2500);
        }
    }

    // Auto-abrir modal de cobro si se solicitó tras crear cita inmediata / walk-in
    document.addEventListener('DOMContentLoaded', function() {
        const urlParams = new URLSearchParams(window.location.search);
        const abrirCobroId = urlParams.get('abrir_cobro_id');
        if (abrirCobroId) {
            setTimeout(() => {
                abrirModalTerminar(parseInt(abrirCobroId));
                const cleanUrl = window.location.pathname + window.location.search.replace(/[\?&]abrir_cobro_id=[^&]+/, '').replace(/^&/, '?');
                window.history.replaceState({}, document.title, cleanUrl || window.location.pathname);
            }, 200);
        }
    });
</script>
<?php include 'includes/modal_historial_cliente.php'; ?>
<script src="js/historial-cliente-modal.js?v=20261214-2" defer></script>

<?php include 'includes/footer.php'; ?>
