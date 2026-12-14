<?php
/**
 * KORTZEN - Procesador de Guardado de Configuración (Admin)
 */
require_once '../config.php';
requireLogin();

if (!isAdminTecnico() && !canManageSettings()) {
    header('Location: ../dashboard.php?error=' . urlencode('Acceso no autorizado'));
    exit;
}

$action = $_POST['action'] ?? '';

$isAjax = (!empty($_POST['ajax']) || !empty($_GET['ajax']) || (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') || (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false));

if ($action === 'save_configs') {
    try {
        $pdo = getConnection();
        
        $puntos_por_corte = max(0, intval($_POST['puntos_por_corte'] ?? 100));
        $puntos_por_referido = max(0, intval($_POST['puntos_por_referido'] ?? 200));
        $descuento_referido_amigo = max(0, floatval($_POST['descuento_referido_amigo'] ?? 2.00));
        $descuento_referente = max(0, floatval($_POST['descuento_referente'] ?? 2.00));
        $puntos_nivel_plata = max(1, intval($_POST['puntos_nivel_plata'] ?? 500));
        $puntos_nivel_oro = max($puntos_nivel_plata + 1, intval($_POST['puntos_nivel_oro'] ?? 1500));
        $puntos_nivel_vip = max($puntos_nivel_oro + 1, intval($_POST['puntos_nivel_vip'] ?? 3000));

        $smtp_host = trim($_POST['smtp_host'] ?? 'smtp.hostinger.com');
        $smtp_port = intval($_POST['smtp_port'] ?? 465);
        $smtp_user = trim($_POST['smtp_user'] ?? '');
        $smtp_pass = trim($_POST['smtp_pass'] ?? '');

        $google_review_url = trim($_POST['google_review_url'] ?? '');

        $politica_reserva_titulo = trim($_POST['politica_reserva_titulo'] ?? 'POLÍTICA DE RESERVAS');
        $politica_reserva_texto = trim($_POST['politica_reserva_texto'] ?? '');
        $politica_reserva_check_texto = trim($_POST['politica_reserva_check_texto'] ?? 'He leído y acepto la política de reserva y condiciones de puntualidad.');
        $politica_reserva_requiere_check = (isset($_POST['politica_reserva_requiere_check']) && $_POST['politica_reserva_requiere_check'] === '0') ? '0' : '1';
        $sistema_referidos_activo = (isset($_POST['sistema_referidos_activo']) && ($_POST['sistema_referidos_activo'] === '1' || $_POST['sistema_referidos_activo'] === 'true')) ? '1' : '0';
        $minutos_anticipacion_reserva = max(0, min(1440, intval($_POST['minutos_anticipacion_reserva'] ?? 40)));
        $horas_limite_cancelacion = max(0, min(72, intval($_POST['horas_limite_cancelacion'] ?? 1)));

        $configs = [
            'puntos_por_corte' => (string)$puntos_por_corte,
            'puntos_por_referido' => (string)$puntos_por_referido,
            'descuento_referido_amigo' => number_format($descuento_referido_amigo, 2, '.', ''),
            'descuento_referente' => number_format($descuento_referente, 2, '.', ''),
            'puntos_nivel_plata' => (string)$puntos_nivel_plata,
            'puntos_nivel_oro' => (string)$puntos_nivel_oro,
            'puntos_nivel_vip' => (string)$puntos_nivel_vip,
            'politica_reserva_titulo' => $politica_reserva_titulo,
            'politica_reserva_texto' => $politica_reserva_texto,
            'politica_reserva_check_texto' => $politica_reserva_check_texto,
            'politica_reserva_requiere_check' => $politica_reserva_requiere_check,
            'sistema_referidos_activo' => $sistema_referidos_activo,
            'minutos_anticipacion_reserva' => (string)$minutos_anticipacion_reserva,
            'horas_limite_cancelacion' => (string)$horas_limite_cancelacion,
            'smtp_host' => $smtp_host,
            'smtp_port' => (string)$smtp_port,
            'smtp_user' => $smtp_user,
            'smtp_pass' => $smtp_pass,
            'google_review_url' => !empty($google_review_url) ? $google_review_url : 'https://www.google.com/maps/place/KORTZEN/@-0.1352812,-78.4460419,17z/data=!3m1!4b1!4m6!3m5!1s0x91d58fc52de96153:0x35f5708deeee0cf7!8m2!3d-0.1352812!4d-78.443467!16s%2Fg%2F11yck29m8p?entry=ttu'
        ];

        $stmt = $pdo->prepare("INSERT INTO configuracion (clave, valor) VALUES (?, ?) ON DUPLICATE KEY UPDATE valor = VALUES(valor)");

        foreach ($configs as $clave => $valor) {
            $stmt->execute([$clave, $valor]);
        }

        if ($isAjax) {
            header('Content-Type: application/json');
            echo json_encode(['success' => true, 'message' => 'Configuración guardada exitosamente.']);
            exit;
        }

        header('Location: ../configuracion.php?success=' . urlencode('Configuración del sistema guardada exitosamente.'));
        exit;

    } catch (Exception $e) {
        if ($isAjax) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            exit;
        }
        header('Location: ../configuracion.php?error=' . urlencode($e->getMessage()));
        exit;
    }
}

// Crear Código Promocional
if ($action === 'crear_codigo_promocional') {
    try {
        $pdo = getConnection();
        $codigo = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', trim($_POST['codigo'] ?? '')));
        $porcentaje = floatval($_POST['descuento_porcentaje'] ?? 10);
        $descripcion = trim($_POST['descripcion'] ?? '');
        $activo = isset($_POST['activo']) ? 1 : 0;

        if (empty($codigo)) {
            if ($isAjax) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'message' => 'El código no puede estar vacío.']);
                exit;
            }
            header('Location: ../configuracion.php?error=' . urlencode('El código no puede estar vacío.'));
            exit;
        }

        if ($porcentaje <= 0 || $porcentaje > 100) {
            if ($isAjax) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'message' => 'El porcentaje de descuento debe estar entre 1% y 100%.']);
                exit;
            }
            header('Location: ../configuracion.php?error=' . urlencode('El porcentaje de descuento debe estar entre 1% y 100%.'));
            exit;
        }

        $stmt = $pdo->prepare("INSERT INTO codigos_promocionales (codigo, descuento_porcentaje, uso_maximo_por_usuario, activo, descripcion) VALUES (?, ?, 1, ?, ?)");
        $stmt->execute([$codigo, $porcentaje, $activo, $descripcion]);

        if ($isAjax) {
            header('Content-Type: application/json');
            echo json_encode(['success' => true, 'message' => "Código promocional '$codigo' creado exitosamente ($porcentaje% de descuento)."]);
            exit;
        }

        header('Location: ../configuracion.php?success=' . urlencode("Código promocional '$codigo' creado exitosamente ($porcentaje% de descuento)."));
        exit;
    } catch (Exception $e) {
        if ($isAjax) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Error: El código ya existe o es inválido.']);
            exit;
        }
        header('Location: ../configuracion.php?error=' . urlencode('Error: El código ya existe o es inválido.'));
        exit;
    }
}

