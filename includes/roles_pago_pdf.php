<?php
if (!function_exists('mb_str_split')) {
    function mb_str_split(string $string, int $length = 1, ?string $encoding = null): array
    {
        if ($length < 1) return [];
        if ($string === '') return [];
        preg_match_all('/.{1,' . $length . '}/us', $string, $matches);
        return !empty($matches[0]) ? $matches[0] : (str_split($string, $length) ?: []);
    }
}

/**
 * Convierte el logo PNG/JPG a un stream JPEG RGB compatible con PDF /DCTDecode.
 * Retorna ['data' => string, 'width' => int, 'height' => int] o null si no es posible.
 */
function prepararLogoPdf(?string $logoPath): ?array
{
    if (!$logoPath || !is_file($logoPath) || !function_exists('imagecreatetruecolor')) {
        return null;
    }
    $info = @getimagesize($logoPath);
    if (!$info) return null;

    $src = null;
    if ($info[2] === IMAGETYPE_PNG && function_exists('imagecreatefrompng')) {
        $src = @imagecreatefrompng($logoPath);
    } elseif ($info[2] === IMAGETYPE_JPEG && function_exists('imagecreatefromjpeg')) {
        $src = @imagecreatefromjpeg($logoPath);
    } elseif ($info[2] === IMAGETYPE_WEBP && function_exists('imagecreatefromwebp')) {
        $src = @imagecreatefromwebp($logoPath);
    }
    if (!$src) return null;

    $w = 140;
    $h = 140;
    $dst = imagecreatetruecolor($w, $h);
    // Fondo oscuro igual al encabezado #111827 para que el logo luzca integrado
    $bg = imagecolorallocate($dst, 17, 24, 39);
    imagefill($dst, 0, 0, $bg);
    imagealphablending($dst, true);
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $w, $h, imagesx($src), imagesy($src));

    ob_start();
    imagejpeg($dst, null, 92);
    $jpegData = ob_get_clean();
    imagedestroy($src);
    imagedestroy($dst);

    if (!$jpegData) return null;
    return ['data' => $jpegData, 'width' => $w, 'height' => $h];
}

/**
 * Genera un PDF profesional A4 vertical con el Rol de Pago detallado por barbero y logo KORTZEN.
 */
