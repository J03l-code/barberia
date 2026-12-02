<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/roles_pago.php';
requireLogin();
$currentUser = getCurrentUser();
$pdo = getConnection();

$esAdmin = esAdministradorCaja($currentUser);
$sucursalesFiltro = [];
$barberosFiltro = [];

try {
    $operador = getOperadorVenta($pdo, (int) $currentUser['id']);
    if (isAdminTecnico()) {
        $sucursalesFiltro = query("SELECT id, nombre FROM sucursales WHERE activo = 1 ORDER BY nombre ASC");
    } else {
        $sucursalesFiltro = getUsuarioSucursales($currentUser['id']);
    }
    if ($esAdmin) {
        $paramsB = [];
        $sqlB = "SELECT id, nombre FROM usuarios WHERE activo = 1 AND rol IN ('barbero', 'admin_local', 'admin')"
            . alcanceReporte($operador, 'usuarios', $paramsB, null) . " ORDER BY CASE WHEN rol = 'barbero' THEN 0 ELSE 1 END, nombre ASC";
        $stmtB = $pdo->prepare($sqlB);
        $stmtB->execute($paramsB);
        $barberosFiltro = $stmtB->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Throwable $e) {}

$pageTitle = 'Roles de Pago - Barberos';
include 'includes/header.php';
?>
<link rel="stylesheet" href="css/gestion-operativa.css?v=<?php echo filemtime(__DIR__ . '/css/gestion-operativa.css'); ?>">

<style>
    .rol-card { background: #FFF; border: 1.5px solid #E5E7EB; border-radius: 14px; margin-bottom: 16px; overflow: hidden; box-shadow: 0 2px 10px rgba(0,0,0,0.03); }
    .rol-card-header { padding: 16px 20px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; background: #F8FAFC; border-bottom: 1px solid #E5E7EB; }
    .rol-metrics { display: grid; grid-template-columns: repeat(auto-fit, minmax(135px, 1fr)); gap: 10px; padding: 14px 20px; background: #FFF; }
    .rol-metric { border: 1px solid #F1F5F9; border-radius: 10px; padding: 10px 12px; background: #FAFAFA; }
    .rol-metric-label { font-size: 0.7rem; font-weight: 800; color: #64748B; text-transform: uppercase; }
    .rol-metric-val { font-size: 1.15rem; font-weight: 900; color: #111827; margin-top: 2px; }
    .rol-detail-box { padding: 14px 20px 18px; border-top: 1px dashed #E2E8F0; background: #FFF; }
    @media print {
        .sidebar, .pwa-bottom-nav, .no-print, button { display: none !important; }
        .main-content { margin: 0 !important; padding: 0 !important; }
        .rol-detail-box { display: block !important; }
    }
</style>

<div class="page-header no-print" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;">
    <div>
        <h1 class="page-title">Roles de Pago de Barberos</h1>
        <p style="margin:4px 0 0;color:#64748B;font-size:0.86rem;">Desglose de servicios realizados, comisiones, propinas, ventas de productos y descuentos por compras en rol.</p>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;">
        <a id="rpBtnPdfGeneral" href="api/roles_pago_pdf.php?periodo=semanal" class="btn-primary" style="background:#DC2626;color:#FFF;text-decoration:none;padding:10px 16px;border-radius:8px;font-weight:800;font-size:0.84rem;display:inline-flex;align-items:center;gap:6px;">
            <i class="fas fa-file-pdf"></i> Descargar PDF
        </a>
        <button type="button" onclick="window.print()" class="btn-secondary" style="padding:10px 16px;font-weight:800;">
            <i class="fas fa-print"></i> Imprimir
        </button>
    </div>
</div>

<div class="no-print" style="background:#FFF;border:1px solid #E5E7EB;border-radius:14px;padding:16px;margin-bottom:18px;">
    <div class="kortzen-filtros" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(145px,1fr));gap:10px;align-items:end;">
        <label style="font-size:0.75rem;font-weight:800;color:#334155;">Período
            <select id="rpPeriodo" style="width:100%;height:38px;margin-top:4px;border-radius:8px;border:1.5px solid #CBD5E1;padding:0 8px;font-weight:700;">
                <option value="diario">Hoy</option>
                <option value="semanal" selected>Esta semana</option>
                <option value="mensual">Este mes</option>
                <option value="rango">Rango personalizado</option>
            </select>
        </label>
        <label style="font-size:0.75rem;font-weight:800;color:#334155;">Desde
            <input type="date" id="rpDesde" value="<?php echo date('Y-m-d', strtotime('monday this week')); ?>" style="width:100%;height:38px;margin-top:4px;border-radius:8px;border:1.5px solid #CBD5E1;padding:0 8px;font-weight:700;box-sizing:border-box;">
        </label>
        <label style="font-size:0.75rem;font-weight:800;color:#334155;">Hasta
            <input type="date" id="rpHasta" value="<?php echo date('Y-m-d'); ?>" style="width:100%;height:38px;margin-top:4px;border-radius:8px;border:1.5px solid #CBD5E1;padding:0 8px;font-weight:700;box-sizing:border-box;">
        </label>
        <?php if ($esAdmin): ?>
            <label style="font-size:0.75rem;font-weight:800;color:#334155;">Sucursal
                <select id="rpSucursal" style="width:100%;height:38px;margin-top:4px;border-radius:8px;border:1.5px solid #CBD5E1;padding:0 8px;font-weight:700;">
                    <option value="">Todas</option>
                    <?php foreach ($sucursalesFiltro as $suc): ?>
                        <option value="<?php echo (int) $suc['id']; ?>"><?php echo htmlspecialchars($suc['nombre']); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label style="font-size:0.75rem;font-weight:800;color:#334155;">Barbero
                <select id="rpBarbero" style="width:100%;height:38px;margin-top:4px;border-radius:8px;border:1.5px solid #CBD5E1;padding:0 8px;font-weight:700;">
                    <option value="">Todos</option>
                    <?php foreach ($barberosFiltro as $bf): ?>
                        <option value="<?php echo (int) $bf['id']; ?>"><?php echo htmlspecialchars($bf['nombre']); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        <?php endif; ?>
        <button type="button" id="rpBtnConsultar" style="height:38px;background:#111827;color:#FFF;border:none;border-radius:8px;font-weight:800;cursor:pointer;">Consultar Rol</button>
    </div>
</div>

<div id="rpTotalesBox" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px;margin-bottom:20px;"></div>
<div id="rpListaBarberos"><p style="color:#64748B;text-align:center;padding:30px;">Cargando roles de pago...</p></div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const csrfToken = <?php echo json_encode(generateCSRFToken()); ?>;
    const money = n => '$' + (Number(n) || 0).toFixed(2);
    const esc = t => String(t ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const periodoEl = document.getElementById('rpPeriodo');
    const desdeEl = document.getElementById('rpDesde');
    const hastaEl = document.getElementById('rpHasta');
    const sucEl = document.getElementById('rpSucursal');
    const barbEl = document.getElementById('rpBarbero');

    const cargar = async () => {
        const params = new URLSearchParams({ periodo: periodoEl.value });
        if (periodoEl.value === 'rango') {
            if (desdeEl.value) params.set('desde', desdeEl.value);
            if (hastaEl.value) params.set('hasta', hastaEl.value);
        }
        if (sucEl && sucEl.value) params.set('sucursal_id', sucEl.value);
        if (barbEl && barbEl.value) params.set('barbero_id', barbEl.value);

        const btnPdfGen = document.getElementById('rpBtnPdfGeneral');
        if (btnPdfGen) btnPdfGen.href = 'api/roles_pago_pdf.php?' + params.toString();

        const cont = document.getElementById('rpListaBarberos');
        try {
            const resp = await fetch('api/roles_pago.php?' + params.toString());
            const data = await resp.json();
            if (!data.success) throw new Error(data.message || 'Error cargando roles');
            const r = data.roles;
            desdeEl.value = r.desde;
            hastaEl.value = r.hasta;

            const t = r.totales;
            document.getElementById('rpTotalesBox').innerHTML = `
                <div style="background:#FFF;border:1.5px solid #E5E7EB;border-radius:12px;padding:14px;">
                    <div class="rol-metric-label">Cortes / Servicios (${t.cortes})</div>
                    <div class="rol-metric-val">${money(t.comision_servicios)}</div>
                    <div style="font-size:0.72rem;color:#64748B;">Facturado bruto: ${money(t.facturado_servicios)}</div>
                </div>
                <div style="background:#FFF;border:1.5px solid #E5E7EB;border-radius:12px;padding:14px;">
                    <div class="rol-metric-label">Propinas + Prod.</div>
                    <div class="rol-metric-val" style="color:#047857;">${money(t.propinas + t.comision_productos)}</div>
                    <div style="font-size:0.72rem;color:#64748B;">Propinas: ${money(t.propinas)} · Prod: ${money(t.comision_productos)}</div>
                </div>
                <div style="background:#FFFBEB;border:1.5px solid #FDE68A;border-radius:12px;padding:14px;">
                    <div class="rol-metric-label" style="color:#92400E;">Descuentos Pendientes (Rol)</div>
                    <div class="rol-metric-val" style="color:#B45309;">-${money(t.compras_pendientes)}</div>
                    <div style="font-size:0.72rem;color:#92400E;">Ya descontado: ${money(t.compras_descontadas)}</div>
                </div>
                <div style="background:#111827;border-radius:12px;padding:14px;color:#FFF;">
                    <div class="rol-metric-label" style="color:#CBD5E1;">Total Neto a Pagar</div>
                    <div class="rol-metric-val" style="color:#34D399;font-size:1.35rem;">${money(t.neto_a_pagar)}</div>
                    <div style="font-size:0.72rem;color:#94A3B8;">Período: ${esc(r.desde)} a ${esc(r.hasta)}</div>
                </div>
            `;

            if (!r.barberos.length) {
                cont.innerHTML = '<div style="background:#FFF;border:1px solid #E5E7EB;border-radius:12px;padding:30px;text-align:center;color:#64748B;">No hay barberos ni movimientos en este período.</div>';
                return;
            }

            cont.innerHTML = r.barberos.map(b => `
                <div class="rol-card">
                    <div class="rol-card-header">
                        <div>
                            <div style="font-size:1.05rem;font-weight:900;color:#111827;">${esc(b.nombre)} <span style="font-size:0.75rem;font-weight:700;color:#64748B;">(${esc(b.sucursal)})</span></div>
                            <div style="font-size:0.74rem;color:#475569;margin-top:2px;">Comisiones: ${b.comision_diaria}% Lun-Vie · ${b.comision_finde}% Sáb-Dom · ${b.comision_productos_pct}% Productos</div>
                        </div>
                        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                            <div style="text-align:right;margin-right:4px;">
                                <div style="font-size:0.7rem;font-weight:800;color:#64748B;text-transform:uppercase;">Neto a Pagar</div>
                                <div style="font-size:1.3rem;font-weight:900;color:#047857;">${money(b.neto_a_pagar)}</div>
                            </div>
                            <a href="api/roles_pago_pdf.php?${(() => { const p = new URLSearchParams(params); p.set('barbero_id', b.barbero_id); return p.toString(); })()}" style="background:#DC2626;color:#FFF;text-decoration:none;border-radius:8px;padding:8px 11px;font-size:0.76rem;font-weight:800;display:inline-flex;align-items:center;gap:5px;">
                                <i class="fas fa-file-pdf"></i> PDF
                            </a>
                            <button type="button" class="no-print" onclick="this.closest('.rol-card').querySelector('.rol-detail-box').hidden = !this.closest('.rol-card').querySelector('.rol-detail-box').hidden" style="background:#111827;color:#FFF;border:none;border-radius:8px;padding:8px 12px;font-size:0.76rem;font-weight:800;cursor:pointer;">
                                Ver Desglose
                            </button>
                        </div>
                    </div>
                    <div class="rol-metrics">
                        <div class="rol-metric"><div class="rol-metric-label">Cortes</div><div class="rol-metric-val">${b.cortes}</div></div>
                        <div class="rol-metric"><div class="rol-metric-label">Comisión Servicios</div><div class="rol-metric-val">${money(b.comision_servicios)}</div></div>
                        <div class="rol-metric"><div class="rol-metric-label">Propinas (100%)</div><div class="rol-metric-val" style="color:#047857;">+${money(b.propinas)}</div></div>
                        <div class="rol-metric"><div class="rol-metric-label">Comisión Productos</div><div class="rol-metric-val">${money(b.comision_productos)}</div></div>
                        <div class="rol-metric"><div class="rol-metric-label">Total Devengado</div><div class="rol-metric-val">${money(b.total_devengado)}</div></div>
                        <div class="rol-metric"><div class="rol-metric-label">(-) Compras Pendientes</div><div class="rol-metric-val" style="color:#B45309;">-${money(b.compras_pendientes)}</div></div>
                    </div>
                    <div class="rol-detail-box" hidden>
                        <h4 style="margin:0 0 8px;font-size:0.86rem;font-weight:900;color:#1E293B;">Detalle de Servicios (${b.detalle_servicios.length})</h4>
                        ${b.detalle_servicios.length ? `
                            <div style="overflow-x:auto;margin-bottom:14px;">
                                <table class="table" style="width:100%;font-size:0.78rem;border-collapse:collapse;">
                                    <thead><tr style="background:#F8FAFC;text-align:left;"><th style="padding:7px 8px;">Fecha</th><th style="padding:7px 8px;">Cliente</th><th style="padding:7px 8px;">Servicio</th><th style="padding:7px 8px;">Método</th><th style="padding:7px 8px;">Valor</th><th style="padding:7px 8px;">Comisión</th><th style="padding:7px 8px;">Propina</th></tr></thead>
                                    <tbody>
                                        ${b.detalle_servicios.map(s => `<tr style="border-top:1px solid #F1F5F9;">
                                            <td style="padding:6px 8px;">${esc(s.fecha_hora)}</td>
                                            <td style="padding:6px 8px;font-weight:700;">${esc(s.cliente)}</td>
                                            <td style="padding:6px 8px;">${esc(s.servicio)}${s.adicionales ? ` <small style="color:#0369A1;">(+ ${esc(s.adicionales)})</small>` : ''}</td>
                                            <td style="padding:6px 8px;">${esc(s.metodo_pago)}</td>
                                            <td style="padding:6px 8px;">${money(s.precio)}</td>
                                            <td style="padding:6px 8px;font-weight:800;">${money(s.comision_monto)} (${s.comision_pct}%)</td>
                                            <td style="padding:6px 8px;color:#047857;font-weight:800;">+${money(s.propina)}</td>
                                        </tr>`).join('')}
                                    </tbody>
                                </table>
                            </div>` : '<p style="font-size:0.78rem;color:#64748B;margin:0 0 12px;">Sin servicios completados en este período.</p>'}

                        ${b.detalle_productos.length ? `
                            <h4 style="margin:0 0 8px;font-size:0.86rem;font-weight:900;color:#1E293B;">Ventas de Productos (${b.detalle_productos.length})</h4>
                            <div style="overflow-x:auto;margin-bottom:14px;">
                                <table class="table" style="width:100%;font-size:0.78rem;border-collapse:collapse;">
                                    <thead><tr style="background:#F8FAFC;text-align:left;"><th style="padding:7px 8px;">Fecha</th><th style="padding:7px 8px;">Producto</th><th style="padding:7px 8px;">Cant.</th><th style="padding:7px 8px;">Venta</th><th style="padding:7px 8px;">Comisión</th></tr></thead>
                                    <tbody>
                                        ${b.detalle_productos.map(p => `<tr style="border-top:1px solid #F1F5F9;">
                                            <td style="padding:6px 8px;">${esc(p.fecha)}</td>
                                            <td style="padding:6px 8px;font-weight:700;">${esc(p.producto)}</td>
                                            <td style="padding:6px 8px;">${p.cantidad}</td>
                                            <td style="padding:6px 8px;">${money(p.subtotal)}</td>
                                            <td style="padding:6px 8px;font-weight:800;">${money(p.comision_monto)} (${p.comision_pct}%)</td>
                                        </tr>`).join('')}
                                    </tbody>
                                </table>
                            </div>` : ''}

                        <h4 style="margin:0 0 8px;font-size:0.86rem;font-weight:900;color:#92400E;">Compras de Barbero / Descuentos en Rol (${b.detalle_compras.length})</h4>
                        ${b.detalle_compras.length ? `
                            <div style="overflow-x:auto;">
                                <table class="table" style="width:100%;font-size:0.78rem;border-collapse:collapse;">
                                    <thead><tr style="background:#FFFBEB;text-align:left;"><th style="padding:7px 8px;">Fecha</th><th style="padding:7px 8px;">Producto</th><th style="padding:7px 8px;">Cant.</th><th style="padding:7px 8px;">Total</th><th style="padding:7px 8px;">Estado Rol</th><th style="padding:7px 8px;" class="no-print">Acción</th></tr></thead>
                                    <tbody>
                                        ${b.detalle_compras.map(c => `<tr style="border-top:1px solid #FEF3C7;">
                                            <td style="padding:6px 8px;">${esc((c.fecha || '').slice(0, 16))}</td>
                                            <td style="padding:6px 8px;font-weight:700;">${esc(c.producto)}</td>
                                            <td style="padding:6px 8px;">${Number(c.cantidad)}</td>
                                            <td style="padding:6px 8px;font-weight:800;">-${money(c.total)}</td>
                                            <td style="padding:6px 8px;">${c.estado_rol === 'pendiente_descuento' ? '<span style="color:#B45309;font-weight:800;">Pendiente Rol</span>' : '<span style="color:#047857;font-weight:800;">Descontado</span>'}</td>
                                            <td style="padding:6px 8px;" class="no-print">${c.estado_rol === 'pendiente_descuento' && r.puede_administrar ? `<button type="button" data-rp-descontar="${Number(c.id)}" style="background:#111827;color:#FFF;border:none;border-radius:6px;padding:4px 8px;font-size:0.72rem;font-weight:700;cursor:pointer;">Marcar descontado</button>` : '—'}</td>
                                        </tr>`).join('')}
                                    </tbody>
                                </table>
                            </div>` : '<p style="font-size:0.78rem;color:#64748B;margin:0;">Sin compras registradas en este período.</p>'}
                    </div>
                </div>
            `).join('');

            cont.querySelectorAll('[data-rp-descontar]').forEach(btn => {
                btn.addEventListener('click', async () => {
                    btn.disabled = true;
                    const fd = new FormData();
                    fd.set('action', 'marcar_descontado');
                    fd.set('compra_id', btn.dataset.rpDescontar);
                    fd.set('csrf_token', csrfToken);
                    try {
                        const res = await (await fetch('api/compras_barberos.php', { method: 'POST', body: fd })).json();
                        if (!res.success) throw new Error(res.message || 'No se pudo actualizar');
                        cargar();
                    } catch (err) {
                        alert(err.message);
                        btn.disabled = false;
                    }
                });
            });
        } catch (err) {
            cont.innerHTML = `<div style="padding:20px;color:#DC2626;text-align:center;">${esc(err.message)}</div>`;
        }
    };

    document.getElementById('rpBtnConsultar').addEventListener('click', cargar);
    periodoEl.addEventListener('change', cargar);
    [sucEl, barbEl].forEach(el => el && el.addEventListener('change', cargar));
    cargar();
});
</script>

<?php include 'includes/footer.php'; ?>