// Toggle Estado (Activo / Inactivo)
if ($action === 'toggle_codigo_promocional') {
    try {
        $pdo = getConnection();
        $id = intval($_POST['id'] ?? 0);
        $activo = intval($_POST['activo'] ?? 0);
        $stmt = $pdo->prepare("UPDATE codigos_promocionales SET activo = ? WHERE id = ?");
        $stmt->execute([$activo, $id]);

        $estadoTexto = $activo ? 'activado' : 'desactivado';
        if ($isAjax) {
            header('Content-Type: application/json');
            echo json_encode(['success' => true, 'message' => "Código promocional $estadoTexto correctamente."]);
            exit;
        }
        header('Location: ../configuracion.php?success=' . urlencode("Código promocional $estadoTexto correctamente."));
        exit;
    } catch (Exception $e) {
        if ($isAjax) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            exit;
        }
        header('Location: ../configuracion.php?error=' . urlencode($e->getMessage()));
        exit;
    }
}

// Eliminar Código Promocional
if ($action === 'eliminar_codigo_promocional') {
    try {
        $pdo = getConnection();
        $id = intval($_POST['id'] ?? 0);
        $stmt = $pdo->prepare("DELETE FROM codigos_promocionales WHERE id = ?");
        $stmt->execute([$id]);

        if ($isAjax) {
            header('Content-Type: application/json');
            echo json_encode(['success' => true, 'message' => 'Código promocional eliminado exitosamente.']);
            exit;
        }
        header('Location: ../configuracion.php?success=' . urlencode("Código promocional eliminado exitosamente."));
        exit;
    } catch (Exception $e) {
        if ($isAjax) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            exit;
        }
        header('Location: ../configuracion.php?error=' . urlencode($e->getMessage()));
        exit;
    }
}

// Toggle directo para Sistema de Referidos & Promociones
if ($action === 'toggle_referidos') {
    try {
        $pdo = getConnection();
        $nuevoEstado = (isset($_POST['estado']) && ($_POST['estado'] === '1' || $_POST['estado'] === 'true')) ? '1' : '0';
        $stmt = $pdo->prepare("INSERT INTO configuracion (clave, valor) VALUES ('sistema_referidos_activo', ?) ON DUPLICATE KEY UPDATE valor = VALUES(valor)");
        $stmt->execute([$nuevoEstado]);

        $msg = ($nuevoEstado === '1') ? 'Sistema de referidos activado exitosamente.' : 'Sistema de referidos desactivado exitosamente.';

        if ($isAjax) {
            header('Content-Type: application/json');
            echo json_encode(['success' => true, 'activo' => ($nuevoEstado === '1'), 'message' => $msg]);
            exit;
        }
        header('Location: ../configuracion.php?success=' . urlencode($msg));
        exit;
    } catch (Exception $e) {
        if ($isAjax) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            exit;
        }
        header('Location: ../configuracion.php?error=' . urlencode($e->getMessage()));
        exit;
    }
}

if ($isAjax) {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Acción no válida']);
    exit;
}

header('Location: ../configuracion.php');
exit;
