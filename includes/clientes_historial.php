<?php
/**
 * KORTZEN - Control de Políticas de Reserva/Cancelación, Bloqueo e Historial Visual de Clientes
 * Compatible con MySQL (producción) y SQLite (tests automatizados).
 */

if (!function_exists('asegurarColumnasControlClientes')) {
function asegurarColumnasControlClientes(PDO $pdo): void
{
    static $hechoPorConexion = [];
    $key = spl_object_id($pdo);
    if (!empty($hechoPorConexion[$key])) {
        return;
    }

    $driver = '';
    try {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    } catch (Throwable $e) {}

    $colsClientes = [];
    $colsCitas = [];
    try {
        if ($driver === 'sqlite') {
            $colsClientes = $pdo->query("PRAGMA table_info(clientes)")->fetchAll(PDO::FETCH_COLUMN, 1) ?: [];
            $colsCitas = $pdo->query("PRAGMA table_info(citas)")->fetchAll(PDO::FETCH_COLUMN, 1) ?: [];
        } else {
            $colsClientes = $pdo->query("SHOW COLUMNS FROM clientes")->fetchAll(PDO::FETCH_COLUMN, 0) ?: [];
            $colsCitas = $pdo->query("SHOW COLUMNS FROM citas")->fetchAll(PDO::FETCH_COLUMN, 0) ?: [];
        }
    } catch (Throwable $e) {}

    $alteraciones = [
        ['clientes', $colsClientes, 'bloqueado', $driver === 'sqlite' ? 'INTEGER DEFAULT 0' : 'TINYINT(1) NOT NULL DEFAULT 0'],
        ['clientes', $colsClientes, 'motivo_bloqueo', $driver === 'sqlite' ? 'TEXT NULL' : 'VARCHAR(255) NULL'],
        ['clientes', $colsClientes, 'notas', 'TEXT NULL'],
        ['citas', $colsCitas, 'cancelado_por', $driver === 'sqlite' ? 'TEXT NULL' : 'VARCHAR(100) NULL'],
        ['citas', $colsCitas, 'fecha_cancelacion', 'DATETIME NULL'],
        ['citas', $colsCitas, 'notas_incidencia', $driver === 'sqlite' ? 'TEXT NULL' : 'VARCHAR(255) NULL'],
    ];

    foreach ($alteraciones as [$tabla, $cols, $columna, $def]) {
        if (!empty($cols) && in_array($columna, $cols, true)) {
            continue;
        }
        try {
            $pdo->exec("ALTER TABLE {$tabla} ADD COLUMN {$columna} {$def}");
        } catch (Throwable $e) {}
    }

    $hechoPorConexion[$key] = true;
}
}

if (!function_exists('obtenerPoliticasReservaCancelacion')) {
function obtenerPoliticasReservaCancelacion(PDO $pdo): array
{
    $minutos = 40;
    $horas = 1;
    try {
        $stmt = $pdo->prepare("SELECT clave, valor FROM configuracion WHERE clave IN ('minutos_anticipacion_reserva', 'horas_limite_cancelacion')");
        $stmt->execute();
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $clave = (string) ($row['clave'] ?? '');
            $val = $row['valor'] ?? null;
            if ($clave === 'minutos_anticipacion_reserva' && is_numeric($val)) {
                $minutos = max(0, min(1440, (int) $val));
            } elseif ($clave === 'horas_limite_cancelacion' && is_numeric($val)) {
                $horas = max(0, min(72, (int) $val));
            }
        }
    } catch (Throwable $e) {}

    return [
        'minutos_anticipacion_reserva' => $minutos,
        'horas_limite_cancelacion' => $horas,
    ];
}
}

