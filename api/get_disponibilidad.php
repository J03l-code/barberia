<?php
require_once __DIR__ . '/../config.php';

header('Content-Type: application/json');

$fecha = $_GET['fecha'] ?? date('Y-m-d');
$barberoId = isset($_GET['barbero_id']) ? intval($_GET['barbero_id']) : 0;
$servicioId = isset($_GET['servicio_id']) ? intval($_GET['servicio_id']) : 0;
$sucursalId = isset($_GET['sucursal_id']) ? intval($_GET['sucursal_id']) : 1;
$excludeCitaId = isset($_GET['exclude_cita_id']) ? intval($_GET['exclude_cita_id']) : 0;
$allowPast = !empty($_GET['allow_past']) || !empty($_GET['is_admin']) || !empty($_GET['admin']);

try {
    $pdo = getConnection();

    // 1. Obtener duración del servicio
    $duracion = 60; // Default 60 min (1 hora completa)
    $nombreServicio = 'Servicio';
    $exclusiveBarberId = null;

    if ($servicioId > 0) {
        $stmtServicio = $pdo->prepare("SELECT * FROM servicios WHERE id = ?");
        $stmtServicio->execute([$servicioId]);
        $servicio = $stmtServicio->fetch(PDO::FETCH_ASSOC);
        if ($servicio) {
            $duracion = !empty($servicio['duracion_minutos']) ? intval($servicio['duracion_minutos']) : (!empty($servicio['duracion']) ? intval($servicio['duracion']) : 60);
            $nombreServicio = $servicio['nombre'] ?? 'Servicio';
            $exclusiveBarberId = !empty($servicio['barbero_id']) ? intval($servicio['barbero_id']) : null;
        }
    }

    // Si el servicio tiene barbero exclusivo (ej. Corte con Mateo)
    if ($exclusiveBarberId && $barberoId == 0) {
        $barberoId = $exclusiveBarberId;
    }

    // 2. Obtener lista de barberos a evaluar (estrictamente rol = 'barbero')
    if ($barberoId > 0) {
        $stmtBarbers = $pdo->prepare("SELECT id, nombre FROM usuarios WHERE id = ? AND activo = 1 AND rol = 'barbero'");
        $stmtBarbers->execute([$barberoId]);
        $barberos = $stmtBarbers->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $stmtBarbers = $pdo->prepare("SELECT id, nombre FROM usuarios WHERE activo = 1 AND rol = 'barbero' AND (sucursal_id = ? OR sucursal_id IS NULL OR sucursal_id = 0) ORDER BY id ASC");
        $stmtBarbers->execute([$sucursalId]);
        $barberos = $stmtBarbers->fetchAll(PDO::FETCH_ASSOC);
    }

    // Filtrar estrictamente por barberos asignados a este servicio en servicios_barberos
    if ($servicioId > 0) {
        $allowedBarberIds = [];
        try {
            $stmtSB = $pdo->prepare("SELECT barbero_id FROM servicios_barberos WHERE servicio_id = ?");
            $stmtSB->execute([$servicioId]);
            $allowedBarberIds = array_map('intval', $stmtSB->fetchAll(PDO::FETCH_COLUMN));
        } catch (Throwable $eSB) {}

        if (!empty($allowedBarberIds)) {
            if ($barberoId > 0) {
                if (!in_array($barberoId, $allowedBarberIds, true)) {
                    $barberos = [];
                }
            } else {
                $barberos = array_values(array_filter($barberos, function($b) use ($allowedBarberIds) {
                    return in_array((int)$b['id'], $allowedBarberIds, true);
                }));
            }
        }
    }

    if (empty($barberos)) {
        echo json_encode([
            'success' => true,
            'slots' => [],
            'slots_manana' => [],
            'slots_tarde' => [],
            'proxima_disponibilidad' => null,
            'mensaje' => 'No hay barberos disponibles para esta selección.'
        ]);
        exit;
    }

    // Función auxiliar para calcular duración efectiva de un servicio
    // Servicios <= 30 min -> 30 min
    // Servicios de 31 a 60 min -> 60 min (hora redonda)
    // Servicios > 60 min -> múltiplos de 30 min (ej. 90m, 120m)
    function calcEffectiveDuration($rawMin) {
        $raw = intval($rawMin);
        if ($raw <= 0) return 60;
        if ($raw <= 30) return 30;
        if ($raw <= 60) return 60;
        return (int)(ceil($raw / 30) * 30);
    }

    // Función auxiliar para obtener slots de un barbero en una fecha dada
    // Forzando siempre horas enteras (:00) y medias horas (:30) consecutivas tras citas de 30 min
    function getBarberSlotsForDate($pdo, $bId, $fDate, $srvDuration, $excludeId = 0, $allowPast = false) {
        $ts = strtotime($fDate);
        $diaSem = date('w', $ts);

        // 1. Horario base semanal
        $stmtHCheck = $pdo->prepare("SELECT * FROM horarios_barberos WHERE barbero_id = ? AND dia_semana = ?");
        $stmtHCheck->execute([$bId, $diaSem]);
        $hCheck = $stmtHCheck->fetch(PDO::FETCH_ASSOC);

        // Si el día está desactivado en la agenda semanal -> día libre, sin disponibilidad
        if ($hCheck && intval($hCheck['activo']) === 0) {
            return [];
        }

        // 2. Día bloqueado completo -> sin disponibilidad
        $stmtB = $pdo->prepare("SELECT * FROM dias_bloqueados WHERE barbero_id = ? AND fecha = ?");
        $stmtB->execute([$bId, $fDate]);
        $bloq = $stmtB->fetch(PDO::FETCH_ASSOC);
        if ($bloq && !empty($bloq['todo_el_dia'])) {
            return [];
        }

        // 3. Definir horario base (respetando estrictamente la jornada configurada por el administrador)
        if ($hCheck && intval($hCheck['activo']) === 1) {
            $hBase = $hCheck;
            if (empty($hBase['hora_inicio']) || $hBase['hora_inicio'] === '00:00:00') {
                $hBase['hora_inicio'] = '10:00:00';
            }
            if (empty($hBase['hora_fin']) || $hBase['hora_fin'] === '00:00:00') {
                $hBase['hora_fin'] = ($diaSem == 0) ? '17:00:00' : '20:00:00';
            }
        } else {
            // Horario predeterminado KORTZEN (10:00 a 20:00 Lun-Sáb, 10:00 a 17:00 Dom)
            $hBase = [
                'hora_inicio' => '10:00:00',
                'hora_fin' => ($diaSem == 0) ? '17:00:00' : '20:00:00',
                'activo' => 1
            ];
        }

        // Bloqueos parciales
        $stmtBH = $pdo->prepare("SELECT * FROM bloqueos_horas WHERE barbero_id = ? AND fecha = ?");
        $stmtBH->execute([$bId, $fDate]);
        $bParciales = $stmtBH->fetchAll(PDO::FETCH_ASSOC);

        // Almuerzo obligatorio: Por defecto TODOS los barberos tienen almuerzo de 13:00 a 14:00 (bloqueado)
        $stmtUser = $pdo->prepare("SELECT almuerzo_inicio, almuerzo_fin FROM usuarios WHERE id = ?");
        $stmtUser->execute([$bId]);
        $uData = $stmtUser->fetch(PDO::FETCH_ASSOC);
        $almInicio = (!empty($uData['almuerzo_inicio']) && $uData['almuerzo_inicio'] !== '00:00:00') ? $uData['almuerzo_inicio'] : '13:00:00';
        $almFin = (!empty($uData['almuerzo_fin']) && $uData['almuerzo_fin'] !== '00:00:00') ? $uData['almuerzo_fin'] : '14:00:00';
        $bParciales[] = [
            'hora_inicio' => $almInicio,
            'hora_fin' => $almFin
        ];

        $startOfDay = strtotime("$fDate " . $hBase['hora_inicio']);
        $endOfDay = strtotime("$fDate " . $hBase['hora_fin']);

        // Citas del día (con duración obtenida del servicio)
        // Excluir citas canceladas y no asistidas para liberar esos slots
        $sqlC = "SELECT c.fecha_hora, COALESCE(s.duracion_minutos, 60) as duracion_minutos 
                 FROM citas c 
                 LEFT JOIN servicios s ON c.servicio_id = s.id 
                 WHERE c.barbero_id = ? AND c.reasignacion_pendiente = 0 AND c.estado NOT IN ('cancelada', 'no_asistio') AND DATE(c.fecha_hora) = ?";
        $paramsC = [$bId, $fDate];
        if ($excludeId > 0) {
            $sqlC .= " AND c.id != ?";
            $paramsC[] = $excludeId;
        }
        $stmtC = $pdo->prepare($sqlC);
        $stmtC->execute($paramsC);
        $citas = $stmtC->fetchAll(PDO::FETCH_ASSOC);

        // Duración efectiva del servicio que se desea agendar
        $effSrvDuration = calcEffectiveDuration($srvDuration);

        // Calcular intervalos ocupados y puntos de continuidad (:30)
        $ocupados = [];
        $puntosContinuidad = [];

        foreach ($citas as $c) {
            $ini = strtotime($c['fecha_hora']);
            $rawDur = intval($c['duracion_minutos']) > 0 ? intval($c['duracion_minutos']) : 60;
            $effDur = calcEffectiveDuration($rawDur);
            $fin = $ini + ($effDur * 60);
            $ocupados[] = ['inicio' => $ini, 'fin' => $fin];

            // Si finaliza en minuto 30, es candidato para dar continuidad inmediata
            if (date('i', $fin) === '30') {
                $puntosContinuidad[] = $fin;
            }
        }

        foreach ($bParciales as $bp) {
            $hIniStr = $bp['hora_inicio'] ?? '';
            $hFinStr = $bp['hora_fin'] ?? '';
            if (empty($hIniStr)) continue;
            
            $iniB = strtotime("$fDate $hIniStr");
            $finB = !empty($hFinStr) ? strtotime("$fDate $hFinStr") : 0;
            if ($finB <= $iniB) {
                // Si la hora de fin no es mayor a la de inicio, bloquear hasta el final de la jornada
                $finB = max($endOfDay, strtotime("$fDate 23:59:00"));
            }

            $ocupados[] = ['inicio' => $iniB, 'fin' => $finB];

            if (date('i', $finB) === '30' && $finB < $endOfDay) {
                $puntosContinuidad[] = $finB;
            }
        }

        // Generar candidatos de horarios:
        // 1. Horas enteras (:00) dentro del horario laboral
        $candidatos = [];
        $startHour = intval(date('H', $startOfDay));
        $endHour = intval(date('H', $endOfDay));

        for ($h = $startHour; $h <= $endHour; $h++) {
            $slotHourTs = strtotime(sprintf('%s %02d:00:00', $fDate, $h));
            if ($slotHourTs >= $startOfDay && $slotHourTs < $endOfDay) {
                $candidatos[] = $slotHourTs;
            }
        }

        // Si la jornada formalmente empieza a los 30 minutos (ej. 10:30), agregarla
        if (date('i', $startOfDay) === '30') {
            $candidatos[] = $startOfDay;
        }

        // 2. Horarios de media hora (:30) continuos inmediatos tras fin de servicio o almuerzo
        foreach ($puntosContinuidad as $pc) {
            if ($pc >= $startOfDay && $pc < $endOfDay) {
                $candidatos[] = $pc;
            }
        }

        // Eliminar duplicados y ordenar cronológicamente
        $candidatos = array_unique($candidatos);
        sort($candidatos);

        // Margen de anticipación mínima para hoy (por defecto +40 min configurable) salvo solicitud administrativa/walk-in
        $politicasReserva = function_exists('obtenerPoliticasReservaCancelacion')
            ? obtenerPoliticasReservaCancelacion($pdo)
            : ['minutos_anticipacion_reserva' => 40, 'horas_limite_cancelacion' => 1];
        $minAnticipacion = (int) ($politicasReserva['minutos_anticipacion_reserva'] ?? 40);
        $nowMargin = ($fDate === date('Y-m-d') && !$allowPast) ? time() + ($minAnticipacion * 60) : 0;
        $slots = [];

        foreach ($candidatos as $cur) {
            // Asegurar estrictamente que no existan minutos extraños (solo :00 o :30)
            $minuto = date('i', $cur);
            if ($minuto !== '00' && $minuto !== '30') {
                continue;
            }

            // Si es hoy y no se permite pasado, descartar turnos pasados o con menos minutos de anticipación que la política
            if (!$allowPast && $fDate === date('Y-m-d') && $cur < $nowMargin) {
                continue;
            }

            // El turno con su duración debe terminar dentro del horario laboral
            $sFin = $cur + ($effSrvDuration * 60);
            if ($sFin > $endOfDay) {
                continue;
            }

            // Comprobar colisión contra turnos y bloqueos ocupados
            $libre = true;
            foreach ($ocupados as $oc) {
                if ($cur < $oc['fin'] && $sFin > $oc['inicio']) {
                    $libre = false;
                    break;
                }
            }

            if ($libre) {
                $slots[] = date('H:i', $cur);
            }
        }

        return $slots;
    }

    // 3. Obtener slots para la fecha seleccionada
    $mergedSlots = [];
    $slotBarberMap = []; // slot => [barberId1, barberId2...]

    foreach ($barberos as $b) {
        $bSlots = getBarberSlotsForDate($pdo, $b['id'], $fecha, $duracion, $excludeCitaId, $allowPast);
        foreach ($bSlots as $s) {
            if (!in_array($s, $mergedSlots)) {
                $mergedSlots[] = $s;
            }
            $slotBarberMap[$s][] = $b['id'];
        }
    }
    sort($mergedSlots);

    // Separar en Mañana (< 13:00) y Tarde/Noche (>= 13:00)
    $slotsManana = [];
    $slotsTarde = [];
    foreach ($mergedSlots as $s) {
        $horaNum = intval(substr($s, 0, 2));
        if ($horaNum < 13) {
            $slotsManana[] = $s;
        } else {
            $slotsTarde[] = $s;
        }
    }

    // 4. Calcular "Próxima disponibilidad" (Earliest next slot)
    $proximaDisp = null;
    $diasNombres = ['Dom', 'Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb'];
    $mesesNombres = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

    // Buscar a partir de hoy durante los siguientes 14 días
    for ($d = 0; $d <= 14; $d++) {
        $testDate = date('Y-m-d', strtotime("+$d days"));
        $testSlots = [];
        $firstBarberFound = null;

        foreach ($barberos as $b) {
            $bS = getBarberSlotsForDate($pdo, $b['id'], $testDate, $duracion, $excludeCitaId);
            if (!empty($bS)) {
                if (empty($testSlots) || strtotime($bS[0]) < strtotime($testSlots[0])) {
                    $testSlots = $bS;
                    $firstBarberFound = $b;
                }
            }
        }

        if (!empty($testSlots)) {
            $earliestSlot = $testSlots[0];
            $testTs = strtotime($testDate);
            $diaSemTxt = $diasNombres[date('w', $testTs)];
            $diaNum = date('j', $testTs);
            $mesTxt = $mesesNombres[intval(date('n', $testTs))];

            $diaLabel = ($d === 0) ? "Hoy $earliestSlot" : (($d === 1) ? "Mañana $earliestSlot" : "$diaSemTxt $diaNum • $earliestSlot");

            $proximaDisp = [
                'fecha' => $testDate,
                'hora' => $earliestSlot,
                'label' => $diaLabel,
                'barbero_id' => $firstBarberFound ? $firstBarberFound['id'] : $barberos[0]['id'],
                'barbero_nombre' => $firstBarberFound ? $firstBarberFound['nombre'] : $barberos[0]['nombre']
            ];
            break;
        }
    }

    echo json_encode([
        'success' => true,
        'fecha' => $fecha,
        'slots' => $mergedSlots,
        'slots_manana' => $slotsManana,
        'slots_tarde' => $slotsTarde,
        'slot_barber_map' => $slotBarberMap,
        'proxima_disponibilidad' => $proximaDisp,
        'duracion_servicio' => $duracion,
        'total_disponibles' => count($mergedSlots)
    ]);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
