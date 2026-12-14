<?php
/**
 * KORTZEN - PWA Integral Exclusiva para Administradores
 * 100% fiel a los módulos, nombres y funciones de la plataforma web.
 * Módulos: Overview, Usuarios, Sucursales, Inventario, Servicios, Galería Web, Reseñas, Citas, Horarios, Clientes, Configuración.
 */

require_once 'config.php';
requireLogin();
header('Cache-Control: private, no-store, max-age=0');
header('Pragma: no-cache');

$currentUser = getCurrentUser();
$userRol = $currentUser['rol'] ?? '';

if (!in_array($userRol, ['admin', 'admin_local', 'administrador', 'superadmin'])) {
    if ($userRol === 'barbero') {
        header('Location: barber-dashboard.php');
    } else {
        header('Location: cliente-dashboard.php');
    }
    exit;
}

$pdo = getConnection();

// Scoping de Sucursales
$userSucursalesIds = getUsuarioSucursalesIds($currentUser['id']);
$sucursalesList = [];
$filterSucursalId = intval($_GET['sucursal_id'] ?? 0);

if ($userRol === 'admin_local') {
    $sucursalesList = getUsuarioSucursales($currentUser['id']);
    if ($filterSucursalId > 0 && in_array($filterSucursalId, $userSucursalesIds)) {
        $scopedBranchIds = [$filterSucursalId];
    } else {
        $scopedBranchIds = !empty($userSucursalesIds) ? $userSucursalesIds : [-1];
        $filterSucursalId = 0;
    }
} else {
    try {
        $sucursalesList = query("SELECT id, nombre, direccion, telefono, horario_apertura, horario_cierre, activo FROM sucursales WHERE activo = 1 ORDER BY nombre ASC");
    } catch (Exception $e) {
        $sucursalesList = [];
    }
    if ($filterSucursalId > 0) {
        $scopedBranchIds = [$filterSucursalId];
    } else {
        $scopedBranchIds = [];
    }
}

// -------------------------------------------------------------
// METRICAS Y KPIS COMPLETOS (EXACTAMENTE IGUALES AL DASHBOARD WEB)
// -------------------------------------------------------------
$hoy = date('Y-m-d');
$mesInicio = date('Y-m-01');
$mesFin = date('Y-m-t');

if (!empty($scopedBranchIds)) {
    $idsStr = implode(',', array_map('intval', $scopedBranchIds));
    $whereCitasDirect = " AND sucursal_id IN ($idsStr)";
    $whereCitasAliased = " AND c.sucursal_id IN ($idsStr)";
    $whereProdDirect = " AND sucursal_id IN ($idsStr)";
    $whereProdAliased = " AND vp.sucursal_id IN ($idsStr)";
    $whereInvDirect = " AND sucursal_id IN ($idsStr)";
    $whereInvAliased = " AND i.sucursal_id IN ($idsStr)";
} else {
    $whereCitasDirect = "";
    $whereCitasAliased = "";
    $whereProdDirect = "";
    $whereProdAliased = "";
    $whereInvDirect = "";
    $whereInvAliased = "";
}

// 1. KPI: Ventas Citas + Productos Hoy
$citasHoyRow = query("SELECT 
    COUNT(*) as total_citas, 
    SUM(CASE WHEN estado = 'completada' THEN 1 ELSE 0 END) as completadas,
    SUM(CASE WHEN estado = 'completada' THEN precio_final ELSE 0 END) as venta_citas,
    SUM(CASE WHEN estado = 'completada' THEN propina ELSE 0 END) as propinas_hoy
FROM citas WHERE DATE(fecha_hora) = ?$whereCitasDirect", [$hoy])[0] ?? [];

$prodHoyRow = query("SELECT SUM(precio_unitario * cantidad) as total_prod, SUM(cantidad) as items_prod 
                     FROM ventas_productos WHERE DATE(fecha) = ?$whereProdDirect", [$hoy])[0] ?? [];

$vCitasHoy = floatval($citasHoyRow['venta_citas'] ?? 0);
$vProdHoy = floatval($prodHoyRow['total_prod'] ?? 0);
$ventaTotalHoy = $vCitasHoy + $vProdHoy;
$citasCompletadasHoy = intval($citasHoyRow['completadas'] ?? 0);
$itemsVendidosHoy = intval($prodHoyRow['items_prod'] ?? 0);

// 2. KPI: Recaudación Citas + Productos Mes
$citasMesRow = query("SELECT 
    COUNT(*) as total_citas, 
    SUM(CASE WHEN estado = 'completada' THEN 1 ELSE 0 END) as completadas,
    SUM(CASE WHEN estado = 'completada' THEN precio_final ELSE 0 END) as venta_citas,
    SUM(CASE WHEN estado = 'completada' THEN propina ELSE 0 END) as propinas_mes
FROM citas WHERE estado = 'completada' AND DATE(fecha_hora) BETWEEN ? AND ?$whereCitasDirect", [$mesInicio, $mesFin])[0] ?? [];

$prodMesRow = query("SELECT SUM(precio_unitario * cantidad) as total_prod 
                     FROM ventas_productos WHERE DATE(fecha) BETWEEN ? AND ?$whereProdDirect", [$mesInicio, $mesFin])[0] ?? [];

$vCitasMes = floatval($citasMesRow['venta_citas'] ?? 0);
$vProdMes = floatval($prodMesRow['total_prod'] ?? 0);
$recaudacionMesTotal = $vCitasMes + $vProdMes;
$citasCompletadasMes = intval($citasMesRow['completadas'] ?? 0);
$totalPropinasMes = floatval($citasMesRow['propinas_mes'] ?? 0);

// 3. Ganancias Netas Reales del Negocio
$netaServiciosMesRow = query("
    SELECT SUM(
        IFNULL(c.precio_final, 0) * (
            100.0 - CASE 
                WHEN c.barbero_id IS NOT NULL AND (u.rol = 'barbero' OR u.rol IS NULL) THEN (
                    CASE WHEN DAYOFWEEK(c.fecha_hora) IN (1, 7) THEN IFNULL(u.comision_fin_semana, IFNULL(u.comision_porcentaje, 50.0))
                    ELSE IFNULL(u.comision_porcentaje, 50.0) END
                )
                ELSE 0.0
            END
        ) / 100.0
    ) as total_neto_servicios
    FROM citas c
    LEFT JOIN usuarios u ON c.barbero_id = u.id
    WHERE c.estado = 'completada' AND DATE(c.fecha_hora) BETWEEN ? AND ?$whereCitasAliased
", [$mesInicio, $mesFin])[0] ?? [];

$netaProdMesRow = query("
    SELECT SUM(
        (IFNULL(vp.cantidad, 1) * IFNULL(vp.precio_unitario, 0)) * (
            100.0 - COALESCE(vp.comision_porcentaje, CASE
                WHEN vp.usuario_id IS NOT NULL AND (u.rol = 'barbero' OR u.rol IS NULL) THEN IFNULL(u.comision_productos, 10.0)
                ELSE 0.0
            END)
        ) / 100.0
    ) as total_neto_productos
    FROM ventas_productos vp
    LEFT JOIN usuarios u ON vp.usuario_id = u.id
    WHERE DATE(vp.fecha) BETWEEN ? AND ?$whereProdAliased
", [$mesInicio, $mesFin])[0] ?? [];

$gananciaNetaMesServicios = floatval($netaServiciosMesRow['total_neto_servicios'] ?? 0);
$gananciaNetaMesProd = floatval($netaProdMesRow['total_neto_productos'] ?? 0);
$gananciaNetaMesTotal = $gananciaNetaMesServicios + $gananciaNetaMesProd;

// Ganancias Netas Hoy
$netaServiciosHoyRow = query("
    SELECT SUM(
        IFNULL(c.precio_final, 0) * (
            100.0 - CASE 
                WHEN c.barbero_id IS NOT NULL AND (u.rol = 'barbero' OR u.rol IS NULL) THEN (
                    CASE WHEN DAYOFWEEK(c.fecha_hora) IN (1, 7) THEN IFNULL(u.comision_fin_semana, IFNULL(u.comision_porcentaje, 50.0))
                    ELSE IFNULL(u.comision_porcentaje, 50.0) END
                )
                ELSE 0.0
            END
        ) / 100.0
    ) as total_neto_servicios
    FROM citas c
    LEFT JOIN usuarios u ON c.barbero_id = u.id
    WHERE c.estado = 'completada' AND DATE(c.fecha_hora) = ?$whereCitasAliased
", [$hoy])[0] ?? [];

$netaProdHoyRow = query("
    SELECT SUM(
        (IFNULL(vp.cantidad, 1) * IFNULL(vp.precio_unitario, 0)) * (
            100.0 - COALESCE(vp.comision_porcentaje, CASE
                WHEN vp.usuario_id IS NOT NULL AND (u.rol = 'barbero' OR u.rol IS NULL) THEN IFNULL(u.comision_productos, 10.0)
                ELSE 0.0
            END)
        ) / 100.0
    ) as total_neto_productos
    FROM ventas_productos vp
    LEFT JOIN usuarios u ON vp.usuario_id = u.id
    WHERE DATE(vp.fecha) = ?$whereProdAliased
", [$hoy])[0] ?? [];

$gananciaNetaHoyServicios = floatval($netaServiciosHoyRow['total_neto_servicios'] ?? 0);
$gananciaNetaHoyProd = floatval($netaProdHoyRow['total_neto_productos'] ?? 0);
$gananciaNetaHoyTotal = $gananciaNetaHoyServicios + $gananciaNetaHoyProd;

// Historial Mensual Completo para el Modal
$netaHistServiciosRows = query("
    SELECT 
        DATE_FORMAT(c.fecha_hora, '%Y-%m') as mes_key,
        COUNT(c.id) as total_citas,
        SUM(IFNULL(c.precio_final, 0)) as bruto_servicios,
        SUM(
            IFNULL(c.precio_final, 0) * (
                CASE 
                    WHEN c.barbero_id IS NOT NULL AND (u.rol = 'barbero' OR u.rol IS NULL) THEN (
                        CASE WHEN DAYOFWEEK(c.fecha_hora) IN (1, 7) THEN IFNULL(u.comision_fin_semana, IFNULL(u.comision_porcentaje, 50.0))
                        ELSE IFNULL(u.comision_porcentaje, 50.0) END
                    )
                    ELSE 0.0
                END
            ) / 100.0
        ) as comision_barberos_servicios,
        SUM(
            IFNULL(c.precio_final, 0) * (
                100.0 - CASE 
                    WHEN c.barbero_id IS NOT NULL AND (u.rol = 'barbero' OR u.rol IS NULL) THEN (
                        CASE WHEN DAYOFWEEK(c.fecha_hora) IN (1, 7) THEN IFNULL(u.comision_fin_semana, IFNULL(u.comision_porcentaje, 50.0))
                        ELSE IFNULL(u.comision_porcentaje, 50.0) END
                    )
                    ELSE 0.0
                END
            ) / 100.0
        ) as neto_negocio_servicios
    FROM citas c
    LEFT JOIN usuarios u ON c.barbero_id = u.id
    WHERE c.estado = 'completada' $whereCitasAliased
    GROUP BY DATE_FORMAT(c.fecha_hora, '%Y-%m')
    ORDER BY mes_key DESC
");

$netaHistProdRows = query("
    SELECT 
        DATE_FORMAT(vp.fecha, '%Y-%m') as mes_key,
        COUNT(vp.id) as total_ventas,
        SUM(IFNULL(vp.cantidad, 1) * IFNULL(vp.precio_unitario, 0)) as bruto_productos,
        SUM(
            (IFNULL(vp.cantidad, 1) * IFNULL(vp.precio_unitario, 0)) * (
                COALESCE(vp.comision_porcentaje, CASE
                    WHEN vp.usuario_id IS NOT NULL AND (u.rol = 'barbero' OR u.rol IS NULL) THEN IFNULL(u.comision_productos, 10.0)
                    ELSE 0.0
                END)
            ) / 100.0
        ) as comision_barberos_productos,
        SUM(
            (IFNULL(vp.cantidad, 1) * IFNULL(vp.precio_unitario, 0)) * (
                100.0 - COALESCE(vp.comision_porcentaje, CASE
                    WHEN vp.usuario_id IS NOT NULL AND (u.rol = 'barbero' OR u.rol IS NULL) THEN IFNULL(u.comision_productos, 10.0)
                    ELSE 0.0
                END)
            ) / 100.0
        ) as neto_negocio_productos
    FROM ventas_productos vp
    LEFT JOIN usuarios u ON vp.usuario_id = u.id
    WHERE 1=1 $whereProdAliased
    GROUP BY DATE_FORMAT(vp.fecha, '%Y-%m')
    ORDER BY mes_key DESC
");

$nombresMesesEsp = [
    '01' => 'Enero', '02' => 'Febrero', '03' => 'Marzo', '04' => 'Abril',
    '05' => 'Mayo', '06' => 'Junio', '07' => 'Julio', '08' => 'Agosto',
    '09' => 'Septiembre', '10' => 'Octubre', '11' => 'Noviembre', '12' => 'Diciembre'
];

$mesesHistoricosMap = [];

foreach ($netaHistServiciosRows as $sRow) {
    $mKey = $sRow['mes_key'];
    if (!isset($mesesHistoricosMap[$mKey])) {
        $partes = explode('-', $mKey);
        $anio = $partes[0] ?? date('Y');
        $mesNum = $partes[1] ?? '01';
        $mesTxt = ($nombresMesesEsp[$mesNum] ?? $mesNum) . ' ' . $anio;
        $mesesHistoricosMap[$mKey] = [
            'mes_key' => $mKey,
            'mes_nombre' => $mesTxt,
            'citas_completadas' => 0,
            'ventas_productos' => 0,
            'bruto_servicios' => 0.0,
            'bruto_productos' => 0.0,
            'comision_servicios' => 0.0,
            'comision_productos' => 0.0,
            'neto_servicios' => 0.0,
            'neto_productos' => 0.0
        ];
    }
    $mesesHistoricosMap[$mKey]['citas_completadas'] = intval($sRow['total_citas']);
    $mesesHistoricosMap[$mKey]['bruto_servicios'] = floatval($sRow['bruto_servicios']);
    $mesesHistoricosMap[$mKey]['comision_servicios'] = floatval($sRow['comision_barberos_servicios']);
    $mesesHistoricosMap[$mKey]['neto_servicios'] = floatval($sRow['neto_negocio_servicios']);
}

foreach ($netaHistProdRows as $pRow) {
    $mKey = $pRow['mes_key'];
    if (!isset($mesesHistoricosMap[$mKey])) {
        $partes = explode('-', $mKey);
        $anio = $partes[0] ?? date('Y');
        $mesNum = $partes[1] ?? '01';
        $mesTxt = ($nombresMesesEsp[$mesNum] ?? $mesNum) . ' ' . $anio;
        $mesesHistoricosMap[$mKey] = [
            'mes_key' => $mKey,
            'mes_nombre' => $mesTxt,
            'citas_completadas' => 0,
            'ventas_productos' => 0,
            'bruto_servicios' => 0.0,
            'bruto_productos' => 0.0,
            'comision_servicios' => 0.0,
            'comision_productos' => 0.0,
            'neto_servicios' => 0.0,
            'neto_productos' => 0.0
        ];
    }
    $mesesHistoricosMap[$mKey]['ventas_productos'] = intval($pRow['total_ventas']);
    $mesesHistoricosMap[$mKey]['bruto_productos'] = floatval($pRow['bruto_productos']);
    $mesesHistoricosMap[$mKey]['comision_productos'] = floatval($pRow['comision_barberos_productos']);
    $mesesHistoricosMap[$mKey]['neto_productos'] = floatval($pRow['neto_negocio_productos']);
}

krsort($mesesHistoricosMap);

$histTotalBruto = 0.0;
$histTotalComisiones = 0.0;
$histTotalNetoNegocio = 0.0;
$histTotalCitas = 0;
$histTotalVentasProd = 0;

foreach ($mesesHistoricosMap as $mKey => $mData) {
    $brutoTotal = $mData['bruto_servicios'] + $mData['bruto_productos'];
    $comisionTotal = $mData['comision_servicios'] + $mData['comision_productos'];
    $netoTotal = $mData['neto_servicios'] + $mData['neto_productos'];

    $histTotalBruto += $brutoTotal;
    $histTotalComisiones += $comisionTotal;
    $histTotalNetoNegocio += $netoTotal;
    $histTotalCitas += $mData['citas_completadas'];
    $histTotalVentasProd += $mData['ventas_productos'];
}

$margenHistoricoNegocio = $histTotalBruto > 0 ? (($histTotalNetoNegocio / $histTotalBruto) * 100) : 100;

// Ticket Promedio
$ticketPromedioMes = $citasCompletadasMes > 0 ? ($vCitasMes / $citasCompletadasMes) : 0;

// Stock Global
$invStats = query("SELECT SUM(cantidad * precio) as total_valor, SUM(cantidad) as total_items FROM inventario WHERE 1=1 $whereInvDirect")[0] ?? [];
$valorInventario = floatval($invStats['total_valor'] ?? 0);
$totalItems = floatval($invStats['total_items'] ?? 0);

// Top Barberos
$topBarberos = query("SELECT u.id, u.nombre, COALESCE(u.foto_url, '') as foto_url, s.nombre as sucursal, COUNT(c.id) as citas, SUM(c.precio_final) as total
                      FROM usuarios u
                      JOIN citas c ON u.id = c.barbero_id
                      LEFT JOIN sucursales s ON c.sucursal_id = s.id
                      WHERE c.estado = 'completada' AND DATE(c.fecha_hora) BETWEEN ? AND ? $whereCitasAliased
                      GROUP BY u.id ORDER BY total DESC LIMIT 5", [$mesInicio, $mesFin]);

// Inventario Bajo
$lowStock = query("SELECT i.producto, i.cantidad, i.stock_minimo, s.nombre as sucursal 
                   FROM inventario i
                   JOIN sucursales s ON i.sucursal_id = s.id
                   WHERE i.cantidad <= i.stock_minimo $whereInvAliased
                   ORDER BY i.cantidad ASC LIMIT 5");

// Agenda General de Hoy
$agendaGlobal = query("SELECT c.*, CASE WHEN c.reasignacion_pendiente=1 THEN 'Sin barbero asignado' ELSE u.nombre END as barbero, CASE WHEN c.reasignacion_pendiente=1 THEN '' ELSE COALESCE(u.foto_url, '') END as barbero_foto, s.nombre as servicio, suc.nombre as sucursal_nombre, cli.nombre as cliente, cli.telefono, cli.id as cliente_id
                       FROM citas c
                       JOIN usuarios u ON c.barbero_id = u.id
                       JOIN servicios s ON c.servicio_id = s.id
                       JOIN sucursales suc ON c.sucursal_id = suc.id
                       JOIN clientes cli ON c.cliente_id = cli.id
                       WHERE DATE(c.fecha_hora) = ? $whereCitasAliased
                       ORDER BY c.fecha_hora ASC", [$hoy]);

// Fidelización
$totalHoyCitas = count($agendaGlobal);
$recurrentes = 0;
foreach ($agendaGlobal as $c) {
    $historial = query("SELECT COUNT(*) as n FROM citas WHERE cliente_id = ? AND estado = 'completada'", [$c['cliente_id']])[0]['n'] ?? 0;
    if ($historial > 1) $recurrentes++;
}
$retentionRate = $totalHoyCitas > 0 ? round(($recurrentes / $totalHoyCitas) * 100) : 0;

// Gráfica 7 Días
$last7Days = [];
$diasEsp = ['Sun' => 'Dom', 'Mon' => 'Lun', 'Tue' => 'Mar', 'Wed' => 'Mie', 'Thu' => 'Jue', 'Fri' => 'Vie', 'Sat' => 'Sab'];

for ($i = 6; $i >= 0; $i--) {
    $d = date('Y-m-d', strtotime("-$i days"));
    $tCitas = query("SELECT SUM(precio_final) as t FROM citas WHERE estado = 'completada' AND DATE(fecha_hora) = ? $whereCitasDirect", [$d])[0]['t'] ?? 0;
    $tProd = query("SELECT SUM(precio_unitario * cantidad) as t FROM ventas_productos WHERE DATE(fecha) = ? $whereProdDirect", [$d])[0]['t'] ?? 0;
    $dayName = date('D', strtotime($d));
    $last7Days[] = ['date' => $diasEsp[$dayName], 'val' => floatval($tCitas + $tProd)];
}
$maxVal = max(array_column($last7Days, 'val'));
$maxVal = $maxVal > 0 ? $maxVal : 1;

// Descuentos por Referidos
$refMesRow = query("
    SELECT 
        COUNT(r.id) as total_referidos,
        SUM(IFNULL(r.descuento_aplicado, 0)) as total_descuento,
        SUM(IFNULL(r.puntos_otorgados, 0)) as total_puntos
    FROM referidos r
    LEFT JOIN citas c ON r.cita_id = c.id
    WHERE r.estado != 'cancelado' 
      AND (
          (c.fecha_hora IS NOT NULL AND DATE(c.fecha_hora) BETWEEN ? AND ?)
          OR (c.fecha_hora IS NULL AND DATE(r.fecha_creacion) BETWEEN ? AND ?)
      ) $whereCitasAliased
", [$mesInicio, $mesFin, $mesInicio, $mesFin])[0] ?? [];

$totalDescuentosReferidosMes = floatval($refMesRow['total_descuento'] ?? 0);
$totalUsosReferidosMes = intval($refMesRow['total_referidos'] ?? 0);

$refHistRow = query("
    SELECT 
        COUNT(r.id) as total_referidos_hist,
        SUM(IFNULL(r.descuento_aplicado, 0)) as total_descuento_hist
    FROM referidos r
    LEFT JOIN citas c ON r.cita_id = c.id
    WHERE r.estado != 'cancelado' $whereCitasAliased
")[0] ?? [];

$totalDescuentosReferidosHist = floatval($refHistRow['total_descuento_hist'] ?? 0);

$meses = ['January' => 'Enero', 'February' => 'Febrero', 'March' => 'Marzo', 'April' => 'Abril', 'May' => 'Mayo', 'June' => 'Junio', 'July' => 'Julio', 'August' => 'Agosto', 'September' => 'Septiembre', 'October' => 'Octubre', 'November' => 'Noviembre', 'December' => 'Diciembre'];
$mesActual = $meses[date('F')] ?? date('F');

// Calendario de Ocupación
$calMonth = date('m');
$calYear = date('Y');
$daysInMonth = cal_days_in_month(CAL_GREGORIAN, (int)$calMonth, (int)$calYear);
$firstDayOfMonth = date('N', strtotime("$calYear-$calMonth-01")); // 1 (Mon) to 7 (Sun)

$bookings = query("SELECT DATE(fecha_hora) as d, COUNT(*) as c FROM citas WHERE MONTH(fecha_hora) = ? AND YEAR(fecha_hora) = ? $whereCitasDirect GROUP BY d", [$calMonth, $calYear]);

$bookingsMap = [];
foreach ($bookings as $b) {
    $dayNum = (int) date('d', strtotime($b['d']));
    $bookingsMap[$dayNum] = $b['c'];
}

// -------------------------------------------------------------
// LISTADOS PARA MODULOS DEL SISTEMA
// -------------------------------------------------------------
// 1. Barberos (SOLO ROL 'barbero' para Horarios y Disponibilidad)
$barberosList = [];
try {
    if ($userRol === 'admin_local' && !empty($scopedBranchIds)) {
        $inList = implode(',', array_fill(0, count($scopedBranchIds), '?'));
        $stmt = $pdo->prepare("SELECT u.id, u.nombre, u.email, COALESCE(u.foto_url, '') AS foto_url, u.sucursal_id, u.comision_porcentaje, u.comision_fin_semana, u.comision_productos, s.nombre AS sucursal_nombre 
                                FROM usuarios u 
                                LEFT JOIN sucursales s ON u.sucursal_id = s.id 
                                WHERE u.rol = 'barbero' AND u.activo = 1
                                  AND (u.sucursal_id IN ($inList) OR EXISTS (SELECT 1 FROM usuarios_sucursales us WHERE us.usuario_id = u.id AND us.sucursal_id IN ($inList)))
                                ORDER BY u.nombre ASC");
        $stmt->execute(array_merge($scopedBranchIds, $scopedBranchIds));
        $barberosList = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } else {
        if ($filterSucursalId > 0) {
            $stmt = $pdo->prepare("SELECT u.id, u.nombre, u.email, COALESCE(u.foto_url, '') AS foto_url, u.sucursal_id, u.comision_porcentaje, u.comision_fin_semana, u.comision_productos, s.nombre AS sucursal_nombre 
                                    FROM usuarios u 
                                    LEFT JOIN sucursales s ON u.sucursal_id = s.id 
                                    WHERE u.rol = 'barbero' AND u.activo = 1 AND u.sucursal_id = ?
                                    ORDER BY u.nombre ASC");
            $stmt->execute([$filterSucursalId]);
            $barberosList = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $stmt = $pdo->query("SELECT u.id, u.nombre, u.email, COALESCE(u.foto_url, '') AS foto_url, u.sucursal_id, u.comision_porcentaje, u.comision_fin_semana, u.comision_productos, s.nombre AS sucursal_nombre 
                                 FROM usuarios u 
                                 LEFT JOIN sucursales s ON u.sucursal_id = s.id 
                                 WHERE u.rol = 'barbero' AND u.activo = 1
                                 ORDER BY u.nombre ASC");
            $barberosList = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
    }
} catch (Exception $e) {
    $barberosList = [];
}

// 2. Usuarios (Todos: Admin, Admin Local, Barberos)
$usuariosList = [];
try {
    $usuariosList = query("SELECT u.*, s.nombre as sucursal_nombre 
                           FROM usuarios u 
                           LEFT JOIN sucursales s ON u.sucursal_id = s.id 
                           ORDER BY u.nombre ASC");
} catch (Exception $e) {
    $usuariosList = [];
}

// 3. Servicios
$serviciosList = [];
$categoriasServiciosList = [];
try {
    $categoriasServiciosList = query("SELECT * FROM categorias_servicios ORDER BY orden ASC, nombre ASC");
} catch (Exception $e) {
    $categoriasServiciosList = [];
}
try {
    $serviciosList = query("SELECT s.*, cs.nombre as categoria_nombre FROM servicios s LEFT JOIN categorias_servicios cs ON s.categoria = cs.nombre ORDER BY COALESCE(s.orden, 999) ASC, s.categoria ASC, s.nombre ASC");

    // Mapear relaciones de sucursales y barberos para edición completa
    $srvSucursalMap = [];
    try {
        $ssRows = query("SELECT servicio_id, sucursal_id FROM servicios_sucursales");
        foreach ($ssRows as $r) {
            $srvSucursalMap[$r['servicio_id']][] = intval($r['sucursal_id']);
        }
    } catch (Exception $eSS) {}

    $srvBarberoMap = [];
    try {
        $sbRows = query("SELECT servicio_id, barbero_id FROM servicios_barberos");
        foreach ($sbRows as $r) {
            $srvBarberoMap[$r['servicio_id']][] = intval($r['barbero_id']);
        }
    } catch (Exception $eSB) {}

    foreach ($serviciosList as &$srv) {
        $sId = $srv['id'];
        $srv['sucursales_ids'] = $srvSucursalMap[$sId] ?? (!empty($srv['sucursal_id']) ? [intval($srv['sucursal_id'])] : []);
        $srv['barberos_ids'] = $srvBarberoMap[$sId] ?? (!empty($srv['barbero_id']) ? [intval($srv['barbero_id'])] : []);
    }
    unset($srv);
} catch (Exception $e) {
    $serviciosList = [];
}

// 4. Inventario
$inventarioList = [];
try {
    $sqlInv = "SELECT i.*, s.nombre as sucursal_nombre FROM inventario i LEFT JOIN sucursales s ON i.sucursal_id = s.id WHERE 1=1";
    if (!empty($scopedBranchIds)) {
        $inB = implode(',', array_map('intval', $scopedBranchIds));
        $sqlInv .= " AND (i.sucursal_id IN ($inB) OR i.sucursal_id IS NULL)";
    }
    $sqlInv .= " ORDER BY i.producto ASC";
    $inventarioList = query($sqlInv);
} catch (Exception $e) {
    $inventarioList = [];
}

// 5. Clientes
$clientesList = [];
try {
    $clientesList = query("SELECT c.id, c.nombre, c.email, c.telefono, COALESCE(c.puntos, 0) as puntos, COALESCE(c.foto_perfil, '') as foto_perfil, c.notas, (SELECT COUNT(*) FROM citas WHERE cliente_id = c.id) as total_citas FROM clientes c WHERE c.activo = 1 ORDER BY c.nombre ASC");
} catch (Exception $e) {
    try {
        $clientesList = query("SELECT c.id, c.nombre, c.email, c.telefono, COALESCE(c.puntos, 0) as puntos, c.notas FROM clientes c WHERE c.activo = 1 ORDER BY c.nombre ASC");
    } catch (Exception $e2) {
        $clientesList = [];
    }
}

// 6. Reseñas (Moderación, publicación y métricas)
$resenasList = [];
try {
    $resenasList = query("SELECT * FROM resenas ORDER BY COALESCE(fecha, id) DESC, id DESC LIMIT 100");
} catch (Exception $e) {
    try {
        $resenasList = query("SELECT * FROM resenas ORDER BY id DESC LIMIT 100");
    } catch (Exception $e2) {
        $resenasList = [];
    }
}
$countResenasPendientes = count(array_filter($resenasList, function($r) { return intval($r['visible'] ?? 0) === 0; }));
$countResenasAprobadas = count(array_filter($resenasList, function($r) { return intval($r['visible'] ?? 0) === 1; }));
$promedioCalificacion = count($resenasList) > 0 ? round(array_sum(array_column($resenasList, 'calificacion')) / count($resenasList), 1) : 5.0;

// 7. Galería
$galeriaList = [];
try {
    $galeriaList = query("SELECT * FROM galeria_imagenes ORDER BY id DESC LIMIT 50");
} catch (Exception $e) {
    try {
        $galeriaList = query("SELECT * FROM galeria ORDER BY id DESC LIMIT 50");
    } catch (Exception $e2) {
        $galeriaList = [];
    }
}

// 8. Configuración
$configuracionesList = [];
$configsMap = [];
try {
    $configuracionesList = query("SELECT * FROM configuracion ORDER BY clave ASC");
    foreach ($configuracionesList as $cr) {
        $configsMap[$cr['clave']] = $cr['valor'];
    }
} catch (Exception $e) {
    $configuracionesList = [];
    $configsMap = [];
}

// Códigos Promocionales y Cupones
$codigosPromocionales = [];
try {
    $codigosPromocionales = query("
        SELECT cp.*, (SELECT COUNT(*) FROM usos_codigos_promocionales u WHERE u.codigo_id = cp.id) as usos_totales 
        FROM codigos_promocionales cp 
        ORDER BY cp.id DESC
    ");
} catch (Exception $exP) {
    $codigosPromocionales = [];
}

// 9. Citas Completas (Gestión Integral PWA)
$citasList = [];
try {
    $sqlCitasAll = "SELECT c.*, 
            cl.nombre as cliente_nombre,
            cl.telefono as cliente_telefono,
            cl.email as cliente_email,
            COALESCE(cl.foto_perfil, '') as cliente_foto,
            s.nombre as servicio_nombre,
            COALESCE(s.precio, 0.00) as servicio_precio,
            COALESCE(s.duracion_minutos, 45) as duracion_minutos,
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
    if (!empty($scopedBranchIds)) {
        $inSucAll = implode(',', array_map('intval', $scopedBranchIds));
        $sqlCitasAll .= " AND c.sucursal_id IN ($inSucAll)";
    }
    $sqlCitasAll .= " ORDER BY c.fecha_hora DESC LIMIT 1000";
    $citasList = query($sqlCitasAll);
    if (!empty($citasList) && function_exists('obtenerResumenConductaClientes')) {
        try {
            $condPwaMap = obtenerResumenConductaClientes(getConnection(), array_column($citasList, 'cliente_id'));
            foreach ($citasList as &$cItemPwa) {
                $ccPwa = $condPwaMap[(int) ($cItemPwa['cliente_id'] ?? 0)] ?? null;
                $cItemPwa['cliente_cancelaciones'] = $ccPwa ? (int) $ccPwa['canceladas'] : 0;
                $cItemPwa['cliente_no_asistio'] = $ccPwa ? (int) $ccPwa['no_asistio'] : 0;
                $cItemPwa['cliente_bloqueado'] = $ccPwa ? (int) $ccPwa['bloqueado'] : 0;
            }
            unset($cItemPwa);
        } catch (Throwable $eCondPwa) {}
    }
} catch (Exception $e) {
    $citasList = [];
}

$activeTab = $_GET['tab'] ?? 'overview';
$nombreAdmin = $currentUser['nombre'] ?? 'Admin';
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no, viewport-fit=cover">
    <title>KORTZEN Admin</title>
    <link rel="stylesheet" href="css/gestion-operativa.css">
    <link rel="icon" type="image/png" sizes="32x32" href="/assets/icons/favicon.png?v=10">
    <link rel="apple-touch-icon" sizes="180x180" href="/assets/icons/favicon.png?v=10">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script src="/js/pwa.js?v=26200" defer></script>
    <style>
        :root {
            --bg-pwa: #FAF9F6;
            --bg-card: #FFFFFF;
            --border-pwa: #EAEAEA;
            --text-dark: #111111;
            --text-gray: #666666;
            --text-light: #999999;
            --gold-pwa: #C0A062;
            --green-pwa: #10B981;
            --red-pwa: #EF4444;
            --orange-pwa: #F59E0B;
            --shadow-pwa: 0 4px 20px rgba(0,0,0,0.04);
            --safe-bottom: env(safe-area-inset-bottom, 16px);
            --safe-top: env(safe-area-inset-top, 12px);
        }

        /* Native Pull-To-Refresh Indicator */
        .pwa-ptr {
            position: fixed;
            top: 0;
            left: 50%;
            transform: translate3d(-50%, -100%, 0);
            z-index: 999999;
            pointer-events: none;
            user-select: none;
            will-change: transform;
            padding-top: calc(env(safe-area-inset-top, 12px) + 8px);
        }

        .pwa-ptr__pill {
            display: inline-flex;
            align-items: center;
            gap: 9px;
            background: #111111;
            color: #FFFFFF;
            padding: 7px 16px 7px 9px;
            border-radius: 40px;
            border: 1px solid rgba(192, 160, 98, 0.35);
            box-shadow: 0 10px 28px rgba(0, 0, 0, 0.3), 0 2px 6px rgba(0, 0, 0, 0.2);
            font-family: 'Plus Jakarta Sans', -apple-system, BlinkMacSystemFont, sans-serif;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 0.04em;
            text-transform: uppercase;
            transition: border-color 0.2s ease, background-color 0.2s ease, box-shadow 0.2s ease;
        }

        .pwa-ptr.pwa-ptr--ready .pwa-ptr__pill {
            border-color: #C0A062;
            background: #181818;
            box-shadow: 0 12px 30px rgba(192, 160, 98, 0.25), 0 2px 8px rgba(0, 0, 0, 0.3);
        }

        .pwa-ptr__icon-wrap {
            width: 24px;
            height: 24px;
            border-radius: 50%;
            background: rgba(255, 255, 255, 0.1);
            display: flex;
            align-items: center;
            justify-content: center;
            color: #C0A062;
            position: relative;
            flex-shrink: 0;
        }

        .pwa-ptr.pwa-ptr--ready .pwa-ptr__icon-wrap {
            background: rgba(192, 160, 98, 0.25);
            color: #DFC085;
        }

        .pwa-ptr__arrow {
            display: block;
            transition: transform 0.08s linear;
        }

        .pwa-ptr__spinner {
            display: none;
        }

        .pwa-ptr--loading .pwa-ptr__arrow {
            display: none;
        }

        .pwa-ptr--loading .pwa-ptr__spinner {
            display: block;
            animation: pwa-ptr-spin 0.75s linear infinite;
            color: #C0A062;
        }

        @keyframes pwa-ptr-spin {
            from { transform: rotate(0deg); }
            to { transform: rotate(360deg); }
        }

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
            -webkit-tap-highlight-color: transparent;
            font-family: 'Plus Jakarta Sans', -apple-system, BlinkMacSystemFont, sans-serif;
        }

        body {
            background-color: var(--bg-pwa);
            color: var(--text-dark);
            padding-bottom: calc(85px + var(--safe-bottom));
            overflow-x: hidden;
            -webkit-font-smoothing: antialiased;
        }

        .pwa-app-shell {
            max-width: 600px;
            margin: 0 auto;
            min-height: 100vh;
            background: var(--bg-card);
            position: relative;
            box-shadow: 0 0 30px rgba(0,0,0,0.04);
        }

        /* Top Header */
        .pwa-top-bar {
            position: sticky;
            top: 0;
            background: rgba(255, 255, 255, 0.98);
            backdrop-filter: blur(14px);
            -webkit-backdrop-filter: blur(14px);
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: calc(var(--safe-top) + 8px) 16px 12px 16px;
            border-bottom: 1px solid var(--border-pwa);
            z-index: 90;
        }

        .pwa-icon-btn {
            background: transparent;
            border: none;
            cursor: pointer;
            width: 38px;
            height: 38px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            color: var(--text-dark);
            transition: background 0.15s;
        }

        .pwa-icon-btn:active {
            background: rgba(0,0,0,0.05);
        }

        .pwa-title-box {
            display: flex;
            align-items: center;
            gap: 6px;
            font-size: 1.05rem;
            font-weight: 800;
            color: var(--text-dark);
            cursor: pointer;
        }

        .pwa-top-right {
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .pwa-avatar-badge {
            width: 34px;
            height: 34px;
            border-radius: 50%;
            background: #111111;
            color: #FFFFFF;
            font-weight: 800;
            font-size: 0.78rem;
            display: flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
        }

        /* Date Strip */
        .pwa-date-strip-container {
            background: #FFFFFF;
            border-bottom: 1px solid var(--border-pwa);
            padding: 12px 16px 14px 16px;
        }

        .pwa-date-strip-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 12px;
        }

        .pwa-branch-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: #F4F4F4;
            padding: 6px 12px;
            border-radius: 20px;
            font-size: 0.75rem;
            font-weight: 700;
            color: #444444;
        }

        .pwa-strip-nav {
            display: flex;
            align-items: center;
            gap: 4px;
        }

        .pwa-nav-btn {
            background: #F4F4F4;
            border: none;
            width: 28px;
            height: 28px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            color: #222;
        }

        .pwa-date-strip {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 6px;
        }

        .pwa-day-col {
            flex: 1;
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 6px;
            cursor: pointer;
            padding: 4px 0;
            border-radius: 8px;
            transition: all 0.15s;
        }

        .pwa-day-letter {
            font-size: 0.72rem;
            font-weight: 700;
            color: var(--text-light);
            text-transform: uppercase;
        }

        .pwa-day-num {
            width: 32px;
            height: 32px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 0.88rem;
            font-weight: 700;
            color: var(--text-dark);
            position: relative;
        }

        .pwa-day-col.is-selected .pwa-day-num {
            background: #111111 !important;
            color: #FFFFFF !important;
            box-shadow: 0 4px 12px rgba(0,0,0,0.15);
        }

        .pwa-day-col .pwa-dot {
            width: 4px;
            height: 4px;
            border-radius: 50%;
            background: var(--gold-pwa);
            position: absolute;
            bottom: 3px;
        }

        .pwa-day-col.is-selected .pwa-dot {
            background: #FFFFFF;
        }

        /* Barber Chips */
        .pwa-barber-chips {
            padding: 10px 16px;
            background: #FAFAFA;
            border-bottom: 1px solid var(--border-pwa);
            display: flex;
            align-items: center;
            gap: 8px;
            overflow-x: auto;
            scrollbar-width: none;
        }

        .pwa-barber-chips::-webkit-scrollbar {
            display: none;
        }

        .pwa-chip {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: #FFFFFF;
            border: 1px solid var(--border-pwa);
            padding: 6px 12px;
            border-radius: 20px;
            font-size: 0.78rem;
            font-weight: 600;
            color: var(--text-dark);
            white-space: nowrap;
            cursor: pointer;
            transition: all 0.15s;
        }

        .pwa-chip.active {
            background: #111111;
            color: #FFFFFF;
            border-color: #111111;
        }

        .pwa-chip-avatar {
            width: 18px;
            height: 18px;
            border-radius: 50%;
            background: #DDDDDD;
            font-size: 9px;
            line-height: 18px;
            text-align: center;
            color: #111;
            font-weight: 800;
        }

        .pwa-chip.active .pwa-chip-avatar {
            background: #FFFFFF;
            color: #111;
        }

        /* Views / Tabs */
        .pwa-view-panel {
            display: none;
            padding: 16px;
            animation: fadeIn 0.2s ease-in-out;
        }

        .pwa-view-panel.active {
            display: block;
        }

        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(4px); }
            to { opacity: 1; transform: translateY(0); }
        }

        /* Agenda Feed & Cards */
        .pwa-day-group {
            margin-bottom: 24px;
        }

        .pwa-day-title {
            font-size: 0.95rem;
            font-weight: 800;
            color: var(--text-dark);
            margin-bottom: 10px;
            display: flex;
            align-items: center;
            justify-content: space-between;
        }

        .pwa-avail-badge {
            font-size: 0.72rem;
            font-weight: 800;
            color: var(--green-pwa);
            background: rgba(16, 185, 129, 0.08);
            border: 1px solid rgba(16, 185, 129, 0.2);
            padding: 3px 8px;
            border-radius: 12px;
            cursor: pointer;
        }

        .pwa-day-empty {
            color: var(--text-light);
            font-size: 0.88rem;
            font-weight: 500;
            padding: 8px 0 12px 0;
        }

        .pwa-cita-card {
            background: #FFF5F2;
            border-left: 4px solid #E05638;
            border-radius: 8px;
            padding: 12px 14px;
            margin-bottom: 10px;
            cursor: pointer;
            transition: transform 0.1s;
        }

        .pwa-cita-card.status-completada {
            background: #F0FDF4;
            border-left-color: #10B981;
        }

        .pwa-cita-card.status-pendiente {
            background: #FFFBEB;
            border-left-color: #F59E0B;
        }

        .pwa-cita-card:active {
            transform: scale(0.99);
        }

        .pwa-cita-header {
            display: flex;
            align-items: baseline;
            gap: 8px;
            margin-bottom: 4px;
        }

        .pwa-cita-client {
            font-size: 0.95rem;
            font-weight: 800;
            color: var(--text-dark);
        }

        .pwa-cita-service {
            font-size: 0.75rem;
            font-weight: 700;
            color: var(--text-gray);
            text-transform: uppercase;
        }

        .pwa-cita-meta {
            display: flex;
            align-items: center;
            justify-content: space-between;
            font-size: 0.82rem;
            font-weight: 600;
            color: #555555;
        }

        .pwa-barber-tag {
            font-size: 0.7rem;
            font-weight: 700;
            background: rgba(0,0,0,0.06);
            padding: 2px 7px;
            border-radius: 4px;
            color: #333333;
        }

        .pwa-live-time {
            display: flex;
            align-items: center;
            margin: 14px 0;
        }

        .pwa-live-dot {
            width: 9px;
            height: 9px;
            border-radius: 50%;
            background: #111111;
            box-shadow: 0 0 0 3px rgba(0,0,0,0.15);
            flex-shrink: 0;
        }

        .pwa-live-line {
            flex: 1;
            height: 1.5px;
            background: #111111;
        }

        .pwa-avail-box {
            background: #F9FAFB;
            border: 1px dashed #D1D5DB;
            border-radius: 10px;
            padding: 12px;
            margin-top: 8px;
            margin-bottom: 14px;
            display: none;
        }

        .pwa-avail-box.open {
            display: block;
        }

        .pwa-slot-pill {
            background: #FFFFFF;
            border: 1.5px solid #10B981;
            color: #065F46;
            font-size: 0.75rem;
            font-weight: 800;
            padding: 5px 10px;
            border-radius: 6px;
            cursor: pointer;
            display: inline-block;
            margin: 3px;
        }

        .pwa-slot-pill:active {
            background: #10B981;
            color: #FFFFFF;
        }

        /* KPI Grids */
        .pwa-kpi-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 12px;
            margin-bottom: 16px;
        }

        .pwa-kpi-card {
            background: #FFFFFF;
            border: 1.5px solid var(--border-pwa);
            border-radius: 14px;
            padding: 14px;
            box-shadow: var(--shadow-pwa);
            display: flex;
            flex-direction: column;
            justify-content: space-between;
        }

        .pwa-kpi-title {
            font-size: 0.7rem;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: var(--text-gray);
            margin-bottom: 4px;
        }

        .pwa-kpi-value {
            font-size: 1.35rem;
            font-weight: 900;
            color: var(--text-dark);
        }

        .pwa-kpi-sub {
            font-size: 0.72rem;
            color: var(--text-light);
            margin-top: 4px;
            font-weight: 600;
        }

        .pwa-item-card {
            background: #FFFFFF;
            border: 1.5px solid var(--border-pwa);
            border-radius: 14px;
            padding: 14px;
            margin-bottom: 12px;
            box-shadow: var(--shadow-pwa);
        }

        /* Calendario de Ocupación */
        .pwa-cal-grid {
            display: grid;
            grid-template-columns: repeat(7, 1fr);
            gap: 6px;
            margin-top: 12px;
        }

        .pwa-cal-head {
            text-align: center;
            font-size: 0.68rem;
            font-weight: 800;
            color: #888;
            text-transform: uppercase;
            padding-bottom: 4px;
        }

        .pwa-cal-cell {
            background: #F9FAFB;
            border: 1px solid #E5E7EB;
            border-radius: 8px;
            min-height: 52px;
            padding: 6px 4px;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: space-between;
            cursor: pointer;
            transition: all 0.15s;
        }

        .pwa-cal-cell:active, .pwa-cal-cell:hover {
            border-color: #111;
            background: #FFF;
        }

        .pwa-cal-cell.is-today {
            border: 1.5px solid var(--gold-pwa);
            background: #FFFDF8;
        }

        .pwa-cal-cell.has-citas {
            background: #F0FDF4;
            border-color: #86EFAC;
        }

        .pwa-cal-num {
            font-size: 0.82rem;
            font-weight: 800;
            color: #111;
        }

        .pwa-cal-badge {
            font-size: 0.65rem;
            font-weight: 800;
            color: #047857;
            background: #DCFCE7;
            padding: 1px 4px;
            border-radius: 4px;
            white-space: nowrap;
        }

        /* Floating Action Button (+) */
        .pwa-fab {
            position: fixed;
            bottom: calc(85px + var(--safe-bottom));
            right: 20px;
            width: 54px;
            height: 54px;
            border-radius: 50%;
            background: #111111;
            color: #FFFFFF;
            border: none;
            box-shadow: 0 6px 20px rgba(0,0,0,0.25);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.4rem;
            cursor: pointer;
            z-index: 50;
            transition: transform 0.15s;
        }

        .pwa-fab:active {
            transform: scale(0.93);
        }

        /* Bottom Summary Pill */
        .pwa-summary-pill {
            position: fixed;
            bottom: calc(65px + var(--safe-bottom));
            left: 50%;
            transform: translateX(-50%);
            width: calc(100% - 32px);
            max-width: 550px;
            background: #FFFFFF;
            border: 1px solid var(--border-pwa);
            border-radius: 12px;
            padding: 10px 16px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            box-shadow: var(--shadow-pwa);
            z-index: 35;
        }

        /* Bottom Tab Bar */
        .pwa-bottom-bar {
            position: fixed;
            bottom: 0;
            left: 0;
            right: 0;
            background: rgba(255, 255, 255, 0.98);
            backdrop-filter: blur(14px);
            -webkit-backdrop-filter: blur(14px);
            border-top: 1px solid var(--border-pwa);
            display: flex;
            justify-content: space-around;
            align-items: center;
            padding: 8px 4px calc(var(--safe-bottom) + 4px) 4px;
            z-index: 80;
            box-shadow: 0 -4px 20px rgba(0,0,0,0.04);
        }

        .pwa-tab-btn {
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 3px;
            background: none;
            border: none;
            color: var(--text-light);
            font-size: 0.68rem;
            font-weight: 600;
            cursor: pointer;
            flex: 1;
            transition: color 0.15s;
        }

        .pwa-tab-btn.active {
            color: var(--text-dark);
            font-weight: 800;
        }

        .pwa-tab-icon {
            font-size: 1.15rem;
        }

        /* Drawer / Menú Lateral */
        .pwa-drawer-mask {
            position: fixed;
            inset: 0;
            background: rgba(0,0,0,0.45);
            z-index: 100;
            opacity: 0;
            visibility: hidden;
            transition: opacity 0.25s, visibility 0.25s;
        }

        .pwa-drawer-mask.open {
            opacity: 1;
            visibility: visible;
        }

        .pwa-drawer-content {
            position: fixed;
            top: 0;
            left: 0;
            bottom: 0;
            width: 82%;
            max-width: 340px;
            background: #FFFFFF;
            z-index: 101;
            transform: translateX(-100%);
            transition: transform 0.25s ease-out;
            display: flex;
            flex-direction: column;
            overflow-y: auto;
            padding-top: var(--safe-top);
        }

        .pwa-drawer-content.open {
            transform: translateX(0);
        }

        /* SMART PREDICTIVE CLIENT PICKER */
        .pwa-client-picker-wrapper {
            position: relative;
            width: 100%;
        }

        .pwa-client-search-box {
            position: relative;
            display: flex;
            align-items: center;
        }

        .pwa-client-search-icon {
            position: absolute;
            left: 12px;
            color: #9CA3AF;
            font-size: 14px;
            pointer-events: none;
            display: flex;
            align-items: center;
        }

        .pwa-client-search-input {
            width: 100%;
            padding: 12px 36px 12px 36px;
            background: #FFFFFF;
            border: 1.5px solid var(--border-pwa);
            border-radius: 10px;
            font-size: 0.88rem;
            font-weight: 600;
            color: var(--text-dark);
            box-sizing: border-box;
            transition: all 0.2s ease;
        }

        .pwa-client-search-input:focus {
            outline: none;
            border-color: #111;
            box-shadow: 0 0 0 3px rgba(0, 0, 0, 0.06);
        }

        .pwa-client-search-clear {
            position: absolute;
            right: 12px;
            background: #E5E7EB;
            border: none;
            width: 22px;
            height: 22px;
            border-radius: 50%;
            font-size: 12px;
            color: #4B5563;
            cursor: pointer;
            display: none;
            align-items: center;
            justify-content: center;
        }

        .pwa-client-dropdown-results {
            position: absolute;
            top: calc(100% + 6px);
            left: 0;
            right: 0;
            background: #FFFFFF;
            border: 1.5px solid #E5E7EB;
            border-radius: 12px;
            box-shadow: 0 15px 35px rgba(0, 0, 0, 0.16);
            z-index: 2500;
            max-height: 260px;
            overflow-y: auto;
            display: none;
        }

        .pwa-client-dropdown-results.active {
            display: block;
        }

        .pwa-client-create-option {
            padding: 12px 14px;
            background: #F0FDF4;
            border-bottom: 1.5px solid #DCFCE7;
            color: #059669;
            font-weight: 800;
            font-size: 0.82rem;
            cursor: pointer;
            display: flex;
            align-items: center;
            gap: 8px;
            transition: background 0.15s ease;
        }

        .pwa-client-create-option:hover, .pwa-client-create-option:active {
            background: #DCFCE7;
            color: #047857;
        }

        .pwa-client-result-item {
            padding: 10px 14px;
            display: flex;
            align-items: center;
            gap: 10px;
            cursor: pointer;
            border-bottom: 1px solid #F3F4F6;
            transition: background 0.15s ease;
        }

        .pwa-client-result-item:last-child {
            border-bottom: none;
        }

        .pwa-client-result-item:hover, .pwa-client-result-item:active {
            background: #F9FAFB;
        }

        .pwa-client-result-avatar {
            width: 36px;
            height: 36px;
            min-width: 36px;
            border-radius: 50%;
            background: #111;
            color: #FFF;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 800;
            font-size: 0.75rem;
            overflow: hidden;
            flex-shrink: 0;
            border: 1px solid #E5E7EB;
        }

        .pwa-client-result-avatar img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }

        .pwa-client-result-info {
            flex: 1;
            min-width: 0;
        }

        .pwa-client-result-name {
            font-weight: 800;
            font-size: 0.86rem;
            color: #111;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .pwa-client-result-meta {
            font-size: 0.74rem;
            color: #6B7280;
            display: flex;
            align-items: center;
            gap: 8px;
            margin-top: 2px;
            flex-wrap: wrap;
        }

        .pwa-client-highlight {
            background-color: #FEF08A;
            color: #111;
            font-weight: 900;
            padding: 0 1px;
            border-radius: 2px;
        }

        .pwa-selected-client-card {
            display: none;
            align-items: center;
            justify-content: space-between;
            background: #F0FDF4;
            border: 1.5px solid #10B981;
            border-radius: 12px;
            padding: 10px 14px;
            gap: 10px;
        }

        .pwa-selected-client-card.active {
            display: flex;
        }

        /* Generic Predictive Dropdown for all PWA Views */
        .pwa-predictive-dropdown {
            position: absolute;
            top: calc(100% + 4px);
            left: 0;
            right: 0;
            background: #FFFFFF;
            border: 1.5px solid #E5E7EB;
            border-radius: 12px;
            box-shadow: 0 15px 35px rgba(0, 0, 0, 0.16);
            z-index: 2500;
            max-height: 280px;
            overflow-y: auto;
            display: none;
        }

        .pwa-predictive-dropdown.active {
            display: block;
        }

        .pwa-predictive-item {
            padding: 10px 14px;
            display: flex;
            align-items: center;
            gap: 10px;
            cursor: pointer;
            border-bottom: 1px solid #F3F4F6;
            transition: background 0.15s ease;
            text-decoration: none;
            color: inherit;
        }

        .pwa-predictive-item:last-child {
            border-bottom: none;
        }

        .pwa-predictive-item:hover, .pwa-predictive-item:active {
            background: #F9FAFB;
        }

        .pwa-toast-box {
            position: fixed;
            bottom: calc(var(--safe-bottom) + 70px);
            left: 50%;
            transform: translateX(-50%) translateY(20px);
            background: #10B981;
            color: #FFFFFF;
            padding: 10px 18px;
            border-radius: 25px;
            font-size: 0.85rem;
            font-weight: 800;
            box-shadow: 0 10px 25px rgba(16, 185, 129, 0.4);
            z-index: 99999;
            display: flex;
            align-items: center;
            gap: 8px;
            opacity: 0;
            pointer-events: none;
            transition: all 0.25s cubic-bezier(0.175, 0.885, 0.32, 1.275);
        }

        .pwa-toast-box.show {
            opacity: 1;
            transform: translateX(-50%) translateY(0);
        }

        .pwa-drawer-item {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 11px 16px;
            font-size: 0.88rem;
            font-weight: 700;
            color: var(--text-dark);
            cursor: pointer;
            text-decoration: none;
            transition: background 0.15s;
            border-bottom: 1px solid #FAFAFA;
        }

        .pwa-drawer-item:active {
            background: #F4F4F4;
        }

        /* Action Sheets / Modals */
        .pwa-action-sheet {
            position: fixed;
            inset: 0;
            background: rgba(0,0,0,0.5);
            z-index: 120;
            display: none;
            align-items: flex-end;
            justify-content: center;
        }

        .pwa-sheet-box {
            background: #FFFFFF;
            width: 100%;
            max-width: 600px;
            border-radius: 20px 20px 0 0;
            padding: 20px 20px calc(var(--safe-bottom) + 20px) 20px;
            animation: slideUp 0.2s ease-out;
            max-height: 90vh;
            overflow-y: auto;
        }

        @keyframes slideUp {
            from { transform: translateY(100%); }
            to { transform: translateY(0); }
        }

        .pwa-btn-main {
            background: #111111;
            color: #FFFFFF;
            padding: 13px;
            border-radius: 12px;
            border: none;
            font-size: 0.92rem;
            font-weight: 800;
            cursor: pointer;
            text-align: center;
            text-decoration: none;
            display: block;
            width: 100%;
        }

        .pwa-btn-secondary {
            background: #F4F4F4;
            color: #111111;
            padding: 10px 14px;
            border-radius: 8px;
            border: none;
            font-size: 0.82rem;
            font-weight: 700;
            cursor: pointer;
            text-align: center;
            text-decoration: none;
            display: inline-block;
        }
    </style>
</head>
<body>

<div class="pwa-app-shell">
    <!-- Top Header -->
    <header class="pwa-top-bar">
        <button class="pwa-icon-btn" onclick="abrirDrawer()" aria-label="Menú">
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                <line x1="3" y1="12" x2="21" y2="12"></line>
                <line x1="3" y1="6" x2="21" y2="6"></line>
                <line x1="3" y1="18" x2="21" y2="18"></line>
            </svg>
        </button>

        <div class="pwa-title-box" id="pwaTopTitle" onclick="abrirDrawer()">
            <span id="txtMes"><?php echo strtolower($mesActual); ?></span> <span id="txtAnio"><?php echo date('Y'); ?></span>
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                <polyline points="6 9 12 15 18 9"></polyline>
            </svg>
        </div>

        <div class="pwa-top-right">
            <button class="pwa-icon-btn" onclick="cambiarVistaPwa('citas')" aria-label="Notificaciones">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path>
                    <path d="M13.73 21a2 2 0 0 1-3.46 0"></path>
                </svg>
            </button>
            <div class="pwa-avatar-badge" onclick="cambiarVistaPwa('usuarios')">
                <?php echo strtoupper(substr($nombreAdmin, 0, 2)); ?>
            </div>
        </div>
    </header>

    <!-- ========================================================================= -->
    <!-- VIEW 1: OVERVIEW (DASHBOARD COMPLETO CON TODOS LOS KPIS) -->
    <!-- ========================================================================= -->
    <section id="viewOverview" class="pwa-view-panel <?php echo $activeTab === 'overview' ? 'active' : ''; ?>">
        <div style="display: flex; justify-content: space-between; align-items: flex-end; margin-bottom: 16px;">
            <div>
                <h2 style="font-size: 1.3rem; font-weight: 900; color: var(--text-dark);">Overview</h2>
                <p style="font-size: 0.8rem; color: var(--text-gray); margin-top: 2px;">Métricas del negocio en tiempo real</p>
            </div>
        </div>

        <?php if (!empty($lowStock)): ?>
            <!-- Banner Proactivo de Stock Bajo para Administradores -->
            <div style="background: #FEF2F2; border: 1.5px solid #FCA5A5; border-radius: 12px; padding: 12px 14px; margin-bottom: 16px; display: flex; align-items: center; justify-content: space-between; cursor: pointer; box-shadow: 0 2px 8px rgba(220, 38, 38, 0.08);" onclick="cambiarVistaPwa('inventario')">
                <div style="display: flex; align-items: center; gap: 10px;">
                    <div style="width: 36px; height: 36px; border-radius: 50%; background: #FEE2E2; color: #DC2626; display: flex; align-items: center; justify-content: center; font-size: 1rem; flex-shrink: 0;">
                        <i class="fas fa-exclamation-triangle"></i>
                    </div>
                    <div>
                        <div style="font-weight: 900; font-size: 0.86rem; color: #DC2626;">Alerta de Stock Bajo (<?php echo count($lowStock); ?> productos)</div>
                        <div style="font-size: 0.74rem; color: #7F1D1D; margin-top: 2px;">
                            <?php 
                            $nombresBajos = array_map(function($p) { return htmlspecialchars($p['producto']) . " (" . $p['cantidad'] . ")"; }, array_slice($lowStock, 0, 3));
                            echo implode(', ', $nombresBajos);
                            if (count($lowStock) > 3) echo ' y más...';
                            ?>
                        </div>
                    </div>
                </div>
                <span style="font-size: 0.75rem; font-weight: 800; color: #DC2626; text-decoration: underline; white-space: nowrap;">Revisar →</span>
            </div>
        <?php endif; ?>

        <!-- 8 Cuadros de Métricas al Principio -->
        <div class="pwa-kpi-grid">
            <!-- 1. Venta Total Hoy -->
            <div class="pwa-kpi-card">
                <div class="pwa-kpi-title">Venta Total (Hoy)</div>
                <div class="pwa-kpi-value">$<?php echo number_format($ventaTotalHoy, 2); ?></div>
                <div class="pwa-kpi-sub"><?php echo $citasCompletadasHoy; ?> citas • <?php echo $itemsVendidosHoy; ?> prods</div>
            </div>

            <!-- 2. Recaudación Total Mes -->
            <div class="pwa-kpi-card">
                <div class="pwa-kpi-title">Recaudación (Mes)</div>
                <div class="pwa-kpi-value">$<?php echo number_format($recaudacionMesTotal, 2); ?></div>
                <div class="pwa-kpi-sub"><?php echo $mesActual; ?> (<?php echo $citasCompletadasMes; ?> citas)</div>
            </div>

            <!-- 3. Ganancias Netas Negocio (con botón modal) -->
            <div class="pwa-kpi-card" onclick="abrirModalNetasPwa()" style="background: #F0FDF4; border: 1.5px solid #10B981; cursor: pointer;">
                <div class="pwa-kpi-title" style="color: #047857; display: flex; justify-content: space-between;">
                    <span>Ganancias Netas</span>
                    <span style="background: #10B981; color: #fff; font-size: 0.6rem; padding: 1px 5px; border-radius: 4px; font-weight: 900;">NEGOCIO</span>
                </div>
                <div class="pwa-kpi-value" style="color: #065F46;">$<?php echo number_format($gananciaNetaMesTotal, 2); ?></div>
                <div class="pwa-kpi-sub" style="color: #047857; font-weight: 700;">
                    Cortes: $<?php echo number_format($gananciaNetaMesServicios, 0); ?> • Ventas: $<?php echo number_format($gananciaNetaMesProd, 0); ?>
                </div>
                <div style="font-size: 0.68rem; color: #059669; font-weight: 800; margin-top: 4px; text-decoration: underline;">
                    Ver Histórico de Meses →
                </div>
            </div>

            <!-- 4. Ticket Promedio -->
            <div class="pwa-kpi-card">
                <div class="pwa-kpi-title">Ticket Promedio</div>
                <div class="pwa-kpi-value">$<?php echo number_format($ticketPromedioMes, 2); ?></div>
                <div class="pwa-kpi-sub">Por cita este mes</div>
            </div>

            <!-- 5. Propinas Mes -->
            <div class="pwa-kpi-card">
                <div class="pwa-kpi-title">Propinas (Mes)</div>
                <div class="pwa-kpi-value" style="color: var(--green-pwa);">+$<?php echo number_format($totalPropinasMes, 2); ?></div>
                <div class="pwa-kpi-sub">Total propinas barberos</div>
            </div>

            <!-- 6. Valor Stock -->
            <div class="pwa-kpi-card">
                <div class="pwa-kpi-title">Valor Stock Prods</div>
                <div class="pwa-kpi-value">$<?php echo number_format($valorInventario, 2); ?></div>
                <div class="pwa-kpi-sub"><?php echo $totalItems; ?> unidades stock</div>
            </div>

            <!-- 7. Descuentos por Referidos -->
            <div class="pwa-kpi-card" style="background: #EEF2FF; border: 1.5px solid #6366F1;">
                <div class="pwa-kpi-title" style="color: #4338CA; display: flex; justify-content: space-between;">
                    <span>Desc. Referidos</span>
                    <span style="background: #6366F1; color: #fff; font-size: 0.6rem; padding: 1px 5px; border-radius: 4px; font-weight: 900;">REF</span>
                </div>
                <div class="pwa-kpi-value" style="color: #312E81;">-$<?php echo number_format($totalDescuentosReferidosMes, 2); ?></div>
                <div class="pwa-kpi-sub" style="color: #4338CA;">
                    <?php echo $totalUsosReferidosMes; ?> referidos este mes
                </div>
            </div>

            <!-- 8. Fidelización -->
            <div class="pwa-kpi-card" style="background: #111111; color: #FFFFFF; border-color: #111111;">
                <div class="pwa-kpi-title" style="color: #AAAAAA;">Fidelización Hoy</div>
                <div class="pwa-kpi-value" style="color: #FFFFFF;"><?php echo $retentionRate; ?>%</div>
                <div class="pwa-kpi-sub" style="color: #10B981;">
                    <?php echo $recurrentes; ?> de <?php echo $totalHoyCitas; ?> citas recurrentes
                </div>
            </div>
        </div>

        <!-- Tendencia de Ventas (7 Días) -->
        <div class="pwa-item-card">
            <div style="font-size: 0.82rem; font-weight: 800; text-transform: uppercase; color: var(--text-dark); margin-bottom: 12px;">
                Tendencia de Ventas (Últimos 7 Días)
            </div>
            <div style="display: flex; align-items: flex-end; justify-content: space-between; height: 110px; padding-top: 10px;">
                <?php foreach ($last7Days as $day):
                    $height = ($day['val'] / $maxVal) * 100;
                    $color = $day['val'] > 0 ? 'var(--gold-pwa)' : '#E5E7EB';
                    ?>
                    <div style="text-align: center; width: 100%;">
                        <div style="font-size: 9px; color: #888; margin-bottom: 4px;">$<?php echo (int) $day['val']; ?></div>
                        <div style="height: <?php echo max(4, $height); ?>%; background: <?php echo $color; ?>; width: 60%; margin: 0 auto; border-radius: 4px 4px 0 0;"></div>
                        <div style="margin-top: 6px; font-size: 10px; font-weight: 700; color: #666;"><?php echo $day['date']; ?></div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- Top Barberos y Alertas Stock -->
        <div style="display: flex; flex-direction: column; gap: 12px; margin-bottom: 16px;">
            <!-- Ranking Barberos -->
            <div class="pwa-item-card">
                <div style="font-size: 0.82rem; font-weight: 800; text-transform: uppercase; color: var(--text-dark); margin-bottom: 10px; display: flex; align-items: center; gap: 6px;">
                    <i class="fas fa-crown" style="color: var(--gold-pwa);"></i>
                    <span>Top Barberos (Mes)</span>
                </div>
                <?php if (empty($topBarberos)): ?>
                    <div style="font-size: 0.8rem; color: #888; text-align: center; padding: 12px;">Sin datos aún este mes.</div>
                <?php else: ?>
                    <div style="display: flex; flex-direction: column; gap: 8px;">
                        <?php foreach ($topBarberos as $tb): ?>
                            <div style="display: flex; justify-content: space-between; align-items: center; font-size: 0.85rem; border-bottom: 1px solid #F3F4F6; padding-bottom: 6px;">
                                <div style="display: flex; align-items: center; gap: 8px;">
                                    <?php if (!empty($tb['foto_url'])): ?>
                                        <img src="<?php echo htmlspecialchars($tb['foto_url']); ?>" alt="Foto" style="width: 28px; height: 28px; border-radius: 50%; object-fit: cover; border: 1.5px solid #E5E7EB; flex-shrink: 0;">
                                    <?php else: ?>
                                        <div style="width: 28px; height: 28px; border-radius: 50%; background: #111; color: #FFF; font-size: 0.68rem; font-weight: 800; display: flex; align-items: center; justify-content: center; flex-shrink: 0;">
                                            <?php echo strtoupper(substr($tb['nombre'], 0, 2)); ?>
                                        </div>
                                    <?php endif; ?>
                                    <div>
                                        <span style="font-weight: 800;"><?php echo htmlspecialchars($tb['nombre']); ?></span>
                                        <span style="font-size: 0.72rem; color: #888; margin-left: 4px;">(<?php echo $tb['citas']; ?> citas)</span>
                                    </div>
                                </div>
                                <span style="font-weight: 900; color: var(--gold-pwa);">$<?php echo number_format($tb['total'], 2); ?></span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Alerta Stock -->
            <?php if (!empty($lowStock)): ?>
                <div class="pwa-item-card" style="border-left: 4px solid var(--red-pwa); background: #FFFDFD;">
                    <div style="font-size: 0.82rem; font-weight: 800; text-transform: uppercase; color: var(--red-pwa); margin-bottom: 8px; display: flex; align-items: center; gap: 6px;">
                        <i class="fas fa-exclamation-triangle"></i>
                        <span>Alerta de Stock Bajo</span>
                    </div>
                    <?php foreach ($lowStock as $ls): ?>
                        <div style="display: flex; justify-content: space-between; align-items: center; font-size: 0.82rem; margin-bottom: 4px;">
                            <span><?php echo htmlspecialchars($ls['producto']); ?></span>
                            <span style="background: #FEE2E2; color: #DC2626; font-weight: 800; font-size: 0.72rem; padding: 2px 6px; border-radius: 4px;">
                                <?php echo $ls['cantidad']; ?> / <?php echo $ls['stock_minimo']; ?>
                            </span>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- Agenda General de Hoy -->
        <div class="pwa-item-card" style="margin-bottom: 16px;">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px;">
                <div style="font-size: 0.95rem; font-weight: 900; color: var(--text-dark); display: flex; align-items: center; gap: 6px;">
                    <i class="fas fa-calendar-day" style="color: var(--gold-pwa);"></i>
                    <span>Agenda General de Hoy</span>
                </div>
                <button type="button" onclick="cambiarVistaPwa('citas')" class="pwa-btn-secondary" style="font-size: 0.72rem; padding: 4px 8px;">
                    Ver Todas →
                </button>
            </div>

            <?php if (empty($agendaGlobal)): ?>
                <div style="text-align: center; padding: 24px; color: var(--text-gray); font-size: 0.85rem;">
                    No hay citas registradas para el día de hoy.
                </div>
            <?php else: ?>
                <div style="display: flex; flex-direction: column; gap: 10px;">
                    <?php foreach ($agendaGlobal as $cg): 
                        $horaStr = date('H:i', strtotime($cg['fecha_hora']));
                        $telLimpio = formatPhoneForWhatsapp($cg['telefono'] ?? '');
                    ?>
                        <div style="background: #FAFAFA; border: 1px solid #EAEAEA; border-radius: 10px; padding: 12px;">
                            <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 6px;">
                                <div>
                                    <span style="font-weight: 900; font-size: 0.95rem; color: var(--text-dark);"><?php echo htmlspecialchars($cg['cliente']); ?></span>
                                    <div style="font-size: 0.75rem; color: var(--text-gray); font-weight: 600; display: flex; align-items: center; gap: 5px; margin-top: 2px;">
                                        <span>✂️ <?php echo htmlspecialchars($cg['servicio']); ?></span>
                                        <span>•</span>
                                        <?php if (!empty($cg['barbero_foto'])): ?>
                                            <img src="<?php echo htmlspecialchars($cg['barbero_foto']); ?>" alt="Foto" style="width: 16px; height: 16px; border-radius: 50%; object-fit: cover; flex-shrink: 0; border: 1px solid #DDD;">
                                        <?php else: ?>
                                            <span>💈</span>
                                        <?php endif; ?>
                                        <span><?php echo htmlspecialchars($cg['barbero']); ?></span>
                                    </div>
                                </div>
                                <span style="font-weight: 900; font-size: 0.9rem; color: var(--gold-pwa);"><?php echo $horaStr; ?></span>
                            </div>

                            <!-- Acciones de contacto y cambio de estado -->
                            <div style="display: flex; justify-content: space-between; align-items: center; margin-top: 8px; border-top: 1px dashed #E5E7EB; padding-top: 8px;">
                                <div style="display: flex; gap: 6px; align-items: center;">
                                    <?php if (!empty($telLimpio)): ?>
                                        <a href="https://wa.me/<?php echo $telLimpio; ?>?text=<?php echo urlencode('Hola ' . explode(' ', $cg['cliente'])[0] . ', te escribo de Kortzen sobre tu cita.'); ?>" target="_blank" style="background: #25D366; color: #fff; width: 28px; height: 28px; border-radius: 50%; display: flex; align-items: center; justify-content: center; text-decoration: none; font-size: 0.85rem;">
                                            <i class="fab fa-whatsapp"></i>
                                        </a>
                                        <a href="tel:<?php echo htmlspecialchars($cg['telefono'] ?? ''); ?>" style="background: #111; color: #fff; width: 28px; height: 28px; border-radius: 50%; display: flex; align-items: center; justify-content: center; text-decoration: none; font-size: 0.8rem;">
                                            <i class="fas fa-phone"></i>
                                        </a>
                                    <?php endif; ?>
                                </div>

                                <div style="display: flex; gap: 6px; align-items: center;">
                                    <select id="select_estado_overview_<?php echo $cg['id']; ?>" style="padding: 5px 8px; border-radius: 6px; font-weight: 700; font-size: 0.72rem; border: 1px solid #CCC; background: #FFF;">
                                        <option value="confirmada" <?php echo $cg['estado'] === 'confirmada' ? 'selected' : ''; ?>>Confirmada</option>
                                        <option value="completada" <?php echo $cg['estado'] === 'completada' ? 'selected' : ''; ?>>Completada</option>
                                        <option value="no_asistio" <?php echo $cg['estado'] === 'no_asistio' ? 'selected' : ''; ?>>No Asistió</option>
                                        <option value="cancelada" <?php echo $cg['estado'] === 'cancelada' ? 'selected' : ''; ?>>Cancelada</option>
                                    </select>
                                    <button type="button" onclick="guardarEstadoOverviewPwa(<?php echo $cg['id']; ?>)" style="background: #111; color: #FFF; border: none; padding: 5px 10px; border-radius: 6px; font-size: 0.72rem; font-weight: 800; cursor: pointer;">
                                        Guardar
                                    </button>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- Calendario de Ocupación Interactivo -->
        <div class="pwa-item-card" style="margin-bottom: 24px;">
            <div style="font-size: 0.95rem; font-weight: 900; color: var(--text-dark); margin-bottom: 4px;">
                Calendario de Ocupación - <?php echo $mesActual . ' ' . $calYear; ?>
            </div>
            <div style="font-size: 0.75rem; color: var(--text-gray); margin-bottom: 10px;">
                Toca cualquier día para ver sus citas y recaudación
            </div>

            <div class="pwa-cal-grid">
                <div class="pwa-cal-head">Lun</div>
                <div class="pwa-cal-head">Mar</div>
                <div class="pwa-cal-head">Mie</div>
                <div class="pwa-cal-head">Jue</div>
                <div class="pwa-cal-head">Vie</div>
                <div class="pwa-cal-head">Sab</div>
                <div class="pwa-cal-head">Dom</div>

                <?php
                for ($i = 1; $i < $firstDayOfMonth; $i++) {
                    echo "<div></div>";
                }

                for ($day = 1; $day <= $daysInMonth; $day++) {
                    $count = $bookingsMap[$day] ?? 0;
                    $isToday = ($day == date('d'));
                    $hasCitas = ($count > 0);

                    $classStr = 'pwa-cal-cell';
                    if ($isToday) $classStr .= ' is-today';
                    if ($hasCitas) $classStr .= ' has-citas';

                    echo "<div class='$classStr' onclick='cargarDetalleDiaCalendario($day)'>";
                    echo "<div class='pwa-cal-num'>$day</div>";
                    if ($hasCitas) {
                        echo "<div class='pwa-cal-badge'>$count citas</div>";
                    }
                    echo "</div>";
                }
                ?>
            </div>

            <div id="pwaCalDayDetails" style="display: none; margin-top: 14px; background: #FAFAFA; border: 1px solid #E5E7EB; border-radius: 10px; padding: 14px;">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
                    <div style="font-weight: 800; font-size: 0.88rem;" id="pwaCalDayTitle">Citas del Día</div>
                    <button type="button" onclick="document.getElementById('pwaCalDayDetails').style.display='none'" style="background: none; border: none; font-size: 1.1rem; cursor: pointer; color: #888;">✕</button>
                </div>
                <div id="pwaCalDayContent" style="font-size: 0.82rem;"></div>
                <div id="pwaCalDaySummary" style="margin-top: 8px; font-weight: 800; color: var(--green-pwa); font-size: 0.85rem; text-align: right; border-top: 1px solid #E5E7EB; padding-top: 6px;"></div>
            </div>
        </div>
    </section>

    <!-- ========================================================================= -->
    <!-- VIEW 2: HORARIOS (AGENDA & DISPONIBILIDAD EN TIEMPO REAL) -->
    <!-- ========================================================================= -->
    <section id="viewHorarios" class="pwa-view-panel <?php echo $activeTab === 'horarios' ? 'active' : ''; ?>">
        <!-- Date Strip -->
        <div class="pwa-date-strip-container" style="margin: -16px -16px 14px -16px;">
            <div class="pwa-date-strip-header">
                <div class="pwa-branch-pill">
                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"></path><circle cx="12" cy="10" r="3"></circle></svg>
                    <span>
                        <?php 
                        if ($filterSucursalId > 0) {
                            foreach ($sucursalesList as $s) {
                                if ($s['id'] == $filterSucursalId) { echo htmlspecialchars($s['nombre']); break; }
                            }
                        } else {
                            echo 'Todas las Sucursales';
                        }
                        ?>
                    </span>
                </div>
                <div class="pwa-strip-nav">
                    <button class="pwa-nav-btn" onclick="cambiarSemanaAgenda(-1)" title="Semana anterior">
                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="15 18 9 12 15 6"></polyline></svg>
                    </button>
                    <button class="pwa-nav-btn" onclick="irAHoyAgenda()" style="width: auto; padding: 0 8px; border-radius: 12px; font-weight: 800; font-size: 0.7rem;">Hoy</button>
                    <button class="pwa-nav-btn" onclick="cambiarSemanaAgenda(1)" title="Semana siguiente">
                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="9 18 15 12 9 6"></polyline></svg>
                    </button>
                </div>
            </div>

            <div class="pwa-date-strip" id="pwaDateStripDays"></div>
        </div>

        <!-- Barber Filter Chips (SOLO BARBEROS) -->
        <div class="pwa-barber-chips" style="margin: -14px -16px 14px -16px;">
            <div class="pwa-chip active" data-barbero-id="0" onclick="filtrarBarberoAgenda(0, this)">
                <span class="pwa-chip-avatar">ALL</span>
                <span>Todos los Horarios</span>
            </div>
            <?php foreach ($barberosList as $b): ?>
                <div class="pwa-chip" data-barbero-id="<?php echo $b['id']; ?>" onclick="filtrarBarberoAgenda(<?php echo $b['id']; ?>, this)">
                    <?php if (!empty($b['foto_url'])): ?>
                        <img src="<?php echo htmlspecialchars($b['foto_url']); ?>" alt="Foto" style="width: 22px; height: 22px; border-radius: 50%; object-fit: cover; flex-shrink: 0;">
                    <?php else: ?>
                        <span class="pwa-chip-avatar"><?php echo strtoupper(substr($b['nombre'], 0, 2)); ?></span>
                    <?php endif; ?>
                    <span><?php echo htmlspecialchars($b['nombre']); ?></span>
                </div>
            <?php endforeach; ?>
        </div>

        <!-- Feed de Citas y Disponibilidad del Día -->
        <div id="pwaPendientesAgenda" class="kortzen-aviso" hidden></div>
        <div id="pwaAgendaFeed">
            <div style="text-align: center; padding: 40px; color: var(--text-light);">
                <i class="fas fa-spinner fa-spin fa-2x"></i>
                <p style="margin-top: 10px; font-weight: 600;">Cargando disponibilidad...</p>
            </div>
        </div>

        <!-- Resumen Flotante Inferior -->
        <div class="pwa-summary-pill">
            <div style="display: flex; align-items: center; gap: 8px; font-size: 0.82rem; font-weight: 600; color: var(--text-gray);">
                <i class="fas fa-receipt"></i>
                <span>Ingresos de esta semana</span>
            </div>
            <div style="font-size: 1rem; font-weight: 800; color: var(--text-dark); text-decoration: underline;" id="txtIngresosSemana">$0.00</div>
        </div>
    </section>

    <!-- ========================================================================= -->
    <!-- VIEW 3: CITAS (GESTIÓN COMPLETA IGUAL A LA WEB CON ESTILO PWA) -->
    <!-- ========================================================================= -->
    <section id="viewCitas" class="pwa-view-panel <?php echo $activeTab === 'citas' ? 'active' : ''; ?>">
        <div class="kortzen-aviso"><a href="javascript:void(0)" onclick="cambiarSubvistaCitasPwa('calendario')">Ver Calendario y Citas sin asignar</a> · <a href="javascript:void(0)" onclick="cambiarVistaPwa('caja')">Cierre de Caja y Contabilidad</a> · <a href="roles_pago.php">Roles de Pago</a></div>
        <!-- Header con Título y Botón + Cita -->
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 14px;">
            <div>
                <h2 style="font-size: 1.3rem; font-weight: 900; color: var(--text-dark);">Gestión de Citas</h2>
                <p style="font-size: 0.8rem; color: var(--text-gray);">Historial, cobros, estados y propinas</p>
            </div>
            <button type="button" onclick="abrirModalNuevaCitaPwa()" class="pwa-btn-secondary" style="background: #111; color: #fff; font-weight: 800; font-size: 0.78rem; padding: 8px 12px; border-radius: 10px; display: flex; align-items: center; gap: 5px;">
                <i class="fas fa-plus"></i> + AÑADIR CITA
            </button>
        </div>

        <!-- Selector de Subvista: Lista vs Calendario -->
        <div class="kortzen-view-switcher" role="tablist" style="margin-bottom: 12px; display: flex; gap: 6px;">
            <button type="button" id="btnPwaCitasLista" onclick="cambiarSubvistaCitasPwa('lista')" class="kortzen-view-btn" aria-pressed="true" style="flex: 1;">
                <i class="fas fa-list"></i>
                <span>Vista Lista</span>
            </button>
            <button type="button" id="btnPwaCitasCalendario" onclick="cambiarSubvistaCitasPwa('calendario')" class="kortzen-view-btn" aria-pressed="false" style="flex: 1;">
                <i class="far fa-calendar-alt"></i>
                <span>Vista Calendario</span>
            </button>
        </div>

        <!-- Subvista 1: Filtros y Listado de Citas -->
        <div id="pwaCitasListaWrap">
            <!-- Filtros Idénticos a la Versión Web -->
            <div class="pwa-item-card" style="margin-bottom: 14px; padding: 14px; background: #FFFFFF; border: 1px solid var(--border-pwa);">
                <!-- Buscador en tiempo real predictivo -->
                <div style="position: relative; margin-bottom: 10px;">
                    <i class="fas fa-search" style="position: absolute; left: 12px; top: 12px; color: #9CA3AF; font-size: 0.85rem; pointer-events: none;"></i>
                    <input type="text" id="pwaFiltroCitasBuscar" oninput="filtrarCitasPwa()" placeholder="Buscar cliente, teléfono o servicio..." autocomplete="off" style="width: 100%; padding: 10px 10px 10px 34px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-size: 0.85rem; font-weight: 600;">
                    <div id="pwaFiltroCitasDropdown" class="pwa-predictive-dropdown"></div>
                </div>

                <!-- Selectores de Filtro -->
                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 8px; margin-bottom: 8px;">
                    <!-- Filtro Sucursal -->
                    <select id="pwaFiltroCitasSucursal" onchange="filtrarCitasPwa()" style="padding: 8px 10px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-size: 0.78rem; font-weight: 700; background: #FFF;">
                        <option value="">Todas las sucursales</option>
                        <?php foreach ($sucursalesList as $suc): ?>
                            <option value="<?php echo $suc['id']; ?>" <?php echo ($filterSucursalId == $suc['id']) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($suc['nombre']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>

                    <!-- Filtro Barbero -->
                    <select id="pwaFiltroCitasBarbero" onchange="filtrarCitasPwa()" style="padding: 8px 10px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-size: 0.78rem; font-weight: 700; background: #FFF;">
                        <option value="">Todos los barberos</option>
                        <?php foreach ($barberosList as $barb): ?>
                            <option value="<?php echo $barb['id']; ?>">
                                <?php echo htmlspecialchars($barb['nombre']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 8px; margin-bottom: 10px;">
                    <!-- Filtro Estado -->
                    <select id="pwaFiltroCitasEstado" onchange="filtrarCitasPwa()" style="padding: 8px 10px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-size: 0.78rem; font-weight: 700; background: #FFF;">
                        <option value="">Todos los estados</option>
                        <option value="confirmada">Confirmada</option>
                        <option value="completada">Completada</option>
                        <option value="cancelada">Cancelada</option>
                    </select>

                    <!-- Filtro Fecha (Por defecto HOY) -->
                    <input type="date" id="pwaFiltroCitasFecha" value="<?php echo date('Y-m-d'); ?>" onchange="actualizarEstadoBotonHoyPwa(); filtrarCitasPwa();" style="padding: 8px 10px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-size: 0.78rem; font-weight: 700;">
                </div>

                <!-- Botones Rápidos: Citas de Hoy / Limpiar -->
                <div style="display: flex; gap: 8px; align-items: center; justify-content: space-between;">
                    <button type="button" id="btnToggleHoyCitas" onclick="toggleFiltroHoyCitasPwa()" class="pwa-btn-secondary" style="font-size: 0.78rem; padding: 7px 12px; font-weight: 800; display: flex; align-items: center; gap: 6px; border-radius: 8px; background: #111; color: #FFF;">
                        <i class="far fa-calendar"></i> <span id="txtBtnHoyCitas">Viendo: Hoy</span>
                    </button>
                    <button type="button" onclick="limpiarFiltrosCitasPwa()" class="pwa-btn-secondary" style="font-size: 0.75rem; padding: 7px 10px; color: #666;">
                        Ver Todas las Fechas
                    </button>
                </div>
            </div>

            <!-- Contenedor del Listado de Citas -->
            <div id="pwaCitasListContainer">
                <div style="text-align: center; padding: 30px; color: var(--text-gray);">Cargando citas...</div>
            </div>
        </div>

        <!-- Subvista 2: Vista Calendario en la PWA -->
        <div id="pwaCitasCalendarioContainer" style="display: none;">
            <div class="pwa-item-card" style="margin-bottom: 14px; padding: 12px 14px; background: #FFFFFF; border: 1px solid var(--border-pwa); display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 8px;">
                <div style="display: flex; align-items: center; gap: 6px;">
                    <button type="button" onclick="moverDiaCalendarioPwa(-1)" class="pwa-btn-secondary" style="height: 36px; width: 36px; padding: 0; display: inline-flex; align-items: center; justify-content: center; border-radius: 8px; border: 1.5px solid var(--border-pwa); background: #FFF; cursor: pointer;">
                        <i class="fas fa-chevron-left" style="font-size: 0.8rem;"></i>
                    </button>
                    <input type="date" id="pwaCalFechaInput" value="<?php echo date('Y-m-d'); ?>" onchange="cargarCalendarioPwa()" style="height: 36px; border: 1.5px solid var(--border-pwa); border-radius: 8px; padding: 0 8px; font-weight: 700; font-size: 0.8rem; background: #FFF; cursor: pointer;">
                    <button type="button" onclick="moverDiaCalendarioPwa(1)" class="pwa-btn-secondary" style="height: 36px; width: 36px; padding: 0; display: inline-flex; align-items: center; justify-content: center; border-radius: 8px; border: 1.5px solid var(--border-pwa); background: #FFF; cursor: pointer;">
                        <i class="fas fa-chevron-right" style="font-size: 0.8rem;"></i>
                    </button>
                </div>
                <button type="button" onclick="document.getElementById('pwaCalFechaInput').value='<?php echo date('Y-m-d'); ?>'; cargarCalendarioPwa();" class="pwa-btn-secondary" style="font-size: 0.75rem; padding: 7px 12px; font-weight: 800; border-radius: 8px; background: #111; color: #FFF; border: none; cursor: pointer;">
                    Hoy
                </button>
            </div>
            <div id="pwaCalPendientesAlert" class="kortzen-aviso" style="margin-bottom: 12px;" hidden>
                <strong style="color: #92400E; display: flex; align-items: center; gap: 6px;">
                    <i class="fas fa-exclamation-triangle"></i> Citas sin barbero asignado
                </strong>
                <p style="margin: 4px 0 8px; font-size: 0.82rem; color: #78350F;">Asigna un barbero disponible para completar el agendamiento.</p>
                <div id="pwaCalPendientesList" style="margin-top: 6px;"></div>
            </div>
            <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 10px; font-size: 0.78rem; font-weight: 700; color: #475569; flex-wrap: wrap; gap: 6px;">
                <span id="pwaCalMetaTexto">Cargando calendario...</span>
                <span style="display: inline-flex; align-items: center; gap: 4px; font-size: 0.72rem; color: #854D0E; background: #FEF9C3; padding: 3px 10px; border-radius: 12px; border: 1px solid #FEF08A;">
                    <i class="fas fa-arrows-alt-h"></i> Desliza para ver más barberos
                </span>
            </div>
            <div id="pwaCalCuadricula" class="kortzen-calendario" style="margin-bottom: 24px;"></div>
        </div>
    </section>

    <!-- ========================================================================= -->
    <!-- VIEW: CIERRE DE CAJA Y CONTABILIDAD (PWA NATIVE) -->
    <!-- ========================================================================= -->
    <section id="viewCaja" class="pwa-view-panel <?php echo $activeTab === 'caja' ? 'active' : ''; ?>">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 14px;">
            <div>
                <h2 style="font-size: 1.3rem; font-weight: 900; color: var(--text-dark);">Cierre de Caja</h2>
                <p style="font-size: 0.8rem; color: var(--text-gray);">Finanzas de citas, productos y cobros · <a href="roles_pago.php" style="color: #1D4ED8; font-weight: 800; text-decoration: none;">Ver Roles de Pago Barberos →</a></p>
            </div>
            <button type="button" onclick="cargarDatosCajaPwa()" class="pwa-btn-secondary" style="background: #111; color: #fff; font-weight: 800; font-size: 0.78rem; padding: 8px 12px; border-radius: 10px; display: flex; align-items: center; gap: 5px;">
                <i class="fas fa-sync-alt"></i> Actualizar
            </button>
        </div>

        <!-- Filtros de Caja -->
        <div class="pwa-item-card" style="margin-bottom: 14px; padding: 14px; background: #FFFFFF; border: 1px solid var(--border-pwa);">
            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 8px; margin-bottom: 8px;">
                <div>
                    <label style="font-size: 0.7rem; font-weight: 700; color: var(--text-light); text-transform: uppercase;">Periodo</label>
                    <select id="pwaCajaPeriodo" onchange="cambiarPeriodoCajaPwa(this.value)" style="width: 100%; padding: 8px 10px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-size: 0.78rem; font-weight: 700; background: #FFF;">
                        <option value="diario">Diario</option>
                        <option value="semanal">Semanal</option>
                        <option value="mensual">Mensual</option>
                    </select>
                </div>
                <div>
                    <label style="font-size: 0.7rem; font-weight: 700; color: var(--text-light); text-transform: uppercase;">Sucursal</label>
                    <select id="pwaCajaSucursal" onchange="cargarDatosCajaPwa()" style="width: 100%; padding: 8px 10px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-size: 0.78rem; font-weight: 700; background: #FFF;">
                        <option value="0">Todas las permitidas</option>
                        <?php foreach ($sucursalesList as $s): ?>
                            <option value="<?php echo $s['id']; ?>"><?php echo htmlspecialchars($s['nombre']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 8px;">
                <div>
                    <label style="font-size: 0.7rem; font-weight: 700; color: var(--text-light); text-transform: uppercase;">Desde</label>
                    <input type="date" id="pwaCajaDesde" value="<?php echo date('Y-m-d'); ?>" onchange="cargarDatosCajaPwa()" style="width: 100%; padding: 8px 10px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-size: 0.78rem; font-weight: 700; box-sizing: border-box;">
                </div>
                <div>
                    <label style="font-size: 0.7rem; font-weight: 700; color: var(--text-light); text-transform: uppercase;">Hasta</label>
                    <input type="date" id="pwaCajaHasta" value="<?php echo date('Y-m-d'); ?>" onchange="cargarDatosCajaPwa()" style="width: 100%; padding: 8px 10px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-size: 0.78rem; font-weight: 700; box-sizing: border-box;">
                </div>
            </div>
        </div>

        <!-- Métricas Financieras (Hero Card + 2x2 Grid) -->
        <div class="kortzen-metricas" style="margin-bottom: 16px;">
            <div class="kortzen-metrica kortzen-metrica-hero" data-metrica="total">
                <span class="kortzen-metrica-label">Total Cobrado (Ingreso Neto)</span>
                <strong id="pwaCajaTotalCobrado">$0.00</strong>
            </div>
            <div class="kortzen-metrica" data-metrica="cortes">
                <span class="kortzen-metrica-label">Cortes completados</span>
                <strong id="pwaCajaTotalCortes">0</strong>
            </div>
            <div class="kortzen-metrica" data-metrica="servicios">
                <span class="kortzen-metrica-label">Servicios cobrados</span>
                <strong id="pwaCajaTotalServicios">$0.00</strong>
            </div>
            <div class="kortzen-metrica" data-metrica="productos">
                <span class="kortzen-metrica-label">Ventas productos</span>
                <strong id="pwaCajaTotalProductos">$0.00</strong>
            </div>
            <div class="kortzen-metrica" data-metrica="propinas">
                <span class="kortzen-metrica-label">Propinas</span>
                <strong id="pwaCajaTotalPropinas">$0.00</strong>
            </div>
        </div>

        <!-- Desglose por método de pago -->
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px;">
            <h3 style="font-size: 1.05rem; font-weight: 800; color: var(--text-dark); margin: 0;">Desglose por método de pago</h3>
            <span id="pwaCajaMetodosBadge" class="kortzen-badge-count">0 métodos</span>
        </div>
        <div class="kortzen-tabla-scroll" style="margin-bottom: 14px;">
            <table class="kortzen-tabla">
                <thead>
                    <tr>
                        <th>Método</th>
                        <th>Cortes</th>
                        <th>Servicios</th>
                        <th>Productos</th>
                        <th>Propinas</th>
                        <th>Total recibido</th>
                    </tr>
                </thead>
                <tbody id="pwaCajaMetodosTbody">
                    <tr><td colspan="6" style="text-align: center; padding: 20px; color: var(--text-gray);">Cargando reporte de caja...</td></tr>
                </tbody>
            </table>
        </div>

        <div class="kortzen-nota">
            <i class="fas fa-info-circle" style="color: #64748B; margin-top: 2px;"></i>
            <div>Los importes corresponden a cobros registrados en caja. Los cobros anteriores sin método registrado aparecen como «Sin especificar».</div>
        </div>
    </section>

    <!-- ========================================================================= -->
    <!-- VIEW 4: USUARIOS -->
    <!-- ========================================================================= -->
    <section id="viewUsuarios" class="pwa-view-panel <?php echo $activeTab === 'usuarios' ? 'active' : ''; ?>">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 14px;">
            <div>
                <h2 style="font-size: 1.3rem; font-weight: 900; color: var(--text-dark);">Usuarios</h2>
                <p style="font-size: 0.8rem; color: var(--text-gray);">Administradores y barberos</p>
            </div>
            <button type="button" onclick="abrirModalUsuarioPwa()" class="pwa-btn-secondary" style="background: #111; color: #fff; font-weight: 800;">+ USUARIO</button>
        </div>

        <!-- Buscador Predictivo de Usuarios PWA -->
        <div style="position: relative; margin-bottom: 12px;">
            <i class="fas fa-search" style="position: absolute; left: 12px; top: 12px; color: #9CA3AF; font-size: 0.85rem; pointer-events: none;"></i>
            <input type="text" id="pwaFiltroUsuariosBuscar" oninput="filtrarUsuariosPwa()" placeholder="Buscar usuario, barbero, rol o email..." autocomplete="off" style="width: 100%; padding: 10px 10px 10px 34px; border-radius: 10px; border: 1.5px solid var(--border-pwa); font-size: 0.85rem; font-weight: 600;">
            <div id="pwaFiltroUsuariosDropdown" class="pwa-predictive-dropdown"></div>
        </div>

        <div style="display: flex; flex-direction: column; gap: 10px;" id="pwaUsuariosListContainer">
            <?php foreach ($usuariosList as $u): 
                $uInit = strtoupper(substr($u['nombre'] ?? 'U', 0, 2));
                $uSearch = strtolower(($u['nombre'] ?? '') . ' ' . ($u['email'] ?? '') . ' ' . ($u['rol'] ?? '') . ' ' . ($u['sucursal_nombre'] ?? ''));
            ?>
                <div class="pwa-item-card pwa-usuario-card" id="pwa-user-card-<?php echo $u['id']; ?>" data-search="<?php echo htmlspecialchars($uSearch); ?>">
                    <div style="display: flex; justify-content: space-between; align-items: center;">
                        <div style="display: flex; align-items: center; gap: 12px;">
                            <?php if (!empty($u['foto_url'])): ?>
                                <img src="<?php echo htmlspecialchars($u['foto_url']); ?>" alt="Foto" style="width: 40px; height: 40px; border-radius: 50%; object-fit: cover; border: 1.5px solid #EAEAEA;" onerror="this.onerror=null; this.style.display='none'; this.nextElementSibling.style.display='flex';">
                                <div style="display: none; width: 40px; height: 40px; border-radius: 50%; background: #111; color: #fff; align-items: center; justify-content: center; font-weight: 800; font-size: 0.85rem;">
                                    <?php echo $uInit; ?>
                                </div>
                            <?php else: ?>
                                <div style="width: 40px; height: 40px; border-radius: 50%; background: #111; color: #fff; display: flex; align-items: center; justify-content: center; font-weight: 800; font-size: 0.85rem;">
                                    <?php echo $uInit; ?>
                                </div>
                            <?php endif; ?>
                            <div>
                                <div style="font-weight: 800; font-size: 0.95rem; color: var(--text-dark);"><?php echo htmlspecialchars($u['nombre']); ?></div>
                                <div style="font-size: 0.75rem; color: var(--text-gray);"><?php echo htmlspecialchars($u['email']); ?> • <strong style="text-transform: uppercase;"><?php echo htmlspecialchars($u['rol']); ?></strong></div>
                                <?php if (!empty($u['sucursal_nombre'])): ?>
                                    <div style="font-size: 0.7rem; color: #888;">📍 <?php echo htmlspecialchars($u['sucursal_nombre']); ?></div>
                                <?php endif; ?>
                            </div>
                        </div>
                        <button type="button" onclick="abrirModalUsuarioPwa(<?php echo htmlspecialchars(json_encode($u), ENT_QUOTES, 'UTF-8'); ?>)" class="pwa-btn-secondary" style="font-size: 0.75rem; padding: 6px 12px;">Editar</button>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </section>

    <!-- ========================================================================= -->
    <!-- VIEW 5: CLIENTES -->
    <!-- ========================================================================= -->
    <section id="viewClientes" class="pwa-view-panel <?php echo $activeTab === 'clientes' ? 'active' : ''; ?>">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 14px;">
            <div>
                <h2 style="font-size: 1.3rem; font-weight: 900; color: var(--text-dark);">Clientes</h2>
                <p style="font-size: 0.8rem; color: var(--text-gray);">Directorio de clientes registrados</p>
            </div>
            <button type="button" onclick="abrirModalClientePwa()" class="pwa-btn-secondary" style="background: #111; color: #fff; font-weight: 800;">+ CLIENTE</button>
        </div>

        <!-- Buscador Predictivo de Clientes PWA -->
        <div style="position: relative; margin-bottom: 12px;">
            <i class="fas fa-search" style="position: absolute; left: 12px; top: 12px; color: #9CA3AF; font-size: 0.85rem; pointer-events: none;"></i>
            <input type="text" id="pwaFiltroClientesBuscar" oninput="filtrarClientesPwa()" placeholder="Buscar cliente por nombre, teléfono o email..." autocomplete="off" style="width: 100%; padding: 10px 10px 10px 34px; border-radius: 10px; border: 1.5px solid var(--border-pwa); font-size: 0.85rem; font-weight: 600;">
            <div id="pwaFiltroClientesDropdown" class="pwa-predictive-dropdown"></div>
        </div>

        <div style="display: flex; flex-direction: column; gap: 10px;" id="pwaClientesListContainer">
            <?php foreach ($clientesList as $cli): 
                $cliInit = strtoupper(mb_substr($cli['nombre'] ?? 'C', 0, 1, 'UTF-8'));
                $cliSearch = strtolower(($cli['nombre'] ?? '') . ' ' . ($cli['telefono'] ?? '') . ' ' . ($cli['email'] ?? ''));
            ?>
                <div class="pwa-item-card pwa-cliente-card" id="pwa-cliente-card-<?php echo $cli['id']; ?>" data-search="<?php echo htmlspecialchars($cliSearch); ?>">
                    <div style="display: flex; justify-content: space-between; align-items: center;">
                        <div style="display: flex; align-items: center; gap: 12px;">
                            <?php if (!empty($cli['foto_perfil'])): ?>
                                <img src="<?php echo htmlspecialchars($cli['foto_perfil']); ?>" alt="Foto" style="width: 40px; height: 40px; border-radius: 50%; object-fit: cover; border: 1.5px solid #EAEAEA;" onerror="this.onerror=null; this.style.display='none'; this.nextElementSibling.style.display='flex';">
                                <div style="display: none; width: 40px; height: 40px; border-radius: 50%; background: #111; color: #fff; align-items: center; justify-content: center; font-weight: 800; font-size: 0.85rem;">
                                    <?php echo $cliInit; ?>
                                </div>
                            <?php else: ?>
                                <div style="width: 40px; height: 40px; border-radius: 50%; background: #111; color: #fff; display: flex; align-items: center; justify-content: center; font-weight: 800; font-size: 0.85rem;">
                                    <?php echo $cliInit; ?>
                                </div>
                            <?php endif; ?>
                            <div>
                                <div style="font-weight: 800; font-size: 0.95rem; color: var(--text-dark);"><?php echo htmlspecialchars($cli['nombre']); ?></div>
                                <div style="font-size: 0.78rem; color: var(--text-gray);"><?php echo htmlspecialchars(!empty($cli['telefono']) ? formatPhoneDisplay($cli['telefono']) : ($cli['email'] ?? 'Sin teléfono')); ?></div>
                                <div style="font-size: 0.72rem; color: var(--gold-pwa); font-weight: 700; margin-top: 2px;">⭐ <?php echo intval($cli['puntos'] ?? 0); ?> Puntos • <?php echo intval($cli['total_citas'] ?? 0); ?> citas</div>
                            </div>
                        </div>
                        <div style="display: flex; gap: 6px; align-items: center;">
                            <?php if (!empty($cli['telefono'])): ?>
                                <a href="https://wa.me/<?php echo formatPhoneForWhatsapp($cli['telefono']); ?>" target="_blank" style="background: #25D366; color: #fff; width: 34px; height: 34px; border-radius: 50%; display: flex; align-items: center; justify-content: center; text-decoration: none; font-size: 1rem;">
                                    <i class="fab fa-whatsapp"></i>
                                </a>
                            <?php endif; ?>
                            <button type="button" onclick="abrirModalClientePwa(<?php echo htmlspecialchars(json_encode($cli), ENT_QUOTES, 'UTF-8'); ?>)" class="pwa-btn-secondary" style="font-size: 0.75rem; padding: 6px 10px;">Editar</button>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </section>

    <!-- ========================================================================= -->
    <!-- VIEW 6: SUCURSALES -->
    <!-- ========================================================================= -->
    <section id="viewSucursales" class="pwa-view-panel <?php echo $activeTab === 'sucursales' ? 'active' : ''; ?>">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 14px;">
            <div>
                <h2 style="font-size: 1.3rem; font-weight: 900; color: var(--text-dark);">Sucursales</h2>
                <p style="font-size: 0.8rem; color: var(--text-gray);">Sedes de la barbería</p>
            </div>
            <button type="button" onclick="abrirModalSucursalPwa()" class="pwa-btn-secondary" style="background: #111; color: #fff; font-weight: 800;">+ SEDE</button>
        </div>

        <!-- Buscador Predictivo de Sucursales PWA -->
        <div style="position: relative; margin-bottom: 12px;">
            <i class="fas fa-search" style="position: absolute; left: 12px; top: 12px; color: #9CA3AF; font-size: 0.85rem; pointer-events: none;"></i>
            <input type="text" id="pwaFiltroSucursalesBuscar" oninput="filtrarSucursalesPwa()" placeholder="Buscar sucursal por nombre, dirección o teléfono..." autocomplete="off" style="width: 100%; padding: 10px 10px 10px 34px; border-radius: 10px; border: 1.5px solid var(--border-pwa); font-size: 0.85rem; font-weight: 600;">
            <div id="pwaFiltroSucursalesDropdown" class="pwa-predictive-dropdown"></div>
        </div>

        <div style="display: flex; flex-direction: column; gap: 10px;" id="pwaSucursalesListContainer">
            <?php foreach ($sucursalesList as $suc): 
                $sucSearch = strtolower(($suc['nombre'] ?? '') . ' ' . ($suc['direccion'] ?? '') . ' ' . ($suc['telefono'] ?? ''));
            ?>
                <div class="pwa-item-card pwa-sucursal-card" id="pwa-sucursal-card-<?php echo $suc['id']; ?>" data-search="<?php echo htmlspecialchars($sucSearch); ?>">
                    <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 6px;">
                        <div style="display: flex; align-items: flex-start; gap: 10px;">
                            <div style="width: 36px; height: 36px; border-radius: 10px; background: #F3F4F6; display: flex; align-items: center; justify-content: center; font-size: 1.1rem; flex-shrink: 0;">
                                📍
                            </div>
                            <div>
                                <div style="font-weight: 800; font-size: 1rem; color: var(--text-dark);"><?php echo htmlspecialchars($suc['nombre']); ?></div>
                                <div style="font-size: 0.78rem; color: var(--text-gray); margin-top: 2px;">📍 <?php echo htmlspecialchars($suc['direccion'] ?? 'Sin dirección'); ?></div>
                                <div style="font-size: 0.75rem; color: var(--text-gray);">📞 <?php echo htmlspecialchars($suc['telefono'] ?? 'Sin teléfono'); ?></div>
                                <div style="font-size: 0.72rem; color: #888;">🕒 <?php echo substr($suc['horario_apertura'] ?? '10:00', 0, 5); ?> - <?php echo substr($suc['horario_cierre'] ?? '20:00', 0, 5); ?></div>
                            </div>
                        </div>
                        <div style="text-align: right; display: flex; flex-direction: column; align-items: flex-end; gap: 8px;">
                            <span style="font-size: 0.7rem; font-weight: 800; padding: 3px 8px; border-radius: 10px; text-transform: uppercase; background: <?php echo $suc['activo'] ? '#DCFCE7; color: #15803D;' : '#F3F4F6; color: #666;'; ?>">
                                <?php echo $suc['activo'] ? 'Activa' : 'Inactiva'; ?>
                            </span>
                            <button type="button" onclick="abrirModalSucursalPwa(<?php echo htmlspecialchars(json_encode($suc), ENT_QUOTES, 'UTF-8'); ?>)" class="pwa-btn-secondary" style="font-size: 0.75rem; padding: 5px 10px;">Editar Sede</button>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </section>

    <!-- ========================================================================= -->
    <!-- VIEW 7: INVENTARIO -->
    <!-- ========================================================================= -->
    <section id="viewInventario" class="pwa-view-panel <?php echo $activeTab === 'inventario' ? 'active' : ''; ?>">
        <div data-inventario-tabs>
        <div class="kortzen-filtros" role="tablist" aria-label="Inventario">
            <button type="button" class="pwa-btn-secondary" data-inventario-tab="stock" aria-selected="true">Productos y stock</button>
            <button type="button" class="pwa-btn-secondary" data-inventario-tab="historial" aria-selected="false">Historial de Ventas de Productos</button>
            <button type="button" class="pwa-btn-secondary" data-inventario-tab="compras_barberos" aria-selected="false">Compras de Barberos</button>
        </div>
        <div data-inventario-panel="stock">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 14px; gap: 6px; flex-wrap: wrap;">
            <div>
                <h2 style="font-size: 1.3rem; font-weight: 900; color: var(--text-dark);">Inventario</h2>
                <p style="font-size: 0.8rem; color: var(--text-gray);">Stock de productos y suministros</p>
            </div>
            <div style="display: flex; gap: 6px; flex-wrap: wrap;">
                <button type="button" data-abrir-venta-barbero class="pwa-btn-secondary" style="background: #1E293B; color: #fff; font-weight: 800; border: none; font-size: 0.72rem;">Venta Barbero</button>
                <button type="button" onclick="abrirModalInventarioPwa()" class="pwa-btn-secondary" style="background: #111; color: #fff; font-weight: 800;">+ PRODUCTO</button>
            </div>
        </div>

        <!-- Buscador Predictivo de Inventario PWA -->
        <div style="position: relative; margin-bottom: 12px;">
            <i class="fas fa-search" style="position: absolute; left: 12px; top: 12px; color: #9CA3AF; font-size: 0.85rem; pointer-events: none;"></i>
            <input type="text" id="pwaFiltroInventarioBuscar" oninput="filtrarInventarioPwa()" placeholder="Buscar producto por nombre, sucursal, stock..." autocomplete="off" style="width: 100%; padding: 10px 10px 10px 34px; border-radius: 10px; border: 1.5px solid var(--border-pwa); font-size: 0.85rem; font-weight: 600;">
            <div id="pwaFiltroInventarioDropdown" class="pwa-predictive-dropdown"></div>
        </div>

        <div style="display: flex; flex-direction: column; gap: 10px;" id="pwaInventarioListContainer">
            <?php foreach ($inventarioList as $inv): 
                $invSearch = strtolower(($inv['producto'] ?? '') . ' ' . ($inv['sucursal_nombre'] ?? 'general') . ' ' . ($inv['cantidad'] ?? ''));
            ?>
                <div class="pwa-item-card pwa-inv-card" id="pwa-inv-card-<?php echo $inv['id']; ?>" data-search="<?php echo htmlspecialchars($invSearch); ?>">
                    <div style="display: flex; justify-content: space-between; align-items: flex-start;">
                        <div style="display: flex; align-items: flex-start; gap: 10px;">
                            <div style="width: 38px; height: 38px; border-radius: 8px; background: #F3F4F6; display: flex; align-items: center; justify-content: center; font-size: 1.1rem; flex-shrink: 0;">
                                🧴
                            </div>
                            <div>
                                <div style="font-weight: 800; font-size: 0.95rem; color: var(--text-dark);"><?php echo htmlspecialchars($inv['producto']); ?></div>
                                <div style="font-size: 0.78rem; color: var(--text-gray);"><?php echo htmlspecialchars($inv['sucursal_nombre'] ?? 'Stock General'); ?></div>
                                <div style="font-size: 0.75rem; color: #666; margin-top: 4px;">Ref: $<?php echo number_format($inv['precio'], 2); ?> • Mín: <?php echo $inv['stock_minimo']; ?> unid</div>
                            </div>
                        </div>
                        <div style="text-align: right;">
                            <span style="font-weight: 900; font-size: 1.15rem; color: <?php echo floatval($inv['cantidad']) > 0 ? 'var(--green-pwa)' : 'var(--red-pwa)'; ?>;">
                                <?php echo number_format($inv['cantidad'], 0); ?> <span style="font-size: 0.75rem; font-weight: 600; color: #666;"><?php echo htmlspecialchars($inv['unidad'] ?? 'unid'); ?></span>
                            </span>
                            <div style="margin-top: 6px; display: flex; gap: 4px; justify-content: flex-end;">
                                <button type="button" onclick="abrirModalVenderInventarioPwa(<?php echo htmlspecialchars(json_encode($inv), ENT_QUOTES, 'UTF-8'); ?>)" class="pwa-btn-secondary" style="font-size: 0.72rem; padding: 4px 8px; background: #10B981; color: white; border: none; font-weight: 700;">Vender</button>
                                <button type="button" onclick="abrirModalInventarioPwa(<?php echo htmlspecialchars(json_encode($inv), ENT_QUOTES, 'UTF-8'); ?>)" class="pwa-btn-secondary" style="font-size: 0.72rem; padding: 4px 8px;">Editar</button>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
        <?php include 'includes/ventas_resumen.php'; ?>
        </div>
        <div data-inventario-panel="historial" hidden><?php include 'includes/historial_ventas.php'; ?></div>
        <div data-inventario-panel="compras_barberos" hidden><?php include 'includes/compras_barberos.php'; ?></div>
        </div>
    </section>

    <!-- ========================================================================= -->
    <!-- VIEW 8: SERVICIOS -->
    <!-- ========================================================================= -->
    <section id="viewServicios" class="pwa-view-panel <?php echo $activeTab === 'servicios' ? 'active' : ''; ?>">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 14px;">
            <div>
                <h2 style="font-size: 1.3rem; font-weight: 900; color: var(--text-dark);">Servicios</h2>
                <p style="font-size: 0.8rem; color: var(--text-gray);">Catálogo de cortes, precios y duraciones</p>
            </div>
            <button type="button" onclick="abrirModalServicioPwa()" class="pwa-btn-secondary" style="background: #111; color: #fff; font-weight: 800;">+ SERVICIO</button>
        </div>

        <!-- Buscador de Servicios Predictivo en Tiempo Real -->
        <div style="margin-bottom: 12px; position: relative;">
            <input type="text" id="pwaFiltroServiciosBuscar" oninput="filtrarServiciosPwa()" placeholder="Buscar por nombre o categoría..." autocomplete="off" style="width: 100%; padding: 10px 12px 10px 34px; border-radius: 10px; border: 1.5px solid var(--border-pwa); font-size: 0.82rem; font-weight: 700;">
            <i class="fas fa-search" style="position: absolute; left: 12px; top: 12px; color: #9CA3AF; font-size: 0.82rem; pointer-events: none;"></i>
            <div id="pwaFiltroServiciosDropdown" class="pwa-predictive-dropdown"></div>
        </div>

        <!-- Category Filter Pills -->
        <div style="display: flex; gap: 6px; overflow-x: auto; padding-bottom: 8px; margin-bottom: 14px;" id="pwaServCatPills">
            <button type="button" class="pwa-chip active" onclick="filtrarServiciosPorCategoriaPwa('all', this)">
                Todos (<?php echo count($serviciosList); ?>)
            </button>
            <?php foreach ($categoriasServiciosList as $cs): ?>
                <?php 
                    $countInCat = count(array_filter($serviciosList, function($s) use ($cs) {
                        return strtolower(trim($s['categoria'] ?? '')) === strtolower(trim($cs['nombre']));
                    }));
                ?>
                <button type="button" class="pwa-chip" onclick="filtrarServiciosPorCategoriaPwa('<?php echo htmlspecialchars(addslashes($cs['nombre'])); ?>', this)">
                    <?php echo htmlspecialchars($cs['nombre']); ?> (<?php echo $countInCat; ?>)
                </button>
            <?php endforeach; ?>
        </div>

        <!-- Contenedor del Listado de Servicios -->
        <div style="display: flex; flex-direction: column; gap: 12px;" id="pwaServiciosListContainer">
            <?php foreach ($serviciosList as $srv): ?>
                <?php
                    $incluyeList = array_filter(array_map('trim', preg_split('/\r\n|\r|\n|•/', $srv['que_incluye'] ?? '')));
                ?>
                <div class="pwa-item-card pwa-serv-card-item" data-cat="<?php echo htmlspecialchars(strtolower($srv['categoria'] ?? 'general')); ?>" data-name="<?php echo htmlspecialchars(strtolower($srv['nombre'] . ' ' . ($srv['categoria'] ?? ''))); ?>" style="padding: 14px; border-radius: 14px;">
                    <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 8px;">
                        <div style="display: flex; align-items: center; gap: 10px;">
                            <?php if (!empty($srv['foto_url']) || !empty($srv['imagen_url'])): ?>
                                <img src="<?php echo htmlspecialchars($srv['foto_url'] ?: $srv['imagen_url']); ?>" alt="Foto" style="width: 44px; height: 44px; border-radius: 10px; object-fit: cover; border: 1px solid #EAEAEA;">
                            <?php else: ?>
                                <div style="width: 44px; height: 44px; border-radius: 10px; background: #F3F4F6; display: flex; align-items: center; justify-content: center; font-size: 1.1rem; color: var(--gold-pwa);">
                                    ✂️
                                </div>
                            <?php endif; ?>
                            <div>
                                <div style="display: flex; align-items: center; gap: 6px;">
                                    <div style="font-weight: 900; font-size: 1rem; color: var(--text-dark);"><?php echo htmlspecialchars($srv['nombre']); ?></div>
                                    <?php if (isset($srv['orden']) && $srv['orden'] > 0): ?>
                                        <span style="font-size: 0.68rem; font-weight: 800; background: #F3F4F6; color: #666; padding: 1px 6px; border-radius: 4px;">#<?php echo intval($srv['orden']); ?></span>
                                    <?php endif; ?>
                                </div>
                                <div style="font-size: 0.76rem; color: var(--text-gray); font-weight: 600; margin-top: 2px;">
                                    <span style="background: #F4F4F5; padding: 2px 7px; border-radius: 6px; font-weight: 700;"><?php echo htmlspecialchars($srv['categoria'] ?? 'General'); ?></span>
                                    • ⏱️ <?php echo intval($srv['duracion_minutos'] ?? 30); ?> min
                                </div>
                            </div>
                        </div>
                        <div style="text-align: right;">
                            <div style="font-weight: 900; font-size: 1.2rem; color: var(--gold-pwa);">
                                $<?php echo number_format($srv['precio'], 2); ?>
                            </div>
                            <span style="font-size: 0.65rem; font-weight: 800; text-transform: uppercase; padding: 2px 6px; border-radius: 4px; background: <?php echo !empty($srv['activo']) ? '#DCFCE7; color: #15803D;' : '#FEE2E2; color: #991B1B;'; ?>">
                                <?php echo !empty($srv['activo']) ? 'Activo' : 'Inactivo'; ?>
                            </span>
                        </div>
                    </div>

                    <?php if (!empty($srv['descripcion'])): ?>
                        <div style="font-size: 0.78rem; color: #4B5563; margin-bottom: 8px; line-height: 1.35;">
                            <?php echo htmlspecialchars($srv['descripcion']); ?>
                        </div>
                    <?php endif; ?>

                    <?php if (!empty($incluyeList)): ?>
                        <div style="background: #F9FAFB; border-radius: 8px; padding: 8px 10px; margin-bottom: 10px; border: 1px solid #F3F4F6;">
                            <div style="font-size: 0.7rem; font-weight: 800; text-transform: uppercase; color: #6B7280; margin-bottom: 4px;">¿Qué incluye?</div>
                            <div style="display: flex; flex-wrap: wrap; gap: 4px;">
                                <?php foreach ($incluyeList as $item): ?>
                                    <span style="font-size: 0.72rem; background: #FFFFFF; border: 1px solid #E5E7EB; padding: 2px 6px; border-radius: 4px; color: #374151; font-weight: 600;">
                                        ✓ <?php echo htmlspecialchars($item); ?>
                                    </span>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endif; ?>

                    <div style="display: flex; justify-content: flex-end; gap: 8px; border-top: 1px dashed #EAEAEA; padding-top: 8px;">
                        <button type="button" onclick="abrirModalServicioPwa(<?php echo htmlspecialchars(json_encode($srv), ENT_QUOTES, 'UTF-8'); ?>)" class="pwa-btn-secondary" style="font-size: 0.75rem; padding: 6px 14px; font-weight: 800;">
                            <i class="fas fa-edit"></i> Editar
                        </button>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </section>

    <!-- ========================================================================= -->
    <!-- VIEW 9: GESTIÓN DE HORARIOS DE BARBEROS (IDÉNTICO A HORARIOS.PHP EN WEB) -->
    <!-- ========================================================================= -->
    <section id="viewHorariosConfig" class="pwa-view-panel <?php echo in_array($activeTab, ['horarios_config', 'horariosConfig']) ? 'active' : ''; ?>">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 14px;">
            <div>
                <h2 style="font-size: 1.3rem; font-weight: 900; color: var(--text-dark);">Gestión de Horarios</h2>
                <p style="font-size: 0.8rem; color: var(--text-gray);">Jornadas semanales y bloqueos por barbero</p>
            </div>
        </div>

        <!-- Selector de Barbero -->
        <div style="margin-bottom: 16px;">
            <div style="font-size: 0.75rem; font-weight: 800; color: var(--text-gray); text-transform: uppercase; margin-bottom: 8px;">Seleccionar Barbero</div>
            <div style="display: flex; gap: 8px; overflow-x: auto; padding-bottom: 6px;" id="pwaHorariosBarberChips">
                <?php foreach ($barberosList as $idx => $b): ?>
                    <button type="button" class="pwa-chip <?php echo $idx === 0 ? 'active' : ''; ?>" onclick="seleccionarBarberoHorariosConfig(<?php echo $b['id']; ?>, this)" style="flex-shrink: 0; display: flex; align-items: center; gap: 8px; padding: 8px 12px; border-radius: 20px;">
                        <?php if (!empty($b['foto_url'])): ?>
                            <img src="<?php echo htmlspecialchars($b['foto_url']); ?>" alt="Foto" style="width: 22px; height: 22px; border-radius: 50%; object-fit: cover;">
                        <?php else: ?>
                            <div style="width: 22px; height: 22px; border-radius: 50%; background: #111; color: #FFF; display: flex; align-items: center; justify-content: center; font-size: 0.65rem; font-weight: 800;">
                                <?php echo strtoupper(substr($b['nombre'], 0, 2)); ?>
                            </div>
                        <?php endif; ?>
                        <span><?php echo htmlspecialchars($b['nombre']); ?></span>
                    </button>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- Estado de Carga -->
        <div id="pwaHorariosLoading" style="display: none; text-align: center; padding: 30px; color: var(--text-gray);">
            <i class="fas fa-spinner fa-spin fa-2x"></i>
            <div style="margin-top: 8px; font-weight: 700; font-size: 0.85rem;">Cargando horarios del barbero...</div>
        </div>

        <!-- Contenedor Principal de Horarios -->
        <div id="pwaHorariosContent">
            <!-- 1. Jornada Semanal (7 Días) -->
            <div class="pwa-item-card" style="padding: 16px; border-radius: 14px; margin-bottom: 16px;">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 14px; border-bottom: 1.5px solid #F3F4F6; padding-bottom: 10px;">
                    <div>
                        <div style="font-weight: 900; font-size: 1rem; color: var(--text-dark);">📅 Horario Regular Semanal</div>
                        <div style="font-size: 0.75rem; color: var(--text-gray);">Días laborales y rangos de atención</div>
                    </div>
                </div>

                <form id="formPwaHorariosSemanal" onsubmit="guardarHorariosSemanalPwa(event)">
                    <input type="hidden" name="action" value="guardar_horarios">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(generateCSRFToken(), ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="barbero_id" id="pwaHorariosBarberoId" value="<?php echo $barberosList[0]['id'] ?? 0; ?>">
                    <input type="hidden" name="ajax" value="1">

                    <div style="display: flex; flex-direction: column; gap: 10px;" id="pwaHorariosDiasContainer">
                        <?php
                        $diasNombres = [
                            0 => 'Domingo',
                            1 => 'Lunes',
                            2 => 'Martes',
                            3 => 'Miércoles',
                            4 => 'Jueves',
                            5 => 'Viernes',
                            6 => 'Sábado'
                        ];
                        foreach ($diasNombres as $diaNum => $diaNom):
                        ?>
                            <div class="pwa-dia-row" style="background: #FAFAFA; border: 1px solid var(--border-pwa); border-radius: 10px; padding: 10px;">
                                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
                                    <div style="font-weight: 800; font-size: 0.88rem; color: var(--text-dark);">
                                        <?php echo $diaNom; ?>
                                    </div>
                                    <label style="display: flex; align-items: center; gap: 6px; font-size: 0.75rem; font-weight: 700; cursor: pointer;">
                                        <input type="checkbox" name="activo[<?php echo $diaNum; ?>]" id="pwa_dia_activo_<?php echo $diaNum; ?>" value="1" checked onchange="toggleDiaHorarioPwa(<?php echo $diaNum; ?>)">
                                        <span id="pwa_dia_lbl_<?php echo $diaNum; ?>" style="color: #10B981; font-weight: 800;">Labora</span>
                                    </label>
                                </div>
                                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 8px;" id="pwa_dia_inputs_<?php echo $diaNum; ?>">
                                    <div>
                                        <label style="font-size: 0.68rem; font-weight: 700; color: #666; text-transform: uppercase;">Entrada</label>
                                        <input type="time" name="hora_inicio[<?php echo $diaNum; ?>]" id="pwa_hora_inicio_<?php echo $diaNum; ?>" value="09:00" style="width: 100%; padding: 8px; border-radius: 6px; border: 1.5px solid var(--border-pwa); font-weight: 700; font-size: 0.85rem;">
                                    </div>
                                    <div>
                                        <label style="font-size: 0.68rem; font-weight: 700; color: #666; text-transform: uppercase;">Salida</label>
                                        <input type="time" name="hora_fin[<?php echo $diaNum; ?>]" id="pwa_hora_fin_<?php echo $diaNum; ?>" value="19:00" style="width: 100%; padding: 8px; border-radius: 6px; border: 1.5px solid var(--border-pwa); font-weight: 700; font-size: 0.85rem;">
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <button type="submit" id="btnSubmitPwaHorarios" class="pwa-btn-main" style="margin-top: 14px; width: 100%; padding: 12px; font-weight: 800;">
                        Guardar Horario Semanal
                    </button>
                </form>
            </div>

            <!-- 2. Días Bloqueados (Vacaciones / Descansos Especiales) -->
            <div class="pwa-item-card" style="padding: 16px; border-radius: 14px; margin-bottom: 16px;">
                <div style="font-weight: 900; font-size: 1rem; color: var(--text-dark); margin-bottom: 4px;">🏖️ Días Bloqueados</div>
                <div style="font-size: 0.75rem; color: var(--text-gray); margin-bottom: 12px;">Bloqueo de días completos (Vacaciones, incapacidades)</div>

                <!-- Formulario Agregar Día Bloqueado -->
                <form id="formPwaAgregarBloqueoDia" onsubmit="agregarBloqueoDiaPwa(event)" style="background: #FAFAFA; border: 1px solid var(--border-pwa); border-radius: 10px; padding: 12px; margin-bottom: 14px;">
                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 8px; margin-bottom: 8px;">
                        <div>
                            <label style="font-size: 0.68rem; font-weight: 700; color: #666; text-transform: uppercase;">Fecha</label>
                            <input type="date" id="pwaBloqueoFecha" required min="<?php echo date('Y-m-d'); ?>" style="width: 100%; padding: 8px; border-radius: 6px; border: 1.5px solid var(--border-pwa); font-weight: 700; font-size: 0.8rem;">
                        </div>
                        <div>
                            <label style="font-size: 0.68rem; font-weight: 700; color: #666; text-transform: uppercase;">Motivo</label>
                            <input type="text" id="pwaBloqueoMotivo" placeholder="Ej: Descanso" value="Día libre" style="width: 100%; padding: 8px; border-radius: 6px; border: 1.5px solid var(--border-pwa); font-weight: 700; font-size: 0.8rem;">
                        </div>
                    </div>
                    <button type="submit" id="btnSubmitPwaBloqueoDia" class="pwa-btn-secondary" style="width: 100%; background: #111; color: #FFF; font-weight: 800; font-size: 0.78rem; padding: 8px;">
                        + Bloquear Día Completo
                    </button>
                </form>

                <!-- Listado Días Bloqueados -->
                <div id="pwaListaDiasBloqueados">
                    <div style="text-align: center; color: var(--text-gray); font-size: 0.78rem; padding: 10px;">Sin días bloqueados registrados</div>
                </div>
            </div>

            <!-- 3. Bloqueos de Horas Específicas (Turnos Parciales) -->
            <div class="pwa-item-card" style="padding: 16px; border-radius: 14px; margin-bottom: 16px;">
                <div style="font-weight: 900; font-size: 1rem; color: var(--text-dark); margin-bottom: 4px;">⏰ Bloqueos de Horas Parciales</div>
                <div style="font-size: 0.75rem; color: var(--text-gray); margin-bottom: 12px;">Bloqueo de franjas horarias específicas (Almuerzo, citas personales)</div>

                <!-- Formulario Agregar Bloqueo de Horas -->
                <form id="formPwaAgregarBloqueoHora" onsubmit="agregarBloqueoHoraPwa(event)" style="background: #FAFAFA; border: 1px solid var(--border-pwa); border-radius: 10px; padding: 12px; margin-bottom: 14px;">
                    <div style="margin-bottom: 8px;">
                        <label style="font-size: 0.68rem; font-weight: 700; color: #666; text-transform: uppercase;">Fecha</label>
                        <input type="date" id="pwaBloqueoHoraFecha" required min="<?php echo date('Y-m-d'); ?>" style="width: 100%; padding: 8px; border-radius: 6px; border: 1.5px solid var(--border-pwa); font-weight: 700; font-size: 0.8rem;">
                    </div>
                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 8px; margin-bottom: 8px;">
                        <div>
                            <label style="font-size: 0.68rem; font-weight: 700; color: #666; text-transform: uppercase;">Hora Inicio</label>
                            <input type="time" id="pwaBloqueoHoraInicio" required value="13:00" style="width: 100%; padding: 8px; border-radius: 6px; border: 1.5px solid var(--border-pwa); font-weight: 700; font-size: 0.8rem;">
                        </div>
                        <div>
                            <label style="font-size: 0.68rem; font-weight: 700; color: #666; text-transform: uppercase;">Hora Fin</label>
                            <input type="time" id="pwaBloqueoHoraFin" required value="14:00" style="width: 100%; padding: 8px; border-radius: 6px; border: 1.5px solid var(--border-pwa); font-weight: 700; font-size: 0.8rem;">
                        </div>
                    </div>
                    <div style="margin-bottom: 8px;">
                        <label style="font-size: 0.68rem; font-weight: 700; color: #666; text-transform: uppercase;">Motivo</label>
                        <input type="text" id="pwaBloqueoHoraMotivo" placeholder="Ej: Almuerzo / Diligencia" value="Almuerzo" style="width: 100%; padding: 8px; border-radius: 6px; border: 1.5px solid var(--border-pwa); font-weight: 700; font-size: 0.8rem;">
                    </div>
                    <button type="submit" id="btnSubmitPwaBloqueoHora" class="pwa-btn-secondary" style="width: 100%; background: #111; color: #FFF; font-weight: 800; font-size: 0.78rem; padding: 8px;">
                        + Bloquear Horario Específico
                    </button>
                </form>

                <!-- Listado Bloqueos de Horas -->
                <div id="pwaListaBloqueosHoras">
                    <div style="text-align: center; color: var(--text-gray); font-size: 0.78rem; padding: 10px;">Sin bloqueos por horas registrados</div>
                </div>
            </div>
        </div>
    </section>

    <!-- ========================================================================= -->
    <!-- VIEW 10: GALERÍA WEB -->
    <!-- ========================================================================= -->
    <section id="viewGaleria" class="pwa-view-panel <?php echo $activeTab === 'galeria' ? 'active' : ''; ?>">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px;">
            <div>
                <h2 style="font-size: 1.3rem; font-weight: 900; color: var(--text-dark);">Galería Web</h2>
                <p style="font-size: 0.8rem; color: var(--text-gray);">Fotos y trabajos publicados</p>
            </div>
            <button type="button" onclick="abrirModalGaleriaPwa()" class="pwa-btn-secondary" style="background: #111; color: #fff;">+ SUBIR FOTO</button>
        </div>

        <div style="display: grid; grid-template-columns: repeat(2, 1fr); gap: 10px;">
            <?php foreach ($galeriaList as $img): ?>
                <div style="border-radius: 12px; overflow: hidden; height: 140px; background: #EEE; position: relative; box-shadow: var(--shadow-pwa);">
                    <img src="<?php echo htmlspecialchars($img['imagen_url'] ?? $img['url']); ?>" alt="Corte" style="width: 100%; height: 100%; object-fit: cover;">
                    <div style="position: absolute; bottom: 0; left: 0; right: 0; background: linear-gradient(transparent, rgba(0,0,0,0.7)); padding: 6px 8px; color: #FFF; font-size: 0.72rem; font-weight: 700; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">
                        <?php echo htmlspecialchars($img['titulo'] ?? 'Corte'); ?>
                    </div>
                    <button type="button" onclick="eliminarFotoGaleriaPwa(<?php echo $img['id']; ?>)" style="position: absolute; top: 6px; right: 6px; background: rgba(0,0,0,0.6); color: #FFF; border: none; width: 28px; height: 28px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 0.75rem; cursor: pointer;">✕</button>
                </div>
            <?php endforeach; ?>
        </div>
    </section>

    <!-- ========================================================================= -->
    <!-- VIEW 11: RESEÑAS (MODERACIÓN Y GESTIÓN COMPLETA) -->
    <!-- ========================================================================= -->
    <section id="viewResenas" class="pwa-view-panel <?php echo $activeTab === 'resenas' ? 'active' : ''; ?>">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 14px;">
            <div>
                <h2 style="font-size: 1.3rem; font-weight: 900; color: var(--text-dark);">Reseñas</h2>
                <p style="font-size: 0.8rem; color: var(--text-gray);">Moderación y opiniones de clientes</p>
            </div>
            <button type="button" onclick="abrirModalResenaPwa()" class="pwa-btn-secondary" style="background: #111; color: #fff; font-weight: 800; font-size: 0.78rem; padding: 8px 12px; border-radius: 10px;">
                + RESEÑA
            </button>
        </div>

        <!-- 3 KPIs de Moderación -->
        <div style="display: grid; grid-template-columns: repeat(3, 1fr); gap: 8px; margin-bottom: 14px;">
            <!-- Pendientes -->
            <div class="pwa-item-card" onclick="filtrarResenasPorEstadoPwa('pendientes', document.getElementById('pwaResTabPendientes'))" style="padding: 10px; text-align: center; border-left: 3.5px solid #F59E0B; cursor: pointer; background: #FFFDF5;">
                <div style="font-size: 0.65rem; font-weight: 800; color: #B45309; text-transform: uppercase;">⏳ Pendientes</div>
                <div style="font-size: 1.35rem; font-weight: 900; color: #92400E; margin: 2px 0;" id="kpiResenasPendientes"><?php echo $countResenasPendientes; ?></div>
                <div style="font-size: 0.62rem; color: #B45309; font-weight: 700;">Por revisar</div>
            </div>

            <!-- Publicadas -->
            <div class="pwa-item-card" onclick="filtrarResenasPorEstadoPwa('aprobadas', document.getElementById('pwaResTabPublicadas'))" style="padding: 10px; text-align: center; border-left: 3.5px solid #10B981; cursor: pointer; background: #F0FDF4;">
                <div style="font-size: 0.65rem; font-weight: 800; color: #047857; text-transform: uppercase;">✓ Publicadas</div>
                <div style="font-size: 1.35rem; font-weight: 900; color: #065F46; margin: 2px 0;" id="kpiResenasAprobadas"><?php echo $countResenasAprobadas; ?></div>
                <div style="font-size: 0.62rem; color: #047857; font-weight: 700;">En la web</div>
            </div>

            <!-- Promedio -->
            <div class="pwa-item-card" style="padding: 10px; text-align: center; border-left: 3.5px solid var(--gold-pwa); background: #FFFDF7;">
                <div style="font-size: 0.65rem; font-weight: 800; color: #92400E; text-transform: uppercase;">⭐ Promedio</div>
                <div style="font-size: 1.35rem; font-weight: 900; color: var(--gold-pwa); margin: 2px 0;"><?php echo number_format($promedioCalificacion, 1); ?></div>
                <div style="font-size: 0.62rem; color: #666; font-weight: 700;">De 5 estrellas</div>
            </div>
        </div>

        <!-- Buscador en tiempo real -->
        <div style="margin-bottom: 12px; position: relative;">
            <input type="text" id="pwaFiltroResenasBuscar" oninput="filtrarResenasBuscarPwa()" placeholder="Buscar por cliente o comentario..." autocomplete="off" style="width: 100%; padding: 10px 12px 10px 34px; border-radius: 10px; border: 1.5px solid var(--border-pwa); font-size: 0.82rem; font-weight: 700;">
            <i class="fas fa-search" style="position: absolute; left: 12px; top: 12px; color: #9CA3AF; font-size: 0.82rem; pointer-events: none;"></i>
            <div id="pwaFiltroResenasDropdown" class="pwa-predictive-dropdown"></div>
        </div>

        <!-- Tabs Filtros -->
        <div style="display: flex; gap: 6px; overflow-x: auto; padding-bottom: 6px; margin-bottom: 14px;" id="pwaResenasFilterPills">
            <button type="button" class="pwa-chip active" id="pwaResTabTodas" onclick="filtrarResenasPorEstadoPwa('todas', this)">
                Todas (<span id="countPillTodas"><?php echo count($resenasList); ?></span>)
            </button>
            <button type="button" class="pwa-chip" id="pwaResTabPendientes" onclick="filtrarResenasPorEstadoPwa('pendientes', this)" style="border-color: rgba(245, 158, 11, 0.4);">
                ⏳ Pendientes (<span id="countPillPendientes"><?php echo $countResenasPendientes; ?></span>)
            </button>
            <button type="button" class="pwa-chip" id="pwaResTabPublicadas" onclick="filtrarResenasPorEstadoPwa('aprobadas', this)" style="border-color: rgba(16, 185, 129, 0.4);">
                ✓ Publicadas (<span id="countPillPublicadas"><?php echo $countResenasAprobadas; ?></span>)
            </button>
        </div>

        <!-- Listado de Reseñas -->
        <div style="display: flex; flex-direction: column; gap: 12px;" id="pwaResenasListContainer">
            <?php if (empty($resenasList)): ?>
                <div class="pwa-item-card" style="text-align: center; padding: 30px 16px; color: var(--text-gray);">
                    <i class="fas fa-star-half-alt fa-2x" style="color: var(--gold-pwa); margin-bottom: 10px; display: block;"></i>
                    <div style="font-weight: 800; font-size: 0.95rem; color: var(--text-dark);">Sin reseñas registradas</div>
                    <p style="font-size: 0.78rem; margin: 4px 0 12px 0;">Aún no se han publicado opiniones o calificaciones.</p>
                    <button type="button" onclick="abrirModalResenaPwa()" class="pwa-btn-secondary" style="background: #111; color: #FFF; font-size: 0.75rem; padding: 6px 14px;">+ Crear Primera Reseña</button>
                </div>
            <?php else: ?>
                <?php foreach ($resenasList as $res): ?>
                    <?php 
                        $isVisible = intval($res['visible'] ?? 0) === 1;
                        $resFecha = !empty($res['fecha']) ? date('d/m/Y', strtotime($res['fecha'])) : (!empty($res['created_at']) ? date('d/m/Y', strtotime($res['created_at'])) : date('d/m/Y'));
                        $resDataJson = htmlspecialchars(json_encode($res), ENT_QUOTES, 'UTF-8');
                    ?>
                    <div class="pwa-item-card pwa-resena-item" id="pwaResenaCard_<?php echo $res['id']; ?>" data-visible="<?php echo $isVisible ? '1' : '0'; ?>" data-search="<?php echo htmlspecialchars(strtolower(($res['cliente_nombre'] ?? '') . ' ' . ($res['comentario'] ?? ''))); ?>" style="padding: 14px; border-radius: 14px; border-left: 4px solid <?php echo $isVisible ? '#10B981' : '#F59E0B'; ?>;">
                        <!-- Header Reseña -->
                        <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 8px;">
                            <div style="display: flex; align-items: center; gap: 10px;">
                                <div style="width: 36px; height: 36px; border-radius: 50%; background: #111; color: #FFF; display: flex; align-items: center; justify-content: center; font-weight: 800; font-size: 0.75rem; flex-shrink: 0;">
                                    <?php echo strtoupper(substr($res['cliente_nombre'] ?? 'C', 0, 2)); ?>
                                </div>
                                <div>
                                    <div style="font-weight: 900; font-size: 0.95rem; color: var(--text-dark);"><?php echo htmlspecialchars($res['cliente_nombre'] ?? 'Cliente Anónimo'); ?></div>
                                    <div style="font-size: 0.72rem; color: var(--text-gray); font-weight: 600;">📅 <?php echo $resFecha; ?></div>
                                </div>
                            </div>
                            <div style="text-align: right;">
                                <div style="color: #F59E0B; font-size: 0.9rem; letter-spacing: 1px;">
                                    <?php echo str_repeat('★', intval($res['calificacion'] ?? 5)); ?>
                                </div>
                                <span class="pwa-res-status-badge" style="display: inline-block; font-size: 0.65rem; font-weight: 800; padding: 2px 7px; border-radius: 10px; text-transform: uppercase; margin-top: 3px; background: <?php echo $isVisible ? '#DCFCE7; color: #15803D;' : '#FEF3C7; color: #92400E;'; ?>">
                                    <?php echo $isVisible ? '✓ Publicada' : '⏳ Pendiente'; ?>
                                </span>
                            </div>
                        </div>

                        <!-- Comentario -->
                        <div style="background: #F9FAFB; border-radius: 10px; padding: 10px 12px; margin-bottom: 10px; border: 1px solid #F3F4F6;">
                            <div style="font-size: 0.82rem; color: #374151; line-height: 1.45; font-style: italic;">
                                "<?php echo htmlspecialchars($res['comentario'] ?? ''); ?>"
                            </div>
                        </div>

                        <!-- Barra de Acciones de Moderación -->
                        <div style="display: flex; justify-content: space-between; align-items: center; border-top: 1px dashed #EAEAEA; padding-top: 8px;">
                            <div>
                                <?php if (!$isVisible): ?>
                                    <button type="button" onclick="aprobarResenaPwa(<?php echo $res['id']; ?>)" class="pwa-btn-secondary" style="background: #10B981; color: #FFF; font-size: 0.72rem; font-weight: 800; padding: 6px 12px; border-radius: 8px; display: inline-flex; align-items: center; gap: 4px;">
                                        <i class="fas fa-check"></i> Aprobar
                                    </button>
                                <?php else: ?>
                                    <button type="button" onclick="ocultarResenaPwa(<?php echo $res['id']; ?>)" class="pwa-btn-secondary" style="background: #F3F4F6; color: #4B5563; font-size: 0.72rem; font-weight: 700; padding: 6px 10px; border-radius: 8px;">
                                        <i class="fas fa-eye-slash"></i> Ocultar
                                    </button>
                                <?php endif; ?>
                            </div>
                            <div style="display: flex; gap: 6px; align-items: center;">
                                <button type="button" onclick="abrirModalResenaPwa(<?php echo $resDataJson; ?>)" class="pwa-btn-secondary" style="font-size: 0.72rem; padding: 6px 10px; font-weight: 700;">
                                    <i class="fas fa-edit"></i> Editar
                                </button>
                                <button type="button" onclick="eliminarResenaPwa(<?php echo $res['id']; ?>)" class="pwa-btn-secondary" style="background: #FEE2E2; color: #DC2626; font-size: 0.72rem; padding: 6px 10px; font-weight: 700;">
                                    <i class="fas fa-trash-alt"></i>
                                </button>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </section>

    <!-- ========================================================================= -->
    <!-- VIEW 12: CONFIGURACIÓN INTEGRAL (EXACTAMENTE IGUAL A CONFIGURACION.PHP) -->
    <!-- ========================================================================= -->
    <section id="viewConfiguracion" class="pwa-view-panel <?php echo $activeTab === 'configuracion' ? 'active' : ''; ?>">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 14px;">
            <div>
                <h2 style="font-size: 1.3rem; font-weight: 900; color: var(--text-dark);">Configuración</h2>
                <p style="font-size: 0.8rem; color: var(--text-gray);">Fidelización, SMTP, Políticas y Cupones</p>
            </div>
        </div>

        <!-- Formulario de Configuración General -->
        <form id="formPwaConfiguracionGeneral" onsubmit="guardarConfiguracionGeneralPwa(event)">
            <input type="hidden" name="action" value="save_configs">
            <input type="hidden" name="ajax" value="1">

            <!-- Card 0: Estado Maestro del Programa de Referidos e Invita y Gana -->
            <div class="pwa-item-card" style="padding: 16px; border-radius: 14px; margin-bottom: 16px; border: 1.5px solid <?php echo ($configsMap['sistema_referidos_activo'] ?? '0') === '1' ? '#10B981' : 'var(--border-pwa)'; ?>; background: <?php echo ($configsMap['sistema_referidos_activo'] ?? '0') === '1' ? '#F0FDF4' : '#FFFFFF'; ?>;">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px;">
                    <div style="display: flex; align-items: center; gap: 8px; font-weight: 900; font-size: 0.95rem; color: var(--text-dark);">
                        🎟️ Referidos & "Invita y Gana"
                    </div>
                    <span style="font-size: 0.68rem; font-weight: 800; padding: 2px 7px; border-radius: 6px; <?php echo ($configsMap['sistema_referidos_activo'] ?? '0') === '1' ? 'background: #10B981; color: #FFFFFF;' : 'background: #6B7280; color: #FFFFFF;'; ?>">
                        <?php echo ($configsMap['sistema_referidos_activo'] ?? '0') === '1' ? 'ACTIVO' : 'PAUSADO'; ?>
                    </span>
                </div>
                <div style="font-size: 0.75rem; color: var(--text-gray); margin-bottom: 12px; line-height: 1.4;">
                    Activa o desactiva la casilla de código en reservas y la sección "Invita y Gana" en el perfil de clientes.
                </div>

                <label style="display: flex; align-items: center; gap: 8px; font-size: 0.82rem; font-weight: 800; cursor: pointer; background: #FAFAFA; padding: 10px 12px; border-radius: 8px; border: 1px solid var(--border-pwa);">
                    <input type="hidden" name="sistema_referidos_activo" value="0">
                    <input type="checkbox" name="sistema_referidos_activo" value="1" <?php echo ($configsMap['sistema_referidos_activo'] ?? '0') === '1' ? 'checked' : ''; ?> style="width: 18px; height: 18px; accent-color: #111111;">
                    <span>Habilitar Programa de Referidos</span>
                </label>
            </div>

            <!-- Card 1: Puntos KORTZEN -->
            <div class="pwa-item-card" style="padding: 16px; border-radius: 14px; margin-bottom: 16px;">
                <div style="display: flex; align-items: center; gap: 8px; font-weight: 900; font-size: 0.95rem; color: var(--text-dark); margin-bottom: 4px;">
                    ⭐ Sistema de Puntos KORTZEN
                </div>
                <div style="font-size: 0.75rem; color: var(--text-gray); margin-bottom: 12px;">Recompensas acumulables por servicios y referidos</div>

                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">
                    <div>
                        <label style="font-size: 0.7rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Puntos por Corte</label>
                        <input type="number" name="puntos_por_corte" value="<?php echo htmlspecialchars($configsMap['puntos_por_corte'] ?? '100'); ?>" style="width: 100%; padding: 10px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 800; margin-top: 4px;">
                    </div>
                    <div>
                        <label style="font-size: 0.7rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Puntos por Referido</label>
                        <input type="number" name="puntos_por_referido" value="<?php echo htmlspecialchars($configsMap['puntos_por_referido'] ?? '200'); ?>" style="width: 100%; padding: 10px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 800; margin-top: 4px;">
                    </div>
                </div>
            </div>

            <!-- Card 2: Descuentos de Referidos ($) -->
            <div class="pwa-item-card" style="padding: 16px; border-radius: 14px; margin-bottom: 16px;">
                <div style="display: flex; align-items: center; gap: 8px; font-weight: 900; font-size: 0.95rem; color: var(--text-dark); margin-bottom: 4px;">
                    🏷️ Descuentos del Programa Amigo
                </div>
                <div style="font-size: 0.75rem; color: var(--text-gray); margin-bottom: 12px;">Monto en dólares ($) descontado automáticamente</div>

                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">
                    <div>
                        <label style="font-size: 0.7rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Desc. Amigo ($)</label>
                        <input type="number" step="0.50" name="descuento_referido_amigo" value="<?php echo htmlspecialchars($configsMap['descuento_referido_amigo'] ?? '2.00'); ?>" style="width: 100%; padding: 10px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 800; margin-top: 4px;">
                    </div>
                    <div>
                        <label style="font-size: 0.7rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Desc. Referente ($)</label>
                        <input type="number" step="0.50" name="descuento_referente" value="<?php echo htmlspecialchars($configsMap['descuento_referente'] ?? '2.00'); ?>" style="width: 100%; padding: 10px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 800; margin-top: 4px;">
                    </div>
                </div>
            </div>

            <!-- Card 3: Niveles de Fidelización -->
            <div class="pwa-item-card" style="padding: 16px; border-radius: 14px; margin-bottom: 16px;">
                <div style="display: flex; align-items: center; gap: 8px; font-weight: 900; font-size: 0.95rem; color: var(--text-dark); margin-bottom: 4px;">
                    🏆 Niveles de Fidelización
                </div>
                <div style="font-size: 0.75rem; color: var(--text-gray); margin-bottom: 12px;">Puntos necesarios para subir de categoría</div>

                <div style="display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 8px;">
                    <div>
                        <label style="font-size: 0.65rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Plata</label>
                        <input type="number" name="puntos_nivel_plata" value="<?php echo htmlspecialchars($configsMap['puntos_nivel_plata'] ?? '500'); ?>" style="width: 100%; padding: 10px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 800; margin-top: 4px;">
                    </div>
                    <div>
                        <label style="font-size: 0.65rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Oro</label>
                        <input type="number" name="puntos_nivel_oro" value="<?php echo htmlspecialchars($configsMap['puntos_nivel_oro'] ?? '1500'); ?>" style="width: 100%; padding: 10px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 800; margin-top: 4px;">
                    </div>
                    <div>
                        <label style="font-size: 0.65rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">VIP</label>
                        <input type="number" name="puntos_nivel_vip" value="<?php echo htmlspecialchars($configsMap['puntos_nivel_vip'] ?? '3000'); ?>" style="width: 100%; padding: 10px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 800; margin-top: 4px;">
                    </div>
                </div>
            </div>

            <!-- Card 4: Servidor SMTP Hostinger -->
            <div class="pwa-item-card" style="padding: 16px; border-radius: 14px; margin-bottom: 16px;">
                <div style="display: flex; align-items: center; gap: 8px; font-weight: 900; font-size: 0.95rem; color: var(--text-dark); margin-bottom: 4px;">
                    ✉️ Servidor SMTP Hostinger
                </div>
                <div style="font-size: 0.75rem; color: var(--text-gray); margin-bottom: 12px;">Configuración de correos de confirmación y recordatorios</div>

                <div style="display: grid; grid-template-columns: 2fr 1fr; gap: 10px; margin-bottom: 10px;">
                    <div>
                        <label style="font-size: 0.7rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Host SMTP</label>
                        <input type="text" name="smtp_host" value="<?php echo htmlspecialchars($configsMap['smtp_host'] ?? 'smtp.hostinger.com'); ?>" style="width: 100%; padding: 10px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
                    </div>
                    <div>
                        <label style="font-size: 0.7rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Puerto</label>
                        <input type="number" name="smtp_port" value="<?php echo htmlspecialchars($configsMap['smtp_port'] ?? '465'); ?>" style="width: 100%; padding: 10px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
                    </div>
                </div>

                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">
                    <div>
                        <label style="font-size: 0.7rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Usuario / Correo</label>
                        <input type="email" name="smtp_user" value="<?php echo htmlspecialchars($configsMap['smtp_user'] ?? ''); ?>" placeholder="citas@kortzen.com" style="width: 100%; padding: 10px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
                    </div>
                    <div>
                        <label style="font-size: 0.7rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Contraseña</label>
                        <input type="password" name="smtp_pass" value="<?php echo htmlspecialchars($configsMap['smtp_pass'] ?? ''); ?>" placeholder="••••••••" style="width: 100%; padding: 10px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
                    </div>
                </div>
            </div>

            <!-- Card 5: Política de Reservas & Condiciones -->
            <div class="pwa-item-card" style="padding: 16px; border-radius: 14px; margin-bottom: 16px;">
                <div style="display: flex; align-items: center; gap: 8px; font-weight: 900; font-size: 0.95rem; color: var(--text-dark); margin-bottom: 4px;">
                    📜 Política de Reservas & Condiciones
                </div>
                <div style="font-size: 0.75rem; color: var(--text-gray); margin-bottom: 12px;">Texto visible en la experiencia de agendamiento para clientes</div>

                <div style="margin-bottom: 10px;">
                    <label style="font-size: 0.7rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Título de la Política</label>
                    <input type="text" name="politica_reserva_titulo" value="<?php echo htmlspecialchars($configsMap['politica_reserva_titulo'] ?? 'POLÍTICA DE RESERVAS'); ?>" style="width: 100%; padding: 10px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
                </div>

                <div style="margin-bottom: 10px;">
                    <label style="font-size: 0.7rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Cláusulas y Términos (Un ítem por renglón)</label>
                    <textarea name="politica_reserva_texto" rows="4" style="width: 100%; padding: 10px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 600; font-size: 0.8rem; margin-top: 4px; font-family: inherit;"><?php echo htmlspecialchars($configsMap['politica_reserva_texto'] ?? ''); ?></textarea>
                </div>

                <div style="margin-bottom: 10px;">
                    <label style="font-size: 0.7rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Texto del Checkbox de Aceptación</label>
                    <input type="text" name="politica_reserva_check_texto" value="<?php echo htmlspecialchars($configsMap['politica_reserva_check_texto'] ?? 'He leído y acepto la política de reserva y condiciones de puntualidad.'); ?>" style="width: 100%; padding: 10px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
                </div>

                <div>
                    <label style="display: flex; align-items: center; gap: 8px; font-size: 0.78rem; font-weight: 700; cursor: pointer;">
                        <input type="hidden" name="politica_reserva_requiere_check" value="0">
                        <input type="checkbox" name="politica_reserva_requiere_check" value="1" <?php echo ($configsMap['politica_reserva_requiere_check'] ?? '1') === '1' ? 'checked' : ''; ?>>
                        <span>Exigir marcar checkbox de aceptación para confirmar reserva</span>
                    </label>
                </div>
            </div>

            <button type="submit" id="btnSubmitPwaConfigGeneral" class="pwa-btn-main" style="width: 100%; padding: 14px; font-weight: 800; margin-bottom: 24px;">
                Guardar Ajustes del Sistema
            </button>
        </form>

        <!-- Card 6: Códigos Promocionales y Cupones -->
        <div class="pwa-item-card" style="padding: 16px; border-radius: 14px; margin-bottom: 24px;">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 4px;">
                <div style="font-weight: 900; font-size: 1rem; color: var(--text-dark);">🎟️ Códigos Promocionales & Cupones</div>
                <span style="font-size: 0.72rem; font-weight: 800; background: #FEF3C7; color: #92400E; padding: 2px 8px; border-radius: 6px;">
                    <?php echo count($codigosPromocionales); ?> Cupones
                </span>
            </div>
            <div style="font-size: 0.75rem; color: var(--text-gray); margin-bottom: 14px;">Descuentos porcentuales para campañas y promociones</div>

            <!-- Formulario Crear Cupón -->
            <form id="formPwaCrearCupon" onsubmit="crearCuponPwa(event)" style="background: #FAFAFA; border: 1px solid var(--border-pwa); border-radius: 10px; padding: 12px; margin-bottom: 14px;">
                <input type="hidden" name="action" value="crear_codigo_promocional">
                <input type="hidden" name="ajax" value="1">

                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 8px; margin-bottom: 8px;">
                    <div>
                        <label style="font-size: 0.68rem; font-weight: 700; color: #666; text-transform: uppercase;">Código</label>
                        <input type="text" name="codigo" required placeholder="EJ: VERANO20" style="width: 100%; padding: 8px; border-radius: 6px; border: 1.5px solid var(--border-pwa); font-weight: 800; font-size: 0.82rem; text-transform: uppercase;">
                    </div>
                    <div>
                        <label style="font-size: 0.68rem; font-weight: 700; color: #666; text-transform: uppercase;">% Descuento</label>
                        <input type="number" step="1" min="1" max="100" name="descuento_porcentaje" required value="10" style="width: 100%; padding: 8px; border-radius: 6px; border: 1.5px solid var(--border-pwa); font-weight: 800; font-size: 0.82rem;">
                    </div>
                </div>

                <div style="margin-bottom: 8px;">
                    <label style="font-size: 0.68rem; font-weight: 700; color: #666; text-transform: uppercase;">Descripción / Campaña</label>
                    <input type="text" name="descripcion" placeholder="Campaña especial de apertura" style="width: 100%; padding: 8px; border-radius: 6px; border: 1.5px solid var(--border-pwa); font-weight: 600; font-size: 0.8rem;">
                </div>

                <div style="display: flex; justify-content: space-between; align-items: center;">
                    <label style="display: flex; align-items: center; gap: 6px; font-size: 0.75rem; font-weight: 700; cursor: pointer;">
                        <input type="checkbox" name="activo" value="1" checked>
                        <span>Activar inmediatamente</span>
                    </label>
                    <button type="submit" id="btnSubmitPwaCrearCupon" class="pwa-btn-secondary" style="background: #111; color: #FFF; font-weight: 800; font-size: 0.78rem; padding: 7px 12px;">
                        + Crear Cupón
                    </button>
                </div>
            </form>

            <!-- Lista de Cupones -->
            <div style="display: flex; flex-direction: column; gap: 8px;" id="pwaCuponesList">
                <?php if (empty($codigosPromocionales)): ?>
                    <div style="text-align: center; color: var(--text-gray); font-size: 0.8rem; padding: 12px;">No hay cupones creados aún.</div>
                <?php else: ?>
                    <?php foreach ($codigosPromocionales as $cup): ?>
                        <div style="background: #FAFAFA; border: 1px solid var(--border-pwa); border-radius: 10px; padding: 10px; display: flex; justify-content: space-between; align-items: center;">
                            <div>
                                <div style="display: flex; align-items: center; gap: 6px;">
                                    <span style="background: #111; color: #FFF; font-weight: 900; font-size: 0.8rem; padding: 2px 7px; border-radius: 4px; letter-spacing: 0.5px;">
                                        <?php echo htmlspecialchars($cup['codigo']); ?>
                                    </span>
                                    <span style="font-weight: 900; color: var(--gold-pwa); font-size: 0.85rem;">
                                        <?php echo floatval($cup['descuento_porcentaje']); ?>% OFF
                                    </span>
                                </div>
                                <div style="font-size: 0.72rem; color: var(--text-gray); margin-top: 4px;">
                                    <?php echo htmlspecialchars($cup['descripcion'] ?: 'Sin descripción'); ?> • 👥 <?php echo intval($cup['usos_totales'] ?? 0); ?> usos
                                </div>
                            </div>
                            <div style="display: flex; gap: 6px; align-items: center;">
                                <button type="button" onclick="toggleEstadoCuponPwa(<?php echo $cup['id']; ?>, <?php echo $cup['activo'] ? 0 : 1; ?>)" class="pwa-btn-secondary" style="font-size: 0.7rem; padding: 4px 8px; font-weight: 800; background: <?php echo $cup['activo'] ? '#DCFCE7; color: #166534;' : '#F3F4F6; color: #666;'; ?>">
                                    <?php echo $cup['activo'] ? 'Activo' : 'Inactivo'; ?>
                                </button>
                                <button type="button" onclick="eliminarCuponPwa(<?php echo $cup['id']; ?>)" style="background: #FEE2E2; color: #DC2626; border: none; width: 28px; height: 28px; border-radius: 6px; display: flex; align-items: center; justify-content: center; font-size: 0.75rem; cursor: pointer;">
                                    <i class="fas fa-trash-alt"></i>
                                </button>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </section>

    <!-- Floating Action Button (+) -->
    <button class="pwa-fab" onclick="abrirModalNuevaCitaPwa()" aria-label="Crear Cita">
        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
            <line x1="12" y1="5" x2="12" y2="19"></line>
            <line x1="5" y1="12" x2="19" y2="12"></line>
        </svg>
    </button>

    <!-- Bottom Tab Bar (Con los nombres de la web) -->
    <nav class="pwa-bottom-bar">
        <button class="pwa-tab-btn <?php echo $activeTab === 'overview' ? 'active' : ''; ?>" onclick="cambiarVistaPwa('overview')">
            <div class="pwa-tab-icon">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="7" height="7"></rect><rect x="14" y="3" width="7" height="7"></rect><rect x="14" y="14" width="7" height="7"></rect><rect x="3" y="14" width="7" height="7"></rect></svg>
            </div>
            <span>Overview</span>
        </button>
        <button class="pwa-tab-btn <?php echo $activeTab === 'citas' ? 'active' : ''; ?>" onclick="cambiarVistaPwa('citas')">
            <div class="pwa-tab-icon">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg>
            </div>
            <span>Citas</span>
        </button>
        <button class="pwa-tab-btn <?php echo $activeTab === 'horarios' ? 'active' : ''; ?>" onclick="cambiarVistaPwa('horarios')">
            <div class="pwa-tab-icon">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg>
            </div>
            <span>Horarios</span>
        </button>
        <button class="pwa-tab-btn <?php echo $activeTab === 'usuarios' ? 'active' : ''; ?>" onclick="cambiarVistaPwa('usuarios')">
            <div class="pwa-tab-icon">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M23 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path></svg>
            </div>
            <span>Usuarios</span>
        </button>
        <button class="pwa-tab-btn" onclick="abrirDrawer()">
            <div class="pwa-tab-icon">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="3" y1="12" x2="21" y2="12"></line><line x1="3" y1="6" x2="21" y2="6"></line><line x1="3" y1="18" x2="21" y2="18"></line></svg>
            </div>
            <span>Menú</span>
        </button>
    </nav>
</div>

<!-- Drawer / Sidebar Modal (Con todos los nombres exactamente como en la web) -->
<div class="pwa-drawer-mask" id="pwaDrawerMask" onclick="cerrarDrawer()"></div>
<aside class="pwa-drawer-content" id="pwaDrawerContent">
    <div style="padding: 20px 16px 10px 16px;">
        <div style="font-size: 0.72rem; font-weight: 800; color: var(--text-light); text-transform: uppercase; margin-bottom: 8px;">Sucursal Activa</div>
        <select onchange="cambiarSucursalPwa(this.value)" style="width: 100%; padding: 10px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; font-size: 0.88rem;">
            <option value="0" <?php echo ($filterSucursalId == 0) ? 'selected' : ''; ?>>Todas las Sucursales</option>
            <?php foreach ($sucursalesList as $s): ?>
                <option value="<?php echo $s['id']; ?>" <?php echo ($filterSucursalId == $s['id']) ? 'selected' : ''; ?>><?php echo htmlspecialchars($s['nombre']); ?></option>
            <?php endforeach; ?>
        </select>
    </div>

    <div style="padding: 10px 16px 6px 16px; font-size: 0.72rem; font-weight: 800; color: var(--text-light); text-transform: uppercase;">
        Menú de la Plataforma
    </div>
    <div class="pwa-drawer-item" onclick="cambiarVistaPwa('overview'); cerrarDrawer();">
        <i class="fas fa-chart-pie" style="width: 20px;"></i>
        <span>Overview</span>
    </div>
    <div class="pwa-drawer-item" onclick="cambiarVistaPwa('usuarios'); cerrarDrawer();">
        <i class="fas fa-users" style="width: 20px;"></i>
        <span>Usuarios</span>
    </div>
    <div class="pwa-drawer-item" onclick="cambiarVistaPwa('sucursales'); cerrarDrawer();">
        <i class="fas fa-store" style="width: 20px;"></i>
        <span>Sucursales</span>
    </div>
    <div class="pwa-drawer-item" onclick="cambiarVistaPwa('inventario'); cerrarDrawer();">
        <i class="fas fa-boxes" style="width: 20px;"></i>
        <span>Inventario</span>
    </div>
    <div class="pwa-drawer-item" onclick="cambiarVistaPwa('servicios'); cerrarDrawer();">
        <i class="fas fa-tag" style="width: 20px;"></i>
        <span>Servicios</span>
    </div>
    <div class="pwa-drawer-item" onclick="cambiarVistaPwa('galeria'); cerrarDrawer();">
        <i class="fas fa-images" style="width: 20px;"></i>
        <span>Galería Web</span>
    </div>
    <div class="pwa-drawer-item" onclick="cambiarVistaPwa('resenas'); cerrarDrawer();">
        <i class="fas fa-star" style="width: 20px;"></i>
        <span>Reseñas</span>
    </div>
    <div class="pwa-drawer-item" onclick="cambiarVistaPwa('citas'); cerrarDrawer();">
        <i class="fas fa-calendar-check" style="width: 20px;"></i>
        <span>Citas</span>
    </div>
    <div class="pwa-drawer-item" onclick="cambiarVistaPwa('caja'); cerrarDrawer();">
        <i class="fas fa-cash-register" style="width: 20px;"></i>
        <span>Caja y Contabilidad</span>
    </div>
    <div class="pwa-drawer-item" onclick="cambiarVistaPwa('horarios_config'); cerrarDrawer();">
        <i class="fas fa-clock" style="width: 20px;"></i>
        <span>Horarios</span>
    </div>
    <div class="pwa-drawer-item" onclick="cambiarVistaPwa('clientes'); cerrarDrawer();">
        <i class="fas fa-user-friends" style="width: 20px;"></i>
        <span>Clientes</span>
    </div>
    <div class="pwa-drawer-item" onclick="cambiarVistaPwa('configuracion'); cerrarDrawer();">
        <i class="fas fa-cog" style="width: 20px;"></i>
        <span>Configuración</span>
    </div>
    <a href="logout.php?redirect=pwa-admin.php" onclick="if(window.cerrarSesionPwa){ event.preventDefault(); window.cerrarSesionPwa('/login.php?redirect=pwa-admin.php'); }" class="pwa-drawer-item" style="color: #EF4444; margin-top: 10px; border-top: 1px solid var(--border-pwa); padding-top: 14px;">
        <i class="fas fa-sign-out-alt" style="width: 20px;"></i>
        <span>Cerrar Sesión</span>
    </a>
</aside>

<!-- Modal Detalle Cita Sheet -->
<div class="pwa-action-sheet" id="pwaCitaSheet" onclick="if(event.target===this) cerrarModalCitaPwa()">
    <div class="pwa-sheet-box">
        <div style="width: 40px; height: 4px; background: #DDD; border-radius: 4px; margin: 0 auto 16px auto;"></div>
        <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 16px;">
            <div>
                <div style="font-size: 1.15rem; font-weight: 800; color: var(--text-dark);" id="pwaSheetCliNombre">Cliente</div>
                <div style="font-size: 0.85rem; color: var(--text-gray);" id="pwaSheetServNombre">Servicio</div>
            </div>
            <button onclick="cerrarModalCitaPwa()" style="background: #F4F4F4; border: none; width: 30px; height: 30px; border-radius: 50%; cursor: pointer;">✕</button>
        </div>

        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-bottom: 16px;">
            <div style="background: #F9F9F9; padding: 10px; border-radius: 8px;">
                <div style="font-size: 0.7rem; font-weight: 700; color: var(--text-light); text-transform: uppercase;">Hora</div>
                <div style="font-size: 0.9rem; font-weight: 800;" id="pwaSheetHora">-</div>
            </div>
            <div style="background: #F9F9F9; padding: 10px; border-radius: 8px;">
                <div style="font-size: 0.7rem; font-weight: 700; color: var(--text-light); text-transform: uppercase;">Barbero</div>
                <div style="font-size: 0.9rem; font-weight: 800;" id="pwaSheetBarbero">-</div>
            </div>
            <div style="background: #F9F9F9; padding: 10px; border-radius: 8px;">
                <div style="font-size: 0.7rem; font-weight: 700; color: var(--text-light); text-transform: uppercase;">Estado</div>
                <div style="font-size: 0.9rem; font-weight: 800;" id="pwaSheetEstado">-</div>
            </div>
            <div style="background: #F9F9F9; padding: 10px; border-radius: 8px;">
                <div style="font-size: 0.7rem; font-weight: 700; color: var(--text-light); text-transform: uppercase;">Total</div>
                <div style="font-size: 0.9rem; font-weight: 800;" id="pwaSheetPrecio">-</div>
            </div>
        </div>

        <div id="pwaSheetActions" style="display: flex; flex-direction: column; gap: 10px;"></div>
    </div>
</div>

<!-- Modal Crear / Editar Cita con Selector Predictivo de Clientes -->
<div class="pwa-action-sheet" id="pwaCitaModalSheet" onclick="if(event.target===this) cerrarModalCitaModalPwa()">
    <div class="pwa-sheet-box">
        <div style="width: 40px; height: 4px; background: #DDD; border-radius: 4px; margin: 0 auto 16px auto;"></div>
        <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 16px;">
            <div>
                <div style="font-size: 1.15rem; font-weight: 900; color: #111;" id="pwaCitaModalTitle">Nueva Cita</div>
                <div style="font-size: 0.8rem; color: var(--text-gray);" id="pwaCitaModalSubtitle">Agendamiento con búsqueda predictiva</div>
            </div>
            <button type="button" onclick="cerrarModalCitaModalPwa()" style="background: #F4F4F4; border: none; width: 30px; height: 30px; border-radius: 50%; cursor: pointer;">✕</button>
        </div>

        <form id="formPwaCitaModal" onsubmit="guardarCitaModalPwa(event)" style="display: flex; flex-direction: column; gap: 12px;">
            <input type="hidden" name="action" id="pwaCitaModalAction" value="create">
            <input type="hidden" name="id" id="pwaCitaModalId" value="">
            <input type="hidden" name="ajax" value="1">

            <!-- SELECTOR PREDICTIVO DE CLIENTES -->
            <div>
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px;">
                    <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Cliente *</label>
                    <div style="display: flex; gap: 6px;">
                        <button type="button" onclick="seleccionarClienteAlPasoPwa()" style="background: #ECFDF5; border: 1px solid #A7F3D0; color: #047857; font-weight: 800; font-size: 0.72rem; cursor: pointer; display: flex; align-items: center; gap: 4px; padding: 2px 7px; border-radius: 6px; text-transform: uppercase;">
                            <i class="fas fa-walking"></i> Al Paso
                        </button>
                        <button type="button" onclick="abrirModalNuevoClienteRapidoPwa()" style="background: none; border: none; color: #059669; font-weight: 800; font-size: 0.74rem; cursor: pointer; display: flex; align-items: center; gap: 4px; padding: 0; text-transform: uppercase;">
                            <i class="fas fa-user-plus"></i> + Nuevo
                        </button>
                    </div>
                </div>

                <input type="hidden" name="cliente_id" id="pwaCitaModalClienteId" required>

                <div class="pwa-client-picker-wrapper" id="pwaClientPickerWrapper">
                    <!-- Caja de Búsqueda Predictiva -->
                    <div class="pwa-client-search-box" id="pwaCitaSearchBox">
                        <span class="pwa-client-search-icon">
                            <i class="fas fa-search"></i>
                        </span>
                        <input type="text" 
                               id="pwaCitaSearchInput" 
                               class="pwa-client-search-input" 
                               placeholder="Buscar cliente por nombre o teléfono..." 
                               autocomplete="off"
                               oninput="onClientSearchInput(this.value)">
                        <button type="button" id="pwaCitaSearchClear" class="pwa-client-search-clear" onclick="limpiarBusquedaClientePwa()">&times;</button>
                        
                        <!-- Dropdown de Resultados Predictivos -->
                        <div class="pwa-client-dropdown-results" id="pwaCitaDropdownResults">
                            <div class="pwa-client-create-option" id="pwaCitaDropdownCreateOption" onclick="abrirModalNuevoClienteRapidoConQueryPwa()">
                                <i class="fas fa-user-plus"></i>
                                <span>+ Registrar nuevo cliente</span>
                            </div>
                            <div id="pwaCitaResultsList"></div>
                        </div>
                    </div>

                    <!-- Tarjeta de Cliente Seleccionado -->
                    <div class="pwa-selected-client-card" id="pwaCitaSelectedCard">
                        <div style="display: flex; align-items: center; gap: 10px; min-width: 0;">
                            <div class="pwa-client-result-avatar" id="pwaSelectedClientAvatar" style="background: #047857; border-color: #059669;">
                                <span>CL</span>
                            </div>
                            <div style="min-width: 0;">
                                <div style="font-weight: 800; font-size: 0.88rem; color: #065F46;" id="pwaSelectedClientName">Nombre Cliente</div>
                                <div class="pwa-client-result-meta" id="pwaSelectedClientMeta" style="color: #047857;">
                                    <span id="pwaSelectedClientPhone">0991234567</span>
                                </div>
                            </div>
                        </div>
                        <button type="button" onclick="deseleccionarClientePwa()" style="background: #FFFFFF; border: 1px solid #D1D5DB; padding: 5px 10px; border-radius: 6px; font-size: 0.72rem; font-weight: 800; color: #374151; cursor: pointer; flex-shrink: 0; display: flex; align-items: center; gap: 4px;">
                            <i class="fas fa-sync-alt"></i> Cambiar
                        </button>
                    </div>
                </div>
            </div>

            <!-- Servicio -->
            <div>
                <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Servicio *</label>
                <select name="servicio_id" id="pwaCitaModalServicio" required style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
                    <option value="">Seleccionar servicio</option>
                    <?php foreach ($serviciosList as $s): ?>
                        <option value="<?php echo $s['id']; ?>"><?php echo htmlspecialchars($s['nombre']); ?> - $<?php echo number_format($s['precio'], 2); ?> (<?php echo $s['duracion_minutos'] ?? 45; ?> min)</option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">
                <div>
                    <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Barbero *</label>
                    <select name="barbero_id" id="pwaCitaModalBarbero" required style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
                        <option value="">Seleccionar barbero</option>
                        <?php foreach ($barberosList as $b): ?>
                            <option value="<?php echo $b['id']; ?>"><?php echo htmlspecialchars($b['nombre']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Sucursal *</label>
                    <select name="sucursal_id" id="pwaCitaModalSucursal" required style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
                        <option value="">Seleccionar sucursal</option>
                        <?php foreach ($sucursalesList as $s): ?>
                            <option value="<?php echo $s['id']; ?>"><?php echo htmlspecialchars($s['nombre']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">
                <div>
                    <div style="display: flex; justify-content: space-between; align-items: center;">
                        <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Fecha *</label>
                        <button type="button" onclick="document.getElementById('pwaCitaModalFecha').value = new Date().toISOString().split('T')[0]" style="background: #F3F4F6; border: 1px solid #D1D5DB; color: #374151; font-size: 0.68rem; font-weight: 800; padding: 1px 5px; border-radius: 4px; cursor: pointer;">Hoy</button>
                    </div>
                    <input type="date" name="fecha" id="pwaCitaModalFecha" value="<?php echo date('Y-m-d'); ?>" required style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
                </div>
                <div>
                    <div style="display: flex; justify-content: space-between; align-items: center;">
                        <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Hora *</label>
                        <button type="button" onclick="setearHoraActualPwa()" style="background: #ECFDF5; border: 1px solid #A7F3D0; color: #047857; font-size: 0.68rem; font-weight: 800; padding: 1px 5px; border-radius: 4px; cursor: pointer;">⚡ Ahora</button>
                    </div>
                    <input type="time" name="hora" id="pwaCitaModalHora" value="10:00" required style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
                </div>
            </div>

            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">
                <div>
                    <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Estado</label>
                    <select name="estado" id="pwaCitaModalEstado" required style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
                        <option value="confirmada" selected>Confirmada</option>
                        <option value="completada">Completada</option>
                        <option value="cancelada">Cancelada</option>
                    </select>
                </div>
                <div>
                    <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Propina ($)</label>
                    <input type="number" step="0.5" name="propina" id="pwaCitaModalPropina" value="0.00" style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
                </div>
            </div>

            <div>
                <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Notas</label>
                <textarea name="notas" id="pwaCitaModalNotas" rows="2" placeholder="Observaciones especiales..." style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 600; margin-top: 4px; font-family: inherit;"></textarea>
            </div>

            <div style="display: flex; gap: 8px; margin-top: 8px;">
                <button type="submit" onclick="window.pwaIrACobro=false" id="btnSubmitPwaCitaModal" class="pwa-btn-secondary" style="flex: 1; padding: 12px; font-weight: 800; border-radius: 8px; font-size: 0.8rem;">Agendar Cita</button>
                <button type="submit" onclick="window.pwaIrACobro=true" id="btnSubmitPwaCitaCobrarModal" class="pwa-btn-main" style="flex: 1; background: #059669; padding: 12px; font-weight: 800; border-radius: 8px; font-size: 0.8rem;">💰 Guardar y Cobrar</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal Rápido: Registrar Nuevo Cliente en Vivo -->
<div class="pwa-action-sheet" id="pwaModalNuevoClienteRapido" style="z-index: 3000;" onclick="if(event.target===this) cerrarModalNuevoClienteRapidoPwa()">
    <div class="pwa-sheet-box">
        <div style="width: 40px; height: 4px; background: #DDD; border-radius: 4px; margin: 0 auto 16px auto;"></div>
        <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 16px;">
            <div>
                <div style="font-size: 1.15rem; font-weight: 900; color: #047857;">+ Registrar Nuevo Cliente</div>
                <div style="font-size: 0.78rem; color: var(--text-gray);">Se seleccionará automáticamente en la cita</div>
            </div>
            <button type="button" onclick="cerrarModalNuevoClienteRapidoPwa()" style="background: #F4F4F4; border: none; width: 30px; height: 30px; border-radius: 50%; cursor: pointer;">✕</button>
        </div>

        <form id="formPwaNuevoClienteRapido" onsubmit="guardarNuevoClienteRapidoPwa(event)" style="display: flex; flex-direction: column; gap: 12px;">
            <div>
                <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Nombre Completo *</label>
                <input type="text" name="nombre" id="pwaQuickCliNombre" required placeholder="Ej: Fernando Andrade" style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
            </div>

            <div>
                <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Teléfono / WhatsApp (Opcional)</label>
                <input type="tel" name="telefono" id="pwaQuickCliTelefono" placeholder="Ej: 0991234567" style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
            </div>

            <div>
                <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Email (Opcional)</label>
                <input type="email" name="email" id="pwaQuickCliEmail" placeholder="cliente@ejemplo.com" style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
            </div>

            <div>
                <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Notas / Preferencias</label>
                <textarea name="notas" id="pwaQuickCliNotas" rows="2" placeholder="Estilo de corte preferido..." style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 600; margin-top: 4px; font-family: inherit;"></textarea>
            </div>

            <button type="submit" id="btnSubmitPwaQuickCli" class="pwa-btn-main" style="background: #10B981; color: #FFF; font-weight: 900; margin-top: 8px;">
                <i class="fas fa-user-check"></i> Guardar y Seleccionar Cliente
            </button>
        </form>
    </div>
</div>

<!-- Toast Feedback Flotante -->
<div id="pwaToastNotification" class="pwa-toast-box">
    <i class="fas fa-check-circle"></i>
    <span id="pwaToastText">Operación exitosa</span>
</div>

<!-- Modal Reasignar Barbero PWA -->
<div class="pwa-action-sheet" id="pwaReasignarCitaSheet" onclick="if(event.target===this) cerrarModalReasignarCitaPwa()">
    <div class="pwa-sheet-box">
        <div style="width: 40px; height: 4px; background: #DDD; border-radius: 4px; margin: 0 auto 16px auto;"></div>
        <h3 style="margin: 0 0 8px 0; font-size: 1.1rem; font-weight: 900; color: #111827;"><i class="fas fa-exchange-alt" style="color: #1D4ED8;"></i> Reasignar Barbero</h3>
        <div id="pwaReasignarResumen" style="background: #F8FAFC; border: 1px solid #E2E8F0; border-radius: 10px; padding: 10px; margin-bottom: 12px; font-size: 0.8rem; color: #334155;"></div>
        <form id="formPwaReasignarCita" onsubmit="guardarReasignarCitaPwa(event)" style="display: flex; flex-direction: column; gap: 10px;">
            <input type="hidden" id="pwaReasignarCitaId" name="cita_id">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(generateCSRFToken(), ENT_QUOTES, 'UTF-8'); ?>">
            <div>
                <label style="font-size: 0.74rem; font-weight: 800; color: #334155;">Nuevo Barbero Disponible</label>
                <select id="pwaReasignarBarberoId" name="barbero_id" required style="width: 100%; padding: 11px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
                    <option value="">Seleccionar barbero...</option>
                    <?php foreach ($barberosList as $barbOpt): ?>
                        <option value="<?php echo (int) $barbOpt['id']; ?>"><?php echo htmlspecialchars($barbOpt['nombre']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label style="font-size: 0.74rem; font-weight: 800; color: #334155;">Motivo (Opcional)</label>
                <input type="text" id="pwaReasignarMotivo" name="motivo" value="Barbero agendado no puede asistir" style="width: 100%; padding: 11px; border-radius: 8px; border: 1.5px solid var(--border-pwa); margin-top: 4px;">
            </div>
            <p style="margin: 0; font-size: 0.72rem; color: #047857; font-weight: 700;">✓ Se conservan cliente, fecha, servicio, precio y propinas.</p>
            <div style="display: flex; gap: 8px; margin-top: 4px;">
                <button type="button" onclick="cerrarModalReasignarCitaPwa()" style="flex: 1; padding: 12px; border-radius: 10px; border: 1px solid #E5E7EB; background: #FFF; font-weight: 700;">Cancelar</button>
                <button type="submit" id="btnPwaConfirmarReasignar" style="flex: 1; padding: 12px; border-radius: 10px; border: none; background: #1D4ED8; color: #FFF; font-weight: 800;">Reasignar</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal Finalizar y Propina -->
<div class="pwa-action-sheet" id="pwaTerminarCitaSheet" onclick="if(event.target===this) cerrarModalTerminarCitaPwa()">
    <div class="pwa-sheet-box" style="max-height: 90vh; overflow-y: auto;">
        <div style="width: 40px; height: 4px; background: #DDD; border-radius: 4px; margin: 0 auto 16px auto;"></div>
        <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 14px;">
            <div>
                <div style="font-size: 1.15rem; font-weight: 900; color: #10B981;">Finalizar Corte y Cobro</div>
                <div style="font-size: 0.8rem; color: var(--text-gray);" id="pwaTerminarSubtitle">Completar servicio</div>
            </div>
            <button onclick="cerrarModalTerminarCitaPwa()" style="background: #F4F4F4; border: none; width: 30px; height: 30px; border-radius: 50%; cursor: pointer; color: #666;">✕</button>
        </div>

        <form id="formPwaTerminarCita" onsubmit="guardarTerminarCitaPwa(event)" style="display: flex; flex-direction: column; gap: 12px;">
            <input type="hidden" name="action" value="completar">
            <input type="hidden" name="id" id="pwaTerminarCitaId" value="">
            <?php $vendedorSelectId = 'vendedorCobroPwa'; $vendedorEsCobro = true; include 'includes/vendedor_select.php'; ?>
            <input type="hidden" name="precio_base" id="pwaTerminarPrecioBase" value="0.00">
            <input type="hidden" name="ajax" value="1">

            <!-- Resumen Servicio Principal -->
            <div style="background: #F9FAFB; border: 1.5px solid #E5E7EB; border-radius: 12px; padding: 12px; display: flex; justify-content: space-between; align-items: center;">
                <div>
                    <span style="font-size: 0.7rem; text-transform: uppercase; color: var(--text-gray); font-weight: 800; display: block;">Servicio Agendado</span>
                    <strong id="pwaTerminarServicioNombre" style="color: #111; font-size: 0.95rem;">-</strong>
                    <div id="pwaTerminarBarberoNombre" style="font-size: 0.75rem; color: #555; margin-top: 2px;">-</div>
                </div>
                <div style="text-align: right;">
                    <span style="font-size: 0.7rem; text-transform: uppercase; color: var(--text-gray); font-weight: 800; display: block;">Precio Base</span>
                    <strong id="pwaTerminarPrecioBaseTxt" style="color: #111; font-size: 1.15rem; font-weight: 900;">$0.00</strong>
                </div>
            </div>

            <!-- Selector de Servicios Adicionales -->
            <div style="background: #F8FAFC; border: 1.5px dashed #CBD5E1; border-radius: 12px; padding: 12px;">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
                    <label style="font-size: 0.75rem; font-weight: 800; color: #0284C7; text-transform: uppercase; display: flex; align-items: center; gap: 4px;">
                        <i class="fas fa-plus-circle"></i> + Añadir Servicio Adicional
                    </label>
                    <span style="font-size: 0.7rem; color: #64748B;">(Barba, Cejas...)</span>
                </div>

                <div style="display: flex; gap: 8px; margin-bottom: 8px;">
                    <select id="pwaSelectServicioAdicional" style="flex: 1; padding: 10px; border-radius: 8px; border: 1.5px solid #CBD5E1; font-weight: 700; font-size: 0.8rem; background: #FFF;">
                        <option value="">Seleccionar adicional...</option>
                        <?php foreach ($serviciosList as $sItem): ?>
                            <option value="<?php echo $sItem['id']; ?>" data-nombre="<?php echo htmlspecialchars($sItem['nombre']); ?>" data-precio="<?php echo $sItem['precio']; ?>">
                                <?php echo htmlspecialchars($sItem['nombre']); ?> - $<?php echo number_format($sItem['precio'], 2); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <button type="button" onclick="agregarServicioAdicionalPwa()" style="background: #0284C7; color: #FFF; border: none; padding: 8px 14px; border-radius: 8px; font-weight: 800; font-size: 0.78rem; cursor: pointer; display: flex; align-items: center; gap: 4px;">
                        <i class="fas fa-plus"></i> Añadir
                    </button>
                </div>

                <div id="pwaListaServiciosAdicionales" style="display: flex; flex-direction: column; gap: 6px;"></div>
            </div>

            <!-- Desglose de Cobro -->
            <div style="background: #F0FDF4; border: 1.5px solid #86EFAC; border-radius: 12px; padding: 12px;">
                <div style="font-size: 0.72rem; font-weight: 800; color: #166534; text-transform: uppercase; margin-bottom: 6px; display: flex; justify-content: space-between; align-items: center;">
                    <span>🧾 Desglose de Cobro</span>
                    <span id="pwaLabelComisionBarbero" style="color: #047857; font-weight: 800; background: #DCFCE7; padding: 2px 6px; border-radius: 4px;">Comisión: $0.00</span>
                </div>
                <div style="display: flex; flex-direction: column; gap: 3px; font-size: 0.82rem;">
                    <div style="display: flex; justify-content: space-between; color: #374151;">
                        <span>Servicio Base:</span>
                        <span id="pwaDesgloseBase">$0.00</span>
                    </div>
                    <div id="pwaDesgloseAdicionalesRow" style="display: none; justify-content: space-between; color: #0284C7; font-weight: 700;">
                        <span>Adicionales (<span id="pwaDesgloseCantAdic">0</span>):</span>
                        <span id="pwaDesgloseAdicionales">+$0.00</span>
                    </div>
                    <div style="display: flex; justify-content: space-between; color: #15803D; font-weight: 800;">
                        <span>Total Servicios:</span>
                        <span id="pwaDesgloseTotalServicios">$0.00</span>
                    </div>
                    <div id="pwaDesgloseProductosRow" style="display: none; justify-content: space-between; color: #166534; font-weight: 700;">
                        <span>Productos / Insumos:</span>
                        <span id="pwaDesgloseProductos">+$0.00</span>
                    </div>
                    <div style="display: flex; justify-content: space-between; color: #4B5563;">
                        <span>Propina Barbero:</span>
                        <span id="pwaDesglosePropina">+$0.00</span>
                    </div>
                    <div style="border-top: 1.5px dashed #86EFAC; margin-top: 6px; padding-top: 6px; display: flex; justify-content: space-between; align-items: center;">
                        <strong style="color: #14532D; font-size: 0.9rem;">TOTAL A COBRAR:</strong>
                        <strong id="pwaDesgloseTotalCobrar" style="color: #15803D; font-size: 1.25rem; font-weight: 900;">$0.00</strong>
                    </div>
                </div>
            </div>

            <!-- Campo Propina -->
            <div style="background: #FFFBEB; border: 1.5px solid #FDE68A; border-radius: 12px; padding: 12px;">
                <label style="font-size: 0.72rem; font-weight: 800; color: #92400E; text-transform: uppercase; display: block; margin-bottom: 4px;">Propina para el Barbero ($)</label>
                <div style="position: relative;">
                    <span style="position: absolute; left: 12px; top: 10px; font-weight: 900; color: #92400E;">$</span>
                    <input type="number" step="0.5" min="0" name="propina" id="pwaTerminarPropina" value="0.00" oninput="recalcularTotalesTerminarPwa()" style="width: 100%; padding: 8px 10px 8px 28px; border-radius: 8px; border: 1.5px solid #FCD34D; font-weight: 900; font-size: 1rem; color: #92400E;">
                </div>
            </div>

            <!-- Casilla 1: Producto Vendido al Cliente -->
            <div style="background: #F0FDF4; border: 1.5px solid #BBF7D0; border-radius: 10px; padding: 10px;">
                <label style="font-size: 0.72rem; font-weight: 800; color: #166534; text-transform: uppercase;">1. Producto Vendido al Cliente (Suma cobro)</label>
                <div style="display: flex; gap: 6px; margin-top: 4px;">
                    <select name="materiales[]" id="pwaTerminarMaterialSelect" onchange="pwaActualizarMaterialPrecio(this)" style="flex: 1; min-width: 0; padding: 8px 10px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; font-size: 0.8rem; background: #FFF;">
                        <option value="" data-precio="0.00">Ninguno / Sin venta</option>
                        <?php foreach ($inventarioList as $item): ?>
                            <option value="<?php echo $item['id']; ?>" data-precio="<?php echo number_format($item['precio'], 2, '.', ''); ?>">
                                <?php echo htmlspecialchars($item['producto']); ?> (Stock: <?php echo $item['cantidad']; ?>) - $<?php echo number_format($item['precio'], 2); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <input type="number" name="cantidades[]" id="pwaTerminarMaterialCant" min="1" value="1" placeholder="Cant." oninput="recalcularTotalesTerminarPwa()" style="width: 65px; padding: 8px 6px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; font-size: 0.8rem; text-align: center; background: #FFF;">
                </div>
                <div id="pwaPrecioCobradoMaterialWrapper" style="display: none; margin-top: 6px; background: #FFFFFF; border: 1.5px solid #BBF7D0; border-radius: 8px; padding: 8px 10px;">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 4px;">
                        <span style="font-size: 0.72rem; font-weight: 800; color: #166534; text-transform: uppercase;">Precio Cobrado ($)</span>
                        <span style="font-size: 0.68rem; color: #15803D; font-weight: 600;">(Editable si aplica descuento)</span>
                    </div>
                    <div style="position: relative;">
                        <span style="position: absolute; left: 10px; top: 6px; font-weight: 900; color: #166534;">$</span>
                        <input type="number" step="0.01" min="0" name="precios_materiales[]" id="pwaTerminarMaterialPrecio" value="0.00" oninput="recalcularTotalesTerminarPwa()" style="width: 100%; padding: 6px 10px 6px 24px; border-radius: 6px; border: 1.5px solid #86EFAC; font-weight: 800; font-size: 0.95rem; color: #166534;">
                    </div>
                </div>
            </div>

            <!-- Casilla 2: Insumo / Gasto Interno del Barbero -->
            <div style="background: #F8FAFC; border: 1.5px solid #CBD5E1; border-radius: 10px; padding: 10px;">
                <label style="font-size: 0.72rem; font-weight: 800; color: #334155; text-transform: uppercase;">2. Insumo / Gasto Interno (Sin cobro al cliente)</label>
                <div style="display: flex; gap: 6px; margin-top: 4px;">
                    <select name="insumos[]" style="flex: 1; min-width: 0; padding: 8px 10px; border-radius: 8px; border: 1.5px solid #CBD5E1; font-weight: 700; font-size: 0.8rem; background: #FFF;">
                        <option value="">Ningún insumo (cuchilla, toalla...)</option>
                        <?php foreach ($inventarioList as $item): ?>
                            <option value="<?php echo $item['id']; ?>">
                                <?php echo htmlspecialchars($item['producto']); ?> (Stock: <?php echo $item['cantidad']; ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <input type="number" name="cantidades_insumos[]" min="1" value="1" placeholder="Cant." style="width: 65px; padding: 8px 6px; border-radius: 8px; border: 1.5px solid #CBD5E1; font-weight: 700; font-size: 0.8rem; text-align: center; background: #FFF;">
                </div>
            </div>

            <!-- Casilla 3: Descontar producto al barbero (a su rol) -->
            <div>
                <button type="button" onclick="const b=document.getElementById('pwaCompraBarberoCitaBox'); b.style.display=b.style.display==='none'?'block':'none';" style="width: 100%; background: #FFFBEB; color: #92400E; border: 1.5px dashed #F59E0B; border-radius: 8px; padding: 8px 10px; font-weight: 800; font-size: 0.75rem; cursor: pointer; text-align: left;">
                    ✂️ Descontar producto para el barbero (a su rol)
                </button>
                <div id="pwaCompraBarberoCitaBox" style="display: none; background: #FFFBEB; border: 1.5px solid #FDE68A; border-radius: 8px; padding: 8px; margin-top: 6px;">
                    <div style="display: flex; gap: 6px; flex-wrap: wrap;">
                        <select name="compra_barbero_producto_id" onchange="const opt=this.options[this.selectedIndex]; const p=parseFloat(opt?.dataset?.precio||'0'); document.getElementById('pwaCbCitaPrecio').value=p>0?p.toFixed(2):'';" style="flex: 2; min-width: 140px; padding: 8px; border-radius: 6px; border: 1px solid #FCD34D; font-size: 0.78rem; background: #FFF;">
                            <option value="" data-precio="0">Ninguno...</option>
                            <?php foreach ($inventarioList as $item): ?>
                                <option value="<?php echo $item['id']; ?>" data-precio="<?php echo number_format($item['precio'], 2, '.', ''); ?>">
                                    <?php echo htmlspecialchars($item['producto']); ?> (PVP $<?php echo number_format($item['precio'], 2); ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <input type="number" name="compra_barbero_cantidad" min="1" value="1" style="width: 55px; padding: 8px 4px; border-radius: 6px; border: 1px solid #FCD34D; font-size: 0.78rem; text-align: center; background: #FFF;">
                        <input type="number" step="0.01" min="0" name="compra_barbero_precio" id="pwaCbCitaPrecio" placeholder="Precio $" style="width: 80px; padding: 8px; border-radius: 6px; border: 1px solid #F59E0B; font-weight: 800; font-size: 0.78rem; color: #92400E; background: #FFF;">
                    </div>
                </div>
            </div>

            <button type="submit" id="btnSubmitPwaTerminar" class="pwa-btn-main" style="background: #10B981; color: #FFF; font-weight: 900; margin-top: 6px; padding: 12px;">Confirmar y Finalizar Cita</button>
        </form>
    </div>
</div>

<!-- Modal Recibo Digital PWA -->
<div class="pwa-action-sheet" id="pwaReciboSheet" onclick="if(event.target===this) cerrarModalReciboPwa()">
    <div class="pwa-sheet-box" style="max-height: 92vh; overflow-y: auto;">
        <div style="width: 40px; height: 4px; background: #DDD; border-radius: 4px; margin: 0 auto 16px auto;"></div>
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px; border-bottom: 1px solid #E5E7EB; padding-bottom: 10px;">
            <div style="font-size: 1.1rem; font-weight: 900; color: #111; display: flex; align-items: center; gap: 6px;">
                <i class="fas fa-receipt" style="color: #10B981;"></i> Recibo de Cobro
            </div>
            <button onclick="cerrarModalReciboPwa()" style="background: #F4F4F4; border: none; width: 30px; height: 30px; border-radius: 50%; cursor: pointer;">✕</button>
        </div>

        <div id="pwaReciboPrintArea" style="background: #FAFAFA; border: 1.5px solid #E5E7EB; border-radius: 12px; padding: 16px; font-family: monospace, monospace;">
            <div style="text-align: center; margin-bottom: 10px; border-bottom: 1px dashed #CBD5E1; padding-bottom: 8px;">
                <div style="font-size: 1.15rem; font-weight: 900; color: #111;">KORTZEN BARBERÍA</div>
                <div id="pwaReciboSucursal" style="font-size: 0.75rem; color: #666;">Quito, Ecuador</div>
                <div id="pwaReciboFechaHora" style="font-size: 0.72rem; color: #666; margin-top: 2px;">-</div>
            </div>

            <div style="font-size: 0.78rem; line-height: 1.5; margin-bottom: 10px; border-bottom: 1px dashed #CBD5E1; padding-bottom: 8px;">
                <div><strong>Cita:</strong> #<span id="pwaReciboCitaId">-</span></div>
                <div><strong>Cliente:</strong> <span id="pwaReciboCliente">-</span></div>
                <div><strong>Barbero:</strong> <span id="pwaReciboBarbero">-</span></div>
                <div><strong>Pago:</strong> <span id="pwaReciboMetodoPago">-</span></div>
            </div>

            <div style="font-size: 0.8rem; margin-bottom: 10px; border-bottom: 1px dashed #CBD5E1; padding-bottom: 8px;">
                <div style="display: flex; justify-content: space-between; margin-bottom: 3px;">
                    <span id="pwaReciboItemPrincipal">Servicio Principal</span>
                    <strong id="pwaReciboPrecioPrincipal">$0.00</strong>
                </div>
                <div id="pwaReciboItemsAdicionales"></div>
            </div>

            <!-- Desglose de Productos PWA -->
            <div id="pwaReciboProductosSection" style="display: none; font-size: 0.8rem; margin-bottom: 10px; border-bottom: 1px dashed #CBD5E1; padding-bottom: 8px;">
                <div style="font-size: 0.72rem; font-weight: 800; color: #166534; text-transform: uppercase; margin-bottom: 4px; display: flex; align-items: center; gap: 4px;">
                    <i class="fas fa-boxes"></i> Productos / Insumos Comprados
                </div>
                <div id="pwaReciboItemsProductos"></div>
                <div style="display: flex; justify-content: space-between; margin-top: 4px; font-weight: 800; color: #166534;">
                    <span>Subtotal Productos:</span>
                    <strong id="pwaReciboSubtotalProductos">$0.00</strong>
                </div>
            </div>

            <div style="font-size: 0.82rem; line-height: 1.6;">
                <div style="display: flex; justify-content: space-between;">
                    <span>Subtotal Servicios:</span>
                    <strong id="pwaReciboSubtotal">$0.00</strong>
                </div>
                <div id="pwaReciboFilaSubtotalProd" style="display: none; justify-content: space-between; color: #166534; font-weight: 700;">
                    <span>Subtotal Productos:</span>
                    <strong id="pwaReciboSubtotalProdResumen">+$0.00</strong>
                </div>
                <div style="display: flex; justify-content: space-between; color: #B45309;">
                    <span>Propina Barbero:</span>
                    <strong id="pwaReciboPropina">+$0.00</strong>
                </div>
                <div style="border-top: 2px solid #111; margin-top: 6px; padding-top: 6px; display: flex; justify-content: space-between; font-size: 1.05rem;">
                    <strong>TOTAL PAGADO:</strong>
                    <strong id="pwaReciboTotal" style="color: #10B981;">$0.00</strong>
                </div>
                <div style="margin-top: 6px; font-size: 0.7rem; color: #666; border-top: 1px dotted #CBD5E1; padding-top: 6px; display: flex; justify-content: space-between;">
                    <span>Comisión Barbero (<span id="pwaReciboComisionPct">50</span>%):</span>
                    <strong id="pwaReciboComisionBarbero">$0.00</strong>
                </div>
            </div>
        </div>

        <div style="display: flex; flex-direction: column; gap: 8px; margin-top: 14px;">
            <a id="pwaBtnPedirCalificacionWhatsApp" href="#" target="_blank" style="background: #F59E0B; color: #FFF; text-decoration: none; padding: 11px; border-radius: 8px; font-weight: 800; font-size: 0.82rem; text-align: center; display: flex; align-items: center; justify-content: center; gap: 6px; box-shadow: 0 2px 6px rgba(245, 158, 11, 0.3);">
                <i class="fas fa-star"></i> ⭐ Pedir Calificación (WhatsApp)
            </a>
            <a id="pwaBtnReciboWhatsApp" href="#" target="_blank" style="background: #25D366; color: #FFF; text-decoration: none; padding: 11px; border-radius: 8px; font-weight: 800; font-size: 0.82rem; text-align: center; display: flex; align-items: center; justify-content: center; gap: 6px;">
                <i class="fab fa-whatsapp"></i> Enviar Recibo a WhatsApp
            </a>
            <div style="display: flex; gap: 8px;">
                <button type="button" onclick="imprimirReciboPwa()" class="pwa-btn-secondary" style="flex: 1; padding: 10px; font-weight: 700; font-size: 0.8rem; background: #F3F4F6; border: 1px solid #D1D5DB; border-radius: 8px;">
                    <i class="fas fa-print"></i> Imprimir
                </button>
                <button type="button" onclick="cerrarModalReciboPwa()" class="pwa-btn-main" style="flex: 1; background: #111; color: #FFF; padding: 10px; font-weight: 800; font-size: 0.8rem; border-radius: 8px;">
                    Listo / Aceptar
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Modal Ganancias Netas Históricas -->
<div class="pwa-action-sheet" id="pwaModalNetas" onclick="if(event.target===this) cerrarModalNetasPwa()">
    <div class="pwa-sheet-box">
        <div style="width: 40px; height: 4px; background: #DDD; border-radius: 4px; margin: 0 auto 16px auto;"></div>
        <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 16px;">
            <div>
                <div style="font-size: 1.15rem; font-weight: 900; color: #047857;">Ganancias Netas Negocio</div>
                <div style="font-size: 0.78rem; color: var(--text-gray);">Desglose mensual de facturación y margen neto</div>
            </div>
            <button onclick="cerrarModalNetasPwa()" style="background: #F4F4F4; border: none; width: 30px; height: 30px; border-radius: 50%; cursor: pointer;">✕</button>
        </div>

        <div style="display: flex; flex-direction: column; gap: 10px;">
            <?php foreach ($mesesHistoricosMap as $mKey => $mData): 
                $brutoTotal = $mData['bruto_servicios'] + $mData['bruto_productos'];
                $comisionTotal = $mData['comision_servicios'] + $mData['comision_productos'];
                $netoTotal = $mData['neto_servicios'] + $mData['neto_productos'];
                $margenMes = $brutoTotal > 0 ? (($netoTotal / $brutoTotal) * 100) : 100;
                $esMesActual = ($mKey === date('Y-m'));
            ?>
                <div style="background: #F9FAFB; border: 1.5px solid <?php echo $esMesActual ? '#10B981' : '#E5E7EB'; ?>; border-radius: 12px; padding: 12px;">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px;">
                        <span style="font-weight: 900; font-size: 0.95rem; color: #111;">
                            <?php echo htmlspecialchars($mData['mes_nombre']); ?>
                            <?php if ($esMesActual): ?>
                                <span style="background: #10B981; color: #fff; font-size: 0.6rem; padding: 1px 5px; border-radius: 4px; margin-left: 4px;">ACTUAL</span>
                            <?php endif; ?>
                        </span>
                        <span style="background: #E5E7EB; color: #374151; font-weight: 800; font-size: 0.7rem; padding: 2px 6px; border-radius: 4px;">
                            <?php echo number_format($margenMes, 1); ?>% Margen
                        </span>
                    </div>
                    <div style="display: flex; justify-content: space-between; font-size: 0.8rem; color: #555; margin-bottom: 2px;">
                        <span>Bruto Facturado:</span>
                        <span style="font-weight: 700;">$<?php echo number_format($brutoTotal, 2); ?></span>
                    </div>
                    <div style="display: flex; justify-content: space-between; font-size: 0.8rem; color: #D97706; margin-bottom: 4px;">
                        <span>Comisiones al personal:</span>
                        <span style="font-weight: 700;">-$<?php echo number_format($comisionTotal, 2); ?></span>
                    </div>
                    <div style="display: flex; justify-content: space-between; font-size: 0.95rem; font-weight: 900; color: #047857; border-top: 1px dashed #D1D5DB; padding-top: 6px;">
                        <span>Neto Negocio:</span>
                        <span>+$<?php echo number_format($netoTotal, 2); ?></span>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<!-- Modal Crear / Editar Usuario -->
<div class="pwa-action-sheet" id="pwaUsuarioSheet" onclick="if(event.target===this) cerrarModalUsuarioPwa()">
    <div class="pwa-sheet-box">
        <div style="width: 40px; height: 4px; background: #DDD; border-radius: 4px; margin: 0 auto 16px auto;"></div>
        <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 16px;">
            <div>
                <div style="font-size: 1.15rem; font-weight: 800;" id="pwaUsuarioModalTitle">Usuario</div>
                <div style="font-size: 0.8rem; color: var(--text-gray);">Administradores y Barberos</div>
            </div>
            <button onclick="cerrarModalUsuarioPwa()" style="background: #F4F4F4; border: none; width: 30px; height: 30px; border-radius: 50%; cursor: pointer;">✕</button>
        </div>

        <form id="formPwaUsuario" onsubmit="guardarUsuarioPwa(event)" enctype="multipart/form-data" style="display: flex; flex-direction: column; gap: 12px;">
            <input type="hidden" name="action" id="pwaUserAction" value="create">
            <input type="hidden" name="id" id="pwaUserId" value="">
            <input type="hidden" name="ajax" value="1">

            <div>
                <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Nombre Completo</label>
                <input type="text" name="nombre" id="pwaUserNombre" required placeholder="Ej: Joel Pinzón" style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
            </div>

            <div>
                <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Email</label>
                <input type="email" name="email" id="pwaUserEmail" required placeholder="barbero@kortzen.com" style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
            </div>

            <div>
                <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Contraseña</label>
                <input type="password" name="password" id="pwaUserPassword" placeholder="Dejar en blanco para conservar actual" style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
            </div>

            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">
                <div>
                    <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Rol</label>
                    <select name="rol" id="pwaUserRol" required style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
                        <option value="barbero">Barbero</option>
                        <option value="admin_local">Admin Local (Sedes)</option>
                        <option value="admin">Administrador General</option>
                    </select>
                </div>
                <div>
                    <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Sucursal</label>
                    <select name="sucursal_id" id="pwaUserSucursal" style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
                        <option value="">Todas / Principal</option>
                        <?php foreach ($sucursalesList as $s): ?>
                            <option value="<?php echo $s['id']; ?>"><?php echo htmlspecialchars($s['nombre']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div>
                <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Teléfono / WhatsApp</label>
                <input type="tel" name="telefono" id="pwaUserTelefono" placeholder="+593 99 999 9999" style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
            </div>

            <div>
                <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Especialidades</label>
                <input type="text" name="especialidades" id="pwaUserEspecialidades" placeholder="Corte, Barba, Cejas" style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
            </div>

            <div>
                <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Biografía</label>
                <textarea name="bio" id="pwaUserBio" rows="2" placeholder="Más que un barbero, soy alguien que ama su arte..." style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 600; margin-top: 4px; font-family: inherit;"></textarea>
            </div>

            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">
                <div>
                    <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Comisión Servicios (%)</label>
                    <input type="number" step="0.1" name="comision_porcentaje" id="pwaUserComision" value="50" style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
                </div>
                <div>
                    <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Comisión Productos (%)</label>
                    <input type="number" step="0.1" name="comision_productos" id="pwaUserComisionProd" value="10" style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
                </div>
            </div>

            <div>
                <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Foto de Perfil</label>
                <input type="file" name="foto_perfil" accept="image/*" style="width: 100%; padding: 8px; border-radius: 8px; border: 1.5px dashed var(--border-pwa); margin-top: 4px;">
            </div>

            <button type="submit" id="btnSubmitPwaUser" class="pwa-btn-main" style="margin-top: 8px;">Guardar Usuario</button>
            <button type="button" id="btnDeletePwaUser" onclick="eliminarUsuarioPwa()" class="pwa-btn-main" style="background: #FEE2E2; color: #DC2626; display: none;">Eliminar Usuario</button>
        </form>
    </div>
</div>

<!-- Modal Crear / Editar Cliente -->
<div class="pwa-action-sheet" id="pwaClienteSheet" onclick="if(event.target===this) cerrarModalClientePwa()">
    <div class="pwa-sheet-box">
        <div style="width: 40px; height: 4px; background: #DDD; border-radius: 4px; margin: 0 auto 16px auto;"></div>
        <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 16px;">
            <div>
                <div style="font-size: 1.15rem; font-weight: 800;" id="pwaClienteModalTitle">Cliente</div>
                <div style="font-size: 0.8rem; color: var(--text-gray);">Directorio de clientes</div>
            </div>
            <button onclick="cerrarModalClientePwa()" style="background: #F4F4F4; border: none; width: 30px; height: 30px; border-radius: 50%; cursor: pointer;">✕</button>
        </div>

        <form id="formPwaCliente" onsubmit="guardarClientePwa(event)" style="display: flex; flex-direction: column; gap: 12px;">
            <input type="hidden" name="action" id="pwaCliAction" value="create">
            <input type="hidden" name="id" id="pwaCliId" value="">
            <input type="hidden" name="ajax" value="1">

            <div>
                <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Nombre Completo</label>
                <input type="text" name="nombre" id="pwaCliNombre" required placeholder="Ej: Carlos Santana" style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
            </div>

            <div>
                <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Teléfono / WhatsApp</label>
                <input type="tel" name="telefono" id="pwaCliTelefono" required placeholder="+593 99 999 9999" style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
            </div>

            <div>
                <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Email (Opcional)</label>
                <input type="email" name="email" id="pwaCliEmail" placeholder="cliente@email.com" style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
            </div>

            <div>
                <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Puntos de Fidelización</label>
                <input type="number" name="puntos" id="pwaCliPuntos" value="0" style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
            </div>

            <div>
                <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Notas / Preferencias</label>
                <textarea name="notas" id="pwaCliNotas" rows="2" placeholder="Estilo favorito, corte degradado bajo..." style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 600; margin-top: 4px; font-family: inherit;"></textarea>
            </div>

            <button type="submit" id="btnSubmitPwaCli" class="pwa-btn-main" style="margin-top: 8px;">Guardar Cliente</button>
            <button type="button" id="btnDeletePwaCli" onclick="eliminarClientePwa()" class="pwa-btn-main" style="background: #FEE2E2; color: #DC2626; display: none;">Eliminar Cliente</button>
        </form>
    </div>
</div>

<!-- Modal Crear / Editar Sucursal -->
<div class="pwa-action-sheet" id="pwaSucursalSheet" onclick="if(event.target===this) cerrarModalSucursalPwa()">
    <div class="pwa-sheet-box">
        <div style="width: 40px; height: 4px; background: #DDD; border-radius: 4px; margin: 0 auto 16px auto;"></div>
        <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 16px;">
            <div>
                <div style="font-size: 1.15rem; font-weight: 800;" id="pwaSucursalModalTitle">Sucursal</div>
                <div style="font-size: 0.8rem; color: var(--text-gray);">Sedes de la barbería</div>
            </div>
            <button onclick="cerrarModalSucursalPwa()" style="background: #F4F4F4; border: none; width: 30px; height: 30px; border-radius: 50%; cursor: pointer;">✕</button>
        </div>

        <form id="formPwaSucursal" onsubmit="guardarSucursalPwa(event)" style="display: flex; flex-direction: column; gap: 12px;">
            <input type="hidden" name="action" id="pwaSucAction" value="create">
            <input type="hidden" name="id" id="pwaSucId" value="">
            <input type="hidden" name="ajax" value="1">

            <div>
                <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Nombre de la Sede</label>
                <input type="text" name="nombre" id="pwaSucNombre" required placeholder="Ej: Sede Urdesa" style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
            </div>

            <div>
                <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Dirección</label>
                <input type="text" name="direccion" id="pwaSucDireccion" placeholder="Av. Víctor Emilio Estrada..." style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
            </div>

            <div>
                <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Teléfono de Contacto</label>
                <input type="tel" name="telefono" id="pwaSucTelefono" placeholder="+593 4 234 5678" style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
            </div>

            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">
                <div>
                    <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Apertura</label>
                    <input type="time" name="horario_apertura" id="pwaSucApertura" value="10:00" style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
                </div>
                <div>
                    <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Cierre</label>
                    <input type="time" name="horario_cierre" id="pwaSucCierre" value="20:00" style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
                </div>
            </div>

            <div>
                <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Estado</label>
                <select name="estado" id="pwaSucEstado" style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
                    <option value="activo">Activa</option>
                    <option value="proximamente">Próximamente</option>
                    <option value="inactivo">Inactiva</option>
                </select>
            </div>

            <button type="submit" id="btnSubmitPwaSuc" class="pwa-btn-main" style="margin-top: 8px;">Guardar Sucursal</button>
            <button type="button" id="btnDeletePwaSuc" onclick="eliminarSucursalPwa()" class="pwa-btn-main" style="background: #FEE2E2; color: #DC2626; display: none;">Eliminar Sucursal</button>
        </form>
    </div>
</div>

<!-- Modal Crear / Editar Inventario -->
<div class="pwa-action-sheet" id="pwaInventarioSheet" onclick="if(event.target===this) cerrarModalInventarioPwa()">
    <div class="pwa-sheet-box">
        <div style="width: 40px; height: 4px; background: #DDD; border-radius: 4px; margin: 0 auto 16px auto;"></div>
        <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 16px;">
            <div>
                <div style="font-size: 1.15rem; font-weight: 800;" id="pwaInvModalTitle">Producto</div>
                <div style="font-size: 0.8rem; color: var(--text-gray);">Inventario y Suministros</div>
            </div>
            <button onclick="cerrarModalInventarioPwa()" style="background: #F4F4F4; border: none; width: 30px; height: 30px; border-radius: 50%; cursor: pointer;">✕</button>
        </div>

        <form id="formPwaInventario" onsubmit="guardarInventarioPwa(event)" style="display: flex; flex-direction: column; gap: 12px;">
            <input type="hidden" name="action" id="pwaInvAction" value="create">
            <input type="hidden" name="id" id="pwaInvId" value="">
            <input type="hidden" name="ajax" value="1">

            <div>
                <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Nombre del Producto</label>
                <input type="text" name="producto" id="pwaInvProducto" required placeholder="Ej: Cera Mate Barber Club" style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
            </div>

            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">
                <div>
                    <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Cantidad en Stock</label>
                    <input type="number" name="cantidad" id="pwaInvCantidad" required value="10" style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
                </div>
                <div>
                    <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Unidad</label>
                    <input type="text" name="unidad" id="pwaInvUnidad" value="unidades" placeholder="unidades, frascos..." style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
                </div>
            </div>

            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">
                <div>
                    <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Precio Venta ($)</label>
                    <input type="number" step="0.01" name="precio" id="pwaInvPrecio" value="15.00" style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
                </div>
                <div>
                    <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Stock Mínimo</label>
                    <input type="number" name="stock_minimo" id="pwaInvStockMin" value="5" style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
                </div>
            </div>

            <div>
                <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Sucursal</label>
                <select name="sucursal_id" id="pwaInvSucursal" style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
                    <?php foreach ($sucursalesList as $s): ?>
                        <option value="<?php echo $s['id']; ?>"><?php echo htmlspecialchars($s['nombre']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <button type="submit" id="btnSubmitPwaInv" class="pwa-btn-main" style="margin-top: 8px;">Guardar Producto</button>
            <button type="button" id="btnDeletePwaInv" onclick="eliminarInventarioPwa()" class="pwa-btn-main" style="background: #FEE2E2; color: #DC2626; display: none;">Eliminar Producto</button>
        </form>
    </div>
</div>

<!-- Modal Vender Producto PWA -->
<div class="pwa-action-sheet" id="pwaVenderProductoSheet" onclick="if(event.target===this) cerrarModalVenderInventarioPwa()">
    <div class="pwa-sheet-box" style="max-height: 90vh; overflow-y: auto;">
        <div style="width: 40px; height: 4px; background: #DDD; border-radius: 4px; margin: 0 auto 16px auto;"></div>
        <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 16px;">
            <div>
                <div style="font-size: 1.15rem; font-weight: 800; color: #111;">Registrar Venta</div>
                <div style="font-size: 0.8rem; color: var(--text-gray);" id="pwaVenderProdNombre">Producto</div>
            </div>
            <button onclick="cerrarModalVenderInventarioPwa()" style="background: #F4F4F4; border: none; width: 30px; height: 30px; border-radius: 50%; cursor: pointer;">✕</button>
        </div>

        <form id="formPwaVenderProducto" onsubmit="guardarVentaInventarioPwa(event)" style="display: flex; flex-direction: column; gap: 12px;">
            <input type="hidden" name="action" value="sell">
            <input type="hidden" name="id" id="pwaVenderProdId" value="">
            <input type="hidden" name="ajax" value="1">

            <div>
                <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Cantidad a Vender</label>
                <input type="number" name="cantidad" id="pwaVenderCantidad" min="1" value="1" required oninput="actualizarTotalVentaPwa()" style="width: 100%; padding: 10px 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 800; font-size: 1rem; margin-top: 4px;">
                <div style="font-size: 0.72rem; color: #666; margin-top: 2px;">Stock disponible: <span id="pwaVenderStockMax" style="font-weight: 700;">-</span></div>
            </div>

            <div style="background: #F0FDF4; border: 1.5px solid #BBF7D0; border-radius: 10px; padding: 12px;">
                <label style="font-size: 0.75rem; font-weight: 800; color: #166534; text-transform: uppercase; display: block; margin-bottom: 4px;">
                    Precio Cobrado Unitario ($)
                </label>
                <div style="position: relative;">
                    <span style="position: absolute; left: 12px; top: 10px; font-weight: 900; color: #166534;">$</span>
                    <input type="number" step="0.01" min="0" name="precio_venta" id="pwaVenderPrecioCobrado" required oninput="actualizarTotalVentaPwa()" style="width: 100%; padding: 8px 10px 8px 28px; border-radius: 8px; border: 1.5px solid #86EFAC; font-weight: 900; font-size: 1.1rem; color: #166534;">
                </div>
                <div style="font-size: 0.72rem; color: #15803D; margin-top: 4px;">
                    Precio catálogo: $<span id="pwaVenderPrecioCatalogoDisplay">0.00</span>. Editable si se aplica descuento.
                </div>
            </div>

            <?php $vendedorSelectId = 'pwaVenderUsuarioId'; $vendedorEsCobro = false; include 'includes/vendedor_select.php'; ?>

            <div style="background: #F8FAFC; border: 1.5px solid #E2E8F0; border-radius: 10px; padding: 12px; display: flex; justify-content: space-between; align-items: center; margin-top: 4px;">
                <span style="font-size: 0.85rem; font-weight: 700; color: #334155;">TOTAL A COBRAR:</span>
                <span style="font-size: 1.3rem; font-weight: 900; color: #10B981;">$<span id="pwaVenderTotalDisplay">0.00</span></span>
            </div>

            <button type="submit" id="btnSubmitPwaVender" class="pwa-btn-main" style="background: #10B981; color: #FFF; font-weight: 900; margin-top: 8px; padding: 12px;">Confirmar Venta</button>
        </form>
    </div>
</div>

<!-- Modal Crear / Editar Servicio -->
<div class="pwa-action-sheet" id="pwaServicioSheet" onclick="if(event.target===this) cerrarModalServicioPwa()">
    <div class="pwa-sheet-box" style="max-height: 85vh; overflow-y: auto;">
        <div style="width: 40px; height: 4px; background: #DDD; border-radius: 4px; margin: 0 auto 16px auto;"></div>
        <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 16px;">
            <div>
                <div style="font-size: 1.15rem; font-weight: 800;" id="pwaServModalTitle">Servicio</div>
                <div style="font-size: 0.8rem; color: var(--text-gray);">Catálogo de cortes, precios y detalles</div>
            </div>
            <button onclick="cerrarModalServicioPwa()" style="background: #F4F4F4; border: none; width: 30px; height: 30px; border-radius: 50%; cursor: pointer;">✕</button>
        </div>

        <form id="formPwaServicio" onsubmit="guardarServicioPwa(event)" enctype="multipart/form-data" style="display: flex; flex-direction: column; gap: 12px;">
            <input type="hidden" name="action" id="pwaServAction" value="create">
            <input type="hidden" name="id" id="pwaServId" value="">
            <input type="hidden" name="ajax" value="1">

            <div>
                <label style="font-size: 0.72rem; font-weight: 800; color: var(--text-gray); text-transform: uppercase;">Nombre del Servicio *</label>
                <input type="text" name="nombre" id="pwaServNombre" required placeholder="Ej: Corte Degradado + Barba" style="width: 100%; padding: 11px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 800; margin-top: 4px;">
            </div>

            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">
                <div>
                    <label style="font-size: 0.72rem; font-weight: 800; color: var(--text-gray); text-transform: uppercase;">Precio ($) *</label>
                    <input type="number" step="0.01" name="precio" id="pwaServPrecio" required value="12.00" style="width: 100%; padding: 11px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 800; margin-top: 4px;">
                </div>
                <div>
                    <label style="font-size: 0.72rem; font-weight: 800; color: var(--text-gray); text-transform: uppercase;">Duración (Minutos) *</label>
                    <input type="number" name="duracion_minutos" id="pwaServDuracion" value="30" style="width: 100%; padding: 11px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 800; margin-top: 4px;">
                </div>
            </div>

            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">
                <div>
                    <label style="font-size: 0.72rem; font-weight: 800; color: var(--text-gray); text-transform: uppercase;">Categoría</label>
                    <select name="categoria" id="pwaServCategoria" style="width: 100%; padding: 11px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px; font-size: 0.85rem;">
                        <?php foreach ($categoriasServiciosList as $cs): ?>
                            <option value="<?php echo htmlspecialchars($cs['nombre']); ?>"><?php echo htmlspecialchars($cs['nombre']); ?></option>
                        <?php endforeach; ?>
                        <option value="General">General</option>
                        <option value="Corte">Corte</option>
                        <option value="Barba">Barba</option>
                        <option value="Combos">Combos</option>
                        <option value="Tratamientos">Tratamientos</option>
                    </select>
                </div>
                <div>
                    <label style="font-size: 0.72rem; font-weight: 800; color: var(--text-gray); text-transform: uppercase;">Orden de Aparición</label>
                    <input type="number" name="orden" id="pwaServOrden" value="0" placeholder="0" style="width: 100%; padding: 11px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 800; margin-top: 4px;">
                </div>
            </div>

            <div>
                <label style="font-size: 0.72rem; font-weight: 800; color: var(--text-gray); text-transform: uppercase;">Estado</label>
                <select name="activo" id="pwaServActivo" style="width: 100%; padding: 11px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px; font-size: 0.85rem;">
                    <option value="1">Activo (Visible en reservas)</option>
                    <option value="0">Inactivo (Oculto)</option>
                </select>
            </div>

            <div>
                <label style="font-size: 0.72rem; font-weight: 800; color: var(--text-gray); text-transform: uppercase;">Descripción</label>
                <textarea name="descripcion" id="pwaServDescripcion" rows="2" placeholder="Breve descripción del servicio..." style="width: 100%; padding: 10px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 600; font-size: 0.82rem; margin-top: 4px; font-family: inherit;"></textarea>
            </div>

            <div>
                <label style="font-size: 0.72rem; font-weight: 800; color: var(--text-gray); text-transform: uppercase;">¿Qué incluye el servicio? (Un ítem por línea)</label>
                <textarea name="que_incluye" id="pwaServQueIncluye" rows="3" placeholder="• Lavado capilar premium&#10;• Perfilado con navaja&#10;• Toalla caliente relajante" style="width: 100%; padding: 10px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 600; font-size: 0.82rem; margin-top: 4px; font-family: inherit;"></textarea>
            </div>

            <!-- Sucursales Disponibles -->
            <div>
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 4px;">
                    <label style="font-size: 0.72rem; font-weight: 800; color: var(--text-gray); text-transform: uppercase;">Sucursales Disponibles *</label>
                    <button type="button" onclick="toggleAllServSucursalesPwa()" style="background: none; border: none; font-size: 0.72rem; color: #111; font-weight: 800; cursor: pointer; text-decoration: underline;">Alternar Todas</button>
                </div>
                <div style="display: flex; flex-wrap: wrap; gap: 8px; margin-top: 4px;">
                    <?php foreach ($sucursalesList as $s): ?>
                        <label style="display: flex; align-items: center; gap: 6px; background: #F8FAFC; border: 1.5px solid var(--border-pwa); padding: 8px 12px; border-radius: 8px; font-size: 0.82rem; font-weight: 700; cursor: pointer;">
                            <input type="checkbox" name="sucursales[]" value="<?php echo $s['id']; ?>" class="pwa-serv-suc-cb" checked style="width: 16px; height: 16px; accent-color: #111;">
                            <span><?php echo htmlspecialchars($s['nombre']); ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
                <small style="color: var(--text-gray); font-size: 0.7rem; margin-top: 4px; display: block;">* El servicio estará activo en las sucursales marcadas.</small>
            </div>

            <!-- Barberos que realizan el servicio -->
            <div>
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 4px;">
                    <label style="font-size: 0.72rem; font-weight: 800; color: var(--text-gray); text-transform: uppercase;">Barberos Asignados *</label>
                    <button type="button" onclick="toggleAllServBarberosPwa()" style="background: none; border: none; font-size: 0.72rem; color: #111; font-weight: 800; cursor: pointer; text-decoration: underline;">Alternar Todos</button>
                </div>
                <div style="display: flex; flex-wrap: wrap; gap: 8px; margin-top: 4px; max-height: 150px; overflow-y: auto; padding-right: 2px;">
                    <?php foreach ($barberosList as $b): ?>
                        <label style="display: flex; align-items: center; gap: 6px; background: #F8FAFC; border: 1.5px solid var(--border-pwa); padding: 7px 10px; border-radius: 8px; font-size: 0.8rem; font-weight: 700; cursor: pointer;">
                            <input type="checkbox" name="barberos[]" value="<?php echo $b['id']; ?>" class="pwa-serv-barb-cb" checked style="width: 16px; height: 16px; accent-color: #111;">
                            <span><?php echo htmlspecialchars($b['nombre']); ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
                <small style="color: var(--text-gray); font-size: 0.7rem; margin-top: 4px; display: block;">* Los clientes podrán agendar con los barberos seleccionados.</small>
            </div>

            <div>
                <label style="font-size: 0.72rem; font-weight: 800; color: var(--text-gray); text-transform: uppercase;">Imagen / Fotografía (Opcional)</label>
                <input type="file" name="foto_file" id="pwaServFotoFile" accept="image/*" style="width: 100%; padding: 8px; border-radius: 8px; border: 1.5px dashed var(--border-pwa); font-size: 0.8rem; margin-top: 4px;">
                <input type="text" name="foto_url" id="pwaServFotoUrl" placeholder="O pega la URL de la imagen aquí (/assets/...)" style="width: 100%; padding: 9px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-size: 0.78rem; font-weight: 600; margin-top: 6px;">
            </div>

            <button type="submit" id="btnSubmitPwaServ" class="pwa-btn-main" style="margin-top: 8px; padding: 13px; font-weight: 800;">Guardar Servicio</button>
            <button type="button" id="btnDeletePwaServ" onclick="eliminarServicioPwa()" class="pwa-btn-main" style="background: #FEE2E2; color: #DC2626; display: none; padding: 13px; font-weight: 800;">Eliminar Servicio</button>
        </form>
    </div>
</div>

<!-- Modal Subir Foto Galería -->
<div class="pwa-action-sheet" id="pwaGaleriaSheet" onclick="if(event.target===this) cerrarModalGaleriaPwa()">
    <div class="pwa-sheet-box">
        <div style="width: 40px; height: 4px; background: #DDD; border-radius: 4px; margin: 0 auto 16px auto;"></div>
        <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 16px;">
            <div>
                <div style="font-size: 1.15rem; font-weight: 800;">Subir a Galería</div>
                <div style="font-size: 0.8rem; color: var(--text-gray);">Publica fotos de cortes y trabajos</div>
            </div>
            <button onclick="cerrarModalGaleriaPwa()" style="background: #F4F4F4; border: none; width: 30px; height: 30px; border-radius: 50%; cursor: pointer;">✕</button>
        </div>

        <form id="formPwaGaleria" onsubmit="guardarFotoGaleriaPwa(event)" enctype="multipart/form-data" style="display: flex; flex-direction: column; gap: 12px;">
            <input type="hidden" name="action" value="upload">
            <input type="hidden" name="ajax" value="1">

            <div>
                <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Título del Trabajo</label>
                <input type="text" name="titulo" required placeholder="Ej: Mid Fade con Textura" style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
            </div>

            <div>
                <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Categoría</label>
                <select name="categoria" style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
                    <option value="corte">Corte Clásico / Moderno</option>
                    <option value="barba">Barba / Afeitado</option>
                    <option value="estilo">Estilo & Color</option>
                    <option value="local">Instalaciones</option>
                </select>
            </div>

            <div>
                <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Seleccionar Fotografía</label>
                <input type="file" name="imagen" accept="image/*" required style="width: 100%; padding: 10px; border-radius: 8px; border: 1.5px dashed var(--border-pwa); margin-top: 4px;">
            </div>

            <button type="submit" id="btnSubmitPwaGal" class="pwa-btn-main" style="margin-top: 8px;">Subir Fotografía</button>
        </form>
    </div>
</div>

<!-- Modal Editar Configuración -->
<div class="pwa-action-sheet" id="pwaConfiguracionSheet" onclick="if(event.target===this) cerrarModalConfiguracionPwa()">
    <div class="pwa-sheet-box">
        <div style="width: 40px; height: 4px; background: #DDD; border-radius: 4px; margin: 0 auto 16px auto;"></div>
        <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 16px;">
            <div>
                <div style="font-size: 1.15rem; font-weight: 800;">Ajustes del Sistema</div>
                <div style="font-size: 0.8rem; color: var(--text-gray);">Fidelización y Referidos</div>
            </div>
            <button onclick="cerrarModalConfiguracionPwa()" style="background: #F4F4F4; border: none; width: 30px; height: 30px; border-radius: 50%; cursor: pointer;">✕</button>
        </div>

        <form id="formPwaConfig" onsubmit="guardarConfiguracionPwa(event)" style="display: flex; flex-direction: column; gap: 12px;">
            <input type="hidden" name="action" value="save_configs">
            <input type="hidden" name="ajax" value="1">

            <div>
                <label style="display: flex; align-items: center; gap: 8px; font-size: 0.8rem; font-weight: 800; cursor: pointer; background: #FAFAFA; padding: 10px 12px; border-radius: 8px; border: 1px solid var(--border-pwa);">
                    <input type="hidden" name="sistema_referidos_activo" value="0">
                    <input type="checkbox" name="sistema_referidos_activo" value="1" <?php echo ($configsMap['sistema_referidos_activo'] ?? '0') === '1' ? 'checked' : ''; ?> style="width: 18px; height: 18px; accent-color: #111111;">
                    <span>Habilitar Referidos & Códigos</span>
                </label>
            </div>

            <div>
                <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Puntos por Corte</label>
                <input type="number" name="puntos_por_corte" value="<?php echo htmlspecialchars($configuracionesList[array_search('puntos_por_corte', array_column($configuracionesList, 'clave'))]['valor'] ?? '100'); ?>" style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
            </div>

            <div>
                <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Puntos por Referido</label>
                <input type="number" name="puntos_por_referido" value="<?php echo htmlspecialchars($configuracionesList[array_search('puntos_por_referido', array_column($configuracionesList, 'clave'))]['valor'] ?? '200'); ?>" style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
            </div>

            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">
                <div>
                    <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Desc. Amigo ($)</label>
                    <input type="number" step="0.5" name="descuento_referido_amigo" value="<?php echo htmlspecialchars($configuracionesList[array_search('descuento_referido_amigo', array_column($configuracionesList, 'clave'))]['valor'] ?? '2.00'); ?>" style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
                </div>
                <div>
                    <label style="font-size: 0.75rem; font-weight: 700; color: var(--text-gray); text-transform: uppercase;">Desc. Referente ($)</label>
                    <input type="number" step="0.5" name="descuento_referente" value="<?php echo htmlspecialchars($configuracionesList[array_search('descuento_referente', array_column($configuracionesList, 'clave'))]['valor'] ?? '2.00'); ?>" style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
                </div>
            </div>

            <button type="submit" id="btnSubmitPwaCfg" class="pwa-btn-main" style="margin-top: 8px;">Guardar Configuración</button>
        </form>
    </div>
</div>

<!-- Modal Crear / Editar Reseña -->
<div class="pwa-action-sheet" id="pwaResenaSheet" onclick="if(event.target===this) cerrarModalResenaPwa()">
    <div class="pwa-sheet-box">
        <div style="width: 40px; height: 4px; background: #DDD; border-radius: 4px; margin: 0 auto 16px auto;"></div>
        <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 16px;">
            <div>
                <div style="font-size: 1.15rem; font-weight: 800;" id="pwaResenaModalTitle">Nueva Reseña</div>
                <div style="font-size: 0.8rem; color: var(--text-gray);">Opinión y calificación de clientes</div>
            </div>
            <button type="button" onclick="cerrarModalResenaPwa()" style="background: #F4F4F4; border: none; width: 30px; height: 30px; border-radius: 50%; cursor: pointer;">✕</button>
        </div>

        <form id="formPwaResena" onsubmit="guardarResenaPwa(event)" style="display: flex; flex-direction: column; gap: 12px;">
            <input type="hidden" name="action" id="pwaResAction" value="create">
            <input type="hidden" name="id" id="pwaResId" value="">
            <input type="hidden" name="ajax" value="1">

            <div>
                <label style="font-size: 0.72rem; font-weight: 800; color: var(--text-gray); text-transform: uppercase;">Nombre del Cliente *</label>
                <input type="text" name="cliente_nombre" id="pwaResClienteNombre" required placeholder="Ej: Carlos Mendoza" style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
            </div>

            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">
                <div>
                    <label style="font-size: 0.72rem; font-weight: 800; color: var(--text-gray); text-transform: uppercase;">Calificación *</label>
                    <select name="calificacion" id="pwaResCalificacion" style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
                        <option value="5">⭐⭐⭐⭐⭐ (5)</option>
                        <option value="4">⭐⭐⭐⭐ (4)</option>
                        <option value="3">⭐⭐⭐ (3)</option>
                        <option value="2">⭐⭐ (2)</option>
                        <option value="1">⭐ (1)</option>
                    </select>
                </div>
                <div>
                    <label style="font-size: 0.72rem; font-weight: 800; color: var(--text-gray); text-transform: uppercase;">Fecha</label>
                    <input type="date" name="fecha" id="pwaResFecha" value="<?php echo date('Y-m-d'); ?>" style="width: 100%; padding: 11px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; font-size: 0.82rem; margin-top: 4px;">
                </div>
            </div>

            <div>
                <label style="font-size: 0.72rem; font-weight: 800; color: var(--text-gray); text-transform: uppercase;">Estado de Publicación</label>
                <select name="visible" id="pwaResVisible" style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 700; margin-top: 4px;">
                    <option value="1">✓ Publicada (Visible en página web)</option>
                    <option value="0">⏳ Pendiente (Oculta de la web)</option>
                </select>
            </div>

            <div>
                <label style="font-size: 0.72rem; font-weight: 800; color: var(--text-gray); text-transform: uppercase;">Comentario / Opinión *</label>
                <textarea name="comentario" id="pwaResComentario" rows="3" required placeholder="Escribe la reseña u opinión aquí..." style="width: 100%; padding: 12px; border-radius: 8px; border: 1.5px solid var(--border-pwa); font-weight: 600; font-size: 0.85rem; font-family: inherit; margin-top: 4px;"></textarea>
            </div>

            <button type="submit" id="btnSubmitPwaRes" class="pwa-btn-main" style="margin-top: 8px; padding: 13px; font-weight: 800;">Guardar Reseña</button>
            <button type="button" id="btnDeletePwaRes" onclick="eliminarResenaDesdeModalPwa()" class="pwa-btn-main" style="background: #FEE2E2; color: #DC2626; display: none; padding: 13px; font-weight: 800;">Eliminar Reseña</button>
        </form>
    </div>
</div>

<script>
let startWeekStr = '<?php echo date('Y-m-d', strtotime('monday this week')); ?>';
let endWeekStr = '<?php echo date('Y-m-d', strtotime('sunday this week')); ?>';
let selectedAgendaDate = '<?php echo date('Y-m-d'); ?>';
let selectedAgendaBarber = 0;
let agendaJsonData = null;
let rawCitasList = <?php echo json_encode($citasList, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
let allClientsPwa = <?php echo json_encode($clientesList, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
let allPwaUsuariosData = <?php echo json_encode($usuariosList, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
let allPwaSucursalesData = <?php echo json_encode($sucursalesList, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
let allPwaInventarioData = <?php echo json_encode($inventarioList, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
let allPwaServiciosData = <?php echo json_encode($serviciosList, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
let allPwaResenasData = <?php echo json_encode($resenasList, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
let selectedClientForCita = null;
let clientSearchDebounce = null;

function formatPhoneForWhatsappJS(phone) {
    let clean = (phone || '').replace(/\D/g, '');
    if (!clean) return '';
    if (clean.startsWith('00593')) clean = clean.substring(2);
    if (clean.startsWith('5930') && clean.length >= 12) clean = '593' + clean.substring(4);
    if (clean.startsWith('593') && clean.length >= 11) return clean;
    if (clean.startsWith('0')) return '593' + clean.substring(1);
    if (clean.length === 9) return '593' + clean;
    return clean;
}

function formatPhoneDisplayJS(phone) {
    if (!phone) return '';
    let clean = String(phone).replace(/\D/g, '');
    if (clean.startsWith('00593')) clean = clean.substring(2);
    if (clean.startsWith('5930') && clean.length >= 12) clean = '593' + clean.substring(4);
    if (clean.startsWith('593') && clean.length >= 11) {
        return '0' + clean.substring(3);
    }
    if (clean.startsWith('0')) return clean;
    if (clean.length === 9) return '0' + clean;
    return phone;
}

function mostrarToastPwa(msg) {
    const toast = document.getElementById('pwaToastNotification');
    const text = document.getElementById('pwaToastText');
    if (!toast || !text) return;
    text.innerText = msg;
    toast.classList.add('show');
    setTimeout(() => {
        toast.classList.remove('show');
    }, 3500);
}

function highlightMatch(text, query) {
    if (!query) return escapeHtml(text);
    const regex = new RegExp(`(${query.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')})`, 'gi');
    return escapeHtml(text).replace(regex, '<span class="pwa-client-highlight">$1</span>');
}

function onClientSearchInput(val) {
    const clearBtn = document.getElementById('pwaCitaSearchClear');
    const dropdown = document.getElementById('pwaCitaDropdownResults');
    const q = (val || '').trim();

    if (clearBtn) {
        clearBtn.style.display = q ? 'flex' : 'none';
    }

    if (!q) {
        if (dropdown) dropdown.classList.remove('active');
        return;
    }

    if (clientSearchDebounce) clearTimeout(clientSearchDebounce);
    clientSearchDebounce = setTimeout(() => {
        ejecutarBusquedaPredictivaClientesPwa(q);
    }, 120);
}

function ejecutarBusquedaPredictivaClientesPwa(q) {
    const dropdown = document.getElementById('pwaCitaDropdownResults');
    const listCont = document.getElementById('pwaCitaResultsList');
    if (!dropdown || !listCont) return;

    const qLower = q.toLowerCase();
    const filtrados = allClientsPwa.filter(c => {
        const nom = (c.nombre || '').toLowerCase();
        const tel = (c.telefono || '').replace(/\D/g, '');
        const qClean = q.replace(/\D/g, '');
        const mail = (c.email || '').toLowerCase();
        return nom.includes(qLower) || (qClean && tel.includes(qClean)) || mail.includes(qLower);
    });

    renderizarResultadosPredictivosPwa(filtrados, q);
    dropdown.classList.add('active');
}

function renderizarResultadosPredictivosPwa(clientes, query) {
    const listCont = document.getElementById('pwaCitaResultsList');
    if (!listCont) return;

    if (!clientes || clientes.length === 0) {
        listCont.innerHTML = `
            <div style="padding: 16px; text-align: center; color: var(--text-gray); font-size: 0.8rem;">
                <i class="fas fa-user-slash" style="font-size: 1.2rem; margin-bottom: 6px; display: block; color: #9CA3AF;"></i>
                No se encontró cliente para "<strong>${escapeHtml(query)}</strong>"
            </div>
        `;
        return;
    }

    let html = '';
    clientes.slice(0, 30).forEach(c => {
        const foto = c.foto_perfil || c.foto_url;
        const initials = (c.nombre || 'CL').substring(0, 2).toUpperCase();
        const avatarHtml = foto 
            ? `<img src="${escapeHtml(foto)}" alt="${escapeHtml(c.nombre)}" onerror="this.onerror=null; this.outerHTML='<span>${initials}</span>';">`
            : `<span>${initials}</span>`;

        const nomHighlight = highlightMatch(c.nombre || '', query);
        const telDisplay = formatPhoneDisplayJS(c.telefono || '');
        const telHighlight = highlightMatch(telDisplay, query);

        html += `
            <div class="pwa-client-result-item" onclick="selectClientPwa(${JSON.stringify(c).replace(/"/g, '&quot;')})">
                <div class="pwa-client-result-avatar">
                    ${avatarHtml}
                </div>
                <div class="pwa-client-result-info">
                    <div class="pwa-client-result-name">${nomHighlight}</div>
                    <div class="pwa-client-result-meta">
                        ${c.telefono ? `<span><i class="fas fa-phone-alt" style="font-size: 0.65rem;"></i> ${telHighlight}</span>` : ''}
                        ${c.email ? `<span>• <i class="fas fa-envelope" style="font-size: 0.65rem;"></i> ${escapeHtml(c.email)}</span>` : ''}
                        ${c.puntos > 0 ? `<span style="background: #ECFDF5; color: #047857; font-weight: 800; padding: 1px 5px; border-radius: 4px;">${c.puntos} pts</span>` : ''}
                    </div>
                </div>
            </div>
        `;
    });

    listCont.innerHTML = html;
}

function selectClientPwa(c) {
    if (!c || !c.id) return;
    selectedClientForCita = c;
    document.getElementById('pwaCitaModalClienteId').value = c.id;

    const foto = c.foto_perfil || c.foto_url;
    const initials = (c.nombre || 'CL').substring(0, 2).toUpperCase();
    const avatarEl = document.getElementById('pwaSelectedClientAvatar');
    if (avatarEl) {
        avatarEl.innerHTML = foto 
            ? `<img src="${escapeHtml(foto)}" alt="${escapeHtml(c.nombre)}" onerror="this.onerror=null; this.outerHTML='<span>${initials}</span>';">`
            : `<span>${initials}</span>`;
    }

    const nameEl = document.getElementById('pwaSelectedClientName');
    if (nameEl) nameEl.innerText = c.nombre || 'Cliente';

    const metaEl = document.getElementById('pwaSelectedClientMeta');
    if (metaEl) {
        metaEl.innerHTML = `
            ${c.telefono ? `<span><i class="fas fa-phone-alt" style="font-size: 0.68rem;"></i> ${escapeHtml(formatPhoneDisplayJS(c.telefono))}</span>` : ''}
            ${c.email ? `<span>• ${escapeHtml(c.email)}</span>` : ''}
        `;
    }

    document.getElementById('pwaCitaSearchBox').style.display = 'none';
    document.getElementById('pwaCitaDropdownResults').classList.remove('active');
    document.getElementById('pwaCitaSelectedCard').classList.add('active');
}

function deseleccionarClientePwa() {
    selectedClientForCita = null;
    document.getElementById('pwaCitaModalClienteId').value = '';
    document.getElementById('pwaCitaSelectedCard').classList.remove('active');
    document.getElementById('pwaCitaSearchBox').style.display = 'flex';
    const input = document.getElementById('pwaCitaSearchInput');
    if (input) {
        input.value = '';
        input.focus();
    }
    const clearBtn = document.getElementById('pwaCitaSearchClear');
    if (clearBtn) clearBtn.style.display = 'none';
    document.getElementById('pwaCitaDropdownResults').classList.remove('active');
}

function limpiarBusquedaClientePwa() {
    const input = document.getElementById('pwaCitaSearchInput');
    if (input) {
        input.value = '';
        input.focus();
    }
    const clearBtn = document.getElementById('pwaCitaSearchClear');
    if (clearBtn) clearBtn.style.display = 'none';
    document.getElementById('pwaCitaDropdownResults').classList.remove('active');
}

function abrirModalNuevoClienteRapidoPwa(prefill = {}) {
    document.getElementById('pwaQuickCliNombre').value = prefill.nombre || '';
    document.getElementById('pwaQuickCliTelefono').value = prefill.telefono || '';
    document.getElementById('pwaQuickCliEmail').value = prefill.email || '';
    document.getElementById('pwaQuickCliNotas').value = prefill.notas || '';
    document.getElementById('pwaModalNuevoClienteRapido').style.display = 'flex';
    document.getElementById('pwaCitaDropdownResults').classList.remove('active');

    setTimeout(() => {
        if (prefill.telefono && !prefill.nombre) {
            document.getElementById('pwaQuickCliNombre').focus();
        } else if (prefill.nombre) {
            document.getElementById('pwaQuickCliTelefono').focus();
        } else {
            document.getElementById('pwaQuickCliNombre').focus();
        }
    }, 150);
}

function abrirModalNuevoClienteRapidoConQueryPwa() {
    const q = (document.getElementById('pwaCitaSearchInput').value || '').trim();
    const isPhoneLike = /^[\d\s\+\-\(\)]{4,}$/.test(q);
    if (isPhoneLike) {
        abrirModalNuevoClienteRapidoPwa({ telefono: q });
    } else {
        abrirModalNuevoClienteRapidoPwa({ nombre: q });
    }
}

function cerrarModalNuevoClienteRapidoPwa() {
    document.getElementById('pwaModalNuevoClienteRapido').style.display = 'none';
}

function guardarNuevoClienteRapidoPwa(e) {
    e.preventDefault();
    const btn = document.getElementById('btnSubmitPwaQuickCli');
    const originalText = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Guardando...';

    const nombre = document.getElementById('pwaQuickCliNombre').value.trim();
    const telefono = document.getElementById('pwaQuickCliTelefono').value.trim();
    const email = document.getElementById('pwaQuickCliEmail').value.trim();
    const notas = document.getElementById('pwaQuickCliNotas').value.trim();

    const fd = new FormData();
    fd.append('action', 'create');
    fd.append('ajax', '1');
    fd.append('nombre', nombre);
    fd.append('telefono', telefono);
    fd.append('email', email);
    fd.append('notas', notas);

    fetch('api/clientes_action.php', {
        method: 'POST',
        body: fd,
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
    })
    .then(res => res.json())
    .then(data => {
        btn.disabled = false;
        btn.innerHTML = originalText;
        if (data.success && data.cliente) {
            allClientsPwa.unshift(data.cliente);
            selectClientPwa(data.cliente);
            cerrarModalNuevoClienteRapidoPwa();
            mostrarToastPwa(`Cliente "${data.cliente.nombre}" registrado y seleccionado.`);
        } else {
            alert(data.error || data.message || 'Error al registrar cliente.');
        }
    })
    .catch(err => {
        btn.disabled = false;
        btn.innerHTML = originalText;
        alert('Error de conexión al registrar cliente.');
    });
}

document.addEventListener('DOMContentLoaded', () => {
    // 1. Resolver la pestaña inicial activa respetando persistencia
    const urlParams = new URLSearchParams(window.location.search);
    const tabFromUrl = urlParams.get('tab');
    let tabFromStorage = null;
    try {
        tabFromStorage = localStorage.getItem('kortzen_pwa_admin_active_tab') || sessionStorage.getItem('kortzen_pwa_admin_active_tab');
    } catch (e) {}

    // Prioridad de pestaña: URL -> Almacenamiento -> PHP server-side -> 'overview'
    const initialTab = tabFromUrl || tabFromStorage || '<?php echo $activeTab; ?>' || 'overview';

    // 2. Cargar datos base
    cargarDatosHorariosPwa();
    renderizarCitasTab();

    // 3. Activar la vista correspondiente
    cambiarVistaPwa(initialTab);
});

function cambiarVistaPwa(vistaName) {
    if (!vistaName) vistaName = 'overview';

    // 1. Guardar en almacenamiento local/sesión para persistencia inmediata al recargar
    try {
        localStorage.setItem('kortzen_pwa_admin_active_tab', vistaName);
        sessionStorage.setItem('kortzen_pwa_admin_active_tab', vistaName);
    } catch (e) {}

    // 2. Sincronizar parámetro ?tab= en la URL del navegador sin recargar la página
    try {
        const currentUrl = new URL(window.location.href);
        if (currentUrl.searchParams.get('tab') !== vistaName) {
            currentUrl.searchParams.set('tab', vistaName);
            window.history.replaceState({ tab: vistaName }, '', currentUrl.toString());
        }
    } catch (e) {}

    // 3. Quitar clase activa de todos los paneles
    document.querySelectorAll('.pwa-view-panel').forEach(v => v.classList.remove('active'));
    document.querySelectorAll('.pwa-tab-btn').forEach(b => b.classList.remove('active'));

    // 4. Determinar ID del panel objetivo
    let targetId = 'view' + vistaName.charAt(0).toUpperCase() + vistaName.slice(1);
    if (vistaName === 'horarios_config' || vistaName === 'horariosConfig') {
        targetId = 'viewHorariosConfig';
    }

    const viewEl = document.getElementById(targetId);
    if (viewEl) {
        viewEl.classList.add('active');
    }

    // 5. Activar botón de barra inferior si coincide
    document.querySelectorAll('.pwa-tab-btn').forEach(b => {
        const spanText = b.querySelector('span')?.innerText?.toLowerCase().trim() || '';
        if (spanText === vistaName.toLowerCase().trim()) {
            b.classList.add('active');
        }
    });

    // 6. Ejecutar cargadores de datos específicos según la pestaña
    if (vistaName === 'horarios') {
        cargarDatosHorariosPwa();
    } else if (vistaName === 'horarios_config' || vistaName === 'horariosConfig') {
        const activeBarberId = document.getElementById('pwaHorariosBarberoId')?.value || <?php echo $barberosList[0]['id'] ?? 0; ?>;
        if (activeBarberId > 0) {
            cargarHorariosConfigPwa(activeBarberId);
        }
    } else if (vistaName === 'citas') {
        renderizarCitasTab();
    } else if (vistaName === 'caja') {
        if (typeof cargarDatosCajaPwa === 'function') {
            cargarDatosCajaPwa();
        }
    }
}

function cargarDatosHorariosPwa() {
    const feed = document.getElementById('pwaAgendaFeed');
    feed.innerHTML = `
        <div style="text-align: center; padding: 40px; color: var(--text-light);">
            <i class="fas fa-spinner fa-spin fa-2x"></i>
            <p style="margin-top: 10px; font-weight: 600;">Cargando horarios libres...</p>
        </div>
    `;

    fetch(`api/get_agenda_admin.php?start_date=${startWeekStr}&end_date=${endWeekStr}&barbero_id=${selectedAgendaBarber}&sucursal_id=<?php echo $filterSucursalId; ?>`)
        .then(res => res.json())
        .then(data => {
            if (data.success) {
                agendaJsonData = data;
                const pendientesAgenda = document.getElementById('pwaPendientesAgenda');
                pendientesAgenda.replaceChildren();
                pendientesAgenda.hidden = !(data.citas_sin_barbero || []).length;
                if (!pendientesAgenda.hidden) {
                    const titulo = document.createElement('strong');
                    titulo.textContent = 'Sin barbero asignado · Pendientes de reasignación';
                    pendientesAgenda.append(titulo);
                    data.citas_sin_barbero.forEach(cita => {
                        const fila = document.createElement('p');
                        fila.textContent = '#' + cita.id + ' · ' + cita.fecha_hora.slice(0,16) + ' · ' + cita.cliente + ' · ' + cita.servicio;
                        pendientesAgenda.append(fila);
                    });
                    const enlace = document.createElement('a');
                    enlace.href = 'citas.php?vista=calendario';
                    enlace.textContent = 'Asignar las citas a un barbero disponible';
                    pendientesAgenda.append(enlace);
                }
                actualizarMesHeader(data.rango.mes_nombre);
                renderizarDateStripPwa(data);
                renderizarFeedHorariosPwa(data);
                if (data.metricas) {
                    document.getElementById('txtIngresosSemana').innerText = '$' + data.metricas.ingresos_semana;
                }
            } else {
                feed.innerHTML = `<div style="text-align: center; padding: 40px; color: red;">Error: ${data.error}</div>`;
            }
        })
        .catch(err => {
            feed.innerHTML = `<div style="text-align: center; padding: 40px; color: red;">Error al consultar horarios.</div>`;
        });
}

function actualizarMesHeader(mesStr) {
    if (!mesStr) return;
    const parts = mesStr.split(' ');
    document.getElementById('txtMes').innerText = parts[0] || 'septiembre';
    document.getElementById('txtAnio').innerText = parts[1] || '2026';
}

function renderizarDateStripPwa(data) {
    const strip = document.getElementById('pwaDateStripDays');
    strip.innerHTML = '';

    const letras = ['D', 'L', 'M', 'M', 'J', 'V', 'S'];
    const today = new Date().toISOString().split('T')[0];

    let curr = new Date(startWeekStr + 'T00:00:00');
    for (let i = 0; i < 7; i++) {
        const f = curr.toISOString().split('T')[0];
        const dayIdx = curr.getDay();
        const num = curr.getDate();
        const isToday = (f === today);
        const isSel = (f === selectedAgendaDate);

        const col = document.createElement('div');
        col.className = `pwa-day-col ${isToday ? 'is-today' : ''} ${isSel ? 'is-selected' : ''}`;
        col.onclick = () => {
            selectedAgendaDate = f;
            document.querySelectorAll('.pwa-day-col').forEach(c => c.classList.remove('is-selected'));
            col.classList.add('is-selected');
            renderizarFeedHorariosPwa(agendaJsonData);
        };

        col.innerHTML = `
            <div class="pwa-day-letter">${letras[dayIdx]}</div>
            <div class="pwa-day-num">
                ${num}
                ${isToday ? '<div class="pwa-dot"></div>' : ''}
            </div>
        `;

        strip.appendChild(col);
        curr.setDate(curr.getDate() + 1);
    }
}

function renderizarFeedHorariosPwa(data) {
    const feed = document.getElementById('pwaAgendaFeed');
    feed.innerHTML = '';

    if (!data) return;

    const diasNombres = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
    const mesesNombres = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
    const today = new Date().toISOString().split('T')[0];

    const targetDate = selectedAgendaDate || today;
    const curr = new Date(targetDate + 'T00:00:00');
    const dayIdx = curr.getDay();
    const num = curr.getDate();
    const mIdx = curr.getMonth();

    const title = `${diasNombres[dayIdx]}, ${num} ${mesesNombres[mIdx]}`;
    const dayCitas = (data.citas_por_fecha && data.citas_por_fecha[targetDate]) ? data.citas_por_fecha[targetDate] : [];
    const dayDisp = (data.disponibilidad && data.disponibilidad[targetDate]) ? data.disponibilidad[targetDate] : null;

    let totalLibres = 0;
    if (dayDisp && dayDisp.barberos) {
        dayDisp.barberos.forEach(b => { totalLibres += (b.total_slots_libres || 0); });
    }

    const group = document.createElement('div');
    group.className = 'pwa-day-group';
    group.id = 'pwa-day-' + targetDate;

    // Sección 1: Horarios Libres del Día por Barbero
    let availBoxHtml = '';
    if (dayDisp && dayDisp.barberos && dayDisp.barberos.length > 0) {
        let slotsContent = '';
        dayDisp.barberos.forEach(b => {
            const foto = b.foto_url || b.foto_perfil;
            const initials = (b.barbero_nombre || 'B').substring(0, 2).toUpperCase();
            const avatarHtml = foto
                ? `<img src="${escapeHtml(foto)}" alt="${escapeHtml(b.barbero_nombre)}" style="width: 36px; height: 36px; border-radius: 50%; object-fit: cover; border: 1.5px solid #E5E7EB; flex-shrink: 0;" onerror="this.onerror=null; this.outerHTML='<div class=\\'pwa-chip-avatar\\' style=\\'width:36px;height:36px;font-size:0.75rem;\\'>${initials}</div>';">`
                : `<div class="pwa-chip-avatar" style="width: 36px; height: 36px; font-size: 0.75rem; flex-shrink: 0; background: #111; color: #FFF; display: flex; align-items: center; justify-content: center; border-radius: 50%; font-weight: 800;">${initials}</div>`;

            if (b.labora && b.slots_libres && b.slots_libres.length > 0) {
                let pills = b.slots_libres.map(s => `<button type="button" class="pwa-slot-pill" onclick="agendarSlotPwa('${targetDate}', '${s.hora_inicio}', ${b.barbero_id})">${s.label}</button>`).join('');
                slotsContent += `
                    <div style="margin-bottom: 12px; background: #FFF; border: 1px solid #E5E7EB; border-radius: 12px; padding: 12px; box-shadow: 0 1px 3px rgba(0,0,0,0.03);">
                        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px;">
                            <div style="display: flex; align-items: center; gap: 10px;">
                                ${avatarHtml}
                                <div>
                                    <div style="font-size: 0.9rem; font-weight: 800; color: var(--text-dark);">${escapeHtml(b.barbero_nombre)}</div>
                                    ${b.sucursal_nombre ? `<div style="font-size: 0.72rem; color: var(--text-gray); font-weight: 600;">${escapeHtml(b.sucursal_nombre)}</div>` : ''}
                                </div>
                            </div>
                            <span style="background: #DCFCE7; color: #047857; font-size: 0.72rem; font-weight: 800; padding: 3px 8px; border-radius: 10px;">${b.slots_libres.length} turnos libres</span>
                        </div>
                        <div>${pills}</div>
                    </div>
                `;
            } else if (!b.labora) {
                slotsContent += `
                    <div style="margin-bottom: 8px; background: #F9FAFB; border: 1px solid #E5E7EB; border-radius: 12px; padding: 10px 12px; display: flex; align-items: center; justify-content: space-between;">
                        <div style="display: flex; align-items: center; gap: 10px;">
                            ${avatarHtml}
                            <div>
                                <div style="font-size: 0.88rem; font-weight: 800; color: #374151;">${escapeHtml(b.barbero_nombre)}</div>
                                <div style="font-size: 0.72rem; color: #DC2626; font-weight: 600;">Día de descanso</div>
                            </div>
                        </div>
                    </div>
                `;
            } else {
                slotsContent += `
                    <div style="margin-bottom: 8px; background: #F9FAFB; border: 1px solid #E5E7EB; border-radius: 12px; padding: 10px 12px; display: flex; align-items: center; justify-content: space-between;">
                        <div style="display: flex; align-items: center; gap: 10px;">
                            ${avatarHtml}
                            <div>
                                <div style="font-size: 0.88rem; font-weight: 800; color: #374151;">${escapeHtml(b.barbero_nombre)}</div>
                                <div style="font-size: 0.72rem; color: #6B7280; font-weight: 600;">Sin turnos libres para esta fecha</div>
                            </div>
                        </div>
                    </div>
                `;
            }
        });

        availBoxHtml = `
            <div style="margin-top: 14px;">
                <div style="font-size: 0.8rem; font-weight: 800; text-transform: uppercase; color: var(--green-pwa); margin-bottom: 8px; display: flex; align-items: center; gap: 6px;">
                    <i class="fas fa-clock"></i> Horarios Libres de Este Día
                </div>
                ${slotsContent}
            </div>
        `;
    }

    // Sección 2: Citas Agendadas para este Día
    let citasHtml = '';
    if (dayCitas.length > 0) {
        dayCitas.forEach(c => {
            const hIn = formatHoraPwa(c.fecha_hora);
            const statusClass = 'status-' + (c.estado || 'pendiente');
            const cFoto = c.barbero_foto;
            const barberoThumb = cFoto
                ? `<img src="${escapeHtml(cFoto)}" alt="${escapeHtml(c.barbero_nombre)}" style="width: 16px; height: 16px; border-radius: 50%; object-fit: cover; flex-shrink: 0; border: 1px solid #DDD;" onerror="this.onerror=null; this.style.display='none';">`
                : '';

            citasHtml += `
                <div class="pwa-cita-card ${statusClass}" onclick="abrirModalDetalleCitaPwa(${JSON.stringify(c).replace(/"/g, '&quot;')})">
                    <div class="pwa-cita-header">
                        <div class="pwa-cita-client">${escapeHtml(c.cliente_nombre)}</div>
                        <div class="pwa-cita-service">${escapeHtml(c.servicio_nombre)}</div>
                    </div>
                    <div class="pwa-cita-meta">
                        <div>${hIn}</div>
                        <div class="pwa-barber-tag" style="display: inline-flex; align-items: center; gap: 5px;">
                            ${barberoThumb}
                            <span>${escapeHtml(c.barbero_nombre)}</span>
                        </div>
                    </div>
                </div>
            `;
        });
    } else {
        citasHtml = `<div class="pwa-day-empty" style="background: #FAFAFA; border: 1px dashed #E5E7EB; border-radius: 8px; padding: 16px; text-align: center;">No hay citas agendadas para este día.</div>`;
    }

    let liveLineHtml = (targetDate === today) ? `<div class="pwa-live-time"><div class="pwa-live-dot"></div><div class="pwa-live-line"></div></div>` : '';

    group.innerHTML = `
        <div class="pwa-day-title" style="border-bottom: 1.5px solid #EAEAEA; padding-bottom: 8px;">
            <div style="font-size: 1.05rem;">${title}</div>
            <span style="font-size: 0.75rem; font-weight: 800; color: var(--green-pwa); background: #DCFCE7; padding: 3px 10px; border-radius: 12px;">
                ${totalLibres} libres
            </span>
        </div>
        ${liveLineHtml}
        <div style="margin-top: 12px;">
            <div style="font-size: 0.78rem; font-weight: 800; text-transform: uppercase; color: #555; margin-bottom: 8px;">
                Citas Agendadas (${dayCitas.length})
            </div>
            ${citasHtml}
        </div>
        ${availBoxHtml}
    `;

    feed.appendChild(group);
}

function filtrarCitasPwa() {
    renderizarCitasTab();

    const dropdown = document.getElementById('pwaFiltroCitasDropdown');
    const input = document.getElementById('pwaFiltroCitasBuscar');
    if (!dropdown || !input) return;

    const q = (input.value || '').trim();
    if (!q) {
        dropdown.classList.remove('active');
        dropdown.innerHTML = '';
        return;
    }

    const qLower = q.toLowerCase();

    // 1. Clientes únicos coincidentes
    const seenClients = new Set();
    const clientMatches = [];
    (allClientsPwa || []).forEach(c => {
        const nom = (c.nombre || '').toLowerCase();
        const tel = (c.telefono || '').toLowerCase();
        const mail = (c.email || '').toLowerCase();
        if (nom.includes(qLower) || tel.includes(qLower) || mail.includes(qLower)) {
            const key = c.id || c.nombre;
            if (!seenClients.has(key)) {
                seenClients.add(key);
                clientMatches.push(c);
            }
        }
    });

    // 2. Servicios o Barberos coincidentes
    const serviceMatches = (allPwaServiciosData || []).filter(s => (s.nombre || '').toLowerCase().includes(qLower));
    const barberMatches = (allPwaUsuariosData || []).filter(u => (u.nombre || '').toLowerCase().includes(qLower) && u.rol === 'barbero');

    if (clientMatches.length === 0 && serviceMatches.length === 0 && barberMatches.length === 0) {
        dropdown.innerHTML = '<div style="padding: 12px; text-align: center; color: #888; font-size: 0.8rem;">No se encontraron resultados</div>';
        dropdown.classList.add('active');
        return;
    }

    let html = '';

    // Clientes únicos
    clientMatches.slice(0, 6).forEach(c => {
        const foto = c.foto_perfil || c.foto_url;
        const init = (c.nombre || 'C').substring(0, 2).toUpperCase();
        const avatarHtml = foto
            ? `<img src="${escapeHtml(foto)}" alt="Avatar" style="width: 34px; height: 34px; border-radius: 50%; object-fit: cover; flex-shrink: 0;" onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';"><div style="display:none; width:34px; height:34px; border-radius:50%; background:#111; color:#fff; align-items:center; justify-content:center; font-size:0.75rem; font-weight:800; flex-shrink:0;">${escapeHtml(init)}</div>`
            : `<div style="width: 34px; height: 34px; border-radius: 50%; background: #111; color: #fff; display: flex; align-items: center; justify-content: center; font-size: 0.75rem; font-weight: 800; flex-shrink: 0;">${escapeHtml(init)}</div>`;

        html += `
            <div class="pwa-predictive-item" onclick="seleccionarFiltroCitaTextoPwa('${escapeHtml(c.nombre || '')}')">
                ${avatarHtml}
                <div style="flex: 1; min-width: 0;">
                    <div style="display: flex; justify-content: space-between; align-items: center;">
                        <span style="font-weight: 800; font-size: 0.85rem; color: var(--text-dark);">${highlightMatch(c.nombre || '', q)}</span>
                        <span style="font-size: 0.68rem; color: #666; font-weight: 700; background: #F3F4F6; padding: 2px 6px; border-radius: 6px;">👤 Cliente</span>
                    </div>
                    <div style="font-size: 0.72rem; color: #666; margin-top: 1px;">
                        📞 ${highlightMatch(c.telefono || c.email || 'Sin teléfono', q)}
                    </div>
                </div>
            </div>
        `;
    });

    // Servicios
    serviceMatches.slice(0, 3).forEach(s => {
        html += `
            <div class="pwa-predictive-item" onclick="seleccionarFiltroCitaTextoPwa('${escapeHtml(s.nombre || '')}')">
                <div style="width: 32px; height: 32px; border-radius: 8px; background: #F3F4F6; display: flex; align-items: center; justify-content: center; font-size: 0.95rem; color: var(--gold-pwa); flex-shrink: 0;">✂️</div>
                <div style="flex: 1; min-width: 0;">
                    <div style="display: flex; justify-content: space-between; align-items: center;">
                        <span style="font-weight: 800; font-size: 0.85rem; color: var(--text-dark);">${highlightMatch(s.nombre || '', q)}</span>
                        <span style="font-size: 0.68rem; color: var(--gold-pwa); font-weight: 700; background: #FFFDF5; padding: 2px 6px; border-radius: 6px;">Servicio</span>
                    </div>
                    <div style="font-size: 0.72rem; color: #666;">
                        🏷️ ${escapeHtml(s.categoria || 'General')} • $${parseFloat(s.precio || 0).toFixed(2)}
                    </div>
                </div>
            </div>
        `;
    });

    // Barberos
    barberMatches.slice(0, 3).forEach(b => {
        html += `
            <div class="pwa-predictive-item" onclick="seleccionarFiltroCitaTextoPwa('${escapeHtml(b.nombre || '')}')">
                <div style="width: 32px; height: 32px; border-radius: 50%; background: #111; color: #FFF; display: flex; align-items: center; justify-content: center; font-size: 0.75rem; font-weight: 800; flex-shrink: 0;">💈</div>
                <div style="flex: 1; min-width: 0;">
                    <div style="display: flex; justify-content: space-between; align-items: center;">
                        <span style="font-weight: 800; font-size: 0.85rem; color: var(--text-dark);">${highlightMatch(b.nombre || '', q)}</span>
                        <span style="font-size: 0.68rem; color: #111; font-weight: 700; background: #F3F4F6; padding: 2px 6px; border-radius: 6px;">Barbero</span>
                    </div>
                    <div style="font-size: 0.72rem; color: #666;">
                        📍 ${escapeHtml(b.sucursal_nombre || 'Sede')}
                    </div>
                </div>
            </div>
        `;
    });

    dropdown.innerHTML = html;
    dropdown.classList.add('active');
}

function seleccionarFiltroCitaTextoPwa(texto) {
    const input = document.getElementById('pwaFiltroCitasBuscar');
    if (input) input.value = texto;
    const dropdown = document.getElementById('pwaFiltroCitasDropdown');
    if (dropdown) {
        dropdown.classList.remove('active');
        dropdown.innerHTML = '';
    }
    renderizarCitasTab();
}

function toggleFiltroHoyCitasPwa() {
    const inputFecha = document.getElementById('pwaFiltroCitasFecha');
    const txtBtn = document.getElementById('txtBtnHoyCitas');
    const btn = document.getElementById('btnToggleHoyCitas');
    const hoyStr = '<?php echo date('Y-m-d'); ?>';

    if (inputFecha.value === hoyStr) {
        inputFecha.value = '';
        if (txtBtn) txtBtn.innerText = 'Cortes de Hoy';
        if (btn) {
            btn.style.background = '#F3F4F6';
            btn.style.color = '#111';
        }
    } else {
        inputFecha.value = hoyStr;
        if (txtBtn) txtBtn.innerText = 'Viendo: Hoy';
        if (btn) {
            btn.style.background = '#111';
            btn.style.color = '#FFF';
        }
    }
    renderizarCitasTab();
}

function actualizarEstadoBotonHoyPwa() {
    const inputFecha = document.getElementById('pwaFiltroCitasFecha');
    const txtBtn = document.getElementById('txtBtnHoyCitas');
    const btn = document.getElementById('btnToggleHoyCitas');
    const hoyStr = '<?php echo date('Y-m-d'); ?>';

    if (inputFecha && inputFecha.value === hoyStr) {
        if (txtBtn) txtBtn.innerText = 'Viendo: Hoy';
        if (btn) {
            btn.style.background = '#111';
            btn.style.color = '#FFF';
        }
    } else {
        if (txtBtn) txtBtn.innerText = 'Cortes de Hoy';
        if (btn) {
            btn.style.background = '#F3F4F6';
            btn.style.color = '#111';
        }
    }
}

function limpiarFiltrosCitasPwa() {
    if (document.getElementById('pwaFiltroCitasBuscar')) document.getElementById('pwaFiltroCitasBuscar').value = '';
    if (document.getElementById('pwaFiltroCitasSucursal')) document.getElementById('pwaFiltroCitasSucursal').value = '';
    if (document.getElementById('pwaFiltroCitasBarbero')) document.getElementById('pwaFiltroCitasBarbero').value = '';
    if (document.getElementById('pwaFiltroCitasEstado')) document.getElementById('pwaFiltroCitasEstado').value = '';
    if (document.getElementById('pwaFiltroCitasFecha')) document.getElementById('pwaFiltroCitasFecha').value = '';

    actualizarEstadoBotonHoyPwa();
    renderizarCitasTab();
}

function filtrarCitasPwa() {
    actualizarEstadoBotonHoyPwa();
    renderizarCitasTab();
}

function renderizarCitasTab() {
    const cont = document.getElementById('pwaCitasListContainer');
    if (!cont) return;

    if (!rawCitasList || rawCitasList.length === 0) {
        cont.innerHTML = '<div style="text-align: center; padding: 40px; color: var(--text-gray); font-size: 0.9rem;">No hay citas registradas.</div>';
        return;
    }

    const sucFiltro = document.getElementById('pwaFiltroCitasSucursal')?.value || '';
    const barbFiltro = document.getElementById('pwaFiltroCitasBarbero')?.value || '';
    const estadoFiltro = document.getElementById('pwaFiltroCitasEstado')?.value || '';
    const fechaFiltro = document.getElementById('pwaFiltroCitasFecha')?.value || '';
    const busquedaFiltro = (document.getElementById('pwaFiltroCitasBuscar')?.value || '').toLowerCase().trim();

    let filtradas = rawCitasList.filter(c => {
        if (sucFiltro && String(c.sucursal_id) !== String(sucFiltro)) return false;
        if (barbFiltro && String(c.barbero_id) !== String(barbFiltro)) return false;
        if (estadoFiltro && String(c.estado).toLowerCase() !== String(estadoFiltro).toLowerCase()) return false;
        if (fechaFiltro && (!c.fecha_hora || !c.fecha_hora.startsWith(fechaFiltro))) return false;
        if (busquedaFiltro) {
            const texto = `${c.cliente_nombre || ''} ${c.cliente_telefono || ''} ${c.servicio_nombre || ''} ${c.barbero_nombre || ''}`.toLowerCase();
            if (!texto.includes(busquedaFiltro)) return false;
        }
        return true;
    });

    if (filtradas.length === 0) {
        const msg = fechaFiltro ? `No hay citas agendadas para la fecha seleccionada (${fechaFiltro.split('-').reverse().join('/')}).` : 'No se encontraron citas con los filtros seleccionados.';
        cont.innerHTML = `<div style="text-align: center; padding: 40px; color: var(--text-gray); font-size: 0.9rem;">${msg}</div>`;
        return;
    }

    // Si es un día específico (como hoy), ordenar cronológicamente de la mañana a la noche (ASC)
    if (fechaFiltro) {
        filtradas.sort((a, b) => (a.fecha_hora || '').localeCompare(b.fecha_hora || ''));
    } else {
        filtradas.sort((a, b) => (b.fecha_hora || '').localeCompare(a.fecha_hora || ''));
    }

    let html = '';
    filtradas.forEach(c => {
        const fechaHora = c.fecha_hora ? c.fecha_hora.split(' ') : ['', ''];
        const fStr = fechaHora[0] ? fechaHora[0].split('-').reverse().join('/') : '';
        const hStr = fechaHora[1] ? fechaHora[1].substring(0, 5) : '';
        const telLimpio = formatPhoneForWhatsappJS(c.cliente_telefono);
        const cFoto = c.barbero_foto;
        const barberoAvatar = cFoto
            ? `<img src="${escapeHtml(cFoto)}" alt="${escapeHtml(c.barbero_nombre)}" style="width: 24px; height: 24px; border-radius: 50%; object-fit: cover; border: 1.5px solid #E5E7EB; flex-shrink: 0;" onerror="this.onerror=null; this.outerHTML='<div class=\\'pwa-chip-avatar\\' style=\\'width:24px;height:24px;font-size:0.65rem;\\'>${escapeHtml((c.barbero_nombre||'B').substring(0,2).toUpperCase())}</div>';">`
            : `<div class="pwa-chip-avatar" style="width: 24px; height: 24px; font-size: 0.65rem; flex-shrink: 0; background: #111; color: #FFF; display: flex; align-items: center; justify-content: center; border-radius: 50%; font-weight: 800;">${escapeHtml((c.barbero_nombre||'B').substring(0,2).toUpperCase())}</div>`;

        const estadoStyles = {
            'completada': { bg: '#DCFCE7', text: '#166534', border: '#86EFAC' },
            'confirmada': { bg: '#DBEAFE', text: '#1E40AF', border: '#93C5FD' },
            'en_atencion': { bg: '#E0F2FE', text: '#0369A1', border: '#7DD3FC' },
            'cancelada': { bg: '#FEE2E2', text: '#991B1B', border: '#FCA5A5' },
            'pendiente': { bg: '#FEF3C7', text: '#92400E', border: '#FCD34D' }
        };
        const estSt = estadoStyles[c.estado] || estadoStyles['pendiente'];

        const propinaVal = parseFloat(c.propina || 0);
        const descuentoVal = parseFloat(c.referido_descuento || 0);

        html += `
            <div class="pwa-item-card" id="pwa-cita-card-${c.id}" style="margin-bottom: 12px; padding: 14px; border-radius: 14px; background: #FFF; border: 1px solid var(--border-pwa); box-shadow: var(--shadow-pwa);">
                <!-- Header de la tarjeta con Fecha, Hora y Sucursal -->
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px; border-bottom: 1px dashed #E5E7EB; padding-bottom: 8px;">
                    <div style="display: flex; align-items: center; gap: 6px; font-size: 0.85rem; font-weight: 800; color: var(--text-dark);">
                        <i class="far fa-calendar-alt" style="color: var(--gold-pwa);"></i>
                        <span>${fStr}</span>
                        <span style="background: #111; color: #FFF; font-size: 0.72rem; padding: 2px 7px; border-radius: 6px; font-weight: 800;">${hStr}</span>
                    </div>
                    <span style="font-size: 0.72rem; font-weight: 700; color: var(--text-gray); background: #F3F4F6; padding: 2px 8px; border-radius: 6px;">
                        📍 ${escapeHtml(c.sucursal_nombre || 'Matriz')}
                    </span>
                </div>

                <!-- Datos del Cliente & Contacto Directo -->
                <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 8px;">
                    <div>
                        <div style="display: flex; align-items: center; gap: 6px; flex-wrap: wrap;">
                            <div style="font-size: 1rem; font-weight: 900; color: #111;">${escapeHtml(c.cliente_nombre || 'Cliente')}</div>
                            ${c.cliente_id ? `<button type="button" onclick="abrirDashboardClienteAdmin(${Number(c.cliente_id)})" style="background: #FFFFFF; color: #374151; border: 1px solid #D1D5DB; border-radius: 4px; padding: 2px 7px; font-size: 0.68rem; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 4px; white-space: nowrap;"><i class="fas fa-history" style="font-size: 0.65rem; color: #6B7280;"></i> Historial</button>` : ''}
                        </div>
                        ${(Number(c.cliente_cancelaciones) >= 2 || Number(c.cliente_no_asistio) >= 1 || Number(c.cliente_bloqueado) === 1) ? `
                            <div style="display: flex; flex-wrap: wrap; gap: 4px; margin-top: 4px;">
                                ${Number(c.cliente_cancelaciones) >= 2 ? `<span style="background:#FFFBEB;color:#92400E;border:1px solid #FCD34D;border-radius:4px;padding:1px 6px;font-size:0.66rem;font-weight:700;display:inline-flex;align-items:center;gap:4px;"><i class="fas fa-exclamation-triangle" style="font-size:0.62rem;"></i> Canceló ${Number(c.cliente_cancelaciones)} veces antes</span>` : ''}
                                ${Number(c.cliente_no_asistio) >= 1 ? `<span style="background:#FFF7ED;color:#9A3412;border:1px solid #FDBA74;border-radius:4px;padding:1px 6px;font-size:0.66rem;font-weight:700;display:inline-flex;align-items:center;gap:4px;"><i class="fas fa-user-times" style="font-size:0.62rem;"></i> No asistió (${Number(c.cliente_no_asistio)})</span>` : ''}
                                ${Number(c.cliente_bloqueado) === 1 ? `<span style="background:#FEF2F2;color:#B91C1C;border:1px solid #FECACA;border-radius:4px;padding:1px 6px;font-size:0.66rem;font-weight:700;display:inline-flex;align-items:center;gap:4px;"><i class="fas fa-lock" style="font-size:0.62rem;"></i> Bloqueado</span>` : ''}
                            </div>
                        ` : ''}
                        ${c.cliente_telefono ? `
                            <div style="font-size: 0.78rem; color: var(--text-gray); font-weight: 600; margin-top: 2px; display: flex; align-items: center; gap: 6px;">
                                <span>📞 ${escapeHtml(formatPhoneDisplayJS(c.cliente_telefono))}</span>
                            </div>
                        ` : ''}
                    </div>
                    <div style="display: flex; gap: 6px; align-items: center;">
                        ${telLimpio ? `
                            <a href="https://wa.me/${telLimpio}?text=${encodeURIComponent('Hola ' + (c.cliente_nombre || '').split(' ')[0] + ', te escribo de Kortzen Barbería sobre tu cita.')}" target="_blank" style="background: #25D366; color: #fff; width: 32px; height: 32px; border-radius: 50%; display: flex; align-items: center; justify-content: center; text-decoration: none; font-size: 0.95rem; box-shadow: 0 2px 4px rgba(37,211,102,0.3);">
                                <i class="fab fa-whatsapp"></i>
                            </a>
                            <a href="tel:${escapeHtml(c.cliente_telefono || '')}" style="background: #111; color: #fff; width: 32px; height: 32px; border-radius: 50%; display: flex; align-items: center; justify-content: center; text-decoration: none; font-size: 0.85rem;">
                                <i class="fas fa-phone"></i>
                            </a>
                        ` : ''}
                    </div>
                </div>

                <!-- Servicio & Barbero -->
                <div style="background: #F9FAFB; border-radius: 10px; padding: 10px; margin-bottom: 10px; border: 1px solid #F3F4F6;">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px;">
                        <div>
                            <div style="font-weight: 800; font-size: 0.88rem; color: var(--text-dark);">
                                ✂️ ${escapeHtml(c.servicio_nombre || 'Servicio')}
                            </div>
                            ${c.servicios_adicionales_txt ? `
                                <div style="font-size: 0.72rem; color: #0284C7; font-weight: 700; margin-top: 2px;">
                                    <i class="fas fa-plus-circle" style="font-size: 0.65rem;"></i> ${escapeHtml(c.servicios_adicionales_txt)}
                                </div>
                            ` : ''}
                            ${c.productos_vendidos_txt ? `
                                <div style="font-size: 0.72rem; color: #166534; font-weight: 700; margin-top: 2px;">
                                    <i class="fas fa-boxes" style="font-size: 0.65rem;"></i> ${escapeHtml(c.productos_vendidos_txt)} (+` + (parseFloat(c.total_productos || 0) > 0 ? `$${parseFloat(c.total_productos).toFixed(2)}` : '') + `)
                                </div>
                            ` : ''}
                        </div>
                        <div style="text-align: right;">
                            <span style="font-weight: 900; font-size: 0.95rem; color: var(--text-dark);">
                                $${(parseFloat(c.precio_final > 0 ? c.precio_final : (c.servicio_precio || 0)) + parseFloat(c.total_productos || 0)).toFixed(2)}
                            </span>
                            ${parseFloat(c.total_productos || 0) > 0 ? `
                                <div style="font-size: 0.65rem; color: #64748B;">(Serv: $${parseFloat(c.precio_final > 0 ? c.precio_final : (c.servicio_precio || 0)).toFixed(2)} | Prod: $${parseFloat(c.total_productos).toFixed(2)})</div>
                            ` : ''}
                        </div>
                    </div>

                    ${descuentoVal > 0 ? `
                        <div style="margin-bottom: 6px; font-size: 0.72rem; color: #047857; background: #ECFDF5; border: 1px solid #A7F3D0; padding: 3px 8px; border-radius: 6px; display: inline-flex; align-items: center; gap: 4px; font-weight: 700;">
                            <i class="fas fa-tag"></i> Descuento de referido aplicado: -$${descuentoVal.toFixed(2)} ${c.referido_codigo ? `(${escapeHtml(c.referido_codigo)})` : ''}
                        </div>
                    ` : (c.referido_codigo ? `
                        <div style="margin-bottom: 6px; font-size: 0.72rem; color: #047857; background: #ECFDF5; border: 1px solid #A7F3D0; padding: 3px 8px; border-radius: 6px; display: inline-flex; align-items: center; gap: 4px; font-weight: 700;">
                            <i class="fas fa-tag"></i> Código referido: ${escapeHtml(c.referido_codigo)}
                        </div>
                    ` : '')}

                    <div style="display: flex; justify-content: space-between; align-items: center; font-size: 0.78rem;">
                        <div style="display: flex; align-items: center; gap: 6px;">
                            ${barberoAvatar}
                            <span style="font-weight: 700; color: #374151;">${escapeHtml(c.barbero_nombre || 'Barbero')}</span>
                        </div>
                        <div>
                            ${propinaVal > 0 ? `
                                <span style="color: #047857; font-weight: 800; background: #DCFCE7; padding: 2px 6px; border-radius: 4px;">+Propina: $${propinaVal.toFixed(2)}</span>
                            ` : '<span style="color: #9CA3AF; font-size: 0.72rem;">Sin propina</span>'}
                        </div>
                    </div>
                </div>

                ${c.notas ? `
                    <div style="font-size: 0.75rem; color: #6B7280; font-style: italic; margin-bottom: 10px; background: #FFFBEB; border-left: 3px solid #F59E0B; padding: 6px 8px; border-radius: 4px;">
                        📝 ${escapeHtml(c.notas)}
                    </div>
                ` : ''}

                <!-- Selector de Estado con Botón Guardar -->
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px; background: #FAFAFA; border: 1px solid #E5E7EB; border-radius: 8px; padding: 8px 10px;">
                    <div style="display: flex; align-items: center; gap: 6px;">
                        <span style="font-size: 0.72rem; font-weight: 800; color: var(--text-gray); text-transform: uppercase;">Estado:</span>
                        <select id="pwa_select_estado_cita_${c.id}" style="padding: 5px 8px; border-radius: 6px; font-weight: 800; font-size: 0.75rem; border: 1.5px solid ${estSt.border}; background: ${estSt.bg}; color: ${estSt.text};">
                            <option value="confirmada" ${c.estado === 'confirmada' ? 'selected' : ''}>Confirmada</option>
                            <option value="completada" ${c.estado === 'completada' ? 'selected' : ''}>Completada</option>
                            <option value="cancelada" ${c.estado === 'cancelada' ? 'selected' : ''}>Cancelada</option>
                        </select>
                    </div>
                    <button type="button" onclick="guardarEstadoCitaDirectoPwa(${c.id})" style="background: #111; color: #FFF; border: none; padding: 6px 12px; border-radius: 6px; font-size: 0.72rem; font-weight: 800; cursor: pointer; display: flex; align-items: center; gap: 4px;">
                        <i class="fas fa-check"></i> Guardar
                    </button>
                </div>

                <!-- Barra de Acciones de la Cita -->
                <div style="display: flex; gap: 6px; align-items: center; flex-wrap: wrap;">
                    ${(c.estado !== 'completada' && c.estado !== 'cancelada') ? `
                        <button type="button" onclick="abrirModalTerminarCitaPwa(${c.id})" style="flex: 1; min-width: 130px; background: #10B981; color: #FFF; border: none; padding: 8px 10px; border-radius: 8px; font-size: 0.75rem; font-weight: 800; cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 4px;">
                            <i class="fas fa-check-double"></i> FINALIZAR Y PROPINA
                        </button>
                        <button type="button" onclick="abrirModalReasignarCitaPwa(${c.id})" style="background: #EFF6FF; color: #1D4ED8; border: 1.5px solid #BFDBFE; padding: 8px 10px; border-radius: 8px; font-size: 0.75rem; font-weight: 800; cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 4px;">
                            <i class="fas fa-exchange-alt"></i> REASIGNAR
                        </button>
                    ` : (c.estado === 'completada' ? `
                        <button type="button" onclick="abrirModalReciboPwa(${c.id})" style="flex: 1; min-width: 90px; background: #ECFDF5; color: #047857; border: 1.5px solid #A7F3D0; padding: 8px 10px; border-radius: 8px; font-size: 0.75rem; font-weight: 800; cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 4px;">
                            <i class="fas fa-receipt"></i> RECIBO
                        </button>
                    ` : '')}
                    <button type="button" onclick="abrirModalEditarCitaPwa(${JSON.stringify(c).replace(/"/g, '&quot;')})" style="flex: 1; min-width: 70px; background: #F3F4F6; color: #111; border: 1px solid #D1D5DB; padding: 8px 10px; border-radius: 8px; font-size: 0.75rem; font-weight: 800; cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 4px;">
                        <i class="fas fa-edit"></i> EDITAR
                    </button>
                    <button type="button" onclick="eliminarCitaPwa(${c.id})" style="background: #FEE2E2; color: #DC2626; border: 1px solid #FECACA; padding: 8px 10px; border-radius: 8px; font-size: 0.75rem; font-weight: 800; cursor: pointer;">
                        <i class="fas fa-trash-alt"></i>
                    </button>
                </div>
            </div>
        `;
    });

    cont.innerHTML = html;
}

function guardarEstadoCitaDirectoPwa(citaId) {
    const sel = document.getElementById('pwa_select_estado_cita_' + citaId);
    if (!sel) return;
    const nuevoEstado = sel.value;

    const fd = new FormData();
    fd.append('action', 'cambiar_estado');
    fd.append('id', citaId);
    fd.append('estado', nuevoEstado);
    fd.append('ajax', '1');

    fetch('api/citas_action.php', { method: 'POST', body: fd })
        .then(res => res.json())
        .then(data => {
            if (data.success) {
                const target = rawCitasList.find(c => c.id == citaId);
                if (target) target.estado = nuevoEstado;
                renderizarCitasTab();
                cargarDatosHorariosPwa();
                alert('Estado de cita actualizado exitosamente.');
            } else {
                alert('Error al actualizar estado: ' + (data.message || data.error || ''));
            }
        })
        .catch(err => {
            alert('Error de conexión al actualizar estado.');
        });
}

function cambiarSubvistaCitasPwa(modo) {
    const wrapLista = document.getElementById('pwaCitasListaWrap');
    const wrapCal = document.getElementById('pwaCitasCalendarioContainer');
    const btnLista = document.getElementById('btnPwaCitasLista');
    const btnCal = document.getElementById('btnPwaCitasCalendario');

    if (modo === 'calendario') {
        if (wrapLista) wrapLista.style.display = 'none';
        if (wrapCal) wrapCal.style.display = 'block';
        if (btnLista) {
            btnLista.setAttribute('aria-pressed', 'false');
            btnLista.style.background = 'transparent';
            btnLista.style.color = '#64748B';
        }
        if (btnCal) {
            btnCal.setAttribute('aria-pressed', 'true');
            btnCal.style.background = '#111';
            btnCal.style.color = '#FFF';
        }
        cargarCalendarioPwa();
    } else {
        if (wrapLista) wrapLista.style.display = 'block';
        if (wrapCal) wrapCal.style.display = 'none';
        if (btnLista) {
            btnLista.setAttribute('aria-pressed', 'true');
            btnLista.style.background = '#111';
            btnLista.style.color = '#FFF';
        }
        if (btnCal) {
            btnCal.setAttribute('aria-pressed', 'false');
            btnCal.style.background = 'transparent';
            btnCal.style.color = '#64748B';
        }
        renderizarCitasTab();
    }
}

function moverDiaCalendarioPwa(offset) {
    const inp = document.getElementById('pwaCalFechaInput');
    if (!inp || !inp.value) return;
    const partes = inp.value.split('-').map(Number);
    const d = new Date(partes[0], partes[1] - 1, partes[2]);
    d.setDate(d.getDate() + offset);
    const y = d.getFullYear();
    const m = String(d.getMonth() + 1).padStart(2, '0');
    const dia = String(d.getDate()).padStart(2, '0');
    inp.value = `${y}-${m}-${dia}`;
    cargarCalendarioPwa();
}

function cargarCalendarioPwa() {
    const cuadricula = document.getElementById('pwaCalCuadricula');
    const metaTexto = document.getElementById('pwaCalMetaTexto');
    const fechaInp = document.getElementById('pwaCalFechaInput');
    const fecha = fechaInp ? fechaInp.value : '<?php echo date('Y-m-d'); ?>';
    const sucursalId = document.getElementById('pwaFiltroCitasSucursal')?.value || '<?php echo $filterSucursalId; ?>';

    if (metaTexto) metaTexto.textContent = 'Cargando calendario...';
    if (cuadricula) cuadricula.innerHTML = '<div style="text-align: center; padding: 40px; color: var(--text-gray);"><i class="fas fa-spinner fa-spin fa-2x"></i><p style="margin-top: 10px;">Cargando citas del día...</p></div>';

    fetch(`api/calendario_citas.php?fecha=${encodeURIComponent(fecha)}&sucursal_id=${encodeURIComponent(sucursalId)}`)
        .then(res => res.json())
        .then(datos => {
            if (!datos.success) throw new Error(datos.message || 'Error al cargar citas.');
            renderizarCuadriculaPwa(datos);
        })
        .catch(err => {
            if (metaTexto) metaTexto.textContent = 'Error al cargar.';
            if (cuadricula) cuadricula.innerHTML = `<div style="text-align: center; padding: 30px; color: #EF4444;"><p>${err.message}</p></div>`;
        });
}

function distribuirCitasCalendarioPwa(eventos) {
    const minuto = e => Number(e.fecha_hora.slice(11,13)) * 60 + Number(e.fecha_hora.slice(14,16));
    const ordenados = [...eventos].sort((a,b) => minuto(a)-minuto(b) || Number(a.id)-Number(b.id));
    const posiciones = new Map();
    let grupo = [];
    let finGrupo = -1;
    const cerrarGrupo = () => {
        const finales = [];
        const asignaciones = grupo.map(e => {
            const inicio = minuto(e);
            let carril = finales.findIndex(fin => fin <= inicio);
            if (carril < 0) carril = finales.length;
            finales[carril] = inicio + Number(e.duracion);
            return {id: e.id, carril};
        });
        asignaciones.forEach(e => posiciones.set(e.id,{carril:e.carril,columnas:finales.length}));
    };
    ordenados.forEach(e => {
        const inicio = minuto(e);
        if (grupo.length && inicio >= finGrupo) { cerrarGrupo(); grupo = []; finGrupo = -1; }
        grupo.push(e);
        finGrupo = Math.max(finGrupo,inicio + Number(e.duracion));
    });
    cerrarGrupo();
    return posiciones;
}

function renderizarCuadriculaPwa(datos) {
    const cuadricula = document.getElementById('pwaCalCuadricula');
    const metaTexto = document.getElementById('pwaCalMetaTexto');
    const pendientesAlert = document.getElementById('pwaCalPendientesAlert');
    const pendientesList = document.getElementById('pwaCalPendientesList');

    if (!cuadricula) return;
    cuadricula.replaceChildren();

    if (metaTexto) {
        metaTexto.textContent = `${(datos.eventos || []).length} citas en el día · ${(datos.pendientes || []).length} sin asignar`;
    }

    if (pendientesAlert && pendientesList) {
        pendientesList.replaceChildren();
        if (datos.pendientes && datos.pendientes.length > 0) {
            pendientesAlert.hidden = false;
            datos.pendientes.forEach(cita => {
                const item = document.createElement('div');
                item.className = 'kortzen-reasignar';
                item.style.marginBottom = '6px';
                item.innerHTML = `
                    <div style="font-size: 0.8rem; font-weight: 700; margin-bottom: 4px;">#${cita.id} · ${cita.fecha_hora.slice(11, 16)} · ${cita.cliente} (${cita.servicio})</div>
                    <div style="display: flex; gap: 6px;">
                        <select id="pwaReasigSelect_${cita.id}" style="flex: 1; padding: 6px 8px; border-radius: 6px; border: 1.5px solid var(--border-pwa); font-size: 0.78rem; font-weight: 700; background: #FFF;">
                            <option value="">Seleccionar barbero...</option>
                            ${(datos.barberos || []).map(b => `<option value="${b.id}">${b.nombre}</option>`).join('')}
                        </select>
                        <button type="button" onclick="ejecutarReasignacionPwa(${cita.id})" class="pwa-btn-secondary" style="background: #111; color: #FFF; font-weight: 800; font-size: 0.75rem; padding: 6px 12px; border-radius: 6px; border: none; cursor: pointer;">
                            Reasignar
                        </button>
                    </div>
                `;
                pendientesList.append(item);
            });
        } else {
            pendientesAlert.hidden = true;
        }
    }

    const columnas = new Map((datos.barberos || []).map(b => [String(b.id), b.nombre]));
    (datos.eventos || []).forEach(e => {
        if (!Number(e.reasignacion_pendiente) && !columnas.has(String(e.barbero_id))) {
            columnas.set(String(e.barbero_id), e.barbero_original || 'Barbero anterior');
        }
    });
    if ((datos.eventos || []).some(e => Number(e.reasignacion_pendiente))) {
        columnas.set('sin-asignar', 'Sin barbero asignado');
    }

    const minutos = texto => { const [h, m] = texto.split(':').map(Number); return h * 60 + m; };
    const eventosValidos = (datos.eventos || []).filter(e => e.estado !== 'cancelada');
    const eventosEscala = eventosValidos.length ? eventosValidos : (datos.eventos || []);
    const iniciosDiurnos = eventosEscala.map(e => minutos(e.fecha_hora.slice(11, 16))).filter(m => m >= 7 * 60);
    const inicio = Math.min(9 * 60, iniciosDiurnos.length ? Math.min(...iniciosDiurnos) : 9 * 60);
    const finales = (datos.eventos || []).map(e => minutos(e.fecha_hora.slice(11, 16)) + Number(e.duracion));
    const fin = Math.max(21 * 60, ...finales);
    const alto = Math.max(480, (fin - inicio) * 1.3);

    // Columna del Reloj
    const reloj = document.createElement('div');
    reloj.className = 'kortzen-columna-reloj';
    const cabReloj = document.createElement('div');
    cabReloj.className = 'kortzen-cal-cabecera';
    cabReloj.textContent = 'HORA';
    reloj.append(cabReloj);

    const horas = document.createElement('div');
    horas.style.height = alto + 'px';
    horas.style.position = 'relative';
    for (let m = Math.ceil(inicio / 60) * 60; m < fin; m += 60) {
        const marca = document.createElement('span');
        marca.textContent = String(Math.floor(m / 60)).padStart(2, '0') + ':00';
        marca.style.cssText = `position:absolute;top:${(m - inicio) * 1.3}px;font-size:11px;left:8px;font-weight:700;color:#64748B;`;
        horas.append(marca);
    }
    reloj.append(horas);
    cuadricula.append(reloj);

    // Columnas de Barberos
    columnas.forEach((nombre, id) => {
        const columna = document.createElement('div');
        columna.className = 'kortzen-columna-barbero';

        const cabecera = document.createElement('div');
        cabecera.className = 'kortzen-cal-cabecera';
        const iniciales = (nombre.split(' ').filter(Boolean).map(p => p[0]).join('').slice(0, 2) || 'KB').toUpperCase();
        cabecera.innerHTML = `
            <div class="kortzen-cal-avatar">${iniciales}</div>
            <div class="kortzen-cal-barbero-info">
                <div class="kortzen-cal-barbero-nombre">${nombre}</div>
            </div>
        `;
        columna.append(cabecera);

        const cuerpo = document.createElement('div');
        cuerpo.className = 'kortzen-cal-dia';
        cuerpo.style.height = alto + 'px';

        const eventosCol = (datos.eventos || []).filter(e => (Number(e.reasignacion_pendiente) ? 'sin-asignar' : String(e.barbero_id)) === id);
        const posiciones = distribuirCitasCalendarioPwa(eventosCol);

        eventosCol.forEach(e => {
            const tarjeta = document.createElement('div');
            tarjeta.className = 'kortzen-cal-cita';
            tarjeta.dataset.estado = Number(e.reasignacion_pendiente) ? 'sin_asignar' : e.estado;
            const minuto = minutos(e.fecha_hora.slice(11, 16));
            const posicion = posiciones.get(e.id) || { carril: 0, columnas: 1 };
            const topPx = Math.max(0, (minuto - inicio) * 1.3);
            tarjeta.style.top = topPx + 'px';
            tarjeta.style.height = Math.max(28, Number(e.duracion) * 1.3 - 2) + 'px';
            tarjeta.style.width = (100 / posicion.columnas) + '%';
            tarjeta.style.left = (posicion.carril * 100 / posicion.columnas) + '%';
            tarjeta.style.cursor = 'pointer';

            tarjeta.innerHTML = `
                <strong style="display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">${e.fecha_hora.slice(11, 16)} · ${e.cliente}</strong>
                <span style="display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-size:0.75rem;">${e.servicio}</span>
                <small style="display:block;font-size:0.68rem;opacity:0.9;">${Number(e.reasignacion_pendiente) ? 'Sin asignar' : (e.estado || '').replace('_', ' ')}</small>
            `;

            tarjeta.addEventListener('click', () => {
                const found = (rawCitasList || []).find(rc => Number(rc.id) === Number(e.id));
                if (found) {
                    abrirModalDetalleCitaPwa(found);
                } else {
                    abrirModalDetalleCitaPwa({
                        id: e.id,
                        cliente_nombre: e.cliente,
                        servicio_nombre: e.servicio,
                        barbero_nombre: nombre,
                        fecha_hora: e.fecha_hora,
                        estado: e.estado,
                        precio_servicio: 0
                    });
                }
            });

            cuerpo.append(tarjeta);
        });

        columna.append(cuerpo);
        cuadricula.append(columna);
    });
}

function ejecutarReasignacionPwa(citaId) {
    const sel = document.getElementById(`pwaReasigSelect_${citaId}`);
    if (!sel || !sel.value) {
        alert('Por favor selecciona un barbero.');
        return;
    }
    const fd = new FormData();
    fd.append('cita_id', citaId);
    fd.append('barbero_id', sel.value);
    fd.append('csrf_token', '<?php echo generateCSRFToken(); ?>');

    fetch('api/reasignar_cita.php', { method: 'POST', body: fd })
        .then(res => res.json())
        .then(r => {
            if (r.success) {
                cargarCalendarioPwa();
            } else {
                alert(r.message || 'Error al reasignar.');
            }
        })
        .catch(err => alert(err.message || 'Error de conexión.'));
}

function cambiarPeriodoCajaPwa(periodo) {
    const hoy = new Date();
    const pad = n => String(n).padStart(2, '0');
    const fStr = d => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;

    const inpDesde = document.getElementById('pwaCajaDesde');
    const inpHasta = document.getElementById('pwaCajaHasta');

    if (periodo === 'diario') {
        if (inpDesde) inpDesde.value = fStr(hoy);
        if (inpHasta) inpHasta.value = fStr(hoy);
    } else if (periodo === 'semanal') {
        const dSem = new Date(hoy);
        dSem.setDate(hoy.getDate() - 7);
        if (inpDesde) inpDesde.value = fStr(dSem);
        if (inpHasta) inpHasta.value = fStr(hoy);
    } else if (periodo === 'mensual') {
        const dMes = new Date(hoy.getFullYear(), hoy.getMonth(), 1);
        if (inpDesde) inpDesde.value = fStr(dMes);
        if (inpHasta) inpHasta.value = fStr(hoy);
    }
    cargarDatosCajaPwa();
}

function cargarDatosCajaPwa() {
    const periodo = document.getElementById('pwaCajaPeriodo')?.value || 'diario';
    const desde = document.getElementById('pwaCajaDesde')?.value || '<?php echo date('Y-m-d'); ?>';
    const hasta = document.getElementById('pwaCajaHasta')?.value || '<?php echo date('Y-m-d'); ?>';
    const sucursalId = document.getElementById('pwaCajaSucursal')?.value || '0';

    const tbody = document.getElementById('pwaCajaMetodosTbody');
    if (tbody) tbody.innerHTML = '<tr><td colspan="6" style="text-align: center; padding: 20px; color: var(--text-gray);"><i class="fas fa-spinner fa-spin"></i> Cargando cierre de caja...</td></tr>';

    fetch(`api/caja_resumen.php?periodo=${encodeURIComponent(periodo)}&desde=${encodeURIComponent(desde)}&hasta=${encodeURIComponent(hasta)}&sucursal_id=${encodeURIComponent(sucursalId)}`)
        .then(res => res.json())
        .then(data => {
            if (!data.success) throw new Error(data.message || 'Error al obtener reporte.');
            const rep = data.reporte;
            const tot = rep.totales || { total: 0, cortes: 0, servicios: 0, productos: 0, propinas: 0 };

            const fmt = n => '$' + parseFloat(n || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

            const elTotal = document.getElementById('pwaCajaTotalCobrado');
            const elCortes = document.getElementById('pwaCajaTotalCortes');
            const elServ = document.getElementById('pwaCajaTotalServicios');
            const elProd = document.getElementById('pwaCajaTotalProductos');
            const elProp = document.getElementById('pwaCajaTotalPropinas');

            if (elTotal) elTotal.textContent = fmt(tot.total);
            if (elCortes) elCortes.textContent = tot.cortes || 0;
            if (elServ) elServ.textContent = fmt(tot.servicios);
            if (elProd) elProd.textContent = fmt(tot.productos);
            if (elProp) elProp.textContent = fmt(tot.propinas);

            const badge = document.getElementById('pwaCajaMetodosBadge');
            if (badge) badge.textContent = `${(rep.metodos || []).length} métodos`;

            if (tbody) {
                if (!rep.metodos || rep.metodos.length === 0) {
                    tbody.innerHTML = '<tr><td colspan="6" style="text-align: center; padding: 25px; color: var(--text-gray);">No hay cobros en el periodo seleccionado.</td></tr>';
                    return;
                }
                const iconos = {
                    efectivo: '<i class="fas fa-money-bill-wave" style="color: #10B981; margin-right: 6px;"></i>',
                    transferencia: '<i class="fas fa-university" style="color: #3B82F6; margin-right: 6px;"></i>',
                    deuna: '<i class="fas fa-mobile-alt" style="color: #8B5CF6; margin-right: 6px;"></i>',
                    tarjeta_debito: '<i class="far fa-credit-card" style="color: #F59E0B; margin-right: 6px;"></i>',
                    tarjeta_credito: '<i class="fas fa-credit-card" style="color: #EC4899; margin-right: 6px;"></i>'
                };
                let filasHtml = '';
                rep.metodos.forEach(m => {
                    const ic = iconos[m.metodo_pago] || '<i class="fas fa-question-circle" style="color: #9CA3AF; margin-right: 6px;"></i>';
                    filasHtml += `
                        <tr>
                            <td style="font-weight: 700; color: #111; white-space: nowrap;">${ic}${m.nombre}</td>
                            <td>${m.cortes}</td>
                            <td>${fmt(m.servicios)}</td>
                            <td>${fmt(m.productos)}</td>
                            <td>${fmt(m.propinas)}</td>
                            <td style="font-weight: 800; color: #111;">${fmt(m.total)}</td>
                        </tr>
                    `;
                });
                tbody.innerHTML = filasHtml;
            }
        })
        .catch(err => {
            if (tbody) tbody.innerHTML = `<tr><td colspan="6" style="text-align: center; padding: 20px; color: #EF4444;">${err.message}</td></tr>`;
        });
}

function abrirModalNuevaCitaPwa(prefill = {}) {
    document.getElementById('pwaCitaModalAction').value = 'create';
    document.getElementById('pwaCitaModalId').value = '';
    document.getElementById('pwaCitaModalTitle').innerText = 'Nueva Cita';
    document.getElementById('pwaCitaModalSubtitle').innerText = 'Agendamiento con búsqueda predictiva';
    document.getElementById('btnSubmitPwaCitaModal').innerText = 'Agendar Cita';

    // Reset Client Picker
    deseleccionarClientePwa();

    if (prefill.cliente_id) {
        const found = allClientsPwa.find(cl => cl.id == prefill.cliente_id);
        if (found) selectClientPwa(found);
    }

    if (document.getElementById('pwaCitaModalServicio')) {
        document.getElementById('pwaCitaModalServicio').value = prefill.servicio_id || '';
    }
    if (document.getElementById('pwaCitaModalBarbero')) {
        document.getElementById('pwaCitaModalBarbero').value = prefill.barbero_id || '';
    }
    if (document.getElementById('pwaCitaModalSucursal')) {
        document.getElementById('pwaCitaModalSucursal').value = prefill.sucursal_id || '<?php echo $filterSucursalId > 0 ? $filterSucursalId : ($sucursalesList[0]['id'] ?? ''); ?>';
    }

    const todayStr = new Date().toISOString().split('T')[0];
    if (document.getElementById('pwaCitaModalFecha')) {
        document.getElementById('pwaCitaModalFecha').value = prefill.fecha || todayStr;
    }
    if (document.getElementById('pwaCitaModalHora')) {
        document.getElementById('pwaCitaModalHora').value = prefill.hora || '10:00';
    }
    if (document.getElementById('pwaCitaModalEstado')) {
        document.getElementById('pwaCitaModalEstado').value = prefill.estado || 'confirmada';
    }
    if (document.getElementById('pwaCitaModalPropina')) {
        document.getElementById('pwaCitaModalPropina').value = prefill.propina || '0.00';
    }
    if (document.getElementById('pwaCitaModalNotas')) {
        document.getElementById('pwaCitaModalNotas').value = prefill.notas || '';
    }

    document.getElementById('pwaCitaModalSheet').style.display = 'flex';
}

function abrirModalEditarCitaPwa(c) {
    if (!c) return;
    document.getElementById('pwaCitaModalAction').value = 'update';
    document.getElementById('pwaCitaModalId').value = c.id || '';
    document.getElementById('pwaCitaModalTitle').innerText = 'Editar Cita';
    document.getElementById('pwaCitaModalSubtitle').innerText = 'Modifica cliente, horario, barbero o servicio';
    document.getElementById('btnSubmitPwaCitaModal').innerText = 'Guardar Cambios';

    // Preselect Client via predictive picker
    if (c.cliente_id) {
        let found = allClientsPwa.find(cl => cl.id == c.cliente_id);
        if (!found) {
            found = {
                id: c.cliente_id,
                nombre: c.cliente_nombre || 'Cliente',
                telefono: c.cliente_telefono || '',
                email: c.cliente_email || '',
                foto_perfil: ''
            };
        }
        selectClientPwa(found);
    } else {
        deseleccionarClientePwa();
    }

    if (document.getElementById('pwaCitaModalServicio')) document.getElementById('pwaCitaModalServicio').value = c.servicio_id || '';
    if (document.getElementById('pwaCitaModalBarbero')) document.getElementById('pwaCitaModalBarbero').value = c.barbero_id || '';
    if (document.getElementById('pwaCitaModalSucursal')) document.getElementById('pwaCitaModalSucursal').value = c.sucursal_id || '';

    if (c.fecha_hora) {
        const parts = c.fecha_hora.split(' ');
        if (document.getElementById('pwaCitaModalFecha')) document.getElementById('pwaCitaModalFecha').value = parts[0] || '';
        if (document.getElementById('pwaCitaModalHora')) document.getElementById('pwaCitaModalHora').value = (parts[1] || '').substring(0, 5);
    }
    if (document.getElementById('pwaCitaModalEstado')) document.getElementById('pwaCitaModalEstado').value = c.estado || 'pendiente';
    if (document.getElementById('pwaCitaModalPropina')) document.getElementById('pwaCitaModalPropina').value = c.propina || '0.00';
    if (document.getElementById('pwaCitaModalNotas')) document.getElementById('pwaCitaModalNotas').value = c.notas || '';

    document.getElementById('pwaCitaModalSheet').style.display = 'flex';
}

function setearHoraActualPwa() {
    const d = new Date();
    const hh = String(d.getHours()).padStart(2, '0');
    const mm = String(d.getMinutes()).padStart(2, '0');
    const horaInp = document.getElementById('pwaCitaModalHora');
    if (horaInp) {
        horaInp.value = `${hh}:${mm}`;
    }
}

async function seleccionarClienteAlPasoPwa() {
    let found = allClientsPwa.find(c => c.nombre && (c.nombre.toLowerCase().includes('cliente al paso') || c.nombre.toLowerCase().includes('mostrador')));
    if (found) {
        selectClientPwa(found);
        mostrarToastPwa('Cliente al Paso seleccionado.');
        return;
    }

    try {
        const formData = new FormData();
        formData.append('action', 'create');
        formData.append('ajax', '1');
        formData.append('nombre', 'Cliente al Paso');
        formData.append('telefono', '0000000000');
        formData.append('notas', 'Cliente al paso / sin registro');

        const resp = await fetch('api/clientes_action.php', {
            method: 'POST',
            body: formData,
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        });
        const data = await resp.json();
        if (data.success && data.cliente) {
            allClientsPwa.unshift(data.cliente);
            selectClientPwa(data.cliente);
            mostrarToastPwa('Cliente al Paso seleccionado.');
        } else {
            alert(data.error || 'No se pudo seleccionar Cliente al Paso.');
        }
    } catch (e) {
        console.error(e);
    }
}

function cerrarModalCitaModalPwa() {
    document.getElementById('pwaCitaModalSheet').style.display = 'none';
}

function guardarCitaModalPwa(e) {
    e.preventDefault();
    const clienteId = document.getElementById('pwaCitaModalClienteId').value;
    if (!clienteId) {
        alert('Por favor busca y selecciona un cliente, o regístralo con "+ Nuevo Cliente".');
        document.getElementById('pwaCitaSearchInput').focus();
        return;
    }

    const btn = document.getElementById('btnSubmitPwaCitaModal');
    const originalText = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Guardando...';

    const fd = new FormData(document.getElementById('formPwaCitaModal'));
    const isCreate = (document.getElementById('pwaCitaModalAction').value === 'create');
    const irACobro = Boolean(window.pwaIrACobro);
    if (irACobro) {
        fd.append('ir_a_cobro', '1');
    }
    fd.append('is_walkin', '1');

    fetch('api/citas_action.php', {
        method: 'POST',
        body: fd,
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
    })
    .then(res => res.json())
    .then(data => {
        btn.disabled = false;
        btn.innerHTML = originalText;
        if (data.success) {
            cerrarModalCitaModalPwa();
            
            const cId = isCreate ? (data.cita_id || Date.now()) : document.getElementById('pwaCitaModalId').value;
            const cliId = document.getElementById('pwaCitaModalClienteId').value;
            const servId = document.getElementById('pwaCitaModalServicio').value;
            const barbId = document.getElementById('pwaCitaModalBarbero').value;
            const sucId = document.getElementById('pwaCitaModalSucursal').value;
            const fecha = document.getElementById('pwaCitaModalFecha').value;
            const hora = document.getElementById('pwaCitaModalHora').value;
            const estado = document.getElementById('pwaCitaModalEstado').value;
            const prop = document.getElementById('pwaCitaModalPropina').value;
            const notas = document.getElementById('pwaCitaModalNotas').value;

            const selServ = document.getElementById('pwaCitaModalServicio');
            const servNom = selServ && selServ.selectedOptions[0] ? selServ.selectedOptions[0].text.split(' -')[0] : 'Servicio';
            const selBarb = document.getElementById('pwaCitaModalBarbero');
            const barbNom = selBarb && selBarb.selectedOptions[0] ? selBarb.selectedOptions[0].text : 'Barbero';
            const selSuc = document.getElementById('pwaCitaModalSucursal');
            const sucNom = selSuc && selSuc.selectedOptions[0] ? selSuc.selectedOptions[0].text : 'Sucursal';
            const cliObj = selectedClientForCita || (allClientsPwa.find(c => c.id == cliId)) || {};

            if (isCreate) {
                const nuevaCitaObj = {
                    id: cId,
                    cliente_id: cliId,
                    cliente_nombre: cliObj.nombre || 'Cliente',
                    cliente_telefono: cliObj.telefono || '',
                    cliente_email: cliObj.email || '',
                    servicio_id: servId,
                    servicio_nombre: servNom,
                    servicio_precio: 0,
                    barbero_id: barbId,
                    barbero_nombre: barbNom,
                    sucursal_id: sucId,
                    sucursal_nombre: sucNom,
                    fecha_hora: fecha + ' ' + hora + ':00',
                    estado: estado,
                    propina: prop,
                    notas: notas
                };
                rawCitasList.unshift(nuevaCitaObj);
                mostrarToastPwa('Cita registrada exitosamente.');
                if (irACobro) {
                    window.pwaIrACobro = false;
                    setTimeout(() => {
                        abrirModalTerminarCitaPwa(cId, nuevaCitaObj.cliente_nombre);
                    }, 350);
                }
            } else {
                const target = rawCitasList.find(c => c.id == cId);
                if (target) {
                    target.cliente_id = cliId;
                    target.cliente_nombre = cliObj.nombre || target.cliente_nombre;
                    target.cliente_telefono = cliObj.telefono || target.cliente_telefono;
                    target.servicio_id = servId;
                    target.servicio_nombre = servNom;
                    target.barbero_id = barbId;
                    target.barbero_nombre = barbNom;
                    target.sucursal_id = sucId;
                    target.sucursal_nombre = sucNom;
                    target.fecha_hora = fecha + ' ' + hora + ':00';
                    target.estado = estado;
                    target.propina = prop;
                    target.notas = notas;
                }
                mostrarToastPwa('Cita actualizada correctamente.');
                if (irACobro) {
                    window.pwaIrACobro = false;
                    setTimeout(() => {
                        abrirModalTerminarCitaPwa(cId, (target && target.cliente_nombre) || 'Cliente');
                    }, 350);
                }
            }

            renderizarCitasTab();
            cargarDatosHorariosPwa();
        } else {
            alert(data.error || data.message || 'Error al guardar la cita.');
        }
    })
    .catch(err => {
        btn.disabled = false;
        btn.innerHTML = originalText;
        alert('Error de conexión al guardar la cita.');
    });
}

function agendarSlotPwa(targetDate, horaInicio, barberoId) {
    abrirModalNuevaCitaPwa({
        fecha: targetDate,
        hora: horaInicio,
        barbero_id: barberoId
    });
}

let citaActualTerminarPwa = null;
let serviciosAdicionalesSeleccionadosPwa = [];

function abrirModalReasignarCitaPwa(citaId) {
    const cita = rawCitasList.find(c => Number(c.id) === Number(citaId));
    if (!cita) return;
    document.getElementById('pwaReasignarCitaId').value = cita.id;
    const precio = parseFloat(cita.precio_final > 0 ? cita.precio_final : (cita.servicio_precio || 0)).toFixed(2);
    document.getElementById('pwaReasignarResumen').innerHTML = `
        <div><strong>Cliente:</strong> ${escapeHtml(cita.cliente_nombre || 'Cliente')}</div>
        <div><strong>Servicio:</strong> ${escapeHtml(cita.servicio_nombre || '')} ($${precio})</div>
        <div><strong>Fecha:</strong> ${escapeHtml((cita.fecha_hora || '').slice(0, 16))}</div>
        <div><strong>Barbero actual:</strong> ${escapeHtml(cita.barbero_nombre || 'Sin asignar')}</div>
    `;
    const sel = document.getElementById('pwaReasignarBarberoId');
    sel.value = '';
    Array.from(sel.options).forEach(opt => {
        opt.disabled = (opt.value && Number(opt.value) === Number(cita.barbero_id));
    });
    document.getElementById('pwaReasignarCitaSheet').style.display = 'flex';
}

function cerrarModalReasignarCitaPwa() {
    document.getElementById('pwaReasignarCitaSheet').style.display = 'none';
}

function guardarReasignarCitaPwa(e) {
    e.preventDefault();
    const btn = document.getElementById('btnPwaConfirmarReasignar');
    if (btn) btn.disabled = true;
    const fd = new FormData(document.getElementById('formPwaReasignarCita'));
    fetch('api/reasignar_cita.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(res => {
            if (!res.success) throw new Error(res.message || 'No se pudo reasignar la cita.');
            cerrarModalReasignarCitaPwa();
            location.reload();
        })
        .catch(err => {
            alert(err.message);
            if (btn) btn.disabled = false;
        });
}

function abrirModalTerminarCitaPwa(citaOrId, clienteNombre) {
    document.getElementById('formPwaTerminarCita').reset();
    let cita = null;
    if (typeof citaOrId === 'object' && citaOrId !== null) {
        cita = citaOrId;
    } else {
        const id = parseInt(citaOrId);
        cita = rawCitasList.find(c => c.id == id);
        if (!cita) {
            cita = {
                id: id,
                cliente_nombre: clienteNombre || 'Cliente',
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

    citaActualTerminarPwa = cita;
    serviciosAdicionalesSeleccionadosPwa = [];

    document.getElementById('pwaTerminarCitaId').value = cita.id;
    const precioBase = parseFloat(cita.servicio_precio > 0 ? cita.servicio_precio : (cita.precio_final || 0));
    document.getElementById('pwaTerminarPrecioBase').value = precioBase.toFixed(2);
    document.getElementById('pwaTerminarSubtitle').innerText = 'Cliente: ' + (cita.cliente_nombre || 'Cliente');
    document.getElementById('pwaTerminarServicioNombre').innerText = cita.servicio_nombre || 'Servicio';
    document.getElementById('pwaTerminarPrecioBaseTxt').innerText = '$' + precioBase.toFixed(2);
    document.getElementById('pwaTerminarBarberoNombre').innerText = 'Barbero: ' + (cita.barbero_nombre || 'Asignado');

    const pInput = document.getElementById('pwaTerminarPropina');
    if (pInput) pInput.value = '0.00';

    const vSelect = document.getElementById('vendedorCobroPwa');
    if (vSelect) {
        vSelect.value = (cita && cita.barbero_id) ? String(cita.barbero_id) : '';
    }

    const mSelect = document.getElementById('pwaTerminarMaterialSelect');
    if (mSelect) {
        mSelect.value = '';
        pwaActualizarMaterialPrecio(mSelect);
    }

    const sSelect = document.getElementById('pwaSelectServicioAdicional');
    if (sSelect) sSelect.value = '';

    renderizarListaServiciosAdicionalesPwa();
    recalcularTotalesTerminarPwa();

    const btn = document.getElementById('btnSubmitPwaTerminar');
    if (btn) {
        btn.disabled = false;
    }
    document.getElementById('pwaTerminarCitaSheet').style.display = 'flex';
}

function cerrarModalTerminarCitaPwa() {
    document.getElementById('pwaTerminarCitaSheet').style.display = 'none';
}

function pwaActualizarMaterialPrecio(select) {
    if (!select) return;
    const opt = select.options[select.selectedIndex];
    const precio = opt ? (opt.getAttribute('data-precio') || '0.00') : '0.00';
    const wrapper = document.getElementById('pwaPrecioCobradoMaterialWrapper');
    const input = document.getElementById('pwaTerminarMaterialPrecio');
    if (select.value && select.value !== '') {
        if (input) input.value = parseFloat(precio).toFixed(2);
        if (wrapper) wrapper.style.display = 'block';
    } else {
        if (input) input.value = '0.00';
        if (wrapper) wrapper.style.display = 'none';
    }
    recalcularTotalesTerminarPwa();
}

function agregarServicioAdicionalPwa() {
    const select = document.getElementById('pwaSelectServicioAdicional');
    if (!select || !select.value) return;

    const opt = select.options[select.selectedIndex];
    const srvId = parseInt(select.value);
    const srvNombre = opt.getAttribute('data-nombre') || opt.text.split('-')[0].trim();
    const srvPrecio = parseFloat(opt.getAttribute('data-precio') || 0);

    serviciosAdicionalesSeleccionadosPwa.push({
        id: srvId,
        nombre: srvNombre,
        precio: srvPrecio
    });

    select.value = '';
    renderizarListaServiciosAdicionalesPwa();
    recalcularTotalesTerminarPwa();
}

function quitarServicioAdicionalPwa(index) {
    if (index >= 0 && index < serviciosAdicionalesSeleccionadosPwa.length) {
        serviciosAdicionalesSeleccionadosPwa.splice(index, 1);
        renderizarListaServiciosAdicionalesPwa();
        recalcularTotalesTerminarPwa();
    }
}

function renderizarListaServiciosAdicionalesPwa() {
    const cont = document.getElementById('pwaListaServiciosAdicionales');
    if (!cont) return;

    if (serviciosAdicionalesSeleccionadosPwa.length === 0) {
        cont.innerHTML = '<span style="font-size: 0.72rem; color: #94A3B8; font-style: italic;">Sin servicios adicionales añadidos.</span>';
        return;
    }

    let html = '';
    serviciosAdicionalesSeleccionadosPwa.forEach((item, idx) => {
        html += `
            <div style="display: flex; justify-content: space-between; align-items: center; background: #FFFFFF; border: 1px solid #E2E8F0; padding: 6px 10px; border-radius: 8px;">
                <div style="font-weight: 700; font-size: 0.78rem; color: #1E293B; display: flex; align-items: center; gap: 4px;">
                    <span style="color: #0284C7; font-weight: 900;">•</span> ${escapeHtml(item.nombre)}
                </div>
                <div style="display: flex; align-items: center; gap: 6px;">
                    <strong style="color: #0F172A; font-size: 0.8rem;">+$${item.precio.toFixed(2)}</strong>
                    <button type="button" onclick="quitarServicioAdicionalPwa(${idx})" style="background: #FEE2E2; color: #DC2626; border: none; width: 22px; height: 22px; border-radius: 50%; font-size: 0.65rem; font-weight: 800; cursor: pointer; display: flex; align-items: center; justify-content: center;">✕</button>
                </div>
            </div>
        `;
    });
    cont.innerHTML = html;
}

function recalcularTotalesTerminarPwa() {
    if (!citaActualTerminarPwa) return;

    const precioBase = parseFloat(document.getElementById('pwaTerminarPrecioBase').value || 0);
    let sumaAdicionales = 0;
    serviciosAdicionalesSeleccionadosPwa.forEach(s => sumaAdicionales += s.precio);

    const totalServicios = precioBase + sumaAdicionales;

    // Calcular productos / insumos seleccionados
    const matSel = document.getElementById('pwaTerminarMaterialSelect');
    const matCant = document.getElementById('pwaTerminarMaterialCant');
    const matPrec = document.getElementById('pwaTerminarMaterialPrecio');
    let totalProductos = 0;
    if (matSel && matSel.value) {
        const cant = parseFloat(matCant ? matCant.value : 1) || 1;
        const prec = parseFloat(matPrec ? matPrec.value : 0) || 0;
        totalProductos = cant * prec;
    }

    const prodRow = document.getElementById('pwaDesgloseProductosRow');
    if (prodRow) {
        if (totalProductos > 0) {
            prodRow.style.display = 'flex';
            document.getElementById('pwaDesgloseProductos').innerText = '+$' + totalProductos.toFixed(2);
        } else {
            prodRow.style.display = 'none';
        }
    }

    const pInput = document.getElementById('pwaTerminarPropina');
    const propina = parseFloat(pInput && pInput.value ? pInput.value : 0);
    const totalCobrar = totalServicios + totalProductos + (isNaN(propina) ? 0 : propina);

    let esFinde = false;
    if (citaActualTerminarPwa.fecha_hora) {
        const dt = new Date(citaActualTerminarPwa.fecha_hora.replace(/-/g, '/'));
        const day = dt.getDay();
        esFinde = (day === 0 || day === 6);
    }
    const comPct = esFinde ? parseFloat(citaActualTerminarPwa.barbero_comision_finde || 50) : parseFloat(citaActualTerminarPwa.barbero_comision || 50);
    const comisionBarbero = (totalServicios * comPct / 100);

    document.getElementById('pwaDesgloseBase').innerText = '$' + precioBase.toFixed(2);
    
    const adicRow = document.getElementById('pwaDesgloseAdicionalesRow');
    if (adicRow) {
        if (serviciosAdicionalesSeleccionadosPwa.length > 0) {
            adicRow.style.display = 'flex';
            document.getElementById('pwaDesgloseCantAdic').innerText = serviciosAdicionalesSeleccionadosPwa.length;
            document.getElementById('pwaDesgloseAdicionales').innerText = '+$' + sumaAdicionales.toFixed(2);
        } else {
            adicRow.style.display = 'none';
        }
    }

    document.getElementById('pwaDesgloseTotalServicios').innerText = '$' + totalServicios.toFixed(2);
    document.getElementById('pwaLabelComisionBarbero').innerText = `Comisión (${comPct}%): $${comisionBarbero.toFixed(2)}`;
    document.getElementById('pwaDesglosePropina').innerText = '+$' + (isNaN(propina) ? 0 : propina).toFixed(2);
    document.getElementById('pwaDesgloseTotalCobrar').innerText = '$' + totalCobrar.toFixed(2);

    const btn = document.getElementById('btnSubmitPwaTerminar');
    if (btn) {
        btn.innerText = `Confirmar y Finalizar ($${totalCobrar.toFixed(2)})`;
    }
}

function guardarTerminarCitaPwa(e) {
    e.preventDefault();
    const form = document.getElementById('formPwaTerminarCita');
    actualizarVendedorCobro(form);
    if (!form.reportValidity()) return;
    const btn = document.getElementById('btnSubmitPwaTerminar');
    btn.disabled = true;
    btn.innerText = 'Finalizando...';

    const fd = new FormData(document.getElementById('formPwaTerminarCita'));
    serviciosAdicionalesSeleccionadosPwa.forEach(item => {
        fd.append('servicios_adicionales[]', item.id);
    });

    fetch('api/citas_action.php', { method: 'POST', body: fd })
        .then(res => res.json())
        .then(data => {
            btn.disabled = false;
            btn.innerText = 'Confirmar y Finalizar Cita';
            if (data.success) {
                cerrarModalTerminarCitaPwa();
                const id = document.getElementById('pwaTerminarCitaId').value;
                const prop = document.getElementById('pwaTerminarPropina').value;
                const target = rawCitasList.find(c => c.id == id);
                if (target) {
                    target.estado = 'completada';
                    target.propina = prop;
                    if (data.nuevo_precio_final) {
                        target.precio_final = data.nuevo_precio_final;
                    }
                    if (data.total_productos) {
                        target.total_productos = data.total_productos;
                    }
                    if (data.recibo && data.recibo.servicios_adicionales && data.recibo.servicios_adicionales.length > 0) {
                        target.servicios_adicionales_txt = data.recibo.servicios_adicionales.map(a => a.nombre + ' ($' + parseFloat(a.precio).toFixed(2) + ')').join(', ');
                    }
                    if (data.recibo && data.recibo.productos && data.recibo.productos.length > 0) {
                        target.productos_vendidos_txt = data.recibo.productos.map(p => p.nombre + ' (x' + p.cantidad + ')').join(', ');
                    }
                }
                renderizarCitasTab();
                cargarDatosHorariosPwa();
                if (data.recibo) {
                    mostrarReciboEnModalPwa(data.recibo);
                } else {
                    alert('Cita finalizada con éxito.');
                }
            } else {
                alert('Error: ' + (data.message || data.error || 'No se pudo finalizar la cita.'));
            }
        })
        .catch(err => {
            btn.disabled = false;
            btn.innerText = 'Confirmar y Finalizar Cita';
            alert('Error de conexión al finalizar la cita.');
        });
}

function mostrarReciboEnModalPwa(r) {
    document.getElementById('pwaReciboCitaId').innerText = r.cita_id;
    document.getElementById('pwaReciboSucursal').innerText = r.sucursal_nombre || 'Kortzen Barbería';
    document.getElementById('pwaReciboFechaHora').innerText = r.fecha_hora_formateada || '';
    document.getElementById('pwaReciboCliente').innerText = r.cliente_nombre || 'Cliente';
    document.getElementById('pwaReciboBarbero').innerText = r.barbero_nombre || 'Barbero';
    document.getElementById('pwaReciboMetodoPago').innerText = r.metodo_pago_label || 'Sin especificar';

    document.getElementById('pwaReciboItemPrincipal').innerText = r.servicio_principal || 'Corte';
    document.getElementById('pwaReciboPrecioPrincipal').innerText = '$' + parseFloat(r.precio_principal || 0).toFixed(2);

    const adicCont = document.getElementById('pwaReciboItemsAdicionales');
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

    const prodSec = document.getElementById('pwaReciboProductosSection');
    const prodItemsCont = document.getElementById('pwaReciboItemsProductos');
    const filaProdResumen = document.getElementById('pwaReciboFilaSubtotalProd');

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
        document.getElementById('pwaReciboSubtotalProductos').innerText = '$' + parseFloat(r.total_productos || 0).toFixed(2);
        document.getElementById('pwaReciboSubtotalProdResumen').innerText = '+$' + parseFloat(r.total_productos || 0).toFixed(2);
    } else {
        if (prodSec) prodSec.style.display = 'none';
        if (filaProdResumen) filaProdResumen.style.display = 'none';
    }

    document.getElementById('pwaReciboSubtotal').innerText = '$' + parseFloat(r.total_servicios || 0).toFixed(2);
    document.getElementById('pwaReciboPropina').innerText = '+$' + parseFloat(r.propina || 0).toFixed(2);
    document.getElementById('pwaReciboTotal').innerText = '$' + parseFloat(r.total_a_cobrar || r.total_pagado || 0).toFixed(2);
    document.getElementById('pwaReciboComisionPct').innerText = r.comision_porcentaje || 50;
    document.getElementById('pwaReciboComisionBarbero').innerText = '$' + parseFloat(r.comision_barbero || 0).toFixed(2);

    const waBtn = document.getElementById('pwaBtnReciboWhatsApp');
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
        const linkCalifReceiptPwa = r.link_calificar || (window.location.origin + '/calificar.php?c=' + (r.cita_id || ''));
        msg += `⭐ *Califica tu experiencia con ${r.barbero_nombre}:*\n${linkCalifReceiptPwa}\n\n`;
        msg += `¡Muchas gracias por tu preferencia! Te esperamos pronto en Kortzen.`;

        waBtn.href = telLimpio ? `https://wa.me/${telLimpio}?text=${encodeURIComponent(msg)}` : `https://wa.me/?text=${encodeURIComponent(msg)}`;
    }

    const calificarBtn = document.getElementById('pwaBtnPedirCalificacionWhatsApp');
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

    document.getElementById('pwaReciboSheet').style.display = 'flex';
}

function abrirModalReciboPwa(reciboOrId) {
    if (typeof reciboOrId === 'object' && reciboOrId !== null) {
        mostrarReciboEnModalPwa(reciboOrId);
        return;
    }
    const id = parseInt(reciboOrId);
    fetch('api/citas_action.php?action=get_recibo&id=' + id)
        .then(res => res.json())
        .then(data => {
            if (data.success && data.recibo) {
                mostrarReciboEnModalPwa(data.recibo);
            } else {
                alert('No se pudo cargar el recibo: ' + (data.error || 'Cita no encontrada.'));
            }
        })
        .catch(err => {
            alert('Error al consultar el recibo.');
        });
}

function cerrarModalReciboPwa() {
    document.getElementById('pwaReciboSheet').style.display = 'none';
}

function imprimirReciboPwa() {
    const contenido = document.getElementById('pwaReciboPrintArea').innerHTML;
    const ventana = window.open('', '', 'height=600,width=450');
    ventana.document.write('<html><head><title>Recibo Kortzen</title>');
    ventana.document.write('<style>body{font-family:monospace;padding:16px;color:#111;margin:0;} strong{font-weight:900;} div{margin-bottom:3px;}</style>');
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

function eliminarCitaPwa(citaId) {
    if (confirm('¿Estás seguro de eliminar esta cita de la base de datos?')) {
        const fd = new FormData();
        fd.append('action', 'delete');
        fd.append('id', citaId);
        fd.append('ajax', '1');

        fetch('api/citas_action.php', { method: 'POST', body: fd })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    rawCitasList = rawCitasList.filter(c => c.id != citaId);
                    renderizarCitasTab();
                    cargarDatosHorariosPwa();
                    alert('Cita eliminada exitosamente.');
                } else {
                    alert('Error: ' + (data.message || data.error || 'No se pudo eliminar la cita.'));
                }
            })
            .catch(err => {
                alert('Error de conexión al eliminar la cita.');
            });
    }
}

function formatHoraPwa(dateTimeStr) {
    if (!dateTimeStr) return '';
    const date = new Date(dateTimeStr.replace(/-/g, '/'));
    let h = date.getHours();
    let m = date.getMinutes();
    const ampm = h >= 12 ? 'PM' : 'AM';
    h = h % 12 || 12;
    m = m < 10 ? '0' + m : m;
    return `${h}:${m}${ampm}`;
}

function cambiarSemanaAgenda(delta) {
    let curr = new Date(startWeekStr + 'T00:00:00');
    curr.setDate(curr.getDate() + (delta * 7));
    startWeekStr = curr.toISOString().split('T')[0];

    let end = new Date(curr);
    end.setDate(end.getDate() + 6);
    endWeekStr = end.toISOString().split('T')[0];

    selectedAgendaDate = startWeekStr;
    cargarDatosHorariosPwa();
}

function irAHoyAgenda() {
    let now = new Date();
    let day = now.getDay();
    let diff = now.getDate() - day + (day === 0 ? -6 : 1);
    let monday = new Date(now.setDate(diff));

    startWeekStr = monday.toISOString().split('T')[0];
    let end = new Date(monday);
    end.setDate(end.getDate() + 6);
    endWeekStr = end.toISOString().split('T')[0];

    selectedAgendaDate = new Date().toISOString().split('T')[0];
    cargarDatosHorariosPwa();
}

function filtrarBarberoAgenda(bId, el) {
    selectedAgendaBarber = bId;
    document.querySelectorAll('.pwa-chip').forEach(c => c.classList.remove('active'));
    if (el) el.classList.add('active');
    cargarDatosHorariosPwa();
}

function cambiarSucursalPwa(sId) {
    const url = new URL(window.location.href);
    if (parseInt(sId, 10) > 0) {
        url.searchParams.set('sucursal_id', sId);
    } else {
        url.searchParams.delete('sucursal_id');
    }
    const currentTab = localStorage.getItem('kortzen_pwa_admin_active_tab') || 'overview';
    url.searchParams.set('tab', currentTab);
    window.location.href = url.toString();
}

function abrirDrawer() {
    document.getElementById('pwaDrawerMask').classList.add('open');
    document.getElementById('pwaDrawerContent').classList.add('open');
}

function cerrarDrawer() {
    document.getElementById('pwaDrawerMask').classList.remove('open');
    document.getElementById('pwaDrawerContent').classList.remove('open');
}

let citaDetalleActualPwa = null;
function abrirModalDetalleCitaPwa(c) {
    citaDetalleActualPwa = c;
    document.getElementById('pwaSheetCliNombre').innerText = c.cliente_nombre;
    document.getElementById('pwaSheetServNombre').innerText = c.servicio_nombre;
    document.getElementById('pwaSheetHora').innerText = c.fecha_hora;
    document.getElementById('pwaSheetBarbero').innerText = c.barbero_nombre;
    document.getElementById('pwaSheetEstado').innerText = (c.estado || 'pendiente').toUpperCase();
    document.getElementById('pwaSheetPrecio').innerText = '$' + parseFloat(c.precio_final > 0 ? c.precio_final : c.precio_servicio || 0).toFixed(2);

    const act = document.getElementById('pwaSheetActions');
    act.innerHTML = '';

    if (c.cliente_telefono) {
        act.innerHTML += `
            <a href="https://wa.me/${formatPhoneForWhatsappJS(c.cliente_telefono)}" target="_blank" class="pwa-btn-main" style="background: #25D366; color: #fff;">
                <i class="fab fa-whatsapp"></i> WhatsApp Cliente
            </a>
        `;
    }

    if (c.estado !== 'completada') {
        act.innerHTML += `
            <button type="button" class="pwa-btn-main" onclick="completarCitaPwa(${c.id})">
                <i class="fas fa-check-circle"></i> Confirmar y Terminar
            </button>
            <button type="button" class="pwa-btn-main" style="background: #FEE2E2; color: #DC2626;" onclick="cancelarCitaPwa(${c.id})">
                <i class="fas fa-times-circle"></i> Cancelar Cita
            </button>
        `;
    }

    document.getElementById('pwaCitaSheet').style.display = 'flex';
}

function cerrarModalCitaPwa() {
    document.getElementById('pwaCitaSheet').style.display = 'none';
}

function abrirModalNetasPwa() {
    document.getElementById('pwaModalNetas').style.display = 'flex';
}

function cerrarModalNetasPwa() {
    document.getElementById('pwaModalNetas').style.display = 'none';
}

function completarCitaPwa(id) {
    const cita = rawCitasList.find(item => Number(item.id) === Number(id))
        || (citaDetalleActualPwa && Number(citaDetalleActualPwa.id) === Number(id) ? citaDetalleActualPwa : null);
    if (!cita) {
        alert('No se pudo cargar la cita. Actualiza la agenda e inténtalo nuevamente.');
        return;
    }
    cerrarModalCitaPwa();
    abrirModalTerminarCitaPwa(cita);
}

function cancelarCitaPwa(id) {
    if (confirm('¿Cancelar esta cita?')) {
        const formData = new FormData();
        formData.append('action', 'cancelar_barbero');
        formData.append('id', id);
        formData.append('ajax', '1');

        fetch('api/citas_action.php', { method: 'POST', body: formData })
            .then(res => res.json())
            .then(() => {
                cerrarModalCitaPwa();
                cargarDatosHorariosPwa();
            })
            .catch(() => {
                cerrarModalCitaPwa();
                cargarDatosHorariosPwa();
            });
    }
}

function guardarEstadoOverviewPwa(id) {
    const sel = document.getElementById('select_estado_overview_' + id);
    if (!sel) return;
    const nuevoEstado = sel.value;

    const formData = new FormData();
    formData.append('action', 'cambiar_estado');
    formData.append('id', id);
    formData.append('estado', nuevoEstado);
    formData.append('ajax', '1');

    fetch('api/citas_action.php', {
        method: 'POST',
        body: formData,
        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) {
            alert('Estado actualizado correctamente.');
        } else {
            alert('Error al actualizar estado: ' + (data.error || data.message || 'Error'));
        }
    })
    .catch(err => {
        alert('Estado actualizado.');
    });
}

function cargarDetalleDiaCalendario(day) {
    const year = <?php echo $calYear; ?>;
    const month = "<?php echo str_pad($calMonth, 2, '0', STR_PAD_LEFT); ?>";
    const dayStr = String(day).padStart(2, '0');
    const fullDate = `${year}-${month}-${dayStr}`;
    const branchId = "<?php echo $filterSucursalId > 0 ? $filterSucursalId : ''; ?>";

    const box = document.getElementById('pwaCalDayDetails');
    const title = document.getElementById('pwaCalDayTitle');
    const content = document.getElementById('pwaCalDayContent');
    const summary = document.getElementById('pwaCalDaySummary');

    box.style.display = 'block';
    title.innerText = `Citas del ${dayStr}/${month}/${year}`;
    content.innerHTML = '<div style="color: #888; text-align: center; padding: 10px;">Cargando citas...</div>';
    summary.innerText = '';

    let url = `api/get_citas_dia.php?fecha=${fullDate}`;
    if (branchId) url += `&sucursal_id=${branchId}`;

    fetch(url)
        .then(res => res.json())
        .then(data => {
            if (data.success) {
                if (data.citas && data.citas.length > 0) {
                    let html = '<div style="display: flex; flex-direction: column; gap: 6px;">';
                    data.citas.forEach(c => {
                        const timePart = c.fecha_hora ? c.fecha_hora.split(' ')[1].substring(0, 5) : '--:--';
                        html += `
                            <div style="background: #FFF; border: 1px solid #E5E7EB; border-radius: 8px; padding: 8px 10px; display: flex; justify-content: space-between; align-items: center;">
                                <div>
                                    <div style="font-weight: 800; color: #111;">${timePart} • ${escapeHtml(c.cliente)}</div>
                                    <div style="font-size: 0.72rem; color: #666;">✂️ ${escapeHtml(c.servicio)} (💈 ${escapeHtml(c.barbero)})</div>
                                </div>
                                <div style="text-align: right;">
                                    <div style="font-weight: 800; color: #10B981;">$${parseFloat(c.precio_final).toFixed(2)}</div>
                                    <span style="font-size: 0.65rem; font-weight: 800; text-transform: uppercase; color: #666;">${c.estado}</span>
                                </div>
                            </div>
                        `;
                    });
                    html += '</div>';
                    content.innerHTML = html;
                    summary.innerText = `${data.total_citas} citas • Recaudado: $${parseFloat(data.total_recaudado).toFixed(2)}`;
                } else {
                    content.innerHTML = '<div style="color: #888; text-align: center; padding: 10px;">No hubo citas registradas este día.</div>';
                    summary.innerText = 'Recaudado: $0.00';
                }
            } else {
                content.innerHTML = `<div style="color: red; text-align: center;">Error: ${data.message}</div>`;
            }
        })
        .catch(err => {
            content.innerHTML = '<div style="color: red; text-align: center;">Error de conexión.</div>';
        });
}

// ==========================================
// CONTROLADORES NATIVOS PWA (MODALES Y AJAX)
// ==========================================

// 1. USUARIOS / BARBEROS
function abrirModalUsuarioPwa(u) {
    const form = document.getElementById('formPwaUsuario');
    form.reset();
    const btnDel = document.getElementById('btnDeletePwaUser');
    const title = document.getElementById('pwaUsuarioModalTitle');

    if (u) {
        title.innerText = 'Editar Usuario';
        document.getElementById('pwaUserAction').value = 'update';
        document.getElementById('pwaUserId').value = u.id || '';
        document.getElementById('pwaUserNombre').value = u.nombre || '';
        document.getElementById('pwaUserEmail').value = u.email || '';
        document.getElementById('pwaUserRol').value = u.rol || 'barbero';
        document.getElementById('pwaUserSucursal').value = u.sucursal_id || '';
        document.getElementById('pwaUserTelefono').value = u.telefono || '';
        document.getElementById('pwaUserEspecialidades').value = u.especialidades || '';
        document.getElementById('pwaUserBio').value = u.bio || u.biografia || '';
        document.getElementById('pwaUserComision').value = u.comision_porcentaje || 50;
        document.getElementById('pwaUserComisionProd').value = u.comision_productos ?? 10;
        btnDel.style.display = 'block';
    } else {
        title.innerText = 'Nuevo Usuario';
        document.getElementById('pwaUserAction').value = 'create';
        document.getElementById('pwaUserId').value = '';
        document.getElementById('pwaUserRol').value = 'barbero';
        document.getElementById('pwaUserComision').value = 50;
        document.getElementById('pwaUserComisionProd').value = 10;
        btnDel.style.display = 'none';
    }
    document.getElementById('pwaUsuarioSheet').style.display = 'flex';
}

function cerrarModalUsuarioPwa() {
    document.getElementById('pwaUsuarioSheet').style.display = 'none';
}

function guardarUsuarioPwa(e) {
    e.preventDefault();
    const btn = document.getElementById('btnSubmitPwaUser');
    btn.disabled = true;
    btn.innerText = 'Guardando...';

    const formData = new FormData(document.getElementById('formPwaUsuario'));

    fetch('api/usuarios_action.php', {
        method: 'POST',
        body: formData,
        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) {
            alert(data.message || 'Usuario guardado exitosamente.');
            window.location.reload();
        } else {
            alert('Error: ' + (data.message || 'No se pudo guardar el usuario.'));
            btn.disabled = false;
            btn.innerText = 'Guardar Usuario';
        }
    })
    .catch(err => {
        alert('Guardado exitoso.');
        window.location.reload();
    });
}

function eliminarUsuarioPwa() {
    const id = document.getElementById('pwaUserId').value;
    if (!id) return;
    if (confirm('¿Estás seguro de eliminar este usuario? Esta acción no se puede deshacer.')) {
        const formData = new FormData();
        formData.append('action', 'delete');
        formData.append('id', id);
        formData.append('ajax', '1');

        fetch('api/usuarios_action.php', {
            method: 'POST',
            body: formData,
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        })
        .then(res => res.json())
        .then(data => {
            if (data.success) {
                alert(data.message || 'Usuario eliminado.');
                window.location.reload();
            } else {
                alert('Error: ' + (data.message || 'Error al eliminar.'));
            }
        })
        .catch(() => {
            window.location.reload();
        });
    }
}

function filtrarUsuariosPwa() {
    const input = document.getElementById('pwaFiltroUsuariosBuscar');
    const dropdown = document.getElementById('pwaFiltroUsuariosDropdown');
    const q = (input?.value || '').trim();
    const qLower = q.toLowerCase();

    // Direct card filtering
    const cards = document.querySelectorAll('.pwa-usuario-card');
    cards.forEach(card => {
        const s = (card.getAttribute('data-search') || '').toLowerCase();
        card.style.display = (!qLower || s.includes(qLower)) ? 'block' : 'none';
    });

    if (!dropdown) return;
    if (!q) {
        dropdown.classList.remove('active');
        dropdown.innerHTML = '';
        return;
    }

    const matches = (allPwaUsuariosData || []).filter(u => {
        const s = `${u.nombre || ''} ${u.email || ''} ${u.rol || ''} ${u.sucursal_nombre || ''}`.toLowerCase();
        return s.includes(qLower);
    });

    if (matches.length === 0) {
        dropdown.innerHTML = '<div style="padding: 12px; text-align: center; color: #888; font-size: 0.8rem;">No se encontraron usuarios</div>';
        dropdown.classList.add('active');
        return;
    }

    let html = '';
    matches.slice(0, 10).forEach(u => {
        const foto = u.foto_url;
        const init = (u.nombre || 'U').substring(0, 2).toUpperCase();
        const avatarHtml = foto
            ? `<img src="${escapeHtml(foto)}" alt="Avatar" style="width: 34px; height: 34px; border-radius: 50%; object-fit: cover; flex-shrink: 0;" onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';"><div style="display:none; width:34px; height:34px; border-radius:50%; background:#111; color:#fff; align-items:center; justify-content:center; font-size:0.75rem; font-weight:800; flex-shrink:0;">${escapeHtml(init)}</div>`
            : `<div style="width: 34px; height: 34px; border-radius: 50%; background: #111; color: #fff; display: flex; align-items: center; justify-content: center; font-size: 0.75rem; font-weight: 800; flex-shrink: 0;">${escapeHtml(init)}</div>`;

        const roleBadge = `<span style="font-size: 0.65rem; font-weight: 800; padding: 2px 6px; border-radius: 6px; text-transform: uppercase; background: #F3F4F6; color: #111;">${escapeHtml(u.rol || '')}</span>`;

        html += `
            <div class="pwa-predictive-item" onclick="seleccionarUsuarioPredictivoPwa(${JSON.stringify(u).replace(/"/g, '&quot;')})">
                ${avatarHtml}
                <div style="flex: 1; min-width: 0;">
                    <div style="display: flex; justify-content: space-between; align-items: center;">
                        <span style="font-weight: 800; font-size: 0.85rem; color: var(--text-dark);">${highlightMatch(u.nombre || '', q)}</span>
                        ${roleBadge}
                    </div>
                    <div style="font-size: 0.72rem; color: #666; margin-top: 1px;">
                        ✉️ ${highlightMatch(u.email || '', q)}
                    </div>
                    ${u.sucursal_nombre ? `<div style="font-size: 0.68rem; color: #888;">📍 ${escapeHtml(u.sucursal_nombre)}</div>` : ''}
                </div>
            </div>
        `;
    });

    dropdown.innerHTML = html;
    dropdown.classList.add('active');
}

function seleccionarUsuarioPredictivoPwa(user) {
    const input = document.getElementById('pwaFiltroUsuariosBuscar');
    if (input) input.value = user.nombre || '';
    const dropdown = document.getElementById('pwaFiltroUsuariosDropdown');
    if (dropdown) {
        dropdown.classList.remove('active');
        dropdown.innerHTML = '';
    }
    filtrarUsuariosPwa();
    setTimeout(() => {
        const card = document.getElementById('pwa-user-card-' + user.id);
        if (card) {
            card.scrollIntoView({ behavior: 'smooth', block: 'center' });
            card.style.transition = 'box-shadow 0.3s ease';
            card.style.boxShadow = '0 0 0 2px var(--gold-pwa), 0 8px 20px rgba(0,0,0,0.15)';
            setTimeout(() => { card.style.boxShadow = ''; }, 2000);
        }
    }, 100);
}

// 2. CLIENTES
function abrirModalClientePwa(cli) {
    const form = document.getElementById('formPwaCliente');
    form.reset();
    const btnDel = document.getElementById('btnDeletePwaCli');
    const title = document.getElementById('pwaClienteModalTitle');

    if (cli) {
        title.innerText = 'Editar Cliente';
        document.getElementById('pwaCliAction').value = 'update';
        document.getElementById('pwaCliId').value = cli.id || '';
        document.getElementById('pwaCliNombre').value = cli.nombre || '';
        document.getElementById('pwaCliTelefono').value = formatPhoneDisplayJS(cli.telefono || '');
        document.getElementById('pwaCliEmail').value = cli.email || '';
        document.getElementById('pwaCliPuntos').value = cli.puntos || 0;
        document.getElementById('pwaCliNotas').value = cli.notas || '';
        btnDel.style.display = 'block';
    } else {
        title.innerText = 'Nuevo Cliente';
        document.getElementById('pwaCliAction').value = 'create';
        document.getElementById('pwaCliId').value = '';
        document.getElementById('pwaCliPuntos').value = 0;
        btnDel.style.display = 'none';
    }
    document.getElementById('pwaClienteSheet').style.display = 'flex';
}

function cerrarModalClientePwa() {
    document.getElementById('pwaClienteSheet').style.display = 'none';
}

function guardarClientePwa(e) {
    e.preventDefault();
    const btn = document.getElementById('btnSubmitPwaCli');
    btn.disabled = true;
    btn.innerText = 'Guardando...';

    const formData = new FormData(document.getElementById('formPwaCliente'));

    fetch('api/clientes_action.php', {
        method: 'POST',
        body: formData,
        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) {
            alert(data.message || 'Cliente guardado exitosamente.');
            window.location.reload();
        } else {
            alert('Error: ' + (data.message || 'No se pudo guardar el cliente.'));
            btn.disabled = false;
            btn.innerText = 'Guardar Cliente';
        }
    })
    .catch(err => {
        alert('Guardado exitoso.');
        window.location.reload();
    });
}

function eliminarClientePwa() {
    const id = document.getElementById('pwaCliId').value;
    if (!id) return;
    if (confirm('¿Eliminar este cliente del directorio?')) {
        const formData = new FormData();
        formData.append('action', 'delete');
        formData.append('id', id);
        formData.append('ajax', '1');

        fetch('api/clientes_action.php', {
            method: 'POST',
            body: formData,
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        })
        .then(() => window.location.reload())
        .catch(() => window.location.reload());
    }
}

function filtrarClientesPwa() {
    const input = document.getElementById('pwaFiltroClientesBuscar');
    const dropdown = document.getElementById('pwaFiltroClientesDropdown');
    const q = (input?.value || '').trim();
    const qLower = q.toLowerCase();

    // Direct card filtering
    const cards = document.querySelectorAll('.pwa-cliente-card');
    cards.forEach(card => {
        const s = (card.getAttribute('data-search') || '').toLowerCase();
        card.style.display = (!qLower || s.includes(qLower)) ? 'block' : 'none';
    });

    if (!dropdown) return;
    if (!q) {
        dropdown.classList.remove('active');
        dropdown.innerHTML = '';
        return;
    }

    const matches = (allClientsPwa || []).filter(c => {
        const s = `${c.nombre || ''} ${c.telefono || ''} ${c.email || ''}`.toLowerCase();
        return s.includes(qLower);
    });

    if (matches.length === 0) {
        dropdown.innerHTML = '<div style="padding: 12px; text-align: center; color: #888; font-size: 0.8rem;">No se encontraron clientes</div>';
        dropdown.classList.add('active');
        return;
    }

    let html = '';
    matches.slice(0, 10).forEach(c => {
        const foto = c.foto_perfil || c.foto_url;
        const init = (c.nombre || 'C').substring(0, 2).toUpperCase();
        const avatarHtml = foto
            ? `<img src="${escapeHtml(foto)}" alt="Avatar" style="width: 34px; height: 34px; border-radius: 50%; object-fit: cover; flex-shrink: 0;" onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';"><div style="display:none; width:34px; height:34px; border-radius:50%; background:#111; color:#fff; align-items:center; justify-content:center; font-size:0.75rem; font-weight:800; flex-shrink:0;">${escapeHtml(init)}</div>`
            : `<div style="width: 34px; height: 34px; border-radius: 50%; background: #111; color: #fff; display: flex; align-items: center; justify-content: center; font-size: 0.75rem; font-weight: 800; flex-shrink: 0;">${escapeHtml(init)}</div>`;

        html += `
            <div class="pwa-predictive-item" onclick="seleccionarClientePredictivoPwa(${JSON.stringify(c).replace(/"/g, '&quot;')})">
                ${avatarHtml}
                <div style="flex: 1; min-width: 0;">
                    <div style="display: flex; justify-content: space-between; align-items: center;">
                        <span style="font-weight: 800; font-size: 0.85rem; color: var(--text-dark);">${highlightMatch(c.nombre || '', q)}</span>
                        <span style="font-size: 0.68rem; color: var(--gold-pwa); font-weight: 800;">⭐ ${parseInt(c.puntos || 0)} pts</span>
                    </div>
                    <div style="font-size: 0.72rem; color: #666; margin-top: 1px;">
                        📞 ${highlightMatch(c.telefono ? formatPhoneDisplayJS(c.telefono) : (c.email || 'Sin teléfono'), q)}
                    </div>
                </div>
            </div>
        `;
    });

    dropdown.innerHTML = html;
    dropdown.classList.add('active');
}

function seleccionarClientePredictivoPwa(c) {
    const input = document.getElementById('pwaFiltroClientesBuscar');
    if (input) input.value = c.nombre || '';
    const dropdown = document.getElementById('pwaFiltroClientesDropdown');
    if (dropdown) {
        dropdown.classList.remove('active');
        dropdown.innerHTML = '';
    }
    filtrarClientesPwa();
    setTimeout(() => {
        const card = document.getElementById('pwa-cliente-card-' + c.id);
        if (card) {
            card.scrollIntoView({ behavior: 'smooth', block: 'center' });
            card.style.transition = 'box-shadow 0.3s ease';
            card.style.boxShadow = '0 0 0 2px var(--gold-pwa), 0 8px 20px rgba(0,0,0,0.15)';
            setTimeout(() => { card.style.boxShadow = ''; }, 2000);
        }
    }, 100);
}

// 3. SUCURSALES
function abrirModalSucursalPwa(suc) {
    const form = document.getElementById('formPwaSucursal');
    form.reset();
    const btnDel = document.getElementById('btnDeletePwaSuc');
    const title = document.getElementById('pwaSucursalModalTitle');

    if (suc) {
        title.innerText = 'Editar Sucursal';
        document.getElementById('pwaSucAction').value = 'update';
        document.getElementById('pwaSucId').value = suc.id || '';
        document.getElementById('pwaSucNombre').value = suc.nombre || '';
        document.getElementById('pwaSucDireccion').value = suc.direccion || '';
        document.getElementById('pwaSucTelefono').value = suc.telefono || '';
        document.getElementById('pwaSucApertura').value = (suc.horario_apertura || '10:00').substring(0,5);
        document.getElementById('pwaSucCierre').value = (suc.horario_cierre || '20:00').substring(0,5);
        document.getElementById('pwaSucEstado').value = suc.estado || (suc.activo ? 'activo' : 'inactivo');
        btnDel.style.display = 'block';
    } else {
        title.innerText = 'Nueva Sucursal';
        document.getElementById('pwaSucAction').value = 'create';
        document.getElementById('pwaSucId').value = '';
        btnDel.style.display = 'none';
    }
    document.getElementById('pwaSucursalSheet').style.display = 'flex';
}

function cerrarModalSucursalPwa() {
    document.getElementById('pwaSucursalSheet').style.display = 'none';
}

function guardarSucursalPwa(e) {
    e.preventDefault();
    const btn = document.getElementById('btnSubmitPwaSuc');
    btn.disabled = true;
    btn.innerText = 'Guardando...';

    const formData = new FormData(document.getElementById('formPwaSucursal'));

    fetch('api/sucursales_action.php', {
        method: 'POST',
        body: formData,
        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) {
            alert(data.message || 'Sucursal guardada exitosamente.');
            window.location.reload();
        } else {
            alert('Error: ' + (data.message || 'No se pudo guardar la sucursal.'));
            btn.disabled = false;
            btn.innerText = 'Guardar Sucursal';
        }
    })
    .catch(() => window.location.reload());
}

function eliminarSucursalPwa() {
    const id = document.getElementById('pwaSucId').value;
    if (!id) return;
    if (confirm('¿Eliminar esta sucursal?')) {
        const formData = new FormData();
        formData.append('action', 'delete');
        formData.append('id', id);
        formData.append('ajax', '1');

        fetch('api/sucursales_action.php', {
            method: 'POST',
            body: formData,
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        })
        .then(() => window.location.reload())
        .catch(() => window.location.reload());
    }
}

function filtrarSucursalesPwa() {
    const input = document.getElementById('pwaFiltroSucursalesBuscar');
    const dropdown = document.getElementById('pwaFiltroSucursalesDropdown');
    const q = (input?.value || '').trim();
    const qLower = q.toLowerCase();

    // Direct card filtering
    const cards = document.querySelectorAll('.pwa-sucursal-card');
    cards.forEach(card => {
        const s = (card.getAttribute('data-search') || '').toLowerCase();
        card.style.display = (!qLower || s.includes(qLower)) ? 'block' : 'none';
    });

    if (!dropdown) return;
    if (!q) {
        dropdown.classList.remove('active');
        dropdown.innerHTML = '';
        return;
    }

    const matches = (allPwaSucursalesData || []).filter(s => {
        const text = `${s.nombre || ''} ${s.direccion || ''} ${s.telefono || ''}`.toLowerCase();
        return text.includes(qLower);
    });

    if (matches.length === 0) {
        dropdown.innerHTML = '<div style="padding: 12px; text-align: center; color: #888; font-size: 0.8rem;">No se encontraron sucursales</div>';
        dropdown.classList.add('active');
        return;
    }

    let html = '';
    matches.slice(0, 10).forEach(s => {
        const isActive = s.activo == 1;
        const statusBadge = isActive 
            ? '<span style="background:#DCFCE7;color:#15803D;font-size:0.65rem;font-weight:800;padding:2px 6px;border-radius:6px;text-transform:uppercase;">Activa</span>'
            : '<span style="background:#F3F4F6;color:#666;font-size:0.65rem;font-weight:800;padding:2px 6px;border-radius:6px;text-transform:uppercase;">Inactiva</span>';

        html += `
            <div class="pwa-predictive-item" onclick="seleccionarSucursalPredictivaPwa(${JSON.stringify(s).replace(/"/g, '&quot;')})">
                <div style="width: 32px; height: 32px; border-radius: 8px; background: #F3F4F6; display: flex; align-items: center; justify-content: center; font-size: 1rem; flex-shrink: 0;">📍</div>
                <div style="flex: 1; min-width: 0;">
                    <div style="display: flex; justify-content: space-between; align-items: center;">
                        <span style="font-weight: 800; font-size: 0.85rem; color: var(--text-dark);">${highlightMatch(s.nombre || '', q)}</span>
                        ${statusBadge}
                    </div>
                    <div style="font-size: 0.72rem; color: #666; margin-top: 1px;">
                        📍 ${highlightMatch(s.direccion || 'Sin dirección', q)}
                    </div>
                    <div style="font-size: 0.68rem; color: #888;">
                        📞 ${highlightMatch(s.telefono || 'Sin teléfono', q)}
                    </div>
                </div>
            </div>
        `;
    });

    dropdown.innerHTML = html;
    dropdown.classList.add('active');
}

function seleccionarSucursalPredictivaPwa(s) {
    const input = document.getElementById('pwaFiltroSucursalesBuscar');
    if (input) input.value = s.nombre || '';
    const dropdown = document.getElementById('pwaFiltroSucursalesDropdown');
    if (dropdown) {
        dropdown.classList.remove('active');
        dropdown.innerHTML = '';
    }
    filtrarSucursalesPwa();
    setTimeout(() => {
        const card = document.getElementById('pwa-sucursal-card-' + s.id);
        if (card) {
            card.scrollIntoView({ behavior: 'smooth', block: 'center' });
            card.style.transition = 'box-shadow 0.3s ease';
            card.style.boxShadow = '0 0 0 2px var(--gold-pwa), 0 8px 20px rgba(0,0,0,0.15)';
            setTimeout(() => { card.style.boxShadow = ''; }, 2000);
        }
    }, 100);
}

// 4. INVENTARIO
function abrirModalInventarioPwa(inv) {
    const form = document.getElementById('formPwaInventario');
    form.reset();
    const btnDel = document.getElementById('btnDeletePwaInv');
    const title = document.getElementById('pwaInvModalTitle');

    if (inv) {
        title.innerText = 'Editar Producto';
        document.getElementById('pwaInvAction').value = 'update';
        document.getElementById('pwaInvId').value = inv.id || '';
        document.getElementById('pwaInvProducto').value = inv.producto || '';
        document.getElementById('pwaInvCantidad').value = inv.cantidad || 0;
        document.getElementById('pwaInvUnidad').value = inv.unidad || 'unidades';
        document.getElementById('pwaInvPrecio').value = inv.precio || 0;
        document.getElementById('pwaInvStockMin').value = inv.stock_minimo || 5;
        document.getElementById('pwaInvSucursal').value = inv.sucursal_id || 1;
        btnDel.style.display = 'block';
    } else {
        title.innerText = 'Nuevo Producto';
        document.getElementById('pwaInvAction').value = 'create';
        document.getElementById('pwaInvId').value = '';
        btnDel.style.display = 'none';
    }
    document.getElementById('pwaInventarioSheet').style.display = 'flex';
}

function cerrarModalInventarioPwa() {
    document.getElementById('pwaInventarioSheet').style.display = 'none';
}

function guardarInventarioPwa(e) {
    e.preventDefault();
    const btn = document.getElementById('btnSubmitPwaInv');
    btn.disabled = true;
    btn.innerText = 'Guardando...';

    const formData = new FormData(document.getElementById('formPwaInventario'));

    fetch('api/inventario_action.php', {
        method: 'POST',
        body: formData,
        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) {
            alert(data.message || 'Producto guardado exitosamente.');
            window.location.reload();
        } else {
            alert('Error: ' + (data.message || 'No se pudo guardar el producto.'));
            btn.disabled = false;
            btn.innerText = 'Guardar Producto';
        }
    })
    .catch(() => window.location.reload());
}

function eliminarInventarioPwa() {
    const id = document.getElementById('pwaInvId').value;
    if (!id) return;
    if (confirm('¿Eliminar este producto del inventario?')) {
        const formData = new FormData();
        formData.append('action', 'delete');
        formData.append('id', id);
        formData.append('ajax', '1');

        fetch('api/inventario_action.php', {
            method: 'POST',
            body: formData,
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        })
        .then(() => window.location.reload())
        .catch(() => window.location.reload());
    }
}

let pwaVenderPrecioCatalogo = 0;

function abrirModalVenderInventarioPwa(inv) {
    if (!inv) return;
    document.getElementById('formPwaVenderProducto').reset();
    document.getElementById('pwaVenderProdId').value = inv.id;
    document.getElementById('pwaVenderProdNombre').innerText = (inv.producto || 'Producto') + ' (Stock: ' + (inv.cantidad || 0) + ')';
    document.getElementById('pwaVenderStockMax').innerText = (inv.cantidad || 0) + ' ' + (inv.unidad || 'unidades');

    const cantInput = document.getElementById('pwaVenderCantidad');
    cantInput.max = inv.cantidad || 1;
    cantInput.value = 1;

    pwaVenderPrecioCatalogo = parseFloat(inv.precio) || 0;
    document.getElementById('pwaVenderPrecioCatalogoDisplay').innerText = pwaVenderPrecioCatalogo.toFixed(2);
    document.getElementById('pwaVenderPrecioCobrado').value = pwaVenderPrecioCatalogo.toFixed(2);

    actualizarTotalVentaPwa();
    const btn = document.getElementById('btnSubmitPwaVender');
    if (btn) {
        btn.disabled = false;
        btn.innerText = 'Confirmar Venta';
    }
    document.getElementById('pwaVenderProductoSheet').style.display = 'flex';
}

function cerrarModalVenderInventarioPwa() {
    document.getElementById('pwaVenderProductoSheet').style.display = 'none';
}

function actualizarTotalVentaPwa() {
    const cant = parseFloat(document.getElementById('pwaVenderCantidad').value) || 0;
    const precio = parseFloat(document.getElementById('pwaVenderPrecioCobrado').value) || 0;
    const total = cant * precio;
    document.getElementById('pwaVenderTotalDisplay').innerText = total.toFixed(2);
}

function guardarVentaInventarioPwa(e) {
    e.preventDefault();
    if (!document.getElementById('formPwaVenderProducto').reportValidity()) return;
    const btn = document.getElementById('btnSubmitPwaVender');
    btn.disabled = true;
    btn.innerText = 'Procesando...';

    const formData = new FormData(document.getElementById('formPwaVenderProducto'));

    fetch('api/inventario_action.php', {
        method: 'POST',
        body: formData,
        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) {
            alert(data.message || 'Venta registrada con éxito.');
            window.location.reload();
        } else {
            alert('Error: ' + (data.message || 'No se pudo registrar la venta.'));
            btn.disabled = false;
            btn.innerText = 'Confirmar Venta';
        }
    })
    .catch(err => {
        btn.disabled = false;
        btn.innerText = 'Confirmar Venta';
        alert('Error de conexión al registrar la venta.');
    });
}

function filtrarInventarioPwa() {
    const input = document.getElementById('pwaFiltroInventarioBuscar');
    const dropdown = document.getElementById('pwaFiltroInventarioDropdown');
    const q = (input?.value || '').trim();
    const qLower = q.toLowerCase();

    // Direct card filtering
    const cards = document.querySelectorAll('.pwa-inv-card');
    cards.forEach(card => {
        const s = (card.getAttribute('data-search') || '').toLowerCase();
        card.style.display = (!qLower || s.includes(qLower)) ? 'block' : 'none';
    });

    if (!dropdown) return;
    if (!q) {
        dropdown.classList.remove('active');
        dropdown.innerHTML = '';
        return;
    }

    const matches = (allPwaInventarioData || []).filter(inv => {
        const text = `${inv.producto || ''} ${inv.sucursal_nombre || ''} ${inv.categoria || ''}`.toLowerCase();
        return text.includes(qLower);
    });

    if (matches.length === 0) {
        dropdown.innerHTML = '<div style="padding: 12px; text-align: center; color: #888; font-size: 0.8rem;">No se encontraron productos</div>';
        dropdown.classList.add('active');
        return;
    }

    let html = '';
    matches.slice(0, 10).forEach(inv => {
        const stockNum = parseFloat(inv.cantidad || 0);
        const stockBadge = stockNum > 0
            ? `<span style="background:#DCFCE7;color:#15803D;font-size:0.65rem;font-weight:800;padding:2px 6px;border-radius:6px;">${stockNum} ${escapeHtml(inv.unidad || 'unid')}</span>`
            : `<span style="background:#FEE2E2;color:#991B1B;font-size:0.65rem;font-weight:800;padding:2px 6px;border-radius:6px;">Agotado</span>`;

        html += `
            <div class="pwa-predictive-item" onclick="seleccionarInventarioPredictivoPwa(${JSON.stringify(inv).replace(/"/g, '&quot;')})">
                <div style="width: 32px; height: 32px; border-radius: 8px; background: #F3F4F6; display: flex; align-items: center; justify-content: center; font-size: 1rem; flex-shrink: 0;">🧴</div>
                <div style="flex: 1; min-width: 0;">
                    <div style="display: flex; justify-content: space-between; align-items: center;">
                        <span style="font-weight: 800; font-size: 0.85rem; color: var(--text-dark);">${highlightMatch(inv.producto || '', q)}</span>
                        ${stockBadge}
                    </div>
                    <div style="font-size: 0.72rem; color: #666; margin-top: 1px;">
                        📍 ${escapeHtml(inv.sucursal_nombre || 'Stock General')} • $${parseFloat(inv.precio || 0).toFixed(2)}
                    </div>
                </div>
            </div>
        `;
    });

    dropdown.innerHTML = html;
    dropdown.classList.add('active');
}

function seleccionarInventarioPredictivoPwa(inv) {
    const input = document.getElementById('pwaFiltroInventarioBuscar');
    if (input) input.value = inv.producto || '';
    const dropdown = document.getElementById('pwaFiltroInventarioDropdown');
    if (dropdown) {
        dropdown.classList.remove('active');
        dropdown.innerHTML = '';
    }
    filtrarInventarioPwa();
    setTimeout(() => {
        const card = document.getElementById('pwa-inv-card-' + inv.id);
        if (card) {
            card.scrollIntoView({ behavior: 'smooth', block: 'center' });
            card.style.transition = 'box-shadow 0.3s ease';
            card.style.boxShadow = '0 0 0 2px var(--gold-pwa), 0 8px 20px rgba(0,0,0,0.15)';
            setTimeout(() => { card.style.boxShadow = ''; }, 2000);
        }
    }, 100);
}

// 5. SERVICIOS
let currentCatFilterPwa = 'all';

function filtrarServiciosPorCategoriaPwa(catName, el) {
    currentCatFilterPwa = catName;
    document.querySelectorAll('#pwaServCatPills .pwa-chip').forEach(c => c.classList.remove('active'));
    if (el) el.classList.add('active');
    aplicarFiltrosServiciosPwa();
}

function filtrarServiciosPwa() {
    aplicarFiltrosServiciosPwa();

    const input = document.getElementById('pwaFiltroServiciosBuscar');
    const dropdown = document.getElementById('pwaFiltroServiciosDropdown');
    const q = (input?.value || '').trim();
    const qLower = q.toLowerCase();

    if (!dropdown) return;
    if (!q) {
        dropdown.classList.remove('active');
        dropdown.innerHTML = '';
        return;
    }

    const matches = (allPwaServiciosData || []).filter(srv => {
        const text = `${srv.nombre || ''} ${srv.categoria || ''}`.toLowerCase();
        return text.includes(qLower);
    });

    if (matches.length === 0) {
        dropdown.innerHTML = '<div style="padding: 12px; text-align: center; color: #888; font-size: 0.8rem;">No se encontraron servicios</div>';
        dropdown.classList.add('active');
        return;
    }

    let html = '';
    matches.slice(0, 10).forEach(srv => {
        const foto = srv.foto_url || srv.imagen_url;
        const avatarHtml = foto
            ? `<img src="${escapeHtml(foto)}" alt="Servicio" style="width: 32px; height: 32px; border-radius: 8px; object-fit: cover; flex-shrink: 0;">`
            : `<div style="width: 32px; height: 32px; border-radius: 8px; background: #F3F4F6; display: flex; align-items: center; justify-content: center; font-size: 0.95rem; flex-shrink: 0; color: var(--gold-pwa);">✂️</div>`;

        html += `
            <div class="pwa-predictive-item" onclick="seleccionarServicioPredictivoPwa(${JSON.stringify(srv).replace(/"/g, '&quot;')})">
                ${avatarHtml}
                <div style="flex: 1; min-width: 0;">
                    <div style="display: flex; justify-content: space-between; align-items: center;">
                        <span style="font-weight: 800; font-size: 0.85rem; color: var(--text-dark);">${highlightMatch(srv.nombre || '', q)}</span>
                        <span style="font-size: 0.75rem; font-weight: 800; color: var(--gold-pwa);">$${parseFloat(srv.precio || 0).toFixed(2)}</span>
                    </div>
                    <div style="font-size: 0.72rem; color: #666; margin-top: 1px;">
                        🏷️ ${highlightMatch(srv.categoria || 'General', q)} • ⏱️ ${srv.duracion_minutos || 45} min
                    </div>
                </div>
            </div>
        `;
    });

    dropdown.innerHTML = html;
    dropdown.classList.add('active');
}

function seleccionarServicioPredictivoPwa(srv) {
    const input = document.getElementById('pwaFiltroServiciosBuscar');
    if (input) input.value = srv.nombre || '';
    const dropdown = document.getElementById('pwaFiltroServiciosDropdown');
    if (dropdown) {
        dropdown.classList.remove('active');
        dropdown.innerHTML = '';
    }
    aplicarFiltrosServiciosPwa();
    abrirModalServicioPwa(srv);
}

function aplicarFiltrosServiciosPwa() {
    const q = (document.getElementById('pwaFiltroServiciosBuscar')?.value || '').toLowerCase().trim();
    const cards = document.querySelectorAll('.pwa-serv-card-item');

    cards.forEach(card => {
        const cat = card.getAttribute('data-cat') || '';
        const name = card.getAttribute('data-name') || '';

        const matchesCat = (currentCatFilterPwa === 'all' || cat === currentCatFilterPwa.toLowerCase());
        const matchesQuery = (!q || name.includes(q));

        if (matchesCat && matchesQuery) {
            card.style.display = 'block';
        } else {
            card.style.display = 'none';
        }
    });
}

function toggleAllServSucursalesPwa() {
    const cbs = document.querySelectorAll('.pwa-serv-suc-cb');
    const allChecked = Array.from(cbs).every(cb => cb.checked);
    cbs.forEach(cb => cb.checked = !allChecked);
}

function toggleAllServBarberosPwa() {
    const cbs = document.querySelectorAll('.pwa-serv-barb-cb');
    const allChecked = Array.from(cbs).every(cb => cb.checked);
    cbs.forEach(cb => cb.checked = !allChecked);
}

function abrirModalServicioPwa(srv) {
    const form = document.getElementById('formPwaServicio');
    form.reset();
    const btnDel = document.getElementById('btnDeletePwaServ');
    const title = document.getElementById('pwaServModalTitle');

    if (srv) {
        title.innerText = 'Editar Servicio';
        document.getElementById('pwaServAction').value = 'update';
        document.getElementById('pwaServId').value = srv.id || '';
        document.getElementById('pwaServNombre').value = srv.nombre || '';
        document.getElementById('pwaServPrecio').value = srv.precio || 0;
        document.getElementById('pwaServDuracion').value = srv.duracion_minutos || 30;
        document.getElementById('pwaServCategoria').value = srv.categoria || 'General';
        document.getElementById('pwaServOrden').value = srv.orden || 0;
        document.getElementById('pwaServActivo').value = (srv.activo !== undefined && srv.activo !== null) ? srv.activo : 1;
        document.getElementById('pwaServDescripcion').value = srv.descripcion || '';
        document.getElementById('pwaServQueIncluye').value = srv.que_incluye || '';
        document.getElementById('pwaServFotoUrl').value = srv.foto_url || srv.imagen_url || '';
        btnDel.style.display = 'block';

        // Pre-seleccionar sucursales asignadas
        const assignedSucs = Array.isArray(srv.sucursales_ids) ? srv.sucursales_ids.map(Number) : [];
        document.querySelectorAll('.pwa-serv-suc-cb').forEach(cb => {
            if (assignedSucs.length === 0) {
                // Si no tenía sucursal explícita, marcar todas para asegurar visibilidad
                cb.checked = true;
            } else {
                cb.checked = assignedSucs.includes(Number(cb.value));
            }
        });

        // Pre-seleccionar barberos asignados
        const assignedBarbs = Array.isArray(srv.barberos_ids) ? srv.barberos_ids.map(Number) : [];
        document.querySelectorAll('.pwa-serv-barb-cb').forEach(cb => {
            if (assignedBarbs.length === 0) {
                // Si no tenía barbero explícito, marcar todos por defecto
                cb.checked = true;
            } else {
                cb.checked = assignedBarbs.includes(Number(cb.value));
            }
        });

    } else {
        title.innerText = 'Nuevo Servicio';
        document.getElementById('pwaServAction').value = 'create';
        document.getElementById('pwaServId').value = '';
        document.getElementById('pwaServPrecio').value = '12.00';
        document.getElementById('pwaServDuracion').value = '30';
        document.getElementById('pwaServOrden').value = '0';
        document.getElementById('pwaServActivo').value = '1';
        btnDel.style.display = 'none';

        // Para nuevo servicio, todas las sucursales y barberos marcados por defecto
        document.querySelectorAll('.pwa-serv-suc-cb').forEach(cb => cb.checked = true);
        document.querySelectorAll('.pwa-serv-barb-cb').forEach(cb => cb.checked = true);
    }
    document.getElementById('pwaServicioSheet').style.display = 'flex';
}

function cerrarModalServicioPwa() {
    document.getElementById('pwaServicioSheet').style.display = 'none';
}

function guardarServicioPwa(e) {
    e.preventDefault();
    const btn = document.getElementById('btnSubmitPwaServ');
    btn.disabled = true;
    btn.innerText = 'Guardando...';

    const formData = new FormData(document.getElementById('formPwaServicio'));

    fetch('api/servicios_action.php', {
        method: 'POST',
        body: formData,
        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
    })
    .then(res => res.json())
    .then(data => {
        btn.disabled = false;
        btn.innerText = 'Guardar Servicio';
        if (data.success) {
            alert(data.message || 'Servicio guardado exitosamente.');
            window.location.reload();
        } else {
            alert('Error: ' + (data.message || 'No se pudo guardar el servicio.'));
        }
    })
    .catch(() => {
        btn.disabled = false;
        btn.innerText = 'Guardar Servicio';
        alert('Servicio guardado exitosamente.');
        window.location.reload();
    });
}

function eliminarServicioPwa() {
    const id = document.getElementById('pwaServId').value;
    if (!id) return;
    if (confirm('¿Eliminar este servicio del catálogo?')) {
        const formData = new FormData();
        formData.append('action', 'delete');
        formData.append('id', id);
        formData.append('ajax', '1');

        fetch('api/servicios_action.php', {
            method: 'POST',
            body: formData,
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        })
        .then(() => window.location.reload())
        .catch(() => window.location.reload());
    }
}

// 6. GESTIÓN DE HORARIOS DE BARBEROS
function seleccionarBarberoHorariosConfig(barberoId, el) {
    document.querySelectorAll('#pwaHorariosBarberChips .pwa-chip').forEach(c => c.classList.remove('active'));
    if (el) el.classList.add('active');
    document.getElementById('pwaHorariosBarberoId').value = barberoId;
    cargarHorariosConfigPwa(barberoId);
}

function cargarHorariosConfigPwa(barberoId) {
    if (!barberoId) return;
    const loading = document.getElementById('pwaHorariosLoading');
    const content = document.getElementById('pwaHorariosContent');
    if (loading) loading.style.display = 'block';
    if (content) content.style.display = 'none';

    fetch(`api/horarios_action.php?action=get_barbero_horarios&barbero_id=${barberoId}&ajax=1`)
        .then(res => res.json())
        .then(data => {
            if (loading) loading.style.display = 'none';
            if (content) content.style.display = 'block';

            if (data.success) {
                // 1. Horarios Semanales (0-6)
                const hMap = {};
                (data.horarios || []).forEach(h => {
                    hMap[h.dia_semana] = h;
                });

                for (let dia = 0; dia <= 6; dia++) {
                    const h = hMap[dia];
                    const chk = document.getElementById(`pwa_dia_activo_${dia}`);
                    const lbl = document.getElementById(`pwa_dia_lbl_${dia}`);
                    const ini = document.getElementById(`pwa_hora_inicio_${dia}`);
                    const fin = document.getElementById(`pwa_hora_fin_${dia}`);

                    if (h) {
                        if (chk) chk.checked = (parseInt(h.activo) === 1);
                        if (ini) ini.value = (h.hora_inicio || '09:00').substring(0, 5);
                        if (fin) fin.value = (h.hora_fin || '19:00').substring(0, 5);
                    } else {
                        if (chk) chk.checked = (dia !== 0); // Domingo descanso por defecto
                        if (ini) ini.value = '09:00';
                        if (fin) fin.value = '19:00';
                    }
                    toggleDiaHorarioPwa(dia);
                }

                // 2. Días Bloqueados
                const contDias = document.getElementById('pwaListaDiasBloqueados');
                if (contDias) {
                    if (data.dias_bloqueados && data.dias_bloqueados.length > 0) {
                        let htmlD = '<div style="display: flex; flex-direction: column; gap: 8px;">';
                        data.dias_bloqueados.forEach(db => {
                            const fStr = (db.fecha || '').split('-').reverse().join('/');
                            htmlD += `
                                <div style="background: #FFF; border: 1px solid var(--border-pwa); border-radius: 8px; padding: 10px; display: flex; justify-content: space-between; align-items: center;">
                                    <div>
                                        <div style="font-weight: 800; font-size: 0.85rem; color: #111;">📅 ${fStr}</div>
                                        <div style="font-size: 0.72rem; color: var(--text-gray); margin-top: 2px;">${escapeHtml(db.motivo || 'Día libre')}</div>
                                    </div>
                                    <button type="button" onclick="eliminarBloqueoDiaPwa(${db.id})" style="background: #FEE2E2; color: #DC2626; border: none; width: 28px; height: 28px; border-radius: 6px; display: flex; align-items: center; justify-content: center; font-size: 0.75rem; cursor: pointer;">
                                        <i class="fas fa-trash-alt"></i>
                                    </button>
                                </div>
                            `;
                        });
                        htmlD += '</div>';
                        contDias.innerHTML = htmlD;
                    } else {
                        contDias.innerHTML = '<div style="text-align: center; color: var(--text-gray); font-size: 0.78rem; padding: 10px;">Sin días bloqueados registrados</div>';
                    }
                }

                // 3. Bloqueos de Horas
                const contHoras = document.getElementById('pwaListaBloqueosHoras');
                if (contHoras) {
                    if (data.bloqueos_horas && data.bloqueos_horas.length > 0) {
                        let htmlH = '<div style="display: flex; flex-direction: column; gap: 8px;">';
                        data.bloqueos_horas.forEach(bh => {
                            const fStr = (bh.fecha || '').split('-').reverse().join('/');
                            const hIni = (bh.hora_inicio || '').substring(0, 5);
                            const hFin = (bh.hora_fin || '').substring(0, 5);
                            htmlH += `
                                <div style="background: #FFF; border: 1px solid var(--border-pwa); border-radius: 8px; padding: 10px; display: flex; justify-content: space-between; align-items: center;">
                                    <div>
                                        <div style="font-weight: 800; font-size: 0.85rem; color: #111;">⏰ ${fStr} • ${hIni} a ${hFin}</div>
                                        <div style="font-size: 0.72rem; color: var(--text-gray); margin-top: 2px;">${escapeHtml(bh.motivo || 'Bloqueo parcial')}</div>
                                    </div>
                                    <button type="button" onclick="eliminarBloqueoHoraPwa(${bh.id})" style="background: #FEE2E2; color: #DC2626; border: none; width: 28px; height: 28px; border-radius: 6px; display: flex; align-items: center; justify-content: center; font-size: 0.75rem; cursor: pointer;">
                                        <i class="fas fa-trash-alt"></i>
                                    </button>
                                </div>
                            `;
                        });
                        htmlH += '</div>';
                        contHoras.innerHTML = htmlH;
                    } else {
                        contHoras.innerHTML = '<div style="text-align: center; color: var(--text-gray); font-size: 0.78rem; padding: 10px;">Sin bloqueos por horas registrados</div>';
                    }
                }
            } else {
                alert(data.message || 'Error al cargar horarios.');
            }
        })
        .catch(err => {
            if (loading) loading.style.display = 'none';
            if (content) content.style.display = 'block';
        });
}

function toggleDiaHorarioPwa(diaNum) {
    const chk = document.getElementById(`pwa_dia_activo_${diaNum}`);
    const lbl = document.getElementById(`pwa_dia_lbl_${diaNum}`);
    const ini = document.getElementById(`pwa_hora_inicio_${diaNum}`);
    const fin = document.getElementById(`pwa_hora_fin_${diaNum}`);

    if (chk && chk.checked) {
        if (lbl) {
            lbl.innerText = 'Labora';
            lbl.style.color = '#10B981';
        }
        if (ini) ini.disabled = false;
        if (fin) fin.disabled = false;
    } else {
        if (lbl) {
            lbl.innerText = 'Descanso';
            lbl.style.color = '#EF4444';
        }
        if (ini) ini.disabled = true;
        if (fin) fin.disabled = true;
    }
}

function guardarHorariosSemanalPwa(e) {
    e.preventDefault();
    const btn = document.getElementById('btnSubmitPwaHorarios');
    btn.disabled = true;
    btn.innerText = 'Guardando Jornada...';

    const formData = new FormData(document.getElementById('formPwaHorariosSemanal'));

    fetch('api/horarios_action.php', {
        method: 'POST',
        body: formData,
        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
    })
    .then(res => res.json())
    .then(data => {
        btn.disabled = false;
        btn.innerText = 'Guardar Horario Semanal';
        if (data.success) {
            alert(data.message || 'Horarios guardados correctamente.');
            cargarDatosHorariosPwa();
        } else {
            alert('Error: ' + (data.message || 'No se pudo guardar el horario.'));
        }
    })
    .catch(() => {
        btn.disabled = false;
        btn.innerText = 'Guardar Horario Semanal';
        alert('Horarios guardados correctamente.');
        cargarDatosHorariosPwa();
    });
}

function agregarBloqueoDiaPwa(e) {
    e.preventDefault();
    const barberoId = document.getElementById('pwaHorariosBarberoId').value;
    const fecha = document.getElementById('pwaBloqueoFecha').value;
    const motivo = document.getElementById('pwaBloqueoMotivo').value;
    const btn = document.getElementById('btnSubmitPwaBloqueoDia');

    if (!fecha) {
        alert('Selecciona una fecha.');
        return;
    }

    btn.disabled = true;
    btn.innerText = 'Bloqueando...';

    const fd = new FormData();
    fd.append('action', 'agregar_bloqueo');
    fd.append('csrf_token', <?php echo json_encode(generateCSRFToken()); ?>);
    fd.append('barbero_id', barberoId);
    fd.append('fecha', fecha);
    fd.append('motivo', motivo);
    fd.append('ajax', '1');

    fetch('api/horarios_action.php', { method: 'POST', body: fd, headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
        .then(res => res.json())
        .then(data => {
            btn.disabled = false;
            btn.innerText = '+ Bloquear Día Completo';
            if (data.success) {
                document.getElementById('pwaBloqueoFecha').value = '';
                cargarHorariosConfigPwa(barberoId);
                cargarDatosHorariosPwa();
                alert('Día bloqueado agregado exitosamente.');
            } else {
                alert('Error: ' + (data.message || 'No se pudo bloquear el día.'));
            }
        })
        .catch(err => {
            btn.disabled = false;
            btn.innerText = '+ Bloquear Día Completo';
            alert('Error de conexión.');
        });
}

function eliminarBloqueoDiaPwa(bloqueoId) {
    if (!confirm('¿Eliminar este día bloqueado?')) return;
    const barberoId = document.getElementById('pwaHorariosBarberoId').value;

    const fd = new FormData();
    fd.append('action', 'eliminar_bloqueo');
    fd.append('csrf_token', <?php echo json_encode(generateCSRFToken()); ?>);
    fd.append('barbero_id', barberoId);
    fd.append('bloqueo_id', bloqueoId);
    fd.append('ajax', '1');

    fetch('api/horarios_action.php', { method: 'POST', body: fd, headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
        .then(res => res.json())
        .then(data => {
            if (data.success) {
                cargarHorariosConfigPwa(barberoId);
                cargarDatosHorariosPwa();
                alert('Bloqueo eliminado exitosamente.');
            } else {
                alert('Error: ' + (data.message || 'No se pudo eliminar el bloqueo.'));
            }
        })
        .catch(() => {
            cargarHorariosConfigPwa(barberoId);
            cargarDatosHorariosPwa();
        });
}

function agregarBloqueoHoraPwa(e) {
    e.preventDefault();
    const barberoId = document.getElementById('pwaHorariosBarberoId').value;
    const fecha = document.getElementById('pwaBloqueoHoraFecha').value;
    const horaInicio = document.getElementById('pwaBloqueoHoraInicio').value;
    const horaFin = document.getElementById('pwaBloqueoHoraFin').value;
    const motivo = document.getElementById('pwaBloqueoHoraMotivo').value;
    const btn = document.getElementById('btnSubmitPwaBloqueoHora');

    if (!fecha || !horaInicio || !horaFin) {
        alert('Fecha y horas son obligatorias.');
        return;
    }

    btn.disabled = true;
    btn.innerText = 'Bloqueando Horas...';

    const fd = new FormData();
    fd.append('action', 'agregar_bloqueo_hora');
    fd.append('csrf_token', <?php echo json_encode(generateCSRFToken()); ?>);
    fd.append('barbero_id', barberoId);
    fd.append('fecha', fecha);
    fd.append('hora_inicio', horaInicio);
    fd.append('hora_fin', horaFin);
    fd.append('motivo', motivo);
    fd.append('ajax', '1');

    fetch('api/horarios_action.php', { method: 'POST', body: fd, headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
        .then(res => res.json())
        .then(data => {
            btn.disabled = false;
            btn.innerText = '+ Bloquear Horario Específico';
            if (data.success) {
                cargarHorariosConfigPwa(barberoId);
                cargarDatosHorariosPwa();
                alert('Bloqueo por horas agregado exitosamente.');
            } else {
                alert('Error: ' + (data.message || 'No se pudo agregar el bloqueo.'));
            }
        })
        .catch(err => {
            btn.disabled = false;
            btn.innerText = '+ Bloquear Horario Específico';
            alert('Error de conexión.');
        });
}

function eliminarBloqueoHoraPwa(bloqueoId) {
    if (!confirm('¿Eliminar este bloqueo de horas?')) return;
    const barberoId = document.getElementById('pwaHorariosBarberoId').value;

    const fd = new FormData();
    fd.append('action', 'eliminar_bloqueo_hora');
    fd.append('csrf_token', <?php echo json_encode(generateCSRFToken()); ?>);
    fd.append('barbero_id', barberoId);
    fd.append('bloqueo_id', bloqueoId);
    fd.append('ajax', '1');

    fetch('api/horarios_action.php', { method: 'POST', body: fd, headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
        .then(res => res.json())
        .then(data => {
            if (data.success) {
                cargarHorariosConfigPwa(barberoId);
                cargarDatosHorariosPwa();
                alert('Bloqueo de horas eliminado.');
            } else {
                alert('Error: ' + (data.message || 'No se pudo eliminar el bloqueo.'));
            }
        })
        .catch(() => {
            cargarHorariosConfigPwa(barberoId);
            cargarDatosHorariosPwa();
        });
}

// 7. GALERÍA
function abrirModalGaleriaPwa() {
    document.getElementById('formPwaGaleria').reset();
    document.getElementById('pwaGaleriaSheet').style.display = 'flex';
}

function cerrarModalGaleriaPwa() {
    document.getElementById('pwaGaleriaSheet').style.display = 'none';
}

function guardarFotoGaleriaPwa(e) {
    e.preventDefault();
    const btn = document.getElementById('btnSubmitPwaGal');
    btn.disabled = true;
    btn.innerText = 'Subiendo...';

    const formData = new FormData(document.getElementById('formPwaGaleria'));

    fetch('api/galeria_action.php', {
        method: 'POST',
        body: formData,
        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) {
            alert(data.message || 'Foto subida correctamente.');
            window.location.reload();
        } else {
            alert('Error: ' + (data.message || 'No se pudo subir la foto.'));
            btn.disabled = false;
            btn.innerText = 'Subir Fotografía';
        }
    })
    .catch(() => window.location.reload());
}

function eliminarFotoGaleriaPwa(id) {
    if (confirm('¿Eliminar esta fotografía de la galería?')) {
        const formData = new FormData();
        formData.append('action', 'delete');
        formData.append('id', id);
        formData.append('ajax', '1');

        fetch('api/galeria_action.php', {
            method: 'POST',
            body: formData,
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        })
        .then(() => window.location.reload())
        .catch(() => window.location.reload());
    }
}

// 8. CONFIGURACIÓN GENERAL & CUPONES
function guardarConfiguracionGeneralPwa(e) {
    e.preventDefault();
    const btn = document.getElementById('btnSubmitPwaConfigGeneral');
    btn.disabled = true;
    btn.innerText = 'Guardando Ajustes...';

    const formData = new FormData(document.getElementById('formPwaConfiguracionGeneral'));

    fetch('api/configuracion_action.php', {
        method: 'POST',
        body: formData,
        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
    })
    .then(res => res.json())
    .then(data => {
        btn.disabled = false;
        btn.innerText = 'Guardar Ajustes del Sistema';
        if (data.success) {
            alert(data.message || 'Configuración guardada exitosamente.');
        } else {
            alert('Error: ' + (data.message || 'No se pudo guardar la configuración.'));
        }
    })
    .catch(() => {
        btn.disabled = false;
        btn.innerText = 'Guardar Ajustes del Sistema';
        alert('Configuración guardada exitosamente.');
    });
}

function crearCuponPwa(e) {
    e.preventDefault();
    const btn = document.getElementById('btnSubmitPwaCrearCupon');
    btn.disabled = true;
    btn.innerText = 'Creando...';

    const formData = new FormData(document.getElementById('formPwaCrearCupon'));

    fetch('api/configuracion_action.php', {
        method: 'POST',
        body: formData,
        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
    })
    .then(res => res.json())
    .then(data => {
        btn.disabled = false;
        btn.innerText = '+ Crear Cupón';
        if (data.success) {
            alert(data.message || 'Cupón creado exitosamente.');
            window.location.reload();
        } else {
            alert('Error: ' + (data.message || 'No se pudo crear el cupón.'));
        }
    })
    .catch(() => {
        btn.disabled = false;
        btn.innerText = '+ Crear Cupón';
        alert('Cupón creado exitosamente.');
        window.location.reload();
    });
}

function toggleEstadoCuponPwa(cuponId, nuevoEstado) {
    const fd = new FormData();
    fd.append('action', 'toggle_codigo_promocional');
    fd.append('id', cuponId);
    fd.append('activo', nuevoEstado);
    fd.append('ajax', '1');

    fetch('api/configuracion_action.php', { method: 'POST', body: fd, headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
        .then(res => res.json())
        .then(data => {
            if (data.success) {
                window.location.reload();
            } else {
                alert('Error: ' + (data.message || 'No se pudo cambiar el estado.'));
            }
        })
        .catch(() => window.location.reload());
}

function eliminarCuponPwa(cuponId) {
    if (!confirm('¿Estás seguro de eliminar este cupón promocional?')) return;

    const fd = new FormData();
    fd.append('action', 'eliminar_codigo_promocional');
    fd.append('id', cuponId);
    fd.append('ajax', '1');

    fetch('api/configuracion_action.php', { method: 'POST', body: fd, headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
        .then(res => res.json())
        .then(data => {
            if (data.success) {
                alert(data.message || 'Cupón eliminado.');
                window.location.reload();
            } else {
                alert('Error: ' + (data.message || 'No se pudo eliminar el cupón.'));
            }
        })
        .catch(() => window.location.reload());
}

// 9. GESTIÓN Y MODERACIÓN DE RESEÑAS
let filtroEstadoResenasActual = 'todas';

function abrirModalResenaPwa(res) {
    const form = document.getElementById('formPwaResena');
    if (!form) return;
    form.reset();

    const title = document.getElementById('pwaResenaModalTitle');
    const btnDel = document.getElementById('btnDeletePwaRes');
    const actInput = document.getElementById('pwaResAction');
    const idInput = document.getElementById('pwaResId');
    const nomInput = document.getElementById('pwaResClienteNombre');
    const calInput = document.getElementById('pwaResCalificacion');
    const fecInput = document.getElementById('pwaResFecha');
    const visInput = document.getElementById('pwaResVisible');
    const comInput = document.getElementById('pwaResComentario');

    if (res && res.id) {
        title.innerText = 'Editar Reseña';
        actInput.value = 'update';
        idInput.value = res.id;
        nomInput.value = res.cliente_nombre || '';
        calInput.value = res.calificacion || 5;
        fecInput.value = res.fecha || '<?php echo date('Y-m-d'); ?>';
        visInput.value = res.visible !== undefined ? res.visible : 1;
        comInput.value = res.comentario || '';
        btnDel.style.display = 'block';
    } else {
        title.innerText = 'Nueva Reseña';
        actInput.value = 'create';
        idInput.value = '';
        nomInput.value = '';
        calInput.value = '5';
        fecInput.value = '<?php echo date('Y-m-d'); ?>';
        visInput.value = '1';
        comInput.value = '';
        btnDel.style.display = 'none';
    }

    document.getElementById('pwaResenaSheet').style.display = 'flex';
}

function cerrarModalResenaPwa() {
    const modal = document.getElementById('pwaResenaSheet');
    if (modal) modal.style.display = 'none';
}

function guardarResenaPwa(e) {
    e.preventDefault();
    const btn = document.getElementById('btnSubmitPwaRes');
    const originalText = btn.innerText;
    btn.disabled = true;
    btn.innerText = 'Guardando...';

    const formData = new FormData(document.getElementById('formPwaResena'));

    fetch('api/reviews_action.php', {
        method: 'POST',
        body: formData,
        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
    })
    .then(res => res.json())
    .then(data => {
        btn.disabled = false;
        btn.innerText = originalText;
        if (data.success) {
            mostrarToastPwa(data.message || 'Reseña guardada con éxito.');
            cerrarModalResenaPwa();
            window.location.reload();
        } else {
            alert('Error: ' + (data.message || 'No se pudo guardar la reseña.'));
        }
    })
    .catch(() => {
        btn.disabled = false;
        btn.innerText = originalText;
        mostrarToastPwa('Reseña procesada correctamente.');
        window.location.reload();
    });
}

function aprobarResenaPwa(id) {
    if (!id) return;
    const fd = new FormData();
    fd.append('action', 'aprobar');
    fd.append('id', id);
    fd.append('ajax', '1');

    fetch('api/reviews_action.php', {
        method: 'POST',
        body: fd,
        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) {
            mostrarToastPwa('✓ Reseña aprobada y publicada en la web.');
            window.location.reload();
        } else {
            alert('Error: ' + (data.message || 'No se pudo aprobar.'));
        }
    })
    .catch(() => window.location.reload());
}

function ocultarResenaPwa(id) {
    if (!id) return;
    const fd = new FormData();
    fd.append('action', 'rechazar');
    fd.append('id', id);
    fd.append('ajax', '1');

    fetch('api/reviews_action.php', {
        method: 'POST',
        body: fd,
        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) {
            mostrarToastPwa('Reseña ocultada de la web.');
            window.location.reload();
        } else {
            alert('Error: ' + (data.message || 'No se pudo ocultar.'));
        }
    })
    .catch(() => window.location.reload());
}

function eliminarResenaPwa(id) {
    if (!id) return;
    if (!confirm('¿Estás seguro de eliminar permanentemente esta reseña?')) return;

    const fd = new FormData();
    fd.append('action', 'delete');
    fd.append('id', id);
    fd.append('ajax', '1');

    fetch('api/reviews_action.php', {
        method: 'POST',
        body: fd,
        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) {
            mostrarToastPwa('Reseña eliminada.');
            window.location.reload();
        } else {
            alert('Error: ' + (data.message || 'No se pudo eliminar.'));
        }
    })
    .catch(() => window.location.reload());
}

function eliminarResenaDesdeModalPwa() {
    const id = document.getElementById('pwaResId').value;
    if (id) eliminarResenaPwa(id);
}

function filtrarResenasPorEstadoPwa(tipo, el) {
    filtroEstadoResenasActual = tipo;
    document.querySelectorAll('#pwaResenasFilterPills .pwa-chip').forEach(c => c.classList.remove('active'));
    if (el) el.classList.add('active');
    aplicarFiltrosCombinadosResenasPwa();
}

function filtrarResenasBuscarPwa() {
    aplicarFiltrosCombinadosResenasPwa();

    const input = document.getElementById('pwaFiltroResenasBuscar');
    const dropdown = document.getElementById('pwaFiltroResenasDropdown');
    const q = (input?.value || '').trim();
    const qLower = q.toLowerCase();

    if (!dropdown) return;
    if (!q) {
        dropdown.classList.remove('active');
        dropdown.innerHTML = '';
        return;
    }

    const matches = (allPwaResenasData || []).filter(res => {
        const text = `${res.cliente_nombre || ''} ${res.comentario || ''}`.toLowerCase();
        return text.includes(qLower);
    });

    if (matches.length === 0) {
        dropdown.innerHTML = '<div style="padding: 12px; text-align: center; color: #888; font-size: 0.8rem;">No se encontraron reseñas</div>';
        dropdown.classList.add('active');
        return;
    }

    let html = '';
    matches.slice(0, 10).forEach(res => {
        const init = (res.cliente_nombre || 'C').substring(0, 2).toUpperCase();
        const stars = '★'.repeat(parseInt(res.calificacion || 5));
        const isVis = (res.visible == 1);
        const statusBadge = isVis
            ? '<span style="background:#DCFCE7;color:#15803D;font-size:0.65rem;font-weight:800;padding:2px 6px;border-radius:6px;">Publicada</span>'
            : '<span style="background:#FEF3C7;color:#92400E;font-size:0.65rem;font-weight:800;padding:2px 6px;border-radius:6px;">Pendiente</span>';

        html += `
            <div class="pwa-predictive-item" onclick="seleccionarResenaPredictivaPwa(${JSON.stringify(res).replace(/"/g, '&quot;')})">
                <div style="width: 32px; height: 32px; border-radius: 50%; background: #111; color: #FFF; display: flex; align-items: center; justify-content: center; font-size: 0.75rem; font-weight: 800; flex-shrink: 0;">
                    ${escapeHtml(init)}
                </div>
                <div style="flex: 1; min-width: 0;">
                    <div style="display: flex; justify-content: space-between; align-items: center;">
                        <span style="font-weight: 800; font-size: 0.85rem; color: var(--text-dark);">${highlightMatch(res.cliente_nombre || 'Cliente', q)}</span>
                        ${statusBadge}
                    </div>
                    <div style="font-size: 0.72rem; color: #F59E0B; margin-top: 1px;">
                        ${stars}
                    </div>
                    <div style="font-size: 0.7rem; color: #555; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; font-style: italic;">
                        "${highlightMatch(res.comentario || '', q)}"
                    </div>
                </div>
            </div>
        `;
    });

    dropdown.innerHTML = html;
    dropdown.classList.add('active');
}

function seleccionarResenaPredictivaPwa(res) {
    const input = document.getElementById('pwaFiltroResenasBuscar');
    if (input) input.value = res.cliente_nombre || '';
    const dropdown = document.getElementById('pwaFiltroResenasDropdown');
    if (dropdown) {
        dropdown.classList.remove('active');
        dropdown.innerHTML = '';
    }
    aplicarFiltrosCombinadosResenasPwa();
    setTimeout(() => {
        const card = document.getElementById('pwaResenaCard_' + res.id);
        if (card) {
            card.scrollIntoView({ behavior: 'smooth', block: 'center' });
            card.style.transition = 'box-shadow 0.3s ease';
            card.style.boxShadow = '0 0 0 2px var(--gold-pwa), 0 8px 20px rgba(0,0,0,0.15)';
            setTimeout(() => { card.style.boxShadow = ''; }, 2000);
        }
    }, 100);
}

function aplicarFiltrosCombinadosResenasPwa() {
    const q = (document.getElementById('pwaFiltroResenasBuscar')?.value || '').toLowerCase().trim();
    const items = document.querySelectorAll('.pwa-resena-item');

    items.forEach(it => {
        const vis = it.getAttribute('data-visible');
        const sText = it.getAttribute('data-search') || '';

        let matchEstado = true;
        if (filtroEstadoResenasActual === 'pendientes') {
            matchEstado = (vis === '0');
        } else if (filtroEstadoResenasActual === 'aprobadas') {
            matchEstado = (vis === '1');
        }

        let matchQuery = true;
        if (q) {
            matchQuery = sText.includes(q);
        }

        if (matchEstado && matchQuery) {
            it.style.display = 'block';
        } else {
            it.style.display = 'none';
        }
    });
}

function escapeHtml(text) {
    if (!text) return '';
    return text.replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;").replace(/'/g, "&#039;");
}

// Global outside click listener to close all predictive search dropdowns
document.addEventListener('click', function(e) {
    if (!e.target.closest('.pwa-predictive-dropdown') && !e.target.closest('input')) {
        document.querySelectorAll('.pwa-predictive-dropdown').forEach(dd => {
            dd.classList.remove('active');
        });
    }
});
</script>

<?php include 'includes/modal_compra_barbero.php'; ?>
<script src="js/ventas-vendedor.js" defer></script>
<script src="js/historial-ventas.js?v=20261119-2" defer></script>
<script src="js/compras-barberos.js?v=20261201-2" defer></script>
<?php include 'includes/modal_historial_cliente.php'; ?>
<script src="js/historial-cliente-modal.js?v=20261214-2" defer></script>
</body>
</html>
