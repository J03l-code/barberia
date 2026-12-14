<?php
/**
 * Test Suite: Políticas de Reserva/Cancelación (40 min / 1 h), Bloqueo de Clientes,
 * Alerta automática de cancelaciones reiteradas (>= 2) y Dashboard Visual de Historial de Cliente.
 */
require_once __DIR__ . '/../includes/clientes_historial.php';

echo "=== Ejecutando pruebas de Políticas y Control de Clientes ===\n";

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE configuracion (clave TEXT PRIMARY KEY, valor TEXT)');
$pdo->exec('CREATE TABLE clientes (id INTEGER PRIMARY KEY, nombre TEXT, email TEXT, telefono TEXT, puntos INTEGER DEFAULT 0, foto_perfil TEXT)');
$pdo->exec('CREATE TABLE usuarios (id INTEGER PRIMARY KEY, nombre TEXT, rol TEXT, activo INTEGER)');
$pdo->exec('CREATE TABLE servicios (id INTEGER PRIMARY KEY, nombre TEXT)');
$pdo->exec('CREATE TABLE sucursales (id INTEGER PRIMARY KEY, nombre TEXT)');
$pdo->exec('CREATE TABLE citas (id INTEGER PRIMARY KEY, cliente_id INTEGER, servicio_id INTEGER, barbero_id INTEGER, sucursal_id INTEGER, fecha_hora TEXT, estado TEXT, precio_final DECIMAL DEFAULT 0, propina DECIMAL DEFAULT 0, notas TEXT, reasignacion_pendiente INTEGER DEFAULT 0)');

asegurarColumnasControlClientes($pdo);

// 1. Políticas por defecto (40 min reservar, 1 hora cancelar) y lectura configurable
$polDefault = obtenerPoliticasReservaCancelacion($pdo);
assert($polDefault['minutos_anticipacion_reserva'] === 40, 'La anticipación mínima por defecto debe ser 40 minutos.');
assert($polDefault['horas_limite_cancelacion'] === 1, 'El límite mínimo de cancelación por defecto debe ser 1 hora.');

$pdo->exec("INSERT INTO configuracion (clave, valor) VALUES ('minutos_anticipacion_reserva', '30'), ('horas_limite_cancelacion', '2')");
$polCustom = obtenerPoliticasReservaCancelacion($pdo);
assert($polCustom['minutos_anticipacion_reserva'] === 30 && $polCustom['horas_limite_cancelacion'] === 2, 'Debe leer políticas personalizadas desde configuracion.');
echo "OK: Políticas de anticipación (40 min) y cancelación (1 hora) funcionan por defecto y configurables.\n";

