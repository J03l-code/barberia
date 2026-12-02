<?php
/**
 * Test Suite: Novedades Operativas
 * 1. Editar y eliminar compras de barberos (ajuste y devolución de stock)
 * 2. Reasignación directa de citas activas sin perder datos confirmados
 * 3. Roles de pago para barberos con desglose de servicios, productos, propinas y compras
 */
require_once __DIR__ . '/../includes/insumos_barberos.php';
require_once __DIR__ . '/../includes/reasignacion.php';
require_once __DIR__ . '/../includes/roles_pago.php';
require_once __DIR__ . '/../includes/roles_pago_pdf.php';

if (!function_exists('getUsuarioSucursalesIds')) {
    function getUsuarioSucursalesIds($id = null) { return [1]; }
}

class NovedadesTestPDO extends PDO
{
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare(str_replace(' FOR UPDATE', '', $query), $options);
    }
}

echo "=== Ejecutando pruebas de Novedades Operativas ===\n";

$pdo = new NovedadesTestPDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE usuarios (id INTEGER PRIMARY KEY, nombre TEXT, rol TEXT, activo INTEGER, sucursal_id INTEGER, comision_porcentaje DECIMAL, comision_fin_semana DECIMAL, comision_productos DECIMAL, almuerzo_activo INTEGER DEFAULT 0, almuerzo_inicio TEXT DEFAULT "13:00:00", almuerzo_fin TEXT DEFAULT "14:00:00")');
$pdo->exec("INSERT INTO usuarios VALUES
    (1, 'Admin', 'admin', 1, 1, 0, 0, 0, 0, '13:00:00', '14:00:00'),
    (3, 'Barbero 1', 'barbero', 1, 1, 50, 50, 10, 0, '13:00:00', '14:00:00'),
    (4, 'Barbero Nuevo', 'barbero', 1, 1, 50, 60, 15, 0, '13:00:00', '14:00:00')");
$pdo->exec('CREATE TABLE usuarios_sucursales (usuario_id INTEGER, sucursal_id INTEGER)');
$pdo->exec('CREATE TABLE sucursales (id INTEGER PRIMARY KEY, nombre TEXT, direccion TEXT)');
$pdo->exec("INSERT INTO sucursales VALUES (1, 'KORTZEN Llano Chico', 'Quito')");
$pdo->exec('CREATE TABLE clientes (id INTEGER PRIMARY KEY, nombre TEXT, telefono TEXT)');
$pdo->exec("INSERT INTO clientes VALUES (1, 'Cliente Prueba', '0999999999')");
$pdo->exec('CREATE TABLE servicios (id INTEGER PRIMARY KEY, nombre TEXT, precio DECIMAL, duracion_minutos INTEGER)');
$pdo->exec("INSERT INTO servicios VALUES (1, 'Corte Pro', 15.00, 45)");
$pdo->exec('CREATE TABLE servicios_barberos (servicio_id INTEGER, barbero_id INTEGER)');
$pdo->exec('CREATE TABLE inventario (id INTEGER PRIMARY KEY, producto TEXT, cantidad INTEGER, precio DECIMAL, stock_minimo INTEGER, sucursal_id INTEGER, unidad TEXT, categoria TEXT, descripcion TEXT)');
$pdo->exec("INSERT INTO inventario VALUES (1, 'Cera Mate', 10, 13.00, 2, 1, 'unidades', 'General', '')");
$pdo->exec('CREATE TABLE ventas_productos (id INTEGER PRIMARY KEY, cita_id INTEGER, producto_id INTEGER, cantidad INTEGER, precio_unitario DECIMAL, sucursal_id INTEGER, usuario_id INTEGER, registrado_por INTEGER, vendedor_nombre TEXT, comision_porcentaje DECIMAL, metodo_pago TEXT, cobro_id INTEGER, fecha DATETIME DEFAULT CURRENT_TIMESTAMP)');
$pdo->exec('CREATE TABLE citas (id INTEGER PRIMARY KEY, cliente_id INTEGER, servicio_id INTEGER, barbero_id INTEGER, sucursal_id INTEGER, estado TEXT, precio_final DECIMAL, propina DECIMAL DEFAULT 0, metodo_pago TEXT, fecha_hora TEXT, servicios_adicionales_txt TEXT, reasignacion_pendiente INTEGER DEFAULT 0, barbero_anterior_id INTEGER, motivo_reasignacion TEXT)');
$pdo->exec("INSERT INTO citas (id, cliente_id, servicio_id, barbero_id, sucursal_id, estado, precio_final, propina, fecha_hora, reasignacion_pendiente) VALUES (42, 1, 1, 3, 1, 'confirmada', 15.00, 0, '2026-12-05 10:00:00', 0)");
$pdo->exec('CREATE TABLE citas_reasignaciones (id INTEGER PRIMARY KEY, cita_id INTEGER, barbero_anterior_id INTEGER, barbero_nuevo_id INTEGER, motivo TEXT, registrado_por INTEGER, fecha DATETIME DEFAULT CURRENT_TIMESTAMP)');
$pdo->exec('CREATE TABLE dias_bloqueados (id INTEGER PRIMARY KEY, barbero_id INTEGER, fecha TEXT, motivo TEXT, creado_por INTEGER)');
$pdo->exec('CREATE TABLE bloqueos_horas (id INTEGER PRIMARY KEY, barbero_id INTEGER, fecha TEXT, hora_inicio TEXT, hora_fin TEXT, motivo TEXT, creado_por INTEGER)');
$pdo->exec('CREATE TABLE horarios_barberos (barbero_id INTEGER, dia_semana INTEGER, hora_inicio TEXT, hora_fin TEXT, activo INTEGER, UNIQUE(barbero_id,dia_semana))');
$pdo->exec("INSERT INTO horarios_barberos (barbero_id, dia_semana, hora_inicio, hora_fin, activo) VALUES
    (3, 0, '09:00:00', '20:00:00', 1), (3, 1, '09:00:00', '20:00:00', 1), (3, 2, '09:00:00', '20:00:00', 1),
    (3, 3, '09:00:00', '20:00:00', 1), (3, 4, '09:00:00', '20:00:00', 1), (3, 5, '09:00:00', '20:00:00', 1), (3, 6, '09:00:00', '20:00:00', 1),
    (4, 0, '09:00:00', '20:00:00', 1), (4, 1, '09:00:00', '20:00:00', 1), (4, 2, '09:00:00', '20:00:00', 1),
    (4, 3, '09:00:00', '20:00:00', 1), (4, 4, '09:00:00', '20:00:00', 1), (4, 5, '09:00:00', '20:00:00', 1), (4, 6, '09:00:00', '20:00:00', 1)");
asegurarTablasInsumosYComprasBarberos($pdo);

// 1. Editar y eliminar compras de barberos
$compra = registrarCompraBarbero($pdo, 1, 3, 2, 8.50, 1, null, null, 'Uso personal');
$stockTrasCompra = (int) $pdo->query("SELECT cantidad FROM inventario WHERE id = 1")->fetchColumn();
assert($stockTrasCompra === 8, "Stock debe bajar de 10 a 8.");

$editada = editarCompraBarbero($pdo, $compra['compra_id'], 3, 3, 9.00, 1, 'Cantidad corregida');
$stockTrasEditUp = (int) $pdo->query("SELECT cantidad FROM inventario WHERE id = 1")->fetchColumn();
assert($stockTrasEditUp === 7 && abs($editada['total'] - 27.0) < 0.01, "Aumentar cantidad de 2 a 3 debe bajar stock a 7 y total a 27.00.");

$editada2 = editarCompraBarbero($pdo, $compra['compra_id'], 4, 1, 9.00, 1, 'Cambiado a barbero 4');
$stockTrasEditDown = (int) $pdo->query("SELECT cantidad FROM inventario WHERE id = 1")->fetchColumn();
assert($stockTrasEditDown === 9 && (int) $editada2['barbero_id'] === 4, "Reducir cantidad de 3 a 1 debe devolver 2 unidades (stock=9).");

$eliminada = eliminarCompraBarbero($pdo, $compra['compra_id'], 1);
$stockTrasDelete = (int) $pdo->query("SELECT cantidad FROM inventario WHERE id = 1")->fetchColumn();
assert($stockTrasDelete === 10 && $eliminada['cantidad_devuelta'] === 1, "Eliminar compra debe devolver stock a 10.");
assert((int) $pdo->query("SELECT COUNT(*) FROM compras_barberos")->fetchColumn() === 0, "Registro debe quedar eliminado.");
echo "OK: Edición y eliminación de compras de barberos ajustan y restauran inventario correctamente.\n";

// 2. Reasignación directa de cita activa sin estar marcada como pendiente de reasignación
$fechaFutura = (new DateTimeImmutable('tomorrow'))->format('Y-m-d') . ' 11:00:00';
$pdo->prepare("UPDATE citas SET barbero_id = 3, reasignacion_pendiente = 0, estado = 'confirmada', fecha_hora = ?, precio_final = 18.00, propina = 3.00, servicios_adicionales_txt = 'Cejas ($2.00)' WHERE id = 42")
    ->execute([$fechaFutura]);
$operadorAdmin = getOperadorVenta($pdo, 1);
reasignarCita($pdo, 42, 4, $operadorAdmin, 'Barbero agendado no puede asistir');
$citaReasig = $pdo->query("SELECT * FROM citas WHERE id = 42")->fetch(PDO::FETCH_ASSOC);
assert((int) $citaReasig['barbero_id'] === 4, "La cita debe quedar asignada al barbero 4.");
assert((int) $citaReasig['barbero_anterior_id'] === 3, "Debe conservar el barbero anterior.");
assert(abs((float) $citaReasig['precio_final'] - 18.0) < 0.01 && abs((float) $citaReasig['propina'] - 3.0) < 0.01, "Debe conservar precio y propina.");
assert($citaReasig['servicios_adicionales_txt'] === 'Cejas ($2.00)' && $citaReasig['fecha_hora'] === $fechaFutura, "Debe conservar adicionales y fecha.");
echo "OK: Reasignación directa de cita activa cambia barbero conservando todos los datos.\n";

// 3. Roles de Pago para Barberos
$hoyStr = date('Y-m-d');
$pdo->prepare("INSERT INTO citas (id, cliente_id, servicio_id, barbero_id, sucursal_id, estado, precio_final, propina, metodo_pago, fecha_hora, reasignacion_pendiente)
    VALUES (43, 1, 1, 3, 1, 'completada', 20.00, 4.00, 'efectivo', ?, 0)")->execute([$hoyStr . ' 10:00:00']);
$pdo->exec("INSERT INTO ventas_productos (id, producto_id, cantidad, precio_unitario, sucursal_id, usuario_id, registrado_por, comision_porcentaje, metodo_pago, fecha)
    VALUES (10, 1, 2, 10.00, 1, 3, 1, 10.00, 'efectivo', '" . $hoyStr . " 12:00:00')");
registrarCompraBarbero($pdo, 1, 3, 1, 5.00, 1, null, null, 'Cera');

$repRoles = obtenerRolesPagoBarberos($pdo, $operadorAdmin, ['periodo' => 'diario', 'barbero_id' => 3]);
assert(count($repRoles['barberos']) === 1, "Debe retornar el rol del barbero 3.");
$rolB3 = $repRoles['barberos'][0];
$comServEsp = round(20.0 * (50.0 / 100.0), 2);
$devengadoEsp = $comServEsp + 4.00 + 2.00;
$netoEsp = $devengadoEsp - 5.00;
assert($rolB3['cortes'] === 1 && abs($rolB3['comision_servicios'] - $comServEsp) < 0.01, "Debe calcular comisión de servicio.");
assert(abs($rolB3['propinas'] - 4.00) < 0.01 && abs($rolB3['comision_productos'] - 2.00) < 0.01, "Debe sumar propinas y comisión de productos.");
assert(abs($rolB3['compras_pendientes'] - 5.00) < 0.01 && abs($rolB3['neto_a_pagar'] - $netoEsp) < 0.01, "Debe restar compras pendientes en rol.");
assert(count($rolB3['detalle_servicios']) === 1 && count($rolB3['detalle_productos']) === 1 && count($rolB3['detalle_compras']) === 1, "Debe incluir desglose completo.");

// Barbero solo ve su propio rol
$operadorBarb = getOperadorVenta($pdo, 3);
$repSoloBarb = obtenerRolesPagoBarberos($pdo, $operadorBarb, ['periodo' => 'diario', 'barbero_id' => 4]);
assert(count($repSoloBarb['barberos']) === 1 && (int) $repSoloBarb['barberos'][0]['barbero_id'] === 3, "Un barbero solo puede ver su propio rol.");
echo "OK: Roles de pago calculan comisiones, propinas, productos, descuentos y desglose correctamente.\n";

// 4. Generación de PDF de Rol de Pago con logo KORTZEN
$logoPath = __DIR__ . '/../assets/icons/icon-192.png';
$pdfBytes = generarRolPagoPdf($repRoles, $logoPath);
assert(str_starts_with($pdfBytes, '%PDF-1.4'), "El archivo debe comenzar con cabecera PDF-1.4.");
assert(str_contains($pdfBytes, "xref\n") && str_contains($pdfBytes, '%%EOF'), "El PDF debe tener tabla xref y cierre %%EOF.");
assert(str_contains($pdfBytes, 'KORTZEN BARBERIA') && str_contains($pdfBytes, 'Barbero 1') && str_contains($pdfBytes, 'NETO A PAGAR'), "El PDF debe contener encabezado, nombre del barbero y neto a pagar.");
if (function_exists('imagecreatetruecolor') && is_file($logoPath)) {
    assert(str_contains($pdfBytes, '/DCTDecode') && str_contains($pdfBytes, '/Im1 Do'), "El PDF debe incrustar el logo de KORTZEN.");
}
echo "OK: PDF de rol de pago se genera correctamente con logo KORTZEN y desglose detallado.\n";

echo "Todas las pruebas de novedades operativas completadas.\n";