if (!function_exists('clienteEstaBloqueado')) {
function clienteEstaBloqueado(PDO $pdo, ?int $clienteId = null, ?string $email = null, ?string $telefono = null): ?array
{
    asegurarColumnasControlClientes($pdo);

    $condiciones = [];
    $params = [];

    if ($clienteId !== null && $clienteId > 0) {
        $condiciones[] = 'id = ?';
        $params[] = $clienteId;
    }

    $emailTrim = strtolower(trim((string) $email));
    if ($emailTrim !== '') {
        $condiciones[] = "LOWER(TRIM(COALESCE(email, ''))) = ?";
        $params[] = $emailTrim;
    }

    $telTrim = trim((string) $telefono);
    $telDigitos = preg_replace('/[^0-9]/', '', $telTrim);
    $telVariants = [];
    if ($telTrim !== '') {
        $telVariants[] = $telTrim;
    }
    if ($telDigitos !== '') {
        $telVariants[] = $telDigitos;
        $telVariants[] = '+' . $telDigitos;
        if (strlen($telDigitos) === 10 && str_starts_with($telDigitos, '0')) {
            $ec = '593' . substr($telDigitos, 1);
            $telVariants[] = $ec;
            $telVariants[] = '+' . $ec;
        } elseif (strlen($telDigitos) === 12 && str_starts_with($telDigitos, '593')) {
            $loc = '0' . substr($telDigitos, 3);
            $telVariants[] = $loc;
        }
    }
    $telVariants = array_values(array_unique(array_filter($telVariants, static fn($v) => $v !== '')));

    if (!empty($telVariants)) {
        $ph = implode(',', array_fill(0, count($telVariants), '?'));
        $condiciones[] = "telefono IN ($ph)";
        $params = array_merge($params, $telVariants);
    }

    if (empty($condiciones)) {
        return null;
    }

    try {
        $sql = "SELECT id, nombre, email, telefono, bloqueado, motivo_bloqueo
                FROM clientes
                WHERE bloqueado = 1 AND (" . implode(' OR ', $condiciones) . ")
                LIMIT 1";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            return $row;
        }
    } catch (Throwable $e) {
        return null;
    }

    // Fallback por dígitos si el teléfono guardado en BD tenía espacios o guiones
    if ($telDigitos !== '' && strlen($telDigitos) >= 8) {
        try {
            $ultimos9 = substr($telDigitos, -9);
            $stmtAll = $pdo->query("SELECT id, nombre, email, telefono, bloqueado, motivo_bloqueo FROM clientes WHERE bloqueado = 1 AND telefono IS NOT NULL AND telefono != ''");
            foreach ($stmtAll->fetchAll(PDO::FETCH_ASSOC) as $c) {
                $cDig = preg_replace('/[^0-9]/', '', (string) ($c['telefono'] ?? ''));
                if ($cDig !== '' && ($cDig === $telDigitos || (strlen($cDig) >= 9 && substr($cDig, -9) === $ultimos9))) {
                    return $c;
                }
            }
        } catch (Throwable $e) {}
    }

    return null;
}
}

if (!function_exists('obtenerResumenConductaClientes')) {
function obtenerResumenConductaClientes(PDO $pdo, array $clienteIds): array
{
    asegurarColumnasControlClientes($pdo);

    $ids = array_values(array_unique(array_filter(array_map('intval', $clienteIds), static fn($id) => $id > 0)));
    if (empty($ids)) {
        return [];
    }

    $mapa = [];
    foreach ($ids as $id) {
        $mapa[$id] = [
            'total' => 0,
            'completadas' => 0,
            'canceladas' => 0,
            'no_asistio' => 0,
            'proximas' => 0,
            'bloqueado' => 0,
            'motivo_bloqueo' => '',
            'alerta_cancelaciones' => false,
        ];
    }

    $ph = implode(',', array_fill(0, count($ids), '?'));
    $ahora = date('Y-m-d H:i:s');

    try {
        $stmtCli = $pdo->prepare("SELECT id, COALESCE(bloqueado, 0) AS bloqueado, COALESCE(motivo_bloqueo, '') AS motivo_bloqueo FROM clientes WHERE id IN ($ph)");
        $stmtCli->execute($ids);
        foreach ($stmtCli->fetchAll(PDO::FETCH_ASSOC) as $cl) {
            $cid = (int) $cl['id'];
            if (isset($mapa[$cid])) {
                $mapa[$cid]['bloqueado'] = (int) $cl['bloqueado'] === 1 ? 1 : 0;
                $mapa[$cid]['motivo_bloqueo'] = (string) ($cl['motivo_bloqueo'] ?? '');
            }
        }
    } catch (Throwable $e) {}

    try {
        $stmtC = $pdo->prepare("SELECT cliente_id, estado, fecha_hora FROM citas WHERE cliente_id IN ($ph)");
        $stmtC->execute($ids);
        foreach ($stmtC->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $cid = (int) ($c['cliente_id'] ?? 0);
            if (!isset($mapa[$cid])) continue;
            $mapa[$cid]['total']++;
            $est = (string) ($c['estado'] ?? '');
            if ($est === 'completada') {
                $mapa[$cid]['completadas']++;
            } elseif ($est === 'cancelada') {
                $mapa[$cid]['canceladas']++;
            } elseif ($est === 'no_asistio') {
                $mapa[$cid]['no_asistio']++;
            } elseif (in_array($est, ['pendiente', 'confirmada', 'en_atencion'], true) && (string) ($c['fecha_hora'] ?? '') >= $ahora) {
                $mapa[$cid]['proximas']++;
            }
        }
    } catch (Throwable $e) {}

    foreach ($mapa as $cid => $info) {
        $mapa[$cid]['alerta_cancelaciones'] = ($info['canceladas'] >= 2);
    }

    return $mapa;
}
}

