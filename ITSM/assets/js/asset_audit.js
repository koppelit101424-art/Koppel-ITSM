/*
 * ============================================================================
 *  AUDIT & CHECK PAGE  (admin/inventory/asset_audit.php)
 * ============================================================================
 *  ANO ITO : Galaw ng tatlong tab:
 *              1. Physical audit: Start, Scan (keyboard / scanner / camera),
 *                 Found / Not found yet, Undo ng scan, Finish (+ Mark missing)
 *              2. Data check: listahan ng records na hindi tugma
 *              3. Item types: Asset / Consumable
 *
 *  GAMIT   : <script src="../assets/js/asset_audit.js"></script>
 *            (pagkatapos ng asset_tools.js)
 *
 *  DATA    : ?ajax=asset_audit_list | asset_audit_start | asset_audit_get |
 *            asset_audit_scan | asset_audit_undo | asset_audit_finish |
 *            asset_check | asset_type_mode   (includes/asset_api.php)
 *
 *  OUTPUT  : Walang return; ina-update ang page.
 * ============================================================================
 */
(function () {
    'use strict';
    const $ = id => document.getElementById(id);
    if (!$('aaTabAudit')) return;

    const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const toast = (m, t) => (window.showToast ? window.showToast(m, t) : alert(m));
    const STATE = { stock: 'In Stock', deployed: 'Deployed', borrowed: 'Borrowed', installed: 'Installed', repair: 'In Repair',
                    missing: 'Missing', unknown: 'No record' };
    const RES = { found: ['success', 'Found'], moved: ['warning', 'Other area'], unexpected: ['secondary', 'Not on list'] };

    async function api(name, params, isPost) {
        const opts = { credentials: 'same-origin' };
        let url = '?ajax=' + name;
        if (isPost) { opts.method = 'POST'; opts.body = new URLSearchParams(params || {}); }
        else if (params) url += '&' + new URLSearchParams(params).toString();
        const res = await fetch(url, opts);
        const text = await res.text();
        try { return JSON.parse(text); }
        catch (_) { throw new Error(res.redirected ? 'Your session has expired. Please log in again.' : 'Server error. Please try again.'); }
    }
    const itemLabel = r => [r.item_code && r.item_code !== 'N/A' ? r.item_code : '', r.name, [r.brand, r.model].filter(Boolean).join(' '),
                            r.serial_number ? 'SN ' + r.serial_number : ''].filter(Boolean).join(' · ');

    // =====================================================================
    //  1. PHYSICAL AUDIT
    // =====================================================================
    let audit = null;          // kasalukuyang bukas na audit

    async function loadAudits() {
        const d = await api('asset_audit_list');
        const rows = d.rows || [];
        $('aaAuditRows').innerHTML = rows.length ? rows.map(a => `
            <tr role="button" data-audit="${a.audit_id}">
                <td><b>${esc(a.title)}</b></td>
                <td class="small">${esc(a.area || 'All locations')} · ${esc(a.type_name || 'All types')}</td>
                <td class="text-end">${+a.scans}</td>
                <td>${a.status === 'open' ? '<span class="badge text-bg-primary">Open</span>' : '<span class="badge text-bg-light border">Closed</span>'}</td>
                <td class="small text-muted">${esc((a.created_at || '').slice(0, 10))}${a.created_name ? ' · ' + esc(a.created_name) : ''}</td>
            </tr>`).join('') : '<tr><td colspan="5" class="text-muted">No audits yet. Start one on the left.</td></tr>';
    }

    $('aaAuditRows').addEventListener('click', e => {
        const tr = e.target.closest('[data-audit]');
        if (tr) openAudit(tr.dataset.audit);
    });

    $('aaStartForm').addEventListener('submit', async e => {
        e.preventDefault();
        const f = e.target;
        const d = await api('asset_audit_start', {
            title: f.title.value, location_id: f.location_id.value, type_id: f.type_id.value,
            with_desktops: f.with_desktops.checked ? '1' : '0'
        }, true);
        if (!d.success) { toast(d.message || 'Could not start.', 'danger'); return; }
        f.reset();
        openAudit(d.audit_id);
    });

    async function openAudit(id) {
        const d = await api('asset_audit_get', { audit_id: id });
        if (!d.success) { toast(d.message || 'Could not open the audit.', 'danger'); return; }
        audit = d.audit;
        $('aaHome').classList.add('d-none');
        $('aaRun').classList.remove('d-none');
        $('aaRunTitle').textContent = audit.title;
        $('aaRunScope').textContent = (audit.area || 'All locations') + ' · ' + (audit.type_name || 'All types');
        const open = audit.status === 'open';
        $('aaRunStatus').className = 'badge ' + (open ? 'text-bg-primary' : 'text-bg-secondary');
        $('aaRunStatus').textContent = open ? 'Open' : 'Closed';
        $('aaFinishBtn').classList.toggle('d-none', !open);
        $('aaScanCard').classList.toggle('d-none', !open);
        $('aaSetLocWrap').classList.toggle('d-none', !audit.location_id);
        $('aaSetLocName').textContent = audit.area || '';
        $('aaMissAll').disabled = !open;
        history.replaceState(null, '', location.pathname + '?page=inventory/asset_audit&audit=' + audit.audit_id);
        render(d);
        if (open) setTimeout(() => $('aaCode').focus(), 50);
    }

    async function refresh() {
        if (!audit) return;
        const d = await api('asset_audit_get', { audit_id: audit.audit_id });
        if (d.success) render(d);
    }

    function render(d) {
        const open = audit.status === 'open';
        const found = d.found || [], miss = d.missing || [], scans = d.scans || [];
        const other = scans.filter(s => s.result !== 'found').length;
        const deskMiss = d.desk_missing || [];
        const foundN = found.length + scans.filter(s => s.desktop_id && s.result === 'found').length;
        $('aaNExpected').textContent = d.expected_n;
        $('aaNFound').textContent = foundN;
        $('aaNMissing').textContent = miss.length + deskMiss.length;
        $('aaNOther').textContent = other;
        $('aaBar').style.width = (d.expected_n ? Math.round(foundN * 100 / d.expected_n) : 0) + '%';

        // checkbox ng Not found yet: tandaan ang mga inalis ang check
        const unchecked = new Set(Array.from(document.querySelectorAll('.aa-miss:not(:checked)')).map(c => c.value));
        $('aaMissRows').innerHTML = miss.length ? miss.map(r => `
            <tr><td><input type="checkbox" class="form-check-input aa-miss" value="${r.item_id}" ${unchecked.has(String(r.item_id)) ? '' : 'checked'} ${open ? '' : 'disabled'}></td>
                <td><a href="?page=inventory/all_assets&view_item=${r.item_id}" class="text-decoration-none">${esc(itemLabel(r))}</a></td>
                <td class="small">${esc(STATE[r.state] || r.state)}${r.holder ? ' · ' + esc(r.holder) : ''}</td></tr>`).join('')
            : '<tr><td colspan="3" class="text-success small">Everything on the list has been found.</td></tr>';
        $('aaDeskMiss').innerHTML = deskMiss.length
            ? '<b>Desktops not scanned yet (' + deskMiss.length + '):</b> ' + deskMiss.map(x => esc(x.label || '#' + x.desktop_id)).join(', ') : '';
        $('aaFoundRows').innerHTML = found.length ? found.map(r => `<tr><td><i class="bi bi-check2 text-success me-1"></i>${esc(itemLabel(r))}</td></tr>`).join('')
            : '<tr><td class="text-muted small">Nothing found yet.</td></tr>';
        $('aaFeed').innerHTML = scans.length ? scans.map(s => {
            const [tone, txt] = RES[s.result] || ['secondary', s.result];
            const lbl = s.desktop_id ? (s.desktop_label || 'Desktop #' + s.desktop_id) : itemLabel(s);
            return `<li><span class="badge text-bg-${tone} aa-res">${esc(txt)}</span><span class="aa-lbl" title="${esc(lbl)}">${esc(lbl)}${s.note ? ' <span class="text-muted">(' + esc(s.note) + ')</span>' : ''}</span>
                    ${open ? `<button type="button" class="btn btn-sm btn-link text-muted p-0" data-undo="${s.scan_id}" title="Remove this scan"><i class="bi bi-x-lg"></i></button>` : ''}</li>`;
        }).join('') : '<li class="text-muted">No scans yet.</li>';
    }

    $('aaMissAll').addEventListener('change', e => document.querySelectorAll('.aa-miss').forEach(c => { c.checked = e.target.checked; }));

    $('aaFeed').addEventListener('click', async e => {
        const b = e.target.closest('[data-undo]');
        if (!b) return;
        const d = await api('asset_audit_undo', { audit_id: audit.audit_id, scan_id: b.dataset.undo }, true);
        toast(d.message, d.success ? 'success' : 'warning');
        refresh();
    });

    // Isang scan: Enter ng scanner / keyboard, o camera
    let busy = false;
    async function scan(code, pick) {
        if (!audit || busy) return;
        busy = true;
        $('aaChoices').innerHTML = '';
        try {
            const d = await api('asset_audit_scan', {
                audit_id: audit.audit_id, code: code || '', pick_item_id: pick || '',
                set_location: $('aaSetLoc').checked && audit.location_id ? '1' : '0'
            }, true);
            if (d.choices) {
                $('aaChoices').innerHTML = '<div class="small fw-semibold mb-1">' + esc(d.message) + '</div>'
                    + d.choices.map(c => `<button type="button" class="btn btn-sm btn-outline-primary me-1 mb-1" data-pick="${c.item_id}">${esc(c.label)}${+c.is_archived ? ' (archived)' : ''}</button>`).join('');
                return;
            }
            const tone = !d.success ? 'danger' : d.already ? 'secondary' : ({ found: 'success', moved: 'warning', unexpected: 'warning' })[d.result] || 'secondary';
            $('aaLast').innerHTML = `<div class="alert alert-${tone} py-2 mb-0 aa-flash">${esc(d.message)}</div>`;
            if (d.success && !d.already) beep(d.result === 'found');
            else if (!d.success) beep(false);
            refresh();
        } catch (err) {
            toast(err.message, 'danger');
        } finally {
            busy = false;
            $('aaCode').value = '';
            $('aaCode').focus();
        }
    }
    $('aaScanForm').addEventListener('submit', e => { e.preventDefault(); const v = $('aaCode').value.trim(); if (v) scan(v); });
    $('aaChoices').addEventListener('click', e => { const b = e.target.closest('[data-pick]'); if (b) scan('', b.dataset.pick); });

    // Maikling tunog (ok = mataas, hindi = mababa)
    let actx = null;
    function beep(ok) {
        try {
            actx = actx || new (window.AudioContext || window.webkitAudioContext)();
            const o = actx.createOscillator(), g = actx.createGain();
            o.frequency.value = ok ? 880 : 220;
            g.gain.value = 0.08;
            o.connect(g); g.connect(actx.destination);
            o.start(); o.stop(actx.currentTime + (ok ? 0.12 : 0.3));
        } catch (_) { /* walang tunog */ }
    }

    // Camera (BarcodeDetector ng browser; Chrome / Edge / Android)
    let stream = null, camTimer = null;
    if ('BarcodeDetector' in window && navigator.mediaDevices) $('aaCamBtn').classList.remove('d-none');
    $('aaCamBtn').addEventListener('click', async () => {
        const video = $('aaCam');
        if (stream) { stopCam(); return; }
        try {
            const det = new window.BarcodeDetector({ formats: ['qr_code', 'code_128', 'code_39', 'ean_13'] });
            stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } });
            video.srcObject = stream;
            video.classList.remove('d-none');
            await video.play();
            let lastVal = '', lastAt = 0;
            camTimer = setInterval(async () => {
                if (busy) return;
                try {
                    const codes = await det.detect(video);
                    if (!codes.length) return;
                    const v = codes[0].rawValue;
                    if (v === lastVal && Date.now() - lastAt < 3000) return;   // parehong sticker: huwag ulitin
                    lastVal = v; lastAt = Date.now();
                    scan(v);
                } catch (_) { /* susunod na frame */ }
            }, 350);
        } catch (e) {
            toast('Camera is not available: ' + e.message, 'warning');
            stopCam();
        }
    });
    function stopCam() {
        clearInterval(camTimer);
        if (stream) stream.getTracks().forEach(t => t.stop());
        stream = null;
        $('aaCam').classList.add('d-none');
    }
    if (window.itsmNav && window.itsmNav.onLeave) window.itsmNav.onLeave(stopCam);

    $('aaBack').addEventListener('click', () => {
        stopCam();
        audit = null;
        $('aaRun').classList.add('d-none');
        $('aaHome').classList.remove('d-none');
        history.replaceState(null, '', location.pathname + '?page=inventory/asset_audit');
        loadAudits();
    });

    $('aaFinishBtn').addEventListener('click', () => {
        const n = document.querySelectorAll('.aa-miss:checked').length;
        const total = document.querySelectorAll('.aa-miss').length;
        $('aaFinishText').innerHTML = total
            ? `<b>${total}</b> item(s) were not found. <b>${n}</b> checked item(s) will be marked <span class="inv-pill inv-pill-missing">Missing</span>. You can still scan them later; a Missing item that is scanned in any audit goes back to normal.`
            : 'Everything on the list was found. The audit will be closed.';
        $('aaFinishNote').value = '';
        bootstrap.Modal.getOrCreateInstance($('aaFinishModal')).show();
    });
    $('aaFinishGo').addEventListener('click', async () => {
        const p = new URLSearchParams();
        p.append('audit_id', audit.audit_id);
        p.append('note', $('aaFinishNote').value);
        document.querySelectorAll('.aa-miss:checked').forEach(c => p.append('missing_ids[]', c.value));
        $('aaFinishGo').disabled = true;
        try {
            const res = await fetch('?ajax=asset_audit_finish', { method: 'POST', body: p, credentials: 'same-origin' });
            const d = JSON.parse(await res.text());
            toast(d.message, d.success ? 'success' : 'danger');
            if (d.success) {
                bootstrap.Modal.getOrCreateInstance($('aaFinishModal')).hide();
                stopCam();
                openAudit(audit.audit_id);
            }
        } catch (e) { toast('Could not finish the audit. Please try again.', 'danger'); }
        finally { $('aaFinishGo').disabled = false; }
    });

    // =====================================================================
    //  2. DATA CHECK
    // =====================================================================
    async function runChecks() {
        $('aaChecks').innerHTML = '<div class="text-muted"><span class="spinner-border spinner-border-sm me-2"></span>Checking…</div>';
        const d = await api('asset_check');
        if (!d.success) { $('aaChecks').innerHTML = `<div class="text-danger">${esc(d.message)}</div>`; return; }
        const bad = d.checks.filter(c => c.level === 'error').reduce((n, c) => n + c.rows.length, 0);
        $('aaCheckBadge').textContent = bad;
        $('aaCheckBadge').classList.toggle('d-none', !bad);
        $('aaChecks').innerHTML = d.checks.map(c => {
            const n = c.rows.length;
            const link = r => r.kind === 'desktop'
                ? `<a href="?page=inventory/desktops" class="text-decoration-none">${esc(r.label || 'Desktop #' + r.id)}</a>`
                : `<a href="?page=inventory/all_assets&view_item=${r.id}" class="text-decoration-none">${esc(r.label || 'Item #' + r.id)}</a>`;
            return `<div class="dc-item dc-${n ? c.level : 'zero'}">
                <div class="dc-head" data-dc="${esc(c.key)}">
                    <span class="dc-n">${n}</span>
                    <div class="min-w-0 flex-grow-1"><div class="dc-title">${esc(c.title)}</div><div class="dc-hint">${esc(c.hint)}</div></div>
                    ${n ? '<i class="bi bi-chevron-down text-muted"></i>' : '<i class="bi bi-check2-circle text-success"></i>'}
                </div>
                ${n ? `<div class="dc-body d-none"><table class="table table-sm align-middle"><tbody>${c.rows.map(r => `<tr>
                        <td>${link(r)}</td><td class="small text-muted">${esc(r.detail)}</td>
                        <td class="text-end">${r.kind === 'item' && window.openAssetStatus ? `<button type="button" class="btn btn-sm btn-outline-secondary py-0" data-status="${r.id}" data-perm="assets.status">Status…</button>` : ''}</td>
                    </tr>`).join('')}</tbody></table></div>` : ''}
            </div>`;
        }).join('');
    }
    $('aaChecks').addEventListener('click', e => {
        const s = e.target.closest('[data-status]');
        if (s) { window.openAssetStatus([s.dataset.status]); return; }
        const h = e.target.closest('.dc-head');
        if (h && h.nextElementSibling) h.nextElementSibling.classList.toggle('d-none');
    });
    $('aaCheckRun').addEventListener('click', runChecks);
    document.addEventListener('asset:updated', () => { if (!$('aaTabCheck').classList.contains('show')) return; runChecks(); });
    let checked = false;
    $('aaCheckTabBtn').addEventListener('shown.bs.tab', () => { if (!checked) { checked = true; runChecks(); } });

    // =====================================================================
    //  3. ITEM TYPES
    // =====================================================================
    document.querySelectorAll('.aa-type-mode').forEach(sel => sel.addEventListener('change', async () => {
        const d = await api('asset_type_mode', { type_id: sel.dataset.typeId, mode: sel.value }, true);
        toast(d.success ? 'Tracking saved.' : (d.message || 'Could not save.'), d.success ? 'success' : 'danger');
    }));

    // ---------------------------------------------------------------------
    loadAudits();
    const qa = new URLSearchParams(location.search).get('audit');
    if (qa) openAudit(qa);
    // Badge ng Data check kahit hindi pa binubuksan ang tab
    api('asset_check').then(d => {
        if (!d.success) return;
        const bad = d.checks.filter(c => c.level === 'error').reduce((n, c) => n + c.rows.length, 0);
        $('aaCheckBadge').textContent = bad;
        $('aaCheckBadge').classList.toggle('d-none', !bad);
    }).catch(() => {});
})();