function generarRolPagoPdf(array $rolesData, ?string $logoPath = null): string
{
    $esc = static function ($s): string {
        $txt = (string) $s;
        $conv = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $txt);
        if ($conv === false) {
            $conv = preg_replace('/[^\x20-\x7E]/', ' ', $txt);
        }
        return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', '', ' '], $conv);
    };

    $drawText = static function (float $x, float $y, string $str, float $size = 9, bool $bold = false, string $rgb = '0.07 0.09 0.15') use ($esc): string {
        $font = $bold ? '/F2' : '/F1';
        return sprintf("%s rg BT %s %.1f Tf %.2f %.2f Td (%s) Tj ET\n", $rgb, $font, $size, $x, $y, $esc($str));
    };

    $drawRect = static function (float $x, float $y, float $w, float $h, string $fillRgb, ?string $strokeRgb = null): string {
        $cmd = sprintf("%s rg %.2f %.2f %.2f %.2f re f\n", $fillRgb, $x, $y, $w, $h);
        if ($strokeRgb !== null) {
            $cmd .= sprintf("%s RG 0.6 w %.2f %.2f %.2f %.2f re S\n", $strokeRgb, $x, $y, $w, $h);
        }
        return $cmd;
    };

    $money = static fn ($n): string => '$' . number_format((float) $n, 2);
    $clip = static function (string $txt, int $max): string {
        $chars = mb_str_split($txt, 1, 'UTF-8');
        if (count($chars) <= $max) return $txt;
        return implode('', array_slice($chars, 0, max(1, $max - 1))) . '.';
    };

    $logo = prepararLogoPdf($logoPath);
    $desde = $rolesData['desde'] ?? date('Y-m-d');
    $hasta = $rolesData['hasta'] ?? date('Y-m-d');
    $fechaEmision = date('d/m/Y H:i');
    $barberos = $rolesData['barberos'] ?? [];

    $paginas = [];

    $iniciarPagina = static function (string $subtitulo) use (&$drawText, &$drawRect, $logo, $desde, $hasta, $fechaEmision): array {
        $c = '';
        // Encabezado ejecutivo oscuro (#111827) en la parte superior A4 (595 x 842)
        $c .= $drawRect(0, 756, 595, 86, '0.07 0.09 0.15');
        if ($logo !== null) {
            $c .= "q 52 0 0 52 34 773 cm /Im1 Do Q\n";
            $titleX = 98;
        } else {
            $titleX = 36;
        }
        $c .= $drawText($titleX, 804, 'KORTZEN BARBERIA', 16, true, '1 1 1');
        $c .= $drawText($titleX, 787, $subtitulo, 9.5, false, '0.80 0.84 0.88');
        $c .= $drawText($titleX, 773, "Periodo: $desde al $hasta", 8.5, true, '0.20 0.83 0.60');
        $c .= $drawText(425, 804, 'EMITIDO', 7.5, true, '0.58 0.64 0.72');
        $c .= $drawText(425, 791, $fechaEmision, 8.5, false, '1 1 1');
        return [$c, 738.0];
    };

    if (empty($barberos)) {
        [$c, $y] = $iniciarPagina('ROL DE PAGO DE BARBEROS');
        $c .= $drawText(36, $y - 30, 'No existen registros de barberos ni movimientos para el periodo seleccionado.', 10.5, false, '0.39 0.45 0.55');
        $paginas[] = $c;
    }

    foreach ($barberos as $b) {
        $nombreBarb = (string) ($b['nombre'] ?? 'Barbero');
        [$c, $y] = $iniciarPagina('ROL DE PAGO Y LIQUIDACION INDIVIDUAL');

        // Ficha del Barbero
        $c .= $drawRect(34, $y - 44, 527, 44, '0.97 0.98 0.99', '0.88 0.91 0.94');
        $c .= $drawText(46, $y - 17, 'BARBERO: ' . $clip($nombreBarb, 34), 11, true, '0.07 0.09 0.15');
        $c .= $drawText(320, $y - 17, 'SUCURSAL: ' . $clip((string) ($b['sucursal'] ?? ''), 28), 9.5, true, '0.20 0.25 0.33');
        $c .= $drawText(46, $y - 34, sprintf(
            'Comisiones configuradas: Lun-Vie %.1f%%  |  Sab-Dom %.1f%%  |  Productos %.1f%%',
            (float) ($b['comision_diaria'] ?? 50),
            (float) ($b['comision_finde'] ?? 50),
            (float) ($b['comision_productos_pct'] ?? 10)
        ), 8.5, false, '0.39 0.45 0.55');
        $y -= 58;

        // 4 Tarjetas Resumen KPI
        $boxW = 124;
        $gap = 10.3;
        $kpis = [
            ['CORTES (' . (int) ($b['cortes'] ?? 0) . ')', $money($b['comision_servicios'] ?? 0), 'Bruto: ' . $money($b['facturado_servicios'] ?? 0), '0.97 0.98 0.99', '0.88 0.91 0.94', '0.07 0.09 0.15', '0.39 0.45 0.55'],
            ['PROPINAS + PROD.', $money(((float) ($b['propinas'] ?? 0)) + ((float) ($b['comision_productos'] ?? 0))), 'Prop: ' . $money($b['propinas'] ?? 0) . ' | Prod: ' . $money($b['comision_productos'] ?? 0), '0.93 0.99 0.96', '0.65 0.95 0.82', '0.02 0.47 0.34', '0.02 0.47 0.34'],
            ['COMPRAS PEND. ROL', '-' . $money($b['compras_pendientes'] ?? 0), 'Ya desc.: ' . $money($b['compras_descontadas'] ?? 0), '1 0.98 0.92', '0.99 0.90 0.54', '0.71 0.33 0.04', '0.57 0.25 0.05'],
            ['NETO A PAGAR', $money($b['neto_a_pagar'] ?? 0), 'Devengado: ' . $money($b['total_devengado'] ?? 0), '0.07 0.09 0.15', '0.07 0.09 0.15', '0.20 0.83 0.60', '0.80 0.84 0.88'],
        ];
        foreach ($kpis as $idx => $kpi) {
            $bx = 34 + $idx * ($boxW + $gap);
            $c .= $drawRect($bx, $y - 54, $boxW, 54, $kpi[3], $kpi[4]);
            $c .= $drawText($bx + 8, $y - 15, $kpi[0], 7.0, true, $idx === 3 ? '0.80 0.84 0.88' : '0.39 0.45 0.55');
            $c .= $drawText($bx + 8, $y - 33, $kpi[1], 12.5, true, $kpi[5]);
            $c .= $drawText($bx + 8, $y - 47, $clip($kpi[2], 24), 6.8, false, $kpi[6]);
        }
        $y -= 72;

        // Helper para tablas paginadas
        $dibujarTabla = static function (string $tituloSec, array $cols, array $anchos, array $filas, string $headerBg = '0.12 0.16 0.23') use (&$paginas, &$c, &$y, $iniciarPagina, $drawText, $drawRect, $nombreBarb): void {
            if ($y < 115) {
                $paginas[] = $c;
                [$c, $y] = $iniciarPagina('ROL DE PAGO - ' . $nombreBarb . ' (Cont.)');
            }
            $c .= $drawText(34, $y, $tituloSec, 10, true, '0.07 0.09 0.15');
            $y -= 10;

            $pintarCabecera = static function () use (&$c, &$y, $cols, $anchos, $headerBg, $drawRect, $drawText): void {
                $c .= $drawRect(34, $y - 20, 527, 20, $headerBg);
                $x = 34;
                foreach ($cols as $i => $col) {
                    $c .= $drawText($x + 5, $y - 13, $col, 7.5, true, '1 1 1');
                    $x += $anchos[$i];
                }
                $y -= 20;
            };
            $pintarCabecera();

            if (empty($filas)) {
                $c .= $drawRect(34, $y - 22, 527, 22, '0.99 0.99 0.99', '0.90 0.92 0.95');
                $c .= $drawText(42, $y - 14, 'Sin movimientos registrados en este periodo.', 8, false, '0.45 0.50 0.58');
                $y -= 32;
                return;
            }

            foreach ($filas as $idx => $fila) {
                if ($y < 70) {
                    $paginas[] = $c;
                    [$c, $y] = $iniciarPagina('ROL DE PAGO - ' . $nombreBarb . ' (Cont.)');
                    $c .= $drawText(34, $y, $tituloSec . ' (Continuacion)', 9.5, true, '0.07 0.09 0.15');
                    $y -= 10;
                    $pintarCabecera();
                }
                $bg = ($idx % 2 === 0) ? '1 1 1' : '0.97 0.98 0.99';
                $c .= $drawRect(34, $y - 18, 527, 18, $bg, '0.91 0.93 0.96');
                $x = 34;
                foreach ($fila as $i => $val) {
                    $c .= $drawText($x + 5, $y - 12, (string) $val, 7.5, false, '0.12 0.16 0.23');
                    $x += $anchos[$i];
                }
                $y -= 18;
            }
            $y -= 14;
        };

        // Tabla 1: Servicios Realizados
        $filasServ = [];
        foreach (($b['detalle_servicios'] ?? []) as $s) {
            $servTxt = (string) ($s['servicio'] ?? '');
            if (!empty($s['adicionales'])) {
                $servTxt .= ' + ' . $s['adicionales'];
            }
            $filasServ[] = [
                substr((string) ($s['fecha_hora'] ?? ''), 0, 16),
                $clip((string) ($s['cliente'] ?? ''), 20),
                $clip($servTxt, 26),
                $clip((string) ($s['metodo_pago'] ?? ''), 12),
                $money($s['precio'] ?? 0),
                $money($s['comision_monto'] ?? 0) . ' (' . (float) ($s['comision_pct'] ?? 0) . '%)',
                '+' . $money($s['propina'] ?? 0),
            ];
        }
        $dibujarTabla(
            '1. DETALLE DE SERVICIOS REALIZADOS (' . count($filasServ) . ')',
            ['FECHA', 'CLIENTE', 'SERVICIO', 'METODO', 'VALOR', 'COMISION', 'PROPINA'],
            [78, 92, 120, 62, 50, 72, 53],
            $filasServ
        );

        // Tabla 2: Ventas de Productos (si hubo)
        $filasProd = [];
        foreach (($b['detalle_productos'] ?? []) as $p) {
            $filasProd[] = [
                substr((string) ($p['fecha'] ?? ''), 0, 16),
                $clip((string) ($p['producto'] ?? ''), 36),
                (string) ((int) ($p['cantidad'] ?? 0)),
                $money($p['subtotal'] ?? 0),
                $money($p['comision_monto'] ?? 0) . ' (' . (float) ($p['comision_pct'] ?? 0) . '%)',
            ];
        }
        if (!empty($filasProd)) {
            $dibujarTabla(
                '2. VENTAS DE PRODUCTOS (' . count($filasProd) . ')',
                ['FECHA', 'PRODUCTO', 'CANT.', 'VENTA', 'COMISION'],
                [95, 215, 47, 75, 95],
                $filasProd
            );
        }

        // Tabla 3: Compras de Barbero / Descuentos en Rol
        $filasComp = [];
        foreach (($b['detalle_compras'] ?? []) as $cb) {
            $estadoTxt = (($cb['estado_rol'] ?? '') === 'pendiente_descuento') ? 'Pendiente Rol' : 'Descontado';
            $filasComp[] = [
                substr((string) ($cb['fecha'] ?? ''), 0, 16),
                $clip((string) ($cb['producto'] ?? ''), 36),
                (string) ((int) ($cb['cantidad'] ?? 0)),
                '-' . $money($cb['total'] ?? 0),
                $estadoTxt,
            ];
        }
        $dibujarTabla(
            '3. COMPRAS DE BARBERO / DESCUENTOS EN ROL (' . count($filasComp) . ')',
            ['FECHA', 'PRODUCTO', 'CANT.', 'TOTAL', 'ESTADO ROL'],
            [95, 215, 47, 75, 95],
            $filasComp,
            '0.47 0.21 0.06'
        );

        // Bloque de Firmas
        if ($y < 95) {
            $paginas[] = $c;
            [$c, $y] = $iniciarPagina('ROL DE PAGO - ' . $nombreBarb . ' (Firmas)');
        }
        $yFirmas = min($y - 16, 110.0);
        if ($yFirmas < 65) $yFirmas = 65.0;
        $c .= sprintf("0.55 G 0.8 w 50 %.2f m 245 %.2f l S\n", $yFirmas, $yFirmas);
        $c .= sprintf("0.55 G 0.8 w 345 %.2f m 540 %.2f l S\n", $yFirmas, $yFirmas);
        $c .= $drawText(75, $yFirmas - 13, 'Firma Administracion / Caja', 8, true, '0.28 0.33 0.41');
        $c .= $drawText(365, $yFirmas - 13, 'Conforme: ' . $clip($nombreBarb, 28), 8, true, '0.28 0.33 0.41');

        $paginas[] = $c;
    }

    // Ensamblar objetos PDF
    $objetos = [
        1 => '<< /Type /Catalog /Pages 2 0 R >>',
        3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
        4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
    ];
    $nextObj = 5;
    $xObjectPart = '';
    if ($logo !== null) {
        $imObj = $nextObj++;
        $objetos[$imObj] = sprintf(
            "<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length %d >>\nstream\n%s\nendstream",
            $logo['width'],
            $logo['height'],
            strlen($logo['data']),
            $logo['data']
        );
        $xObjectPart = " /XObject << /Im1 $imObj 0 R >>";
    }

    $hijos = [];
    $totalPags = count($paginas);
    foreach ($paginas as $i => $pagina) {
        $pageObj = $nextObj++;
        $contentObj = $nextObj++;
        $hijos[] = "$pageObj 0 R";
        $pagina .= $drawText(34, 22, 'KORTZEN Barberia · Rol de Pago Oficial', 7.5, false, '0.45 0.50 0.58');
        $pagina .= $drawText(490, 22, 'Pagina ' . ($i + 1) . ' de ' . $totalPags, 7.5, false, '0.45 0.50 0.58');
        $objetos[$pageObj] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R /F2 4 0 R >>' . $xObjectPart . ' >> /Contents ' . $contentObj . ' 0 R >>';
        $objetos[$contentObj] = '<< /Length ' . strlen($pagina) . " >>\nstream\n" . $pagina . "endstream";
    }
    $objetos[2] = '<< /Type /Pages /Count ' . $totalPags . ' /Kids [' . implode(' ', $hijos) . '] >>';
    ksort($objetos);

    $pdf = "%PDF-1.4\n";
    $offsets = [0];
    foreach ($objetos as $num => $objeto) {
        $offsets[$num] = strlen($pdf);
        $pdf .= "$num 0 obj\n$objeto\nendobj\n";
    }
    $xref = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objetos) + 1) . "\n0000000000 65535 f \n";
    for ($i = 1; $i <= count($objetos); $i++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
    }
    return $pdf . 'trailer << /Size ' . (count($objetos) + 1) . " /Root 1 0 R >>\nstartxref\n$xref\n%%EOF";
}
