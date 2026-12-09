/*
 * ============================================================================
 *  PC INVENTORY (admin/pcinv/devices.php)
 * ============================================================================
 *  ANO ITO : Galaw ng PC Inventory page -- listahan, search/filter, Scan now,
 *            detail modal (edit, link asset, credential vault) at Connect RDP.
 *  DATA    : admin/index.php?ajax=pcinv_*  (admin/pcinv/pcinv_api.php)
 * ============================================================================
 */
(function () {
    const page = document.querySelector('.pci-page');
    if (!page) return;
    const $ = id => document.getElementById(id);
    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const toast = (m, t) => window.showToast ? showToast(m, t) : alert(m);
    const TYPES = { pc: ['fa-display', 'PC'], laptop: ['fa-laptop', 'Laptop'], printer: ['fa-print', 'Printer'], phone: ['fa-phone', 'IP phone'], server: ['fa-server', 'Server'], other: ['fa-microchip', 'Other'] };

    let rows = [], filter = 'all', q = '', can = {}, cur = null, lastOpen = 0;

    const get = (a, extra = '') => fetch(`?ajax=${a}${extra}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } }).then(r => r.json());
    const post = (a, body) => fetch(`?ajax=${a}`, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify(body) }).then(async r => { const d = await r.json(); if (!r.ok || !d.success) throw new Error(d.message || 'Something went wrong.'); return d; });

    /* ---------- LIST ---------- */
    function load(quiet) {
        return get('pcinv_list').then(d => {
            if (!d.success) { if (!quiet) toast(d.message || 'Could not load.', 'danger'); return; }
            rows = d.rows; can = d;
            ['total', 'online', 'offline'].forEach(k => { const el = page.querySelector(`[data-ov="${k}"]`); if (el) el.textContent = d.summary[k]; });
            render();
        }).catch(() => { if (!quiet) toast('Could not load the device list.', 'danger'); });
    }

    function match(r) {
        if (filter === 'online' && !r.online) return false;
        if (filter === 'offline' && r.online) return false;
        if (filter === 'unlinked' && r.item_id) return false;
        if (q) { const hay = (r.display_name + ' ' + r.hostname + ' ' + r.ip + ' ' + r.mac + ' ' + r.user + ' ' + r.vendor + ' ' + r.os).toLowerCase(); if (!hay.includes(q)) return false; }
        return true;
    }

    function render() {
        const list = rows.filter(match);
        if (!list.length) { $('pciRows').innerHTML = `<tr><td colspan="9" class="pci-empty">${rows.length ? 'No devices match.' : 'No devices yet. Run Scan now, or deploy the agent.'}</td></tr>`; return; }
        $('pciRows').innerHTML = list.map(r => {
            const ty = TYPES[r.dtype] || TYPES.pc;
            const name = r.display_name || r.hostname || '(unknown host)';
            const sub = r.display_name && r.hostname ? r.hostname : r.os;
            return `<tr data-id="${r.id}">
                <td><span class="pci-name"><span class="pci-st ${r.online ? 'on' : 'off'}" title="${r.online ? 'Online' : 'Offline'}"></span><i class="fa-solid ${ty[0]} pci-tyico"></i><b>${esc(name)}</b>${r.enroll_state === 'pending' ? ` <span class="pci-pend" title="Registered from ${esc(r.enroll_ip || 'outside the office network')} - not reporting until approved">Pending approval</span>${can.can_edit ? ` <button type="button" class="pci-approve" data-approve="${r.id}">Approve</button>` : ''}` : ''}${r.rename_state === 'pending' || r.rename_state === 'restart' ? ' <i class="fa-solid fa-i-cursor pci-renico" title="Rename in progress"></i>' : ''}</span>${sub ? `<small class="pci-os">${esc(sub)}</small>` : ''}</td>
                <td>${esc(r.ip || '—')}</td>
                <td class="pci-mac">${esc(r.mac || '—')}</td>
                <td>${esc(r.user || '—')}</td>
                <td>${health(r)}</td>
                <td><span class="pci-ty">${ty[1]}</span></td>
                <td>${r.item_id ? `<span class="pci-asset" title="Linked asset"><i class="fa-solid fa-link"></i>${esc(r.item_name || ('#' + r.item_id))}</span>` : '<span class="pci-unl">—</span>'}</td>
                <td><small>${esc(r.last_seen || '—')}</small></td>
                <td class="pci-act-col">
                    ${can.can_rdp && r.rdp_enabled && r.ip && r.online ? `<a class="pci-rico" href="#" data-connect="${r.id}" title="Connect RDP"><i class="fa-solid fa-plug"></i></a>` : ''}
                    <button type="button" class="pci-rico" data-open title="Details"><i class="fa-solid fa-ellipsis"></i></button>
                </td>
            </tr>`;
        }).join('');
    }

    /* Maliit na CPU / RAM / Disk / Internet sa listahan */
    const lvl = p => p >= 90 ? 'bad' : p >= 75 ? 'warn' : 'ok';
    function health(r) {
        const chips = [['CPU', r.cpu_pct], ['RAM', r.ram_pct], ['GPU', r.gpu_pct], ['Disk', r.disk_pct]].filter(x => x[1] != null)
            .map(x => `<span class="pci-hc ${lvl(x[1])}" title="${x[0]} ${x[1]}%${x[0] === 'Disk' ? ' (fullest drive)' : ''}"><em>${x[0]}</em>${x[1]}%</span>`).join('');
        const net = r.internet == null ? '' : `<span class="pci-net ${r.internet ? 'ok' : 'bad'}" title="${r.internet ? 'Internet OK' : 'No internet'}"><i class="fa-solid fa-globe"></i></span>`;
        const usb = r.usb ? `<span class="pci-net usb" title="${r.usb} USB / flash drive plugged in"><i class="fa-brands fa-usb"></i></span>` : '';
        return chips || net || usb ? `<span class="pci-health">${chips}${net}${usb}</span>` : '<span class="pci-unl">—</span>';
    }
    const gb = b => b >= 1e12 ? (b / 1e12).toFixed(2) + ' TB' : (b / 1e9).toFixed(b >= 1e11 ? 0 : 1) + ' GB';
    function bar(label, pct, text) {
        return `<div class="pci-rb"><div class="pci-rb-top"><b>${esc(label)}</b><span>${esc(text)}</span></div><div class="pci-rb-track"><i class="${lvl(pct)}" style="width:${Math.max(0, Math.min(100, pct))}%"></i></div></div>`;
    }
    const parseDisks = d => { try { const k = JSON.parse(d.disks_json || '[]'); return Array.isArray(k) ? k : []; } catch (e) { return []; } };
    const pctOf = (used, total) => total > 0 ? Math.round(100 * used / total) : 0;
    const kpi = (icon, label, value, sub, pct, cls) => `<div class="pci-kpi ${cls || ''}"><div class="pci-kpi-top"><span class="pci-kpi-ico"><i class="fa-solid ${icon}"></i></span><span class="pci-kpi-l">${esc(label)}</span></div>
        <div class="pci-kpi-v">${value}</div>${pct != null ? `<div class="pci-rb-track"><i class="${lvl(pct)}" style="width:${Math.max(0, Math.min(100, pct))}%"></i></div>` : ''}<div class="pci-kpi-s">${sub}</div></div>`;
    const mediaBadge = k => {
        const bus = k.bus || '';
        if (k.media) return `<span class="pci-media ${k.media.toLowerCase()}" title="${k.media === 'SSD' ? 'Solid-state drive' : k.media === 'HDD' ? 'Hard disk (spinning)' : 'Storage class memory'}"><i class="fa-solid ${k.media === 'HDD' ? 'fa-compact-disc' : 'fa-bolt'}"></i>${esc(k.media)}${bus && bus.toUpperCase() !== 'UNKNOWN' ? ' · ' + esc(bus) : ''}</span>`;
        return `<span class="pci-media unk" title="Shown after the PC updates to Koppel PC Monitor 1.3.1">SSD / HDD: not reported yet</span>`;
    };

    const parseHw = d => { try { return JSON.parse(d.hw_json || '{}') || {}; } catch (e) { return {}; } };
    const temp = (t, warnAt) => t == null ? '' : `<span class="pci-temp ${t >= warnAt ? 'hot' : t >= warnAt - 10 ? 'warm' : ''}" title="Temperature"><i class="fa-solid fa-temperature-half"></i>${+t}°C</span>`;
    const RDP_ST = {
        on: '<span class="pci-ok-t">On</span>', policy_on: '<span class="pci-ok-t">On</span> <small>(Group Policy)</small>',
        off: '<span class="pci-bad-t">Off</span> <small>- reinstall Koppel PC Monitor or turn it on in Windows Settings</small>',
        policy_off: '<span class="pci-bad-t">Off by Group Policy</span>', home: '<span class="pci-bad-t">Not supported</span> <small>(Windows Home)</small>',
    };
    const HEALTH = { Healthy: ['ok', 'Healthy'], Warning: ['warn', 'Health warning'], Unhealthy: ['bad', 'Unhealthy - back up now'] };

    function driveCard(k) {
        const used = Math.max(0, k.size - k.free), p = pctOf(used, k.size), l = k.removable ? 'ok' : lvl(p), h = HEALTH[k.health];
        const chips = [
            h ? `<span class="pci-hchip ${h[0]}"><i class="fa-solid ${h[0] === 'ok' ? 'fa-heart-pulse' : 'fa-triangle-exclamation'}"></i>${h[1]}</span>` : '',
            temp(k.temp, 60),
            k.wear != null ? `<span class="pci-hchip ${k.wear >= 90 ? 'bad' : k.wear >= 70 ? 'warn' : ''}" title="How much of the SSD's rated life is used"><i class="fa-solid fa-gauge-high"></i>${+k.wear}% worn</span>` : '',
        ].filter(Boolean).join('');
        return `<div class="pci-drive ${k.removable ? 'usb' : l}">
            <div class="pci-drive-h">
                <span class="pci-drive-ico ${k.removable ? 'usb' : (k.media || '').toLowerCase()}"><i class="fa-${k.removable ? 'brands fa-usb' : 'solid fa-hard-drive'}"></i><b>${esc(k.drive)}</b></span>
                <div class="pci-drive-t"><div><b>${esc(k.label || (k.removable ? 'USB drive' : 'Local Disk'))}</b> <small>(${esc(k.drive)})</small> ${k.removable ? '<span class="pci-media usb"><i class="fa-brands fa-usb"></i>USB / removable</span>' : mediaBadge(k)}</div>
                    <small>${esc([k.model, k.fs].filter(Boolean).join(' · ') || (k.removable ? 'Removable drive' : 'Local drive'))}</small></div>
                ${!k.removable && p >= 90 ? `<span class="pci-low"><i class="fa-solid fa-triangle-exclamation"></i> ${p >= 98 ? 'Full' : 'Low space'}</span>` : ''}
            </div>
            ${chips ? `<div class="pci-drive-chips">${chips}</div>` : ''}
            <div class="pci-drive-bar"><div class="pci-rb-track"><i class="${l}" style="width:${p}%"></i></div><span>${p}% used</span></div>
            <div class="pci-drive-nums"><div><em>Capacity</em><b>${gb(k.size)}</b></div><div><em>Used</em><b>${gb(used)}</b></div><div><em>Free</em><b>${gb(k.free)}</b></div><div title="Free space this PC's user may use (quotas can make it lower than Free)"><em>Available</em><b>${gb(k.avail)}</b></div></div>
        </div>`;
    }

    /* KPI strip sa taas + Storage tab (flash drive = hiwalay, hindi kasama sa kabuuan) */
    function renderRes(d, usbLog) {
        const all = parseDisks(d), disks = all.filter(k => !k.removable), usb = all.filter(k => k.removable), hw = parseHw(d);
        const tot = disks.reduce((t, k) => t + (+k.size || 0), 0), free = disks.reduce((t, k) => t + (+k.free || 0), 0);
        const off = !+d.online;   // patay / walang network: luma na ang CPU/RAM/GPU/Internet
        const has = d.cpu_pct != null || +d.ram_total_mb > 0 || all.length || d.internet != null;
        $('pciKpis').hidden = !has;
        if (has) {
            let h = '';
            const offK = (icon, label) => kpi(icon, label, '—', 'PC is offline', null, 'na');
            if (off) {
                h += offK('fa-microchip', 'CPU') + offK('fa-memory', 'Memory') + offK('fa-display', 'GPU');
            } else {
            h += d.cpu_pct != null ? kpi('fa-microchip', 'CPU', `${+d.cpu_pct}%`, esc(d.cpu ? d.cpu.replace(/\s+with .*$/i, '') : 'Usage'), +d.cpu_pct) : kpi('fa-microchip', 'CPU', '—', 'Not reported', null, 'na');
            if (+d.ram_total_mb > 0) { const p = pctOf(+d.ram_used_mb, +d.ram_total_mb); h += kpi('fa-memory', 'Memory', `${p}%`, `${(d.ram_used_mb / 1024).toFixed(1)} of ${(d.ram_total_mb / 1024).toFixed(1)} GB used`, p); }
            else h += kpi('fa-memory', 'Memory', '—', 'Not reported', null, 'na');
            const g0 = (hw.gpus || [])[0];
            if (d.gpu_pct != null) h += kpi('fa-display', 'GPU', `${+d.gpu_pct}%`, esc(g0 ? g0.name : 'Usage'), +d.gpu_pct);
            else h += kpi('fa-display', 'GPU', '—', g0 ? esc(g0.name) : 'Needs PC Monitor 1.3.2', null, 'na');
            }
            if (disks.length) {
                const p = pctOf(tot - free, tot), full = disks.filter(k => pctOf(k.size - k.free, k.size) >= 90).map(k => k.drive);
                h += kpi('fa-hard-drive', 'Storage', `${p}%`, full.length ? `<b class="pci-warn-t"><i class="fa-solid fa-triangle-exclamation"></i> ${esc(full.join(' '))} almost full</b>` : `${gb(free)} free of ${gb(tot)}`, p);
            } else h += kpi('fa-hard-drive', 'Storage', '—', 'Not reported', null, 'na');
            if (off) h += kpi('fa-power-off', 'Status', 'Offline', d.last_report ? 'Last report ' + esc(d.last_report) : 'Not reporting', null, 'net-bad');
            else if (d.internet != null) h += kpi('fa-globe', 'Internet', +d.internet ? 'Online' : 'Offline', +d.internet ? (d.internet_ms != null ? `${+d.internet_ms} ms response` : 'Reachable') : 'No internet access', null, +d.internet ? 'net-ok' : 'net-bad');
            else h += kpi('fa-globe', 'Internet', '—', 'Not reported', null, 'na');
            $('pciKpis').innerHTML = h;
        }

        // Storage tab
        $('pciTabDiskN').textContent = all.length || '';
        if (!all.length) {
            $('pciStSum').innerHTML = '';
            $('pciDrives').innerHTML = `<div class="pci-noinfo"><i class="fa-solid fa-hard-drive"></i><b>No drive details yet</b><span>${d.disk ? 'Last known: ' + esc(d.disk) + '<br>' : ''}Drive usage appears when Koppel PC Monitor 1.3 or newer reports from this PC.</span></div>`;
            $('pciUsb').innerHTML = '';
            return;
        }
        const up = pctOf(tot - free, tot);
        $('pciStSum').innerHTML = disks.length ? `<div class="pci-st-nums"><div><em>Total capacity</em><b>${gb(tot)}</b></div><div><em>Used</em><b>${gb(tot - free)}</b></div><div><em>Free</em><b>${gb(free)}</b></div><div><em>Drives</em><b>${disks.length}</b></div></div>
            <div class="pci-stack" title="All drives: ${up}% used">${disks.map((k, i) => `<i class="c${i % 5}" style="width:${tot > 0 ? (100 * Math.max(0, k.size - k.free) / tot) : 0}%" title="${esc(k.drive)} used ${gb(Math.max(0, k.size - k.free))}"></i>`).join('')}</div>
            <div class="pci-stack-leg">${disks.map((k, i) => `<span><i class="c${i % 5}"></i>${esc(k.drive)} used</span>`).join('')}<span><i class="free"></i>Free</span>${d.metrics_at ? `<span class="pci-when">as of ${esc(d.metrics_at)}</span>` : ''}</div>` : '';
        $('pciDrives').innerHTML = disks.map(driveCard).join('');
        // USB / flash drive: nakasaksak ngayon + history
        const log = usbLog || [];
        $('pciUsb').innerHTML = (usb.length || log.length) ? `<div class="pci-sub-h"><i class="fa-brands fa-usb"></i> USB / removable drives <small>${usb.length ? usb.length + ' plugged in now' : 'none plugged in now'}</small></div>
            ${usb.length ? `<div class="pci-drives">${usb.map(driveCard).join('')}</div>` : ''}
            ${log.length ? `<div class="pci-card pci-usb-log"><div class="pci-card-h"><i class="fa-solid fa-clock-rotate-left"></i> Recently plugged in</div><table><thead><tr><th>When</th><th>Drive</th><th>Device</th><th>Size</th><th>Signed-in user</th></tr></thead><tbody>
                ${log.map(u => `<tr><td>${esc(u.seen)}</td><td><b>${esc(u.drive)}</b> ${esc(u.label)}</td><td>${esc(u.model || '—')}</td><td>${u.size ? gb(u.size) : '—'}</td><td>${esc(u.user || '—')}</td></tr>`).join('')}</tbody></table></div>` : ''}` : '';
    }

    /* Hardware tab: specs + GPU + temperatura (kung ano ang kaya ng PC) */
    function renderHw(d, ty) {
        const hw = parseHw(d), gpus = hw.gpus || [], disks = parseDisks(d).filter(k => !k.removable);
        const spec = dl([
            ['Processor', d.cpu], ['Memory', d.ram], ['Manufacturer', d.manufacturer], ['Model', d.model],
            ['Serial number', d.serial], ['Device type', ty[1]], ['Disks (summary)', d.disk], ['Agent version', d.agent_ver],
        ]);
        const gpu = gpus.length ? gpus.map(g => `<div class="pci-gpu"><div class="pci-gpu-h"><b>${esc(g.name)}</b>${temp(g.temp, 85)}</div>
                <small>${esc([g.vram_mb ? (g.vram_mb >= 1024 ? (g.vram_mb / 1024).toFixed(g.vram_mb % 1024 ? 1 : 0) + ' GB' : g.vram_mb + ' MB') + ' video memory' : '', g.driver ? 'driver ' + g.driver : ''].filter(Boolean).join(' · '))}</small>
                ${g.pct != null ? `<div class="pci-drive-bar"><div class="pci-rb-track"><i class="${lvl(g.pct)}" style="width:${g.pct}%"></i></div><span>${g.pct}% used</span></div>` : ''}</div>`).join('')
            + (d.gpu_pct != null ? `<div class="pci-hint">Overall GPU usage (busiest engine, like Task Manager): <b>${+d.gpu_pct}%</b></div>` : '')
            : `<div class="pci-none">${d.hw_json ? 'No graphics card reported.' : 'Shown after the PC updates to Koppel PC Monitor 1.3.2.'}</div>`;
        const na = '<span class="pci-na">Not available</span>';
        const trow = (name, val, note) => `<tr><td>${name}</td><td>${val}</td><td><small>${note}</small></td></tr>`;
        const temps = d.hw_json == null ? '<div class="pci-none">Shown after the PC updates to Koppel PC Monitor 1.3.2.</div>' : `<table class="pci-temps"><tbody>
            ${trow('<i class="fa-solid fa-microchip"></i> CPU', na, 'Windows does not share the CPU sensor without a hardware driver.')}
            ${trow('<i class="fa-solid fa-chess-board"></i> Board (ACPI)', hw.board_temp != null ? temp(hw.board_temp, 80) : na, hw.board_temp != null ? 'Motherboard thermal zone - near the CPU on most PCs, not the CPU itself.' : 'This PC has no ACPI thermal sensor.')}
            ${gpus.map(g => trow('<i class="fa-solid fa-display"></i> ' + esc(g.name), g.temp != null ? temp(g.temp, 85) : na, g.temp != null ? 'From the NVIDIA driver.' : 'Only NVIDIA cards report temperature.')).join('')}
            ${disks.map(k => trow('<i class="fa-solid fa-hard-drive"></i> ' + esc(k.drive + ' ' + (k.model || '')), k.temp != null ? temp(k.temp, 60) + (k.temp_max ? ` <small>max ${+k.temp_max}°C</small>` : '') : na, k.temp != null ? 'From the drive (SMART).' : 'This drive does not report temperature.')).join('')}
            ${trow('<i class="fa-solid fa-memory"></i> RAM', na, 'Memory modules have no sensor Windows can read.')}
        </tbody></table>`;
        $('pciHw').innerHTML = `<div class="pci-cards2"><div class="pci-card"><div class="pci-card-h"><i class="fa-solid fa-list"></i> Specs</div><dl class="pci-dl">${spec}</dl></div>
            <div class="pci-card"><div class="pci-card-h"><i class="fa-solid fa-display"></i> Graphics</div>${gpu}</div></div>
            <div class="pci-card"><div class="pci-card-h"><i class="fa-solid fa-temperature-half"></i> Temperatures</div>${temps}</div>`;
    }

    /* ---------- TABS ---------- */
    let tab = 'overview';
    function showTab(t) {
        const btn = modal.querySelector(`.pci-tab[data-tab="${t}"]`);
        if (!btn || btn.hidden) t = 'overview';
        tab = t;
        modal.querySelectorAll('.pci-tab').forEach(b => { const on = b.dataset.tab === t; b.classList.toggle('active', on); b.setAttribute('aria-selected', on ? 'true' : 'false'); });
        modal.querySelectorAll('.pci-pane').forEach(p => { p.hidden = p.dataset.pane !== t; });
        modal.querySelector('.pci-modal-body').scrollTop = 0;
    }
    $('pciTabs').addEventListener('click', e => { const b = e.target.closest('.pci-tab'); if (b) showTab(b.dataset.tab); });
    const dl = rows => rows.filter(x => x[1] != null && x[1] !== '').map(x => `<dt>${esc(x[0])}</dt><dd>${x[2] ? x[1] : esc(x[1])}</dd>`).join('') || '<dd class="pci-none">Nothing reported.</dd>';

    const REN = { pending: ['info', 'Waiting for the PC to apply the new name'], restart: ['warn', 'Renamed - restart the PC to finish'], done: ['ok', 'Renamed'], failed: ['bad', 'Rename failed'] };
    function renderRename(d, canEdit) {
        $('pciRenSec').hidden = !(canEdit && d.source === 'agent');
        const st = REN[d.rename_state];
        const box = $('pciRenState');
        box.hidden = !st || !d.rename_to;
        if (st && d.rename_to) { box.className = 'pci-ren-state ' + st[0]; box.innerHTML = `<b>${esc(d.rename_to)}</b> &mdash; ${esc(d.rename_msg || st[1])}`; }
        $('pciRenName').value = '';
        $('pciRenCancel').hidden = !(d.rename_state === 'pending' || d.rename_state === 'failed');
    }

    /* ---------- CONNECT RDP (v1.3.5) ----------
     * Kinukuha ang koppel-rdp:// link (naka-log sa ITSM) at binubuksan: ang Koppel PC Monitor
     * sa PC ng IT ang magtatanong ng password ng local admin; shadow kapag may naka-login na user. */
    function connectRdp(id, admin) {
        if (askBox) { toast('Still waiting for the user to answer the previous request.', 'warning'); return; }
        const adm = admin ? '&admin=' + encodeURIComponent(admin) : '';
        get('pcinv_rdp', '&mode=link&id=' + id + adm).then(d => {
            if (!d.success) { toast(d.message || 'Cannot connect.', 'danger'); return; }
            if (d.ask) { d.adm = adm; waitAsk(d); return; }  // 1.3.12: Koppel pop-up sa PC ni user muna
            openLink(d);
        }).catch(() => toast('Cannot connect right now.', 'danger'));
    }
    function openLink(d) {
        window.location.href = d.url;
        toast((d.shadow ? 'Joining the user\'s screen. ' : 'Opening a new Remote Desktop session. ')
            + 'Type the password of ' + (d.user || 'the PC\'s local admin') + ' in the Koppel PC Monitor window. '
            + 'Nothing opened? Your PC needs Koppel PC Monitor 1.3.6+.', 'success');
    }

    /* ---------- PAALAM KAY USER (1.3.12) ----------
     * Lumalabas sa PC ni user ang Koppel pop-up na may pangalan mo (Allow / Deny).
     * Dito: maliit na kahon na naghihintay; pagka-Allow saka bubuksan ang koppel-rdp:// link. */
    let askBox = null;
    function waitAsk(d) {
        const box = document.createElement('div');
        box.className = 'pci-ask';
        box.innerHTML = '<div class="pci-ask-spin"></div><div class="pci-ask-body"><strong>Asking the user to allow…</strong>'
            + '<span class="pci-ask-msg"></span></div><div class="pci-ask-act"><button type="button" class="pci-btn" data-ask-cancel>Cancel</button></div>';
        document.body.appendChild(box);
        askBox = box;
        const msg = box.querySelector('.pci-ask-msg');
        const who = d.signed_in ? d.signed_in : 'the user';
        msg.textContent = 'Sending the request to the PC…';
        let timer = null, done = false;
        const finish = (text, kind) => {
            done = true; clearTimeout(timer);
            box.remove(); if (askBox === box) askBox = null;
            if (text) toast(text, kind || 'danger');
        };
        box.querySelector('[data-ask-cancel]').addEventListener('click', () => {
            post('pcinv_rdp&mode=cancel', { req: d.req }).catch(() => {});
            finish('Remote request cancelled.', 'warning');
        });
        const tick = () => {
            if (done) return;
            get('pcinv_rdp', '&mode=status&req=' + encodeURIComponent(d.req) + (d.adm || '')).then(r => {
                if (done) return;
                if (!r.success) { finish(r.message || 'Cannot connect.'); return; }
                if (r.url) {
                    // Pagka-Allow: buksan agad; may button kung hinarangan ng browser
                    box.querySelector('.pci-ask-spin').classList.add('ok');
                    box.querySelector('strong').textContent = 'Allowed by ' + who;
                    msg.textContent = 'Opening Koppel PC Monitor… Nothing opened?';
                    const act = box.querySelector('.pci-ask-act');
                    act.innerHTML = '<button type="button" class="pci-btn pci-btn-primary">Connect now</button><button type="button" class="pci-btn">Close</button>';
                    act.children[0].addEventListener('click', () => { window.location.href = r.url; });
                    act.children[1].addEventListener('click', () => finish(''));
                    done = true;
                    openLink(r);
                    setTimeout(() => { if (box.isConnected) { box.remove(); if (askBox === box) askBox = null; } }, 30000);
                    return;
                }
                if (r.state === 'sending' || r.state === 'waiting') {
                    msg.textContent = r.state === 'sending' ? 'Sending the request to the PC…'
                        : 'Waiting for ' + who + ' to click Allow (' + r.left + ' s)';
                    timer = setTimeout(tick, 1500);
                    return;
                }
                finish(r.message || 'Not allowed.', r.state === 'denied' ? 'warning' : 'danger');
            }).catch(() => { if (!done) timer = setTimeout(tick, 3000); });
        };
        tick();
    }
    $('pciRdp').addEventListener('click', e => { e.preventDefault(); if (cur) connectRdp(cur.id); });

    $('pciRows').addEventListener('click', e => {
        const tr = e.target.closest('tr[data-id]'); if (!tr) return;
        const ap = e.target.closest('[data-approve]');
        if (ap) {
            e.preventDefault(); ap.disabled = true;
            post('pcinv_enroll', { id: +ap.dataset.approve, op: 'approve' }).then(d => { toast(d.message, 'success'); load(true); })
                .catch(err => { toast(err.message, 'danger'); ap.disabled = false; });
            return;
        }
        const con = e.target.closest('[data-connect]');
        if (con) { e.preventDefault(); connectRdp(+con.dataset.connect); return; }
        openModal(+tr.dataset.id);
    });

    /* ---------- SEARCH / FILTER ---------- */
    let qt;
    $('pciSearch').addEventListener('input', e => { clearTimeout(qt); qt = setTimeout(() => { q = e.target.value.trim().toLowerCase(); render(); }, 150); });
    $('pciFilters').addEventListener('click', e => { const b = e.target.closest('.pci-filter'); if (!b) return; filter = b.dataset.f; $('pciFilters').querySelectorAll('.pci-filter').forEach(x => x.classList.toggle('active', x === b)); render(); });

    /* ---------- SCAN NOW ---------- */
    const scanBtn = $('pciScan');
    scanBtn && scanBtn.addEventListener('click', () => {
        scanBtn.disabled = true; scanBtn.classList.add('is-busy');
        post('pcinv_scan', {}).then(d => { toast(d.message, 'success'); load(); })
            .catch(e => toast(e.message, 'danger'))
            .finally(() => { scanBtn.disabled = false; scanBtn.classList.remove('is-busy'); });
    });

    /* ---------- MODAL ---------- */
    const modal = $('pciModal');
    const closeModal = () => { modal.hidden = true; cur = null; };
    modal.querySelectorAll('[data-pci-close]').forEach(b => b.addEventListener('click', closeModal));
    document.addEventListener('keydown', e => { if (e.key === 'Escape' && !modal.hidden) closeModal(); });

    function setStatus(on) {
        $('pciMDot').className = 'pci-dot ' + (on ? 'on' : 'off');
        $('pciMStatus').className = 'pci-status ' + (on ? 'on' : 'off');
        $('pciMStatusText').textContent = on ? 'Online' : 'Offline';
    }

    /* ---------- LIVE: bawat 15 segundo (listahan + status/CPU/RAM ng bukas na PC) ----------
     * Hindi ginagalaw ang mga form (Manage / Passwords) para hindi mabura ang tina-type. */
    const LIVE_KEYS = ['online', 'cpu_pct', 'ram_total_mb', 'ram_used_mb', 'gpu_pct', 'internet', 'internet_ms', 'disks_json', 'hw_json',
                       'last_report', 'last_seen', 'logged_user', 'session_id', 'ip'];
    setInterval(() => {
        if (document.hidden) return;
        load(true);
        if (!cur || modal.hidden) return;
        const id = cur.id;
        get('pcinv_get', '&id=' + id).then(d => {
            if (!d.success || !cur || cur.id !== id || modal.hidden) return;
            LIVE_KEYS.forEach(k => { cur[k] = d.device[k]; });
            setStatus(+cur.online);
            renderRes(cur, d.usb);
            $('pciRdp').hidden = !(d.can_rdp && +cur.rdp_enabled && cur.ip && +cur.online);
        }).catch(() => {});
    }, 15000);

    function openModal(id) {
        get('pcinv_get', '&id=' + id).then(d => {
            if (!d.success) { toast(d.message || 'Not found.', 'danger'); return; }
            cur = d.device; cur.id = +cur.pc_id; can = Object.assign(can, d);
            const ty = TYPES[cur.dtype] || TYPES.pc, on = +cur.online;
            if (lastOpen !== cur.id) { tab = 'overview'; lastOpen = cur.id; }
            $('pciMTitle').textContent = cur.display_name || cur.hostname || '(unknown host)';
            $('pciMSub').textContent = [cur.display_name ? cur.hostname : '', cur.ip, cur.mac].filter(Boolean).join('  ·  ');
            setStatus(on);
            $('pciMIco').innerHTML = `<i class="fa-solid ${ty[0]}"></i>`;
            $('pciMMeta').innerHTML = [
                `<span>${esc(ty[1])}</span>`,
                cur.source === 'agent' ? `<span title="Koppel PC Monitor"><i class="fa-solid fa-shield-halved"></i> Agent ${esc(cur.agent_ver || '')}</span>` : `<span><i class="fa-solid fa-satellite-dish"></i> ${esc(cur.source || 'scan')}</span>`,
                cur.last_report ? `<span><i class="fa-regular fa-clock"></i> Reported ${esc(cur.last_report)}</span>` : (cur.last_seen ? `<span><i class="fa-regular fa-clock"></i> Seen ${esc(cur.last_seen)}</span>` : ''),
                cur.item_name ? `<span class="pci-asset"><i class="fa-solid fa-link"></i>${esc(cur.item_name)}</span>` : '',
            ].filter(Boolean).join('');
            $('pciOvIdent').innerHTML = dl([
                ['Signed-in user', cur.logged_user], ['Domain', cur.domain], ['Operating system', cur.os],
                ['Linked asset', cur.item_name], ['Last report', cur.last_report], ['Last seen', cur.last_seen],
            ]);
            $('pciOvNet').innerHTML = dl([
                ['IP address', cur.ip], ['MAC address', cur.mac], ['Hostname', cur.hostname], ['Vendor (from MAC)', cur.vendor],
                ['Internet', cur.internet == null ? '' : (+cur.internet ? `<span class="pci-ok-t">Reachable</span>${cur.internet_ms != null ? ` · ${+cur.internet_ms} ms` : ''}` : '<span class="pci-bad-t">No access</span>'), true],
                ['Remote Desktop on PC', RDP_ST[cur.rdp_state] || '', true],
                ['RDP from ITSM', +cur.rdp_enabled ? 'Allowed · port ' + (cur.rdp_port || 3389) : 'Not allowed'],
                ['Sign in as', cur.remote_user
                    ? esc(cur.remote_user) + ' <small>(' + ({
                        vault: 'from Passwords · type its password only',
                        domain: 'PC is on the domain · type your domain admin account and password',
                    }[cur.remote_src] || 'local admin of this PC · type its password only') + ')</small>'
                    : '<small>Not known yet - needs Koppel PC Monitor 1.3.4+, or tick "Use for remote" on an admin account in Passwords</small>', true],
                ['Local admins on PC', (cur.local_admins || []).map(a => esc(a.name)
                    + (a.builtin ? ' <small>(built-in)</small>' : '') + (!a.enabled ? ' <small>(disabled)</small>' : '')
                    + (a.signed_in ? ' <small>(signed-in user)</small>' : '')).join(', '), true],
                ['Domain admins on PC', (cur.domain_admins || []).map(a => esc(a.name) + (a.group ? ' <small>(group)</small>' : '')).join(', '), true],
            ]);
            $('pciOvNotes').hidden = !cur.notes;
            $('pciOvNotes').innerHTML = cur.notes ? `<div class="pci-card-h"><i class="fa-regular fa-note-sticky"></i> Notes</div><p>${esc(cur.notes)}</p>` : '';
            renderHw(cur, ty);
            renderRes(cur, d.usb);
            renderRename(cur, d.can_edit);

            // Edit section
            const canEdit = d.can_edit;
            $('pciEditSec').hidden = !canEdit;
            if (canEdit) {
                $('pciFType').value = cur.dtype || 'pc';
                $('pciFHost').value = cur.hostname || '';
                $('pciFHost').disabled = cur.source === 'agent';
                $('pciFHost').title = cur.source === 'agent' ? 'Reported by the PC. Use "Windows computer name" below to rename it.' : '';
                $('pciFDisp').value = cur.display_name || '';
                $('pciFPort').value = cur.rdp_port || 3389;
                $('pciFRdp').checked = +cur.rdp_enabled === 1;
                $('pciFNotes').value = cur.notes || '';
                $('pciFAsset').value = cur.item_name || '';
                $('pciFAsset').dataset.itemId = cur.item_id || '';
                $('pciAssetList').hidden = true;
            }
            // Delete
            $('pciDelete').hidden = !canEdit;
            // RDP
            const rdpOk = d.can_rdp && +cur.rdp_enabled && cur.ip && +cur.online;
            $('pciRdp').hidden = !rdpOk;
            // Credentials
            renderCreds(d.creds || [], d.can_creds, canEdit);
            modal.querySelector('.pci-tab[data-tab="manage"]').hidden = !canEdit;
            modal.querySelector('.pci-tab[data-tab="passwords"]').hidden = $('pciCredSec').hidden;
            $('pciTabCredN').textContent = (d.creds || []).length || '';
            showTab(tab);

            modal.hidden = false;
        }).catch(() => toast('Could not open the device.', 'danger'));
    }

    /* ---------- EDIT SAVE ---------- */
    $('pciSave').addEventListener('click', () => {
        if (!cur) return;
        post('pcinv_save', { id: cur.id, dtype: $('pciFType').value, display_name: $('pciFDisp').value.trim(), hostname: $('pciFHost').value.trim(), notes: $('pciFNotes').value.trim(), rdp_port: +$('pciFPort').value, rdp_enabled: $('pciFRdp').checked ? 1 : 0 })
            .then(d => { toast(d.message, 'success'); load(); closeModal(); })
            .catch(e => toast(e.message, 'danger'));
    });
    /* ---------- RENAME (Windows computer name) ---------- */
    $('pciRenGo').addEventListener('click', () => {
        if (!cur) return;
        const name = $('pciRenName').value.trim().toUpperCase();
        if (!/^(?![0-9]+$)(?!-)[A-Z0-9-]{1,15}$/.test(name) || name.endsWith('-')) { toast('Use 1-15 letters, numbers or hyphens (not only numbers).', 'danger'); return; }
        if (!confirm(`Rename this PC to ${name}? The user will be asked to restart.`)) return;
        post('pcinv_rename', { id: cur.id, name }).then(d => { toast(d.message, 'success'); openModal(cur.id); load(); }).catch(e => toast(e.message, 'danger'));
    });
    $('pciRenCancel').addEventListener('click', () => {
        if (!cur) return;
        post('pcinv_rename', { id: cur.id, name: '' }).then(d => { toast(d.message, 'success'); openModal(cur.id); load(); }).catch(e => toast(e.message, 'danger'));
    });

    $('pciDelete').addEventListener('click', () => {
        if (!cur || !confirm('Remove this device from the inventory? Saved passwords for it are also deleted.')) return;
        post('pcinv_delete', { id: cur.id }).then(d => { toast(d.message, 'success'); load(); closeModal(); }).catch(e => toast(e.message, 'danger'));
    });

    /* ---------- LINK ASSET (search) ---------- */
    let at;
    $('pciFAsset').addEventListener('input', e => {
        clearTimeout(at); const v = e.target.value.trim();
        e.target.dataset.itemId = '';   // binago ang text: kailangang pumili ulit
        if (v.length < 1) { $('pciAssetList').hidden = true; return; }
        at = setTimeout(() => get('pcinv_link', '&q=' + encodeURIComponent(v)).then(d => {
            const ul = $('pciAssetList');
            ul.innerHTML = (d.rows || []).map(r => `<li data-item="${r.item_id}" data-name="${esc(r.name)}">${esc(r.name)}${r.serial ? ` <small>${esc(r.serial)}</small>` : ''}</li>`).join('') || '<li class="pci-none">No match</li>';
            ul.hidden = false;
        }), 180);
    });
    $('pciAssetList').addEventListener('click', e => {
        const li = e.target.closest('li[data-item]'); if (!li) return;
        $('pciFAsset').value = li.dataset.name; $('pciFAsset').dataset.itemId = li.dataset.item; $('pciAssetList').hidden = true;
        post('pcinv_link', { id: cur.id, item_id: +li.dataset.item }).then(d => { toast(d.message, 'success'); load(); }).catch(e => toast(e.message, 'danger'));
    });
    $('pciAssetClear').addEventListener('click', () => {
        if (!cur) return;
        $('pciFAsset').value = ''; $('pciFAsset').dataset.itemId = '';
        post('pcinv_link', { id: cur.id, item_id: 0 }).then(d => { toast(d.message, 'success'); load(); }).catch(e => toast(e.message, 'danger'));
    });

    /* ---------- CREDENTIAL VAULT ---------- */
    let credList = [];
    function renderCreds(creds, canReveal, canEdit) {
        credList = creds;
        $('pciCredSec').hidden = !(canReveal || canEdit);
        $('pciCredAdd').hidden = !canEdit;
        $('pciCreds').innerHTML = creds.map(c => `<li data-cid="${c.id}">
            <div class="pci-cred-main"><b>${esc(c.label || 'Credential')}</b>${+c.use_remote ? '<span class="pci-cred-rem" title="Used as the Connect RDP sign-in">remote</span>' : ''}${c.username ? `<span class="pci-cred-u">${esc(c.username)}</span>` : ''}${c.note ? `<small>${esc(c.note)}</small>` : ''}</div>
            <div class="pci-cred-pw">${c.has_secret ? `<code class="pci-pw" data-pw>••••••••</code>${canReveal ? '<button type="button" class="pci-rico" data-reveal title="Show"><i class="fa-regular fa-eye"></i></button><button type="button" class="pci-rico" data-copy title="Copy"><i class="fa-regular fa-copy"></i></button>' : ''}` : '<span class="pci-unl">no password</span>'}
            ${canEdit ? '<button type="button" class="pci-rico" data-cedit title="Edit"><i class="fa-solid fa-pen"></i></button><button type="button" class="pci-rico" data-cdel title="Delete"><i class="fa-regular fa-trash-can"></i></button>' : ''}</div>
        </li>`).join('') || '<li class="pci-none">No saved passwords.</li>';
    }
    $('pciCreds').addEventListener('click', e => {
        const li = e.target.closest('li[data-cid]'); if (!li) return;
        const cid = +li.dataset.cid;
        if (e.target.closest('[data-reveal]') || e.target.closest('[data-copy]')) {
            const copy = !!e.target.closest('[data-copy]');
            post('pcinv_cred', { op: 'reveal', cred_id: cid }).then(d => {
                if (copy) { navigator.clipboard?.writeText(d.password); toast('Password copied.', 'success'); }
                else { const el = li.querySelector('[data-pw]'); el.textContent = el.textContent.includes('•') ? (d.password || '(empty)') : '••••••••'; }
            }).catch(e => toast(e.message, 'danger'));
        } else if (e.target.closest('[data-cedit]')) credForm(cid, li);
        else if (e.target.closest('[data-cdel]')) { if (confirm('Delete this credential?')) post('pcinv_cred', { op: 'delete', cred_id: cid }).then(() => openModal(cur.id)).catch(e => toast(e.message, 'danger')); }
    });
    $('pciCredAdd').addEventListener('click', () => credForm(0));

    function credForm(cid, li) {
        const box = document.createElement('li');
        box.className = 'pci-cred-form';
        box.innerHTML = `<input type="text" placeholder="Label (e.g. Local admin)" data-cf="label">
            <input type="text" placeholder="Username" data-cf="username" autocomplete="off">
            <input type="password" placeholder="${cid ? 'New password (blank = keep)' : 'Password'}" data-cf="password" autocomplete="new-password">
            <input type="text" placeholder="Note (optional)" data-cf="note">
            <label class="pci-check"><input type="checkbox" data-cf="use_remote"> Use for Connect RDP sign-in (instead of the PC\'s reported local admin)</label>
            <div class="pci-cf-foot"><button type="button" class="pci-btn" data-cf-cancel>Cancel</button><button type="button" class="pci-btn pci-btn-primary" data-cf-save>Save</button></div>`;
        const was = credList.find(c => c.id === cid);
        if (was) {
            ['label', 'username', 'note'].forEach(k => { box.querySelector(`[data-cf="${k}"]`).value = was[k] || ''; });
            box.querySelector('[data-cf="use_remote"]').checked = +was.use_remote === 1;
        } else if (!credList.some(c => +c.use_remote)) box.querySelector('[data-cf="use_remote"]').checked = true;
        if (li) li.replaceWith(box); else $('pciCreds').appendChild(box);
        box.querySelector('[data-cf-cancel]').addEventListener('click', () => openModal(cur.id));
        box.querySelector('[data-cf-save]').addEventListener('click', () => {
            const g = k => box.querySelector(`[data-cf="${k}"]`).value;
            post('pcinv_cred', { op: 'save', cred_id: cid, pc_id: cur.id, label: g('label'), username: g('username'), password: g('password'), note: g('note'), use_remote: box.querySelector('[data-cf="use_remote"]').checked ? 1 : 0 })
                .then(d => { toast(d.message, 'success'); openModal(cur.id); }).catch(e => toast(e.message, 'danger'));
        });
    }

    load();
})();
