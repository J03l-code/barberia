<?php
if (isset($currentUser) && esAdministradorCaja($currentUser)):
    $csrfHistCli = htmlspecialchars(generateCSRFToken(), ENT_QUOTES, 'UTF-8');
?>
<!-- Modal Dashboard Visual de Historial de Cliente (Exclusivo Admin - Estilo Sobrio KORTZEN) -->
<div id="modalDashboardClienteAdmin" data-csrf="<?php echo $csrfHistCli; ?>" style="display:none; position:fixed; inset:0; background:rgba(10,10,12,0.72); z-index:10050; align-items:center; justify-content:center; padding:16px; backdrop-filter:blur(4px);">
    <div style="background:#FFFFFF; border:1px solid #E5E7EB; border-radius:14px; width:100%; max-width:860px; max-height:92vh; display:flex; flex-direction:column; overflow:hidden; box-shadow:0 24px 64px rgba(0,0,0,0.32);">
        <!-- Header ejecutivo monocromático -->
        <div style="background:#111111; color:#FFFFFF; padding:18px 22px; border-bottom:1px solid rgba(255,255,255,0.08); display:flex; justify-content:space-between; align-items:center; gap:14px; flex-wrap:wrap;">
            <div style="min-width:0;">
                <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
                    <h3 id="mdcNombre" style="margin:0; font-size:1.15rem; font-weight:800; color:#FFFFFF; letter-spacing:-0.01em;">Cargando cliente...</h3>
                    <span id="mdcBadgeBloqueado" style="display:none; background:rgba(220,38,38,0.18); color:#FCA5A5; border:1px solid rgba(248,113,113,0.45); font-size:0.66rem; font-weight:800; padding:3px 9px; border-radius:4px; letter-spacing:0.06em; text-transform:uppercase;">
                        <i class="fas fa-lock" style="margin-right:4px;"></i>Bloqueado
                    </span>
                </div>
                <div id="mdcContacto" style="font-size:0.78rem; color:#9CA3AF; margin-top:4px; font-weight:500;"></div>
            </div>
            <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap; flex-shrink:0;">
                <a id="mdcBtnWhatsapp" href="#" target="_blank" style="display:none; background:#16A34A; color:#FFFFFF; text-decoration:none; padding:7px 12px; border-radius:6px; font-size:0.74rem; font-weight:700; white-space:nowrap; align-items:center; gap:6px; border:1px solid rgba(255,255,255,0.1);">
                    <i class="fab fa-whatsapp"></i> WhatsApp
                </a>
                <button type="button" id="mdcBtnBloqueo" style="background:rgba(220,38,38,0.12); color:#FCA5A5; border:1px solid rgba(248,113,113,0.4); padding:7px 12px; border-radius:6px; font-size:0.74rem; font-weight:700; cursor:pointer; white-space:nowrap; display:inline-flex; align-items:center; gap:6px;">
                    <i class="fas fa-lock"></i> Bloquear
                </button>
                <a id="mdcBtnVerFicha" href="#" style="background:rgba(255,255,255,0.08); color:#E5E7EB; text-decoration:none; padding:7px 11px; border-radius:6px; font-size:0.74rem; font-weight:700; white-space:nowrap; display:inline-flex; align-items:center; gap:6px; border:1px solid rgba(255,255,255,0.14);">
                    <i class="fas fa-external-link-alt" style="font-size:0.68rem;"></i> Ficha completa
                </a>
                <button type="button" id="mdcBtnCerrar" aria-label="Cerrar" style="background:transparent; color:#9CA3AF; border:1px solid rgba(255,255,255,0.14); width:32px; height:32px; border-radius:6px; font-size:0.95rem; cursor:pointer; display:inline-flex; align-items:center; justify-content:center;">
                    <i class="fas fa-times"></i>
                </button>
            </div>
        </div>

        <!-- Contenido scrollable -->
        <div id="mdcBody" style="padding:20px 22px; overflow-y:auto; flex:1; display:flex; flex-direction:column; gap:16px; background:#F9FAFB;">
            <div style="text-align:center; padding:32px; color:#6B7280; font-size:0.86rem;">Cargando historial del cliente...</div>
        </div>
    </div>
</div>
<?php endif; ?>