if (!function_exists('obtenerDashboardClienteAdmin')) {
function obtenerDashboardClienteAdmin(PDO $pdo, int $clienteId): array
{
    asegurarColumnasControlClientes($pdo);
    if ($clienteId <= 0) {
        throw new InvalidArgumentException('ID de cliente inválido.');
    }

    $stmtCli = $pdo->prepare("SELECT * FROM clientes WHERE id = ? LIMIT 1");
    $stmtCli->execute([$clienteId]);
    $cli = $stmtCli->fetch(PDO::FETCH_ASSOC);
    if (!$cli) {
        throw new InvalidArgumentException('Cliente no encontrado.');
    }

    $stmtH = $pdo->prepare("
        SELECT c.id, c.fecha_hora, c.estado, COALESCE(c.precio_final, 0) AS precio_final,
               COALESCE(c.propina, 0) AS propina,
               c.cancelado_por, c.fecha_cancelacion, c.notas_incidencia, c.notas,
               COALESCE(s.nombre, 'Servicio') AS servicio,
               CASE WHEN COALESCE(c.reasignacion_pendiente, 0) = 1 THEN 'Sin barbero asignado' ELSE COALESCE(u.nombre, 'Sin barbero') END AS barbero,
               COALESCE(suc.nombre, 'Sucursal') AS sucursal
        FROM citas c
        LEFT JOIN servicios s ON s.id = c.servicio_id
        LEFT JOIN usuarios u ON u.id = c.barbero_id
        LEFT JOIN sucursales suc ON suc.id = c.sucursal_id
        WHERE c.cliente_id = ?
        ORDER BY c.fecha_hora DESC, c.id DESC
    ");
    $stmtH->execute([$clienteId]);
    $citas = $stmtH->fetchAll(PDO::FETCH_ASSOC);

    $ahora = date('Y-m-d H:i:s');
    $total = count($citas);
    $completadas = 0;
    $canceladas = 0;
    $noAsistio = 0;
    $proximas = 0;
    $totalInvertido = 0.0;
    $porBarberoMap = [];

    foreach ($citas as &$c) {
        $est = (string) ($c['estado'] ?? '');
        $barb = (string) ($c['barbero'] ?? 'Sin barbero');
        if (!isset($porBarberoMap[$barb])) {
            $porBarberoMap[$barb] = [
                'barbero' => $barb,
                'total' => 0,
                'completadas' => 0,
                'canceladas' => 0,
                'no_asistio' => 0,
            ];
        }
        $porBarberoMap[$barb]['total']++;

        if ($est === 'completada') {
            $completadas++;
            $porBarberoMap[$barb]['completadas']++;
            $totalInvertido += (float) $c['precio_final'];
        } elseif ($est === 'cancelada') {
            $canceladas++;
            $porBarberoMap[$barb]['canceladas']++;
        } elseif ($est === 'no_asistio') {
            $noAsistio++;
            $porBarberoMap[$barb]['no_asistio']++;
        } elseif (in_array($est, ['pendiente', 'confirmada', 'en_atencion'], true) && (string) ($c['fecha_hora'] ?? '') >= $ahora) {
            $proximas++;
        }

        $c['id'] = (int) $c['id'];
        $c['precio_final'] = round((float) $c['precio_final'], 2);
        $c['propina'] = round((float) $c['propina'], 2);
    }
    unset($c);

    $porBarbero = array_values($porBarberoMap);
    usort($porBarbero, static fn($a, $b) => $b['total'] <=> $a['total']);

    $cerradas = $completadas + $canceladas + $noAsistio;
    $baseTasa = $cerradas > 0 ? $cerradas : ($total > 0 ? $total : 1);
    $tasaAsistencia = $total > 0 ? round(($completadas / $baseTasa) * 100, 1) : 0.0;
    $tasaCancelacion = $total > 0 ? round(($canceladas / $baseTasa) * 100, 1) : 0.0;
    $tasaNoAsistio = $total > 0 ? round(($noAsistio / $baseTasa) * 100, 1) : 0.0;

    $tel = (string) ($cli['telefono'] ?? '');
    $waPhone = function_exists('formatPhoneForWhatsapp') ? formatPhoneForWhatsapp($tel) : preg_replace('/[^0-9]/', '', $tel);
    $waUrl = $waPhone !== '' ? ('https://wa.me/' . $waPhone . '?text=' . rawurlencode('Hola ' . explode(' ', (string) ($cli['nombre'] ?? 'Cliente'))[0] . ', te saludamos de KORTZEN Barbería.')) : '';

    return [
        'cliente' => [
            'id' => (int) $cli['id'],
            'nombre' => (string) ($cli['nombre'] ?? 'Cliente'),
            'email' => (string) ($cli['email'] ?? ''),
            'telefono' => $tel,
            'puntos' => (int) ($cli['puntos'] ?? 0),
            'bloqueado' => (int) ($cli['bloqueado'] ?? 0) === 1 ? 1 : 0,
            'motivo_bloqueo' => (string) ($cli['motivo_bloqueo'] ?? ''),
            'notas' => (string) ($cli['notas'] ?? ''),
            'foto_perfil' => (string) ($cli['foto_perfil'] ?? ''),
            'whatsapp_url' => $waUrl,
        ],
        'kpis' => [
            'total' => $total,
            'completadas' => $completadas,
            'canceladas' => $canceladas,
            'no_asistio' => $noAsistio,
            'proximas' => $proximas,
            'total_invertido' => round($totalInvertido, 2),
            'tasa_asistencia' => $tasaAsistencia,
            'tasa_cancelacion' => $tasaCancelacion,
            'tasa_no_asistio' => $tasaNoAsistio,
            'alerta_cancelaciones' => ($canceladas >= 2),
        ],
        'por_barbero' => $porBarbero,
        'citas' => $citas,
    ];
}
}
