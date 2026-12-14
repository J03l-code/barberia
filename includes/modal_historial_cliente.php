<?php
if (isset($currentUser) && esAdministradorCaja($currentUser)):
    $csrfHistCli = htmlspecialchars(generateCSRFToken(), ENT_QUOTES, 'UTF-8');
?>
<!-- Modal Dashboard Visual de Historial de Cliente (Exclusivo Admin) -->
<div id="modalDashboardClienteAdmin" data-csrf="<?php echo $csrfHistCli; ?>" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.72); z-index:10050; align-items:center; justify-content:center; padding:14px; backdrop-filter:blur(4px);">
    <div style="background:#FFFFFF; border-radius:18px; width:100%; max-width:860px; max-height:92vh; display:flex; flex-direction:column; overflow:hidden; box-shadow:0 25px 60px rgba(0,0,0,0.35);">
        <!-- Header oscuro -->
        <div style="background:#111827; color:#FFFFFF; padding:16px 20px; display:flex; justify-content:space-between; align-items:flex-start; gap:12px;">
            <div style="min-width:0;">
                <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                    <h3 id="mdcNombre" style="margin:0; font-size:1.15rem; font-weight:900; color:#FFFFFF;">Cargando cliente...</h3>
                    <span id="mdcBadgeBloqueado" style="display:none; background:#DC2626; color:#FFF; font-size:0.68rem; font-weight:900; padding:3px 8px; border-radius:999px; letter-spacing:0.5px;">🔒 BLOQUEADO</span>
                </div>
                <div id="mdcContacto" style="font-size:0.78rem; color:#9CA3AF; margin-top:4px;"></div>
            </div>
            <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap; flex-shrink:0;">
                <a id="mdcBtnWhatsapp" href="#" target="_blank" style="display:none; background:#25D366; color:#FFF; text-decoration:none; padding:7px 12px; border-radius:8px; font-size:0.74rem; font-weight:800;">
                    <i class="fab fa-whatsapp"></i> WhatsApp
                </a>
                <button type="button" id="mdcBtnBloqueo" style="background:#FEF2F2; color:#DC2626; border:1px solid #FECACA; padding:7px 12px; border-radius:8px; font-size:0.74rem; font-weight:800; cursor:pointer;">
                    🔒 Bloquear
                </button>
                <a id="mdcBtnVerFicha" href="#" style="background:#374151; color:#FFF; text-decoration:none; padding:7px 10px; border-radius:8px; font-size:0.74rem; font-weight:700;">
                    Ficha completa
                </a>
                <button type="button" id="mdcBtnCerrar" style="background:rgba(255,255,255,0.12); color:#FFF; border:none; width:32px; height:32px; border-radius:8px; font-size:1rem; cursor:pointer;">✕</button>
            </div>
        </div>

        <!-- Contenido scrollable -->
        <div id="mdcBody" style="padding:18px 20px; overflow-y:auto; flex:1; display:flex; flex-direction:column; gap:14px;">
            <div style="text-align:center; padding:30px; color:#64748B;">Cargando historial del cliente...</div>
        </div>
    </div>
</div>
<?php endif; ?>
