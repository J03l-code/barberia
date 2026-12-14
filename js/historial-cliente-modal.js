(function () {
    const esc = (t) => String(t ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const money = (n) => '$' + (Number(n) || 0).toFixed(2);
    const dot = (color) => `<span style="display:inline-block;width:7px;height:7px;border-radius:50%;background:${color};margin-right:5px;vertical-align:middle;"></span>`;

    let currentDashboard = null;
    let currentFilter = 'todas';

    function getModal() {
        return document.getElementById('modalDashboardClienteAdmin');
    }

    function cerrarModal() {
        const m = getModal();
        if (m) m.style.display = 'none';
    }

    function estadoBadge(estado) {
        const map = {
            completada: { txt: 'Finalizada', bg: '#ECFDF5', fg: '#047857', bd: '#A7F3D0' },
            confirmada: { txt: 'Confirmada', bg: '#EFF6FF', fg: '#1D4ED8', bd: '#BFDBFE' },
            pendiente: { txt: 'Pendiente', bg: '#FFFBEB', fg: '#B45309', bd: '#FDE68A' },
            en_atencion: { txt: 'En atención', bg: '#F0F9FF', fg: '#0369A1', bd: '#BAE6FD' },
            cancelada: { txt: 'Cancelada', bg: '#FEF2F2', fg: '#B91C1C', bd: '#FECACA' },
            no_asistio: { txt: 'No asistió', bg: '#FFF7ED', fg: '#C2410C', bd: '#FED7AA' }
        };
        const cfg = map[estado] || { txt: String(estado || ''), bg: '#F3F4F6', fg: '#4B5563', bd: '#D1D5DB' };
        return `<span style="display:inline-block;padding:3px 8px;border-radius:4px;font-size:0.68rem;font-weight:800;text-transform:uppercase;letter-spacing:0.04em;background:${cfg.bg};color:${cfg.fg};border:1px solid ${cfg.bd};">${esc(cfg.txt)}</span>`;
    }

    function filtrarCitas(citas, filtro) {
        if (filtro === 'completada') return citas.filter((c) => c.estado === 'completada');
        if (filtro === 'cancelada') return citas.filter((c) => c.estado === 'cancelada');
        if (filtro === 'no_asistio') return citas.filter((c) => c.estado === 'no_asistio');
        if (filtro === 'proximas') {
            const nowStr = new Date().toISOString().slice(0, 10);
            return citas.filter((c) => ['pendiente', 'confirmada', 'en_atencion'].includes(c.estado) && (c.fecha_hora || '') >= nowStr);
        }
        return citas;
    }

    function renderDashboard(dash) {
        currentDashboard = dash;
        const modal = getModal();
        if (!modal) return;

        const cli = dash.cliente;
        const k = dash.kpis;
        const csrf = modal.dataset.csrf || '';

        document.getElementById('mdcNombre').textContent = cli.nombre || 'Cliente';
        document.getElementById('mdcContacto').textContent = [cli.telefono, cli.email, `${cli.puntos || 0} pts`].filter(Boolean).join('  ·  ');
        document.getElementById('mdcBadgeBloqueado').style.display = cli.bloqueado ? 'inline-flex' : 'none';

        const btnWa = document.getElementById('mdcBtnWhatsapp');
        if (cli.whatsapp_url) {
            btnWa.href = cli.whatsapp_url;
            btnWa.style.display = 'inline-flex';
        } else {
            btnWa.style.display = 'none';
        }

        const btnFicha = document.getElementById('mdcBtnVerFicha');
        if (btnFicha) btnFicha.href = 'cliente_detalle.php?id=' + Number(cli.id);

        const btnBloq = document.getElementById('mdcBtnBloqueo');
        if (cli.bloqueado) {
            btnBloq.innerHTML = '<i class="fas fa-unlock"></i> Desbloquear';
            btnBloq.style.background = 'rgba(16,185,129,0.16)';
            btnBloq.style.color = '#6EE7B7';
            btnBloq.style.borderColor = 'rgba(16,185,129,0.45)';
        } else {
            btnBloq.innerHTML = '<i class="fas fa-lock"></i> Bloquear Cliente';
            btnBloq.style.background = 'rgba(220,38,38,0.14)';
            btnBloq.style.color = '#FCA5A5';
            btnBloq.style.borderColor = 'rgba(248,113,113,0.4)';
        }
        btnBloq.onclick = async () => {
            const bloquear = cli.bloqueado ? 0 : 1;
            let motivo = '';
            if (bloquear) {
                const respPrompt = prompt(`¿Bloquear a ${cli.nombre} para que no pueda agendar más citas?\nIngresa el motivo (opcional):`, cli.motivo_bloqueo || 'Cancelaciones / inasistencias reiteradas');
                if (respPrompt === null) return;
                motivo = respPrompt;
            } else {
                if (!confirm(`¿Desbloquear a ${cli.nombre} para permitirle volver a agendar citas?`)) return;
            }
            btnBloq.disabled = true;
            try {
                const fd = new FormData();
                fd.set('action', 'toggle_bloqueo');
                fd.set('cliente_id', cli.id);
                fd.set('bloqueado', String(bloquear));
                fd.set('motivo_bloqueo', motivo);
                fd.set('csrf_token', csrf);
                const r = await fetch('api/cliente_historial.php', { method: 'POST', body: fd });
                const res = await r.json();
                if (!res.success) throw new Error(res.message || 'No se pudo actualizar el bloqueo.');
                renderDashboard(res.dashboard);
            } catch (e) {
                alert(e.message);
            } finally {
                btnBloq.disabled = false;
            }
        };

        let alertasHtml = '';
        if (cli.bloqueado) {
            alertasHtml += `<div style="background:#FFFFFF;border:1px solid #FECACA;border-left:4px solid #DC2626;color:#991B1B;padding:11px 14px;border-radius:8px;font-size:0.8rem;font-weight:700;display:flex;align-items:center;gap:9px;"><i class="fas fa-lock" style="color:#DC2626;"></i><span>Cliente bloqueado para reservas en línea.${cli.motivo_bloqueo ? ' Motivo: ' + esc(cli.motivo_bloqueo) : ''}</span></div>`;
        }
        if (k.alerta_cancelaciones || k.no_asistio > 0) {
            const partes = [];
            if (k.canceladas >= 2) partes.push(`ya ha cancelado ${k.canceladas} citas antes`);
            if (k.no_asistio > 0) partes.push(`no asistió ${k.no_asistio} ${k.no_asistio === 1 ? 'vez' : 'veces'}`);
            alertasHtml += `<div style="background:#FFFFFF;border:1px solid #FDE68A;border-left:4px solid #D97706;color:#92400E;padding:11px 14px;border-radius:8px;font-size:0.8rem;font-weight:700;display:flex;align-items:center;gap:9px;"><i class="fas fa-exclamation-triangle" style="color:#D97706;"></i><span>Alerta de conducta: este cliente ${partes.join(' y ')}. Confirmar asistencia antes del turno.</span></div>`;
        }

        const pctComp = Math.max(0, Math.min(100, Number(k.tasa_asistencia) || 0));
        const pctCanc = Math.max(0, Math.min(100, Number(k.tasa_cancelacion) || 0));
        const pctNoAs = Math.max(0, Math.min(100, Number(k.tasa_no_asistio) || 0));

        const barberChips = (dash.por_barbero || []).length
            ? dash.por_barbero.map((b) => `<span style="background:#F9FAFB;border:1px solid #E5E7EB;border-radius:6px;padding:5px 10px;font-size:0.74rem;font-weight:600;color:#1F2937;display:inline-flex;align-items:center;gap:6px;"><i class="fas fa-cut" style="color:#6B7280;font-size:0.68rem;"></i><span>${esc(b.barbero)}:</span> <strong>${b.total}</strong> <span style="color:#059669;font-size:0.7rem;">(${b.completadas} fin.)</span>${b.canceladas ? `<span style="color:#DC2626;font-size:0.7rem;">(${b.canceladas} canc.)</span>` : ''}${b.no_asistio ? `<span style="color:#C2410C;font-size:0.7rem;">(${b.no_asistio} no asis.)</span>` : ''}</span>`).join('')
            : '<span style="font-size:0.76rem;color:#6B7280;">Sin citas registradas aún.</span>';

        const citasFiltradas = filtrarCitas(dash.citas || [], currentFilter);
        const tabs = [
            { id: 'todas', label: `Todas (${k.total})` },
            { id: 'completada', label: `Finalizadas (${k.completadas})` },
            { id: 'cancelada', label: `Canceladas (${k.canceladas})` },
            { id: 'no_asistio', label: `No asistió (${k.no_asistio})` },
            { id: 'proximas', label: `Próximas (${k.proximas})` }
        ];

        const kpiCard = (label, value, accent, valColor) => `
            <div style="background:#FFFFFF;border:1px solid #E5E7EB;border-top:3px solid ${accent};border-radius:8px;padding:12px 10px;text-align:center;">
                <div style="font-size:0.65rem;font-weight:800;color:#6B7280;text-transform:uppercase;letter-spacing:0.06em;">${label}</div>
                <div style="font-size:1.4rem;font-weight:800;color:${valColor};margin-top:4px;font-variant-numeric:tabular-nums;">${value}</div>
            </div>
        `;

        const body = document.getElementById('mdcBody');
        body.innerHTML = `
            ${alertasHtml}

            <!-- 6 KPIs sobrios con acento superior -->
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(115px,1fr));gap:10px;">
                ${kpiCard('Agendadas', k.total, '#111111', '#111111')}
                ${kpiCard('Finalizadas', k.completadas, '#10B981', '#047857')}
                ${kpiCard('Canceladas', k.canceladas, '#EF4444', '#B91C1C')}
                ${kpiCard('No asistió', k.no_asistio, '#F97316', '#C2410C')}
                ${kpiCard('Próximas', k.proximas, '#3B82F6', '#1D4ED8')}
                <div style="background:#111111;border:1px solid #111111;border-top:3px solid #C0A062;border-radius:8px;padding:12px 10px;text-align:center;">
                    <div style="font-size:0.65rem;font-weight:800;color:#9CA3AF;text-transform:uppercase;letter-spacing:0.06em;">Invertido</div>
                    <div style="font-size:1.25rem;font-weight:800;color:#C0A062;margin-top:4px;font-variant-numeric:tabular-nums;">${money(k.total_invertido)}</div>
                </div>
            </div>

            <!-- Barra visual de cumplimiento sobria -->
            <div style="background:#FFFFFF;border:1px solid #E5E7EB;border-radius:10px;padding:14px 16px;">
                <div style="display:flex;justify-content:space-between;align-items:center;font-size:0.75rem;font-weight:700;color:#111827;margin-bottom:8px;flex-wrap:wrap;gap:8px;">
                    <span style="text-transform:uppercase;letter-spacing:0.04em;font-size:0.7rem;color:#6B7280;font-weight:800;">Comportamiento de Asistencia</span>
                    <span style="display:inline-flex;align-items:center;gap:12px;color:#374151;font-size:0.74rem;flex-wrap:wrap;">
                        <span>${dot('#10B981')}${pctComp}% Finalizadas</span>
                        <span>${dot('#EF4444')}${pctCanc}% Canceladas</span>
                        <span>${dot('#F97316')}${pctNoAs}% No asistió</span>
                    </span>
                </div>
                <div style="height:8px;background:#F3F4F6;border-radius:999px;overflow:hidden;display:flex;">
                    <div style="width:${pctComp}%;background:#10B981;" title="Finalizadas ${pctComp}%"></div>
                    <div style="width:${pctCanc}%;background:#EF4444;" title="Canceladas ${pctCanc}%"></div>
                    <div style="width:${pctNoAs}%;background:#F97316;" title="No asistió ${pctNoAs}%"></div>
                </div>
                <div style="display:flex;flex-wrap:wrap;gap:6px;margin-top:12px;">
                    ${barberChips}
                </div>
            </div>

            <!-- Notas internas del cliente -->
            <div style="background:#FFFFFF;border:1px solid #E5E7EB;border-radius:10px;padding:14px 16px;">
                <label style="display:flex;align-items:center;gap:6px;font-size:0.7rem;font-weight:800;color:#4B5563;text-transform:uppercase;letter-spacing:0.05em;margin-bottom:8px;">
                    <i class="fas fa-sticky-note" style="color:#6B7280;"></i> Notas Internas del Cliente (solo visible para administración)
                </label>
                <div style="display:flex;gap:8px;align-items:flex-start;">
                    <textarea id="mdcNotasCliente" rows="2" placeholder="Ej: No vino y no contestó, cliente puntual, vino pero no pagó..." style="flex:1;border:1px solid #D1D5DB;border-radius:6px;padding:8px 10px;font-size:0.82rem;font-family:inherit;resize:vertical;color:#111827;background:#FAFAFA;">${esc(cli.notas || '')}</textarea>
                    <button type="button" id="mdcGuardarNotasCli" style="background:#111111;color:#FFFFFF;border:none;border-radius:6px;padding:10px 14px;font-size:0.75rem;font-weight:700;cursor:pointer;white-space:nowrap;display:inline-flex;align-items:center;gap:6px;">
                        <i class="fas fa-save"></i> Guardar Nota
                    </button>
                </div>
            </div>

            <!-- Filtros y tabla de citas -->
            <div style="background:#FFFFFF;border:1px solid #E5E7EB;border-radius:10px;padding:14px 16px;">
                <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:12px;">
                    ${tabs.map((t) => `<button type="button" data-mdc-filter="${t.id}" style="padding:6px 12px;border-radius:6px;font-size:0.73rem;font-weight:700;cursor:pointer;border:1px solid ${currentFilter === t.id ? '#111111' : '#D1D5DB'};background:${currentFilter === t.id ? '#111111' : '#FFFFFF'};color:${currentFilter === t.id ? '#FFFFFF' : '#374151'};">${t.label}</button>`).join('')}
                </div>
                <div style="overflow-x:auto;border:1px solid #E5E7EB;border-radius:8px;">
                    <table style="width:100%;border-collapse:collapse;font-size:0.78rem;">
                        <thead>
                            <tr style="background:#F9FAFB;text-align:left;color:#6B7280;font-size:0.7rem;text-transform:uppercase;letter-spacing:0.04em;">
                                <th style="padding:9px 10px;border-bottom:1px solid #E5E7EB;">Fecha</th>
                                <th style="padding:9px 10px;border-bottom:1px solid #E5E7EB;">Servicio</th>
                                <th style="padding:9px 10px;border-bottom:1px solid #E5E7EB;">Barbero</th>
                                <th style="padding:9px 10px;border-bottom:1px solid #E5E7EB;">Valor</th>
                                <th style="padding:9px 10px;border-bottom:1px solid #E5E7EB;">Estado / Cancelación</th>
                                <th style="padding:9px 10px;border-bottom:1px solid #E5E7EB;">Incidencia / Nota</th>
                            </tr>
                        </thead>
                        <tbody>
                            ${citasFiltradas.length ? citasFiltradas.map((c) => `
                                <tr style="border-top:1px solid #F3F4F6;">
                                    <td style="padding:9px 10px;white-space:nowrap;font-weight:700;color:#111827;font-variant-numeric:tabular-nums;">${esc((c.fecha_hora || '').slice(0, 16))}</td>
                                    <td style="padding:9px 10px;color:#1F2937;">${esc(c.servicio)}</td>
                                    <td style="padding:9px 10px;color:#4B5563;">${esc(c.barbero)}</td>
                                    <td style="padding:9px 10px;font-weight:700;color:#111827;font-variant-numeric:tabular-nums;">${money(c.precio_final)}</td>
                                    <td style="padding:9px 10px;">
                                        ${estadoBadge(c.estado)}
                                        ${c.cancelado_por ? `<div style="font-size:0.68rem;color:#991B1B;margin-top:4px;">Por: ${esc(c.cancelado_por)}${c.fecha_cancelacion ? ' (' + esc(String(c.fecha_cancelacion).slice(0, 16)) + ')' : ''}</div>` : ''}
                                    </td>
                                    <td style="padding:9px 10px;min-width:175px;">
                                        <div style="display:flex;gap:5px;">
                                            <input type="text" data-mdc-cita-nota-input="${c.id}" value="${esc(c.notas_incidencia || '')}" placeholder="Ej: No contestó..." style="flex:1;min-width:110px;border:1px solid #D1D5DB;border-radius:6px;padding:5px 8px;font-size:0.74rem;color:#111827;">
                                            <button type="button" data-mdc-cita-nota-save="${c.id}" title="Guardar incidencia" style="background:#111111;color:#FFFFFF;border:none;border-radius:6px;padding:5px 9px;font-size:0.7rem;cursor:pointer;"><i class="fas fa-check"></i></button>
                                        </div>
                                    </td>
                                </tr>
                            `).join('') : `<tr><td colspan="6" style="padding:20px;text-align:center;color:#6B7280;">Sin citas en esta categoría.</td></tr>`}
                        </tbody>
                    </table>
                </div>
            </div>
        `;

        body.querySelectorAll('[data-mdc-filter]').forEach((btn) => {
            btn.addEventListener('click', () => {
                currentFilter = btn.dataset.mdcFilter;
                renderDashboard(currentDashboard);
            });
        });

        const btnSaveCliNota = document.getElementById('mdcGuardarNotasCli');
        if (btnSaveCliNota) {
            btnSaveCliNota.addEventListener('click', async () => {
                btnSaveCliNota.disabled = true;
                try {
                    const fd = new FormData();
                    fd.set('action', 'guardar_notas_cliente');
                    fd.set('cliente_id', cli.id);
                    fd.set('notas', document.getElementById('mdcNotasCliente').value);
                    fd.set('csrf_token', csrf);
                    const res = await (await fetch('api/cliente_historial.php', { method: 'POST', body: fd })).json();
                    if (!res.success) throw new Error(res.message || 'No se pudo guardar');
                    renderDashboard(res.dashboard);
                } catch (e) {
                    alert(e.message);
                } finally {
                    btnSaveCliNota.disabled = false;
                }
            });
        }

        body.querySelectorAll('[data-mdc-cita-nota-save]').forEach((btn) => {
            btn.addEventListener('click', async () => {
                const citaId = btn.dataset.mdcCitaNotaSave;
                const inp = body.querySelector(`[data-mdc-cita-nota-input="${citaId}"]`);
                btn.disabled = true;
                try {
                    const fd = new FormData();
                    fd.set('action', 'guardar_nota_cita');
                    fd.set('cliente_id', cli.id);
                    fd.set('cita_id', citaId);
                    fd.set('notas_incidencia', inp ? inp.value : '');
                    fd.set('csrf_token', csrf);
                    const res = await (await fetch('api/cliente_historial.php', { method: 'POST', body: fd })).json();
                    if (!res.success) throw new Error(res.message || 'No se pudo guardar');
                    renderDashboard(res.dashboard);
                } catch (e) {
                    alert(e.message);
                } finally {
                    btn.disabled = false;
                }
            });
        });
    }

    window.abrirDashboardClienteAdmin = async function (clienteId) {
        const modal = getModal();
        if (!modal || !clienteId) return;
        currentFilter = 'todas';
        modal.style.display = 'flex';
        document.getElementById('mdcNombre').textContent = 'Cargando cliente...';
        document.getElementById('mdcContacto').textContent = '';
        document.getElementById('mdcBody').innerHTML = '<div style="text-align:center;padding:32px;color:#6B7280;font-size:0.86rem;">Cargando historial del cliente...</div>';

        try {
            const resp = await fetch('api/cliente_historial.php?cliente_id=' + encodeURIComponent(clienteId));
            const res = await resp.json();
            if (!res.success) throw new Error(res.message || 'No se pudo cargar el historial.');
            renderDashboard(res.dashboard);
        } catch (err) {
            document.getElementById('mdcBody').innerHTML = `<div style="padding:20px;color:#B91C1C;text-align:center;font-weight:700;">${esc(err.message)}</div>`;
        }
    };

    document.addEventListener('DOMContentLoaded', () => {
        const modal = getModal();
        if (!modal) return;
        document.getElementById('mdcBtnCerrar')?.addEventListener('click', cerrarModal);
        modal.addEventListener('click', (ev) => {
            if (ev.target === modal) cerrarModal();
        });
    });
})();
