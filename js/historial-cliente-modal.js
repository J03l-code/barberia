(function () {
    const esc = (t) => String(t ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const money = (n) => '$' + (Number(n) || 0).toFixed(2);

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
            completada: { txt: 'FINALIZADA', bg: '#DCFCE7', fg: '#166534' },
            confirmada: { txt: 'CONFIRMADA', bg: '#DBEAFE', fg: '#1D4ED8' },
            pendiente: { txt: 'PENDIENTE', bg: '#FEF3C7', fg: '#92400E' },
            en_atencion: { txt: 'EN ATENCIÓN', bg: '#E0F2FE', fg: '#0369A1' },
            cancelada: { txt: 'CANCELADA', bg: '#FEE2E2', fg: '#DC2626' },
            no_asistio: { txt: 'NO ASISTIÓ', bg: '#FFEDD5', fg: '#C2410C' }
        };
        const cfg = map[estado] || { txt: String(estado || '').toUpperCase(), bg: '#F1F5F9', fg: '#475569' };
        return `<span style="display:inline-block;padding:3px 8px;border-radius:6px;font-size:0.68rem;font-weight:900;background:${cfg.bg};color:${cfg.fg};">${cfg.txt}</span>`;
    }

    function filtrarCitas(citas, filtro) {
        if (filtro === 'completada') return citas.filter((c) => c.estado === 'completada');
        if (filtro === 'cancelada') return citas.filter((c) => c.estado === 'cancelada');
        if (filtro === 'no_asistio') return citas.filter((c) => c.estado === 'no_asistio');
        if (filtro === 'proximas') {
            const nowStr = new Date().toISOString().slice(0, 16).replace('T', ' ');
            return citas.filter((c) => ['pendiente', 'confirmada', 'en_atencion'].includes(c.estado) && (c.fecha_hora || '') >= nowStr.slice(0, 10));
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
        document.getElementById('mdcContacto').textContent = [cli.telefono, cli.email, `${cli.puntos || 0} pts`].filter(Boolean).join(' · ');
        document.getElementById('mdcBadgeBloqueado').style.display = cli.bloqueado ? 'inline-block' : 'none';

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
            btnBloq.textContent = '🔓 Desbloquear';
            btnBloq.style.background = '#ECFDF5';
            btnBloq.style.color = '#047857';
            btnBloq.style.borderColor = '#A7F3D0';
        } else {
            btnBloq.textContent = '🔒 Bloquear Cliente';
            btnBloq.style.background = '#FEF2F2';
            btnBloq.style.color = '#DC2626';
            btnBloq.style.borderColor = '#FECACA';
        }
        btnBloq.onclick = async () => {
            const bloquear = cli.bloqueado ? 0 : 1;
            let motivo = '';
            if (bloquear) {
                const respPrompt = prompt(`¿Bloquear a ${cli.nombre} para que NO pueda agendar más citas?\nIngresa el motivo (opcional):`, cli.motivo_bloqueo || 'Cancelaciones / inasistencias reiteradas');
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
            alertasHtml += `<div style="background:#FEF2F2;border:1.5px solid #F87171;color:#991B1B;padding:10px 14px;border-radius:10px;font-size:0.82rem;font-weight:800;">🔒 Cliente BLOQUEADO para reservas en línea.${cli.motivo_bloqueo ? ' Motivo: ' + esc(cli.motivo_bloqueo) : ''}</div>`;
        }
        if (k.alerta_cancelaciones || k.no_asistio > 0) {
            const partes = [];
            if (k.canceladas >= 2) partes.push(`ya ha cancelado ${k.canceladas} citas antes`);
            if (k.no_asistio > 0) partes.push(`no asistió ${k.no_asistio} ${k.no_asistio === 1 ? 'vez' : 'veces'}`);
            alertasHtml += `<div style="background:#FFFBEB;border:1.5px solid #F59E0B;color:#92400E;padding:10px 14px;border-radius:10px;font-size:0.82rem;font-weight:800;">⚠️ Alerta de conducta: Este cliente ${partes.join(' y ')}. Tener precaución o confirmar asistencia por WhatsApp.</div>`;
        }

        const pctComp = Math.max(0, Math.min(100, Number(k.tasa_asistencia) || 0));
        const pctCanc = Math.max(0, Math.min(100, Number(k.tasa_cancelacion) || 0));
        const pctNoAs = Math.max(0, Math.min(100, Number(k.tasa_no_asistio) || 0));

        const barberChips = (dash.por_barbero || []).length
            ? dash.por_barbero.map((b) => `<span style="background:#F8FAFC;border:1px solid #E2E8F0;border-radius:8px;padding:5px 10px;font-size:0.74rem;font-weight:700;color:#1E293B;">✂️ ${esc(b.barbero)}: <strong>${b.total}</strong> <small style="color:#16A34A;">(${b.completadas} ✓)</small>${b.canceladas ? ` <small style="color:#DC2626;">(${b.canceladas} ✕)</small>` : ''}${b.no_asistio ? ` <small style="color:#C2410C;">(${b.no_asistio} no asistió)</small>` : ''}</span>`).join('')
            : '<span style="font-size:0.78rem;color:#64748B;">Sin citas registradas aún.</span>';

        const citasFiltradas = filtrarCitas(dash.citas || [], currentFilter);
        const tabs = [
            { id: 'todas', label: `Todas (${k.total})` },
            { id: 'completada', label: `Finalizadas (${k.completadas})` },
            { id: 'cancelada', label: `Canceladas (${k.canceladas})` },
            { id: 'no_asistio', label: `No asistió (${k.no_asistio})` },
            { id: 'proximas', label: `Próximas (${k.proximas})` }
        ];

        const body = document.getElementById('mdcBody');
        body.innerHTML = `
            ${alertasHtml}

            <!-- 6 KPIs -->
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(115px,1fr));gap:8px;">
                <div style="background:#F8FAFC;border:1px solid #E2E8F0;border-radius:10px;padding:10px;text-align:center;">
                    <div style="font-size:0.66rem;font-weight:800;color:#64748B;text-transform:uppercase;">Agendadas</div>
                    <div style="font-size:1.35rem;font-weight:900;color:#111827;">${k.total}</div>
                </div>
                <div style="background:#ECFDF5;border:1px solid #A7F3D0;border-radius:10px;padding:10px;text-align:center;">
                    <div style="font-size:0.66rem;font-weight:800;color:#065F46;text-transform:uppercase;">Finalizadas</div>
                    <div style="font-size:1.35rem;font-weight:900;color:#047857;">${k.completadas}</div>
                </div>
                <div style="background:#FEF2F2;border:1px solid #FECACA;border-radius:10px;padding:10px;text-align:center;">
                    <div style="font-size:0.66rem;font-weight:800;color:#991B1B;text-transform:uppercase;">Canceladas</div>
                    <div style="font-size:1.35rem;font-weight:900;color:#DC2626;">${k.canceladas}</div>
                </div>
                <div style="background:#FFF7ED;border:1px solid #FED7AA;border-radius:10px;padding:10px;text-align:center;">
                    <div style="font-size:0.66rem;font-weight:800;color:#9A3412;text-transform:uppercase;">No Asistió</div>
                    <div style="font-size:1.35rem;font-weight:900;color:#C2410C;">${k.no_asistio}</div>
                </div>
                <div style="background:#EFF6FF;border:1px solid #BFDBFE;border-radius:10px;padding:10px;text-align:center;">
                    <div style="font-size:0.66rem;font-weight:800;color:#1E40AF;text-transform:uppercase;">Próximas</div>
                    <div style="font-size:1.35rem;font-weight:900;color:#1D4ED8;">${k.proximas}</div>
                </div>
                <div style="background:#111827;border-radius:10px;padding:10px;text-align:center;">
                    <div style="font-size:0.66rem;font-weight:800;color:#9CA3AF;text-transform:uppercase;">Invertido</div>
                    <div style="font-size:1.2rem;font-weight:900;color:#FBBF24;">${money(k.total_invertido)}</div>
                </div>
            </div>

            <!-- Barra visual de cumplimiento -->
            <div style="background:#F8FAFC;border:1px solid #E2E8F0;border-radius:10px;padding:12px;">
                <div style="display:flex;justify-content:space-between;font-size:0.74rem;font-weight:800;color:#334155;margin-bottom:6px;flex-wrap:wrap;gap:6px;">
                    <span>Comportamiento de Asistencia</span>
                    <span>🟢 ${pctComp}% Finalizadas · 🔴 ${pctCanc}% Canceladas · 🟠 ${pctNoAs}% No asistió</span>
                </div>
                <div style="height:12px;background:#E2E8F0;border-radius:999px;overflow:hidden;display:flex;">
                    <div style="width:${pctComp}%;background:#10B981;" title="Finalizadas ${pctComp}%"></div>
                    <div style="width:${pctCanc}%;background:#EF4444;" title="Canceladas ${pctCanc}%"></div>
                    <div style="width:${pctNoAs}%;background:#F97316;" title="No asistió ${pctNoAs}%"></div>
                </div>
                <div style="display:flex;flex-wrap:wrap;gap:6px;margin-top:10px;">
                    ${barberChips}
                </div>
            </div>

            <!-- Notas internas del cliente -->
            <div style="background:#FAFAFA;border:1px solid #E5E7EB;border-radius:10px;padding:12px;">
                <label style="display:block;font-size:0.72rem;font-weight:800;color:#334155;text-transform:uppercase;margin-bottom:6px;">📝 Notas Internas del Cliente (solo visible para Admin)</label>
                <div style="display:flex;gap:8px;align-items:flex-start;">
                    <textarea id="mdcNotasCliente" rows="2" placeholder="Ej: No vino y no contestó, cliente puntual, vino pero no pagó..." style="flex:1;border:1.5px solid #CBD5E1;border-radius:8px;padding:8px 10px;font-size:0.82rem;font-family:inherit;resize:vertical;">${esc(cli.notas || '')}</textarea>
                    <button type="button" id="mdcGuardarNotasCli" style="background:#111827;color:#FFF;border:none;border-radius:8px;padding:10px 14px;font-size:0.76rem;font-weight:800;cursor:pointer;white-space:nowrap;">Guardar Nota</button>
                </div>
            </div>

            <!-- Filtros y tabla de citas -->
            <div>
                <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:10px;">
                    ${tabs.map((t) => `<button type="button" data-mdc-filter="${t.id}" style="padding:6px 11px;border-radius:8px;font-size:0.74rem;font-weight:800;cursor:pointer;border:1px solid ${currentFilter === t.id ? '#111827' : '#CBD5E1'};background:${currentFilter === t.id ? '#111827' : '#FFF'};color:${currentFilter === t.id ? '#FFF' : '#334155'};">${t.label}</button>`).join('')}
                </div>
                <div style="overflow-x:auto;border:1px solid #E2E8F0;border-radius:10px;">
                    <table style="width:100%;border-collapse:collapse;font-size:0.78rem;">
                        <thead>
                            <tr style="background:#F8FAFC;text-align:left;color:#475569;">
                                <th style="padding:8px 10px;">Fecha</th>
                                <th style="padding:8px 10px;">Servicio</th>
                                <th style="padding:8px 10px;">Barbero</th>
                                <th style="padding:8px 10px;">Valor</th>
                                <th style="padding:8px 10px;">Estado / Cancelación</th>
                                <th style="padding:8px 10px;">Incidencia / Nota</th>
                            </tr>
                        </thead>
                        <tbody>
                            ${citasFiltradas.length ? citasFiltradas.map((c) => `
                                <tr style="border-top:1px solid #F1F5F9;">
                                    <td style="padding:8px 10px;white-space:nowrap;font-weight:700;">${esc((c.fecha_hora || '').slice(0, 16))}</td>
                                    <td style="padding:8px 10px;">${esc(c.servicio)}</td>
                                    <td style="padding:8px 10px;">${esc(c.barbero)}</td>
                                    <td style="padding:8px 10px;font-weight:800;">${money(c.precio_final)}</td>
                                    <td style="padding:8px 10px;">
                                        ${estadoBadge(c.estado)}
                                        ${c.cancelado_por ? `<div style="font-size:0.68rem;color:#991B1B;margin-top:3px;">Por: ${esc(c.cancelado_por)}${c.fecha_cancelacion ? ' (' + esc(String(c.fecha_cancelacion).slice(0, 16)) + ')' : ''}</div>` : ''}
                                    </td>
                                    <td style="padding:8px 10px;min-width:170px;">
                                        <div style="display:flex;gap:4px;">
                                            <input type="text" data-mdc-cita-nota-input="${c.id}" value="${esc(c.notas_incidencia || '')}" placeholder="Ej: No contestó..." style="flex:1;min-width:110px;border:1px solid #CBD5E1;border-radius:6px;padding:4px 7px;font-size:0.74rem;">
                                            <button type="button" data-mdc-cita-nota-save="${c.id}" style="background:#334155;color:#FFF;border:none;border-radius:6px;padding:4px 8px;font-size:0.7rem;font-weight:700;cursor:pointer;">✓</button>
                                        </div>
                                    </td>
                                </tr>
                            `).join('') : `<tr><td colspan="6" style="padding:18px;text-align:center;color:#64748B;">Sin citas en esta categoría.</td></tr>`}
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
        document.getElementById('mdcBody').innerHTML = '<div style="text-align:center;padding:30px;color:#64748B;">Cargando historial del cliente...</div>';

        try {
            const resp = await fetch('api/cliente_historial.php?cliente_id=' + encodeURIComponent(clienteId));
            const res = await resp.json();
            if (!res.success) throw new Error(res.message || 'No se pudo cargar el historial.');
            renderDashboard(res.dashboard);
        } catch (err) {
            document.getElementById('mdcBody').innerHTML = `<div style="padding:20px;color:#DC2626;text-align:center;font-weight:700;">${esc(err.message)}</div>`;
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