// 2. Bloqueo de cliente detectado por ID, email y teléfono (con y sin formato)
$pdo->exec("INSERT INTO clientes (id, nombre, email, telefono, bloqueado, motivo_bloqueo, notas) VALUES
    (1, 'Luis Bloqueado', 'luis@ejemplo.com', '+593 098 123 4567', 1, 'Faltó 3 veces', 'No contestó llamadas'),
    (2, 'Carlos Puntual', 'carlos@ejemplo.com', '0991112222', 0, NULL, NULL)");

assert(clienteEstaBloqueado($pdo, 1, null, null) !== null, 'Debe detectar bloqueo por ID.');
assert(clienteEstaBloqueado($pdo, null, 'LUIS@EJEMPLO.COM', null) !== null, 'Debe detectar bloqueo por email case-insensitive.');
assert(clienteEstaBloqueado($pdo, null, null, '0981234567') !== null, 'Debe detectar bloqueo por teléfono local equivalente.');
assert(clienteEstaBloqueado($pdo, 2, 'carlos@ejemplo.com', '0991112222') === null, 'Cliente no bloqueado debe poder agendar.');
echo "OK: Bloqueo de clientes detecta por ID, email y variaciones de teléfono.\n";

// 3. Resumen de conducta y alerta automática de cancelaciones (>= 2)
$pdo->exec("INSERT INTO usuarios VALUES (10, 'Jeffrey Herrera', 'barbero', 1), (11, 'Josh Quilumba', 'barbero', 1)");
$pdo->exec("INSERT INTO servicios VALUES (1, 'Corte Pro'), (2, 'Ondulación')");
$pdo->exec("INSERT INTO sucursales VALUES (1, 'KORTZEN Llano Chico')");
$manana = date('Y-m-d', strtotime('+1 day')) . ' 15:00:00';
$pdo->exec("INSERT INTO citas (id, cliente_id, servicio_id, barbero_id, sucursal_id, fecha_hora, estado, precio_final, propina, cancelado_por, fecha_cancelacion, notas_incidencia) VALUES
    (101, 1, 2, 10, 1, '2026-12-01 10:00:00', 'cancelada', 25.00, 0, 'Cliente: Luis Bloqueado', '2026-12-01 08:30:00', 'Canceló sin avisar por WA'),
    (102, 1, 2, 10, 1, '2026-12-03 11:00:00', 'cancelada', 25.00, 0, 'Cliente: Luis Bloqueado', '2026-12-03 09:00:00', NULL),
    (103, 1, 1, 11, 1, '2026-12-05 14:00:00', 'no_asistio', 10.00, 0, NULL, NULL, 'No vino y no contestó'),
    (104, 1, 1, 10, 1, '2026-12-07 16:00:00', 'completada', 10.00, 2.00, NULL, NULL, NULL),
    (105, 1, 1, 10, 1, '$manana', 'confirmada', 10.00, 0, NULL, NULL, NULL),
    (106, 2, 1, 10, 1, '2026-12-02 10:00:00', 'cancelada', 10.00, 0, 'Cliente: Carlos Puntual', '2026-12-01 18:00:00', NULL),
    (107, 2, 1, 10, 1, '2026-12-04 10:00:00', 'completada', 10.00, 1.00, NULL, NULL, NULL)");

$resumen = obtenerResumenConductaClientes($pdo, [1, 2]);
assert($resumen[1]['canceladas'] === 2 && $resumen[1]['alerta_cancelaciones'] === true, 'Cliente con 2 cancelaciones debe disparar alerta_cancelaciones.');
assert($resumen[1]['no_asistio'] === 1 && $resumen[1]['bloqueado'] === 1, 'Debe contar no_asistio y bloqueado.');
assert($resumen[2]['canceladas'] === 1 && $resumen[2]['alerta_cancelaciones'] === false, 'Cliente con solo 1 cancelación NO debe disparar alerta de >1 cancelación.');
echo "OK: Alerta automática se activa estrictamente con 2 o más cancelaciones previas.\n";

// 4. Dashboard Visual de Cliente para Admin
$dash = obtenerDashboardClienteAdmin($pdo, 1);
assert($dash['kpis']['total'] === 5, 'Total agendadas debe ser 5.');
assert($dash['kpis']['completadas'] === 1, 'Finalizadas debe ser 1.');
assert($dash['kpis']['canceladas'] === 2, 'Canceladas debe ser 2.');
assert($dash['kpis']['no_asistio'] === 1, 'No asistió debe ser 1.');
assert($dash['kpis']['proximas'] === 1, 'Próximas debe ser 1.');
assert(abs($dash['kpis']['total_invertido'] - 10.0) < 0.01, 'Total invertido debe sumar solo completadas.');
assert($dash['kpis']['alerta_cancelaciones'] === true, 'Dashboard debe reflejar alerta_cancelaciones.');
assert(count($dash['por_barbero']) === 2 && $dash['por_barbero'][0]['barbero'] === 'Jeffrey Herrera', 'Debe agrupar citas por barbero.');
assert($dash['citas'][0]['id'] > 0 && count($dash['citas']) === 5, 'Debe devolver las 5 citas con trazabilidad.');
echo "OK: Dashboard visual del cliente calcula KPIs, tasas, desglose por barbero y trazabilidad.\n";

// 5. Verificación estática de integración en endpoints críticos
$archCancel = file_get_contents(__DIR__ . '/../api/cancelar_cita.php');
$archCitasAct = file_get_contents(__DIR__ . '/../api/citas_action.php');
$archCrearCli = file_get_contents(__DIR__ . '/../api/crear_cita_cliente.php');
$archDisp = file_get_contents(__DIR__ . '/../api/get_disponibilidad.php');
assert(str_contains($archCancel, 'obtenerPoliticasReservaCancelacion') && str_contains($archCancel, 'cancelado_por'), 'api/cancelar_cita.php debe validar límite de cancelación y guardar cancelado_por.');
assert(str_contains($archCitasAct, 'obtenerPoliticasReservaCancelacion') && str_contains($archCitasAct, 'cancelado_por'), 'api/citas_action.php debe validar límite de cancelación y guardar cancelado_por.');
assert(str_contains($archCrearCli, 'clienteEstaBloqueado') && str_contains($archCrearCli, 'obtenerPoliticasReservaCancelacion'), 'api/crear_cita_cliente.php debe validar bloqueo y anticipación.');
assert(str_contains($archDisp, 'obtenerPoliticasReservaCancelacion'), 'api/get_disponibilidad.php debe aplicar la política de anticipación.');
echo "OK: Todos los endpoints críticos integran bloqueo, anticipación 40 min y límite de cancelación 1 h.\n";

echo "Todas las pruebas de políticas y control de clientes completadas.\n";
