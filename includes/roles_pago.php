<?php
require_once __DIR__ . '/finanzas.php';
require_once __DIR__ . '/insumos_barberos.php';

if (!function_exists('obtenerRolesPagoBarberos')) {
function obtenerRolesPagoBarberos(PDO $pdo, array $usuario, array $filtros = []): array
{
    asegurarTablasInsumosYComprasBarberos($pdo);
    [$desde, $hasta] = rangoReporte($filtros);
    $esAdmin = esAdministradorCaja($usuario);

    $sucursalFiltro = !empty($filtros['sucursal_id']) ? (int) $filtros['sucursal_id'] : null;
    $barberoFiltro = !empty($filtros['barbero_id']) ? (int) $filtros['barbero_id'] : null;

    if (!$esAdmin) {
        $barberoFiltro = (int) $usuario['id'];
    }

    // 1. Obtener barberos dentro del alcance permitido
    $paramsBarb = [];
    $sqlBarb = "SELECT DISTINCT u.id, u.nombre, u.rol, u.sucursal_id,
        COALESCE(s.nombre, 'Sin sucursal') AS sucursal_nombre,
        COALESCE(u.comision_porcentaje, 50.0) AS comision_porcentaje,
        COALESCE(u.comision_fin_semana, COALESCE(u.comision_porcentaje, 50.0)) AS comision_fin_semana,
        COALESCE(u.comision_productos, 10.0) AS comision_productos
        FROM usuarios u
        LEFT JOIN sucursales s ON s.id = u.sucursal_id
        WHERE u.activo = 1";

    if ($esAdmin) {
        $sqlBarb .= " AND u.rol IN ('barbero', 'admin_local', 'admin')";
        if ($barberoFiltro) {
            $sqlBarb .= " AND u.id = ?";
            $paramsBarb[] = $barberoFiltro;
        }
        $alcanceSuc = alcanceReporte($usuario, 'u', $paramsBarb, $sucursalFiltro);
        $sqlBarb .= $alcanceSuc;
    } else {
        $sqlBarb .= " AND u.id = ?";
        $paramsBarb[] = (int) $usuario['id'];
    }
    $sqlBarb .= " ORDER BY CASE WHEN u.rol = 'barbero' THEN 0 ELSE 1 END, u.nombre ASC";

    $stmtB = $pdo->prepare($sqlBarb);
    $stmtB->execute($paramsBarb);
    $barberos = $stmtB->fetchAll(PDO::FETCH_ASSOC);

    $roles = [];
    $porBarbero = [];
    foreach ($barberos as $b) {
        $bId = (int) $b['id'];
        // Mostrar siempre los barberos, y otros roles solo si tuvieron actividad o se filtró explícitamente
        $porBarbero[$bId] = [
            'barbero_id' => $bId,
            'nombre' => $b['nombre'],
            'rol' => $b['rol'],
            'sucursal' => $b['sucursal_nombre'],
            'comision_diaria' => round((float) $b['comision_porcentaje'], 2),
            'comision_finde' => round((float) $b['comision_fin_semana'], 2),
            'comision_productos_pct' => round((float) $b['comision_productos'], 2),
            'cortes' => 0,
            'facturado_servicios' => 0.0,
            'comision_servicios' => 0.0,
            'propinas' => 0.0,
            'ventas_productos_count' => 0,
            'facturado_productos' => 0.0,
            'comision_productos' => 0.0,
            'total_devengado' => 0.0,
            'compras_pendientes' => 0.0,
            'compras_descontadas' => 0.0,
            'compras_total' => 0.0,
            'neto_a_pagar' => 0.0,
            'detalle_servicios' => [],
            'detalle_productos' => [],
            'detalle_compras' => [],
        ];
    }

    if (empty($porBarbero)) {
        return [
            'desde' => substr($desde, 0, 10),
            'hasta' => date('Y-m-d', strtotime($hasta . ' -1 day')),
            'puede_administrar' => $esAdmin,
            'barberos' => [],
            'totales' => [
                'cortes' => 0,
                'facturado_servicios' => 0.0,
                'comision_servicios' => 0.0,
                'propinas' => 0.0,
                'comision_productos' => 0.0,
                'total_devengado' => 0.0,
                'compras_pendientes' => 0.0,
                'compras_descontadas' => 0.0,
                'neto_a_pagar' => 0.0,
            ],
        ];
    }

    // 2. Citas completadas del período
    $paramsC = [$desde, $hasta];
    $whereC = " WHERE c.estado = 'completada' AND c.reasignacion_pendiente = 0 AND c.fecha_hora >= ? AND c.fecha_hora < ?";
    if (!$esAdmin) {
        $whereC .= " AND c.barbero_id = ?";
        $paramsC[] = (int) $usuario['id'];
    } else {
        if ($barberoFiltro) {
            $whereC .= " AND c.barbero_id = ?";
            $paramsC[] = $barberoFiltro;
        }
        $whereC .= alcanceReporte($usuario, 'c', $paramsC, $sucursalFiltro);
    }

    $sqlC = "SELECT c.id, c.barbero_id, c.fecha_hora, c.precio_final, COALESCE(c.propina, 0) AS propina,
        c.metodo_pago, c.servicios_adicionales_txt,
        COALESCE(cl.nombre, 'Cliente') AS cliente_nombre,
        COALESCE(s.nombre, 'Servicio') AS servicio_nombre,
        COALESCE(suc.nombre, 'Sucursal') AS sucursal_nombre
        FROM citas c
        LEFT JOIN clientes cl ON cl.id = c.cliente_id
        LEFT JOIN servicios s ON s.id = c.servicio_id
        LEFT JOIN sucursales suc ON suc.id = c.sucursal_id" . $whereC . " ORDER BY c.fecha_hora DESC, c.id DESC";
    $stmtC = $pdo->prepare($sqlC);
    $stmtC->execute($paramsC);
    foreach ($stmtC->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $bId = (int) $c['barbero_id'];
        if (!isset($porBarbero[$bId])) continue;
        $diaSem = (int) date('w', strtotime($c['fecha_hora']));
        $esFinde = ($diaSem === 0 || $diaSem === 6);
        $pct = $esFinde ? $porBarbero[$bId]['comision_finde'] : $porBarbero[$bId]['comision_diaria'];
        $precio = round((float) $c['precio_final'], 2);
        $comision = round($precio * ($pct / 100.0), 2);
        $propina = round((float) $c['propina'], 2);

        $porBarbero[$bId]['cortes']++;
        $porBarbero[$bId]['facturado_servicios'] = round($porBarbero[$bId]['facturado_servicios'] + $precio, 2);
        $porBarbero[$bId]['comision_servicios'] = round($porBarbero[$bId]['comision_servicios'] + $comision, 2);
        $porBarbero[$bId]['propinas'] = round($porBarbero[$bId]['propinas'] + $propina, 2);
        $porBarbero[$bId]['detalle_servicios'][] = [
            'cita_id' => (int) $c['id'],
            'fecha_hora' => substr((string) $c['fecha_hora'], 0, 16),
            'cliente' => $c['cliente_nombre'],
            'servicio' => $c['servicio_nombre'],
            'adicionales' => $c['servicios_adicionales_txt'] ?? '',
            'sucursal' => $c['sucursal_nombre'],
            'metodo_pago' => $c['metodo_pago'] ?: 'sin_especificar',
            'precio' => $precio,
            'comision_pct' => $pct,
            'comision_monto' => $comision,
            'propina' => $propina,
        ];
    }

    // 3. Ventas de productos del período
    $paramsV = [$desde, $hasta];
    $whereV = " WHERE vp.fecha >= ? AND vp.fecha < ?";
    if (!$esAdmin) {
        $whereV .= " AND vp.usuario_id = ?";
        $paramsV[] = (int) $usuario['id'];
    } else {
        if ($barberoFiltro) {
            $whereV .= " AND vp.usuario_id = ?";
            $paramsV[] = $barberoFiltro;
        }
        $whereV .= alcanceReporte($usuario, 'vp', $paramsV, $sucursalFiltro);
    }

    $sqlV = "SELECT vp.id, vp.usuario_id, vp.fecha, vp.cantidad, vp.precio_unitario, vp.comision_porcentaje,
        vp.metodo_pago, COALESCE(i.producto, 'Producto') AS producto_nombre
        FROM ventas_productos vp
        LEFT JOIN inventario i ON i.id = vp.producto_id" . $whereV . " ORDER BY vp.fecha DESC, vp.id DESC";
    $stmtV = $pdo->prepare($sqlV);
    $stmtV->execute($paramsV);
    foreach ($stmtV->fetchAll(PDO::FETCH_ASSOC) as $v) {
        $bId = (int) $v['usuario_id'];
        if (!isset($porBarbero[$bId])) continue;
        $cant = (int) $v['cantidad'];
        $sub = round($cant * (float) $v['precio_unitario'], 2);
        $pct = ($v['comision_porcentaje'] !== null && $v['comision_porcentaje'] !== '')
            ? (float) $v['comision_porcentaje']
            : $porBarbero[$bId]['comision_productos_pct'];
        $comProd = round($sub * ($pct / 100.0), 2);

        $porBarbero[$bId]['ventas_productos_count'] += $cant;
        $porBarbero[$bId]['facturado_productos'] = round($porBarbero[$bId]['facturado_productos'] + $sub, 2);
        $porBarbero[$bId]['comision_productos'] = round($porBarbero[$bId]['comision_productos'] + $comProd, 2);
        $porBarbero[$bId]['detalle_productos'][] = [
            'venta_id' => (int) $v['id'],
            'fecha' => substr((string) $v['fecha'], 0, 16),
            'producto' => $v['producto_nombre'],
            'cantidad' => $cant,
            'precio_unitario' => round((float) $v['precio_unitario'], 2),
            'subtotal' => $sub,
            'comision_pct' => round($pct, 2),
            'comision_monto' => $comProd,
            'metodo_pago' => $v['metodo_pago'] ?: 'sin_especificar',
        ];
    }

    // 4. Compras de barberos del período (descuento en rol)
    $repCompras = obtenerComprasBarberos($pdo, $usuario, $filtros);
    foreach ($repCompras['filas'] as $cb) {
        $bId = (int) $cb['barbero_id'];
        if (!isset($porBarbero[$bId])) continue;
        $totalCb = round((float) $cb['total'], 2);
        if ($cb['estado_rol'] === 'pendiente_descuento') {
            $porBarbero[$bId]['compras_pendientes'] = round($porBarbero[$bId]['compras_pendientes'] + $totalCb, 2);
        } else {
            $porBarbero[$bId]['compras_descontadas'] = round($porBarbero[$bId]['compras_descontadas'] + $totalCb, 2);
        }
        $porBarbero[$bId]['compras_total'] = round($porBarbero[$bId]['compras_total'] + $totalCb, 2);
        $porBarbero[$bId]['detalle_compras'][] = $cb;
    }

    // 5. Consolidar totales y filtrar no-barberos sin actividad
    $totales = [
        'cortes' => 0,
        'facturado_servicios' => 0.0,
        'comision_servicios' => 0.0,
        'propinas' => 0.0,
        'comision_productos' => 0.0,
        'total_devengado' => 0.0,
        'compras_pendientes' => 0.0,
        'compras_descontadas' => 0.0,
        'neto_a_pagar' => 0.0,
    ];

    foreach ($porBarbero as $bId => $row) {
        $tieneActividad = $row['cortes'] > 0 || $row['ventas_productos_count'] > 0 || $row['compras_total'] > 0;
        if ($row['rol'] !== 'barbero' && !$tieneActividad && $barberoFiltro !== $bId) {
            continue;
        }
        $devengado = round($row['comision_servicios'] + $row['propinas'] + $row['comision_productos'], 2);
        $neto = round($devengado - $row['compras_pendientes'], 2);
        $row['total_devengado'] = $devengado;
        $row['neto_a_pagar'] = $neto;
        $roles[] = $row;

        $totales['cortes'] += $row['cortes'];
        $totales['facturado_servicios'] = round($totales['facturado_servicios'] + $row['facturado_servicios'], 2);
        $totales['comision_servicios'] = round($totales['comision_servicios'] + $row['comision_servicios'], 2);
        $totales['propinas'] = round($totales['propinas'] + $row['propinas'], 2);
        $totales['comision_productos'] = round($totales['comision_productos'] + $row['comision_productos'], 2);
        $totales['total_devengado'] = round($totales['total_devengado'] + $devengado, 2);
        $totales['compras_pendientes'] = round($totales['compras_pendientes'] + $row['compras_pendientes'], 2);
        $totales['compras_descontadas'] = round($totales['compras_descontadas'] + $row['compras_descontadas'], 2);
        $totales['neto_a_pagar'] = round($totales['neto_a_pagar'] + $neto, 2);
    }

    return [
        'desde' => substr($desde, 0, 10),
        'hasta' => date('Y-m-d', strtotime($hasta . ' -1 day')),
        'puede_administrar' => $esAdmin,
        'barberos' => $roles,
        'totales' => $totales,
    ];
}
}
