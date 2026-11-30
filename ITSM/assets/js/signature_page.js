/*
 * ============================================================================
 *  MY SIGNATURES PAGE - galaw
 * ============================================================================
 *  ANO ITO : Galaw ng admin/signature/signature.php:
 *              - 3 slot: naka-blur na preview (i-click ang mata = 10 segundo),
 *                "Show all", Set as preset, Delete (i-click ulit = kumpirma)
 *              - Rename: i-click ang pangalan (o ✎) -> Enter = save, Esc = cancel
 *              - pad: kulay (4 preset + custom color picker), kapal, Undo (Ctrl+Z), Clear, Save
 *              - phone: Show QR -> realtime status (waiting / connected / received),
 *                countdown 10:00, Copy link, New code
 *  GAMIT   : <script src="../assets/js/signature_pad.js"></script>
 *            <script src="../assets/js/signature_page.js"></script>
 *  DATA    : window.SIGNATURES = { items: [{id, label, preset, source, date, url}], max, realtime }
 *            ?ajax=signature_api&action=list|save|delete|preset|rename|qr
 *  OUTPUT  : Walang return.
 * ============================================================================
 */
(function () {
    const page = document.querySelector('.sg-page');
    if (!page) return;
    const cfg   = window.SIGNATURES || { items: [], max: 3, realtime: '' };
    const $     = id => document.getElementById(id);
    const toast = (m, t) => window.showToast ? showToast(m, t) : alert(m);
    const esc   = s => String(s == null ? '' : s).replace(/[&<>"']/g, c =>
        ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    let items = cfg.items || [], revealAll = false, flashId = 0;
    const revealed = new Map();          // id -> timeout
    let renaming = false;                // habang nagre-rename: huwag i-render ulit ang slots (mawawala ang tina-type)

    function api(action, body) {
        const opt = body === undefined
            ? { credentials: 'same-origin', headers: { Accept: 'application/json' } }
            : { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify(body) };
        return fetch('?ajax=signature_api&action=' + action, opt).then(async res => {
            let d;
            try { d = JSON.parse(await res.text()); } catch (_) { throw new Error(res.redirected ? 'Your session has expired. Please log in again.' : 'Unexpected server response.'); }
            if (!res.ok || !d.success) throw new Error(d.message || 'Something went wrong.');
            return d;
        });
    }

    /* ---------- SLOTS ---------- */
    function render() {
        if (renaming) return;
        const n = items.length, max = cfg.max;
        $('sgUsageText').textContent = `${n} of ${max} used`;
        $('sgUsageFill').style.width = (n / max * 100) + '%';
        $('sgUsage').classList.toggle('is-full', n >= max);
        $('sgFull').classList.toggle('d-none', n < max);
        $('sgAddBody').classList.toggle('d-none', n >= max);
        $('sgRevealAll').disabled = !n;
        $('sgRevealAll').querySelector('span').textContent = revealAll ? 'Hide all' : 'Show all';
        $('sgRevealAll').querySelector('i').className = (revealAll ? 'fa-regular fa-eye-slash' : 'fa-regular fa-eye') + ' me-1';
        if (n >= max) stopQr('full');

        let html = '';
        for (let i = 0; i < max; i++) {
            const s = items[i];
            if (!s) {
                html += `<div class="sg-slot is-empty">
                    <div class="sg-slot-empty"><i class="fa-solid fa-plus"></i><b>Empty slot</b><small>Draw or scan below</small></div>
                </div>`;
                continue;
            }
            const shown = revealAll || revealed.has(s.id);
            const name = s.label || `Signature ${i + 1}`;
            html += `<div class="sg-slot${s.preset ? ' is-preset' : ''}${shown ? ' is-shown' : ''}${s.id === flashId ? ' is-new' : ''}" data-id="${s.id}">
                <div class="sg-slot-head">
                    <button type="button" class="sg-name${s.label ? '' : ' is-default'}" data-rename="${s.id}" title="Rename">
                        <span class="text-truncate">${esc(name)}</span><i class="fa-solid fa-pen"></i>
                    </button>
                    ${s.preset ? '<span class="sg-badge"><i class="fa-solid fa-star me-1"></i>Preset</span>' : ''}
                    <span class="sg-src ms-auto" title="${s.source === 'phone' ? 'Signed on phone' : 'Signed on computer'}"><i class="fa-solid ${s.source === 'phone' ? 'fa-mobile-screen-button' : 'fa-display'}"></i></span>
                </div>
                <button type="button" class="sg-preview" data-reveal="${s.id}" aria-label="${shown ? 'Hide' : 'Show'} ${esc(name)}">
                    <img src="${esc(s.url)}" alt="${esc(name)}" draggable="false">
                    <span class="sg-censor"><i class="fa-regular fa-eye-slash"></i><span>Hidden · click to show</span></span>
                    <span class="sg-eye" aria-hidden="true"><i class="fa-regular ${shown ? 'fa-eye-slash' : 'fa-eye'}"></i></span>
                </button>
                <div class="sg-slot-foot">
                    <small class="text-muted text-truncate">${esc(s.date)}</small>
                    <div class="ms-auto d-flex gap-1">
                        ${s.preset ? '' : `<button type="button" class="sg-act" data-preset="${s.id}" title="Use as preset"><i class="fa-regular fa-star"></i><span>Set as preset</span></button>`}
                        <button type="button" class="sg-act sg-act-del" data-del="${s.id}" title="Delete" aria-label="Delete ${esc(name)}"><i class="fa-regular fa-trash-can"></i></button>
                    </div>
                </div>
            </div>`;
        }
        $('sgSlots').innerHTML = html;
        flashId = 0;
    }

    function reveal(id) {
        if (revealAll) return;
        if (revealed.has(id)) { clearTimeout(revealed.get(id)); revealed.delete(id); render(); return; }
        revealed.set(id, setTimeout(() => { revealed.delete(id); render(); }, 10000));
        render();
    }
    $('sgRevealAll').addEventListener('click', () => {
        revealAll = !revealAll;
        revealed.forEach(t => clearTimeout(t)); revealed.clear();
        render();
    });

    /* ---------- RENAME (inline sa slot) ---------- */
    function startRename(btn) {
        const id = +btn.dataset.rename;
        const s = items.find(x => x.id === id);
        if (!s) return;
        const idx = items.indexOf(s);
        const wrap = document.createElement('div');
        wrap.className = 'sg-rename';
        wrap.innerHTML = `<input type="text" class="form-control form-control-sm" maxlength="40" placeholder="Signature ${idx + 1}"
                              value="${esc(s.label)}" aria-label="Signature name">
            <button type="button" class="sg-rename-ok" title="Save (Enter)" aria-label="Save name"><i class="fa-solid fa-check"></i></button>
            <button type="button" class="sg-rename-x" title="Cancel (Esc)" aria-label="Cancel"><i class="fa-solid fa-xmark"></i></button>`;
        btn.replaceWith(wrap);
        renaming = true;
        const inp = wrap.querySelector('input');
        inp.focus(); inp.select();
        let done = false;
        const cancel = () => { if (done) return; done = true; renaming = false; render(); };
        const save = () => {
            if (done) return;
            const label = inp.value.trim();
            if (label === (s.label || '')) { cancel(); return; }
            done = true;
            inp.disabled = true;
            api('rename', { id, label })
                .then(d => { items = d.items; renaming = false; render(); toast(d.message, 'success'); })
                .catch(err => {
                    toast(err.message, 'danger');
                    done = false; inp.disabled = false; inp.classList.add('is-invalid'); inp.focus();
                });
        };
        inp.addEventListener('keydown', e => {
            if (e.key === 'Enter') { e.preventDefault(); save(); }
            else if (e.key === 'Escape') { e.preventDefault(); cancel(); }
            else inp.classList.remove('is-invalid');
        });
        wrap.querySelector('.sg-rename-ok').addEventListener('mousedown', e => { e.preventDefault(); save(); });
        wrap.querySelector('.sg-rename-x').addEventListener('mousedown', e => { e.preventDefault(); cancel(); });
        inp.addEventListener('blur', () => setTimeout(() => { if (!done && !inp.disabled) save(); }, 0));
    }

    $('sgSlots').addEventListener('click', e => {
        const rn = e.target.closest('[data-rename]');
        if (rn) { startRename(rn); return; }
        const r = e.target.closest('[data-reveal]');
        if (r) { reveal(+r.dataset.reveal); return; }
        const p = e.target.closest('[data-preset]');
        if (p) {
            p.disabled = true;
            api('preset', { id: +p.dataset.preset })
                .then(d => { items = d.items; render(); toast(d.message, 'success'); })
                .catch(err => { p.disabled = false; toast(err.message, 'danger'); });
            return;
        }
        const del = e.target.closest('[data-del]');
        if (del) {
            if (!del.classList.contains('confirm')) {
                $('sgSlots').querySelectorAll('.sg-act-del.confirm').forEach(x => { x.classList.remove('confirm'); x.innerHTML = '<i class="fa-regular fa-trash-can"></i>'; });
                del.classList.add('confirm');
                del.innerHTML = '<i class="fa-regular fa-trash-can me-1"></i>Delete?';
                setTimeout(() => { if (del.isConnected && del.classList.contains('confirm')) { del.classList.remove('confirm'); del.innerHTML = '<i class="fa-regular fa-trash-can"></i>'; } }, 3000);
                return;
            }
            del.disabled = true;
            api('delete', { id: +del.dataset.del })
                .then(d => { items = d.items; render(); toast(d.message, 'success'); })
                .catch(err => { del.disabled = false; toast(err.message, 'danger'); });
            return;
        }
        if (e.target.closest('.sg-slot.is-empty')) {
            $('sgAdd').scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    });

    const reload = id => api('list').then(d => { items = d.items; flashId = id || 0; render(); }).catch(() => {});

    /* ---------- PAD ---------- */
    const pad = SignaturePad($('sgCanvas'), {
        onChange(empty) {
            $('sgUndo').disabled = $('sgClear').disabled = $('sgSave').disabled = empty;
            $('sgHint').classList.toggle('d-none', !empty);
        }
    });
    page.querySelectorAll('.sg-color[data-color]').forEach(b => b.addEventListener('click', () => {
        page.querySelectorAll('.sg-color').forEach(x => x.classList.toggle('active', x === b));
        pad.setColor(b.dataset.color);
    }));
    // Custom na kulay (color picker): ang bilog ay nagiging kulay ng napili
    const pick = $('sgColorPick');
    if (pick) {
        const pickBox = pick.closest('.sg-color');
        const usePick = () => {
            page.querySelectorAll('.sg-color').forEach(x => x.classList.toggle('active', x === pickBox));
            pickBox.style.setProperty('--c', pick.value);
            pickBox.classList.add('is-set');
            pickBox.title = 'Custom color ' + pick.value;
            pad.setColor(pick.value);
        };
        pick.addEventListener('input', usePick);
        pick.addEventListener('change', usePick);
    }
    page.querySelectorAll('.sg-size').forEach(b => b.addEventListener('click', () => {
        page.querySelectorAll('.sg-size').forEach(x => x.classList.toggle('active', x === b));
        pad.setWidth(+b.dataset.w);
    }));
    $('sgUndo').addEventListener('click', () => pad.undo());
    $('sgClear').addEventListener('click', () => pad.clear());
    document.addEventListener('keydown', e => {
        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'z' && !e.target.closest('input, textarea') && !pad.isEmpty()) {
            e.preventDefault(); pad.undo();
        }
    });
    $('sgSave').addEventListener('click', () => {
        const img = pad.toDataURL();
        if (!img) return;
        const btn = $('sgSave');
        window.itsmBusy ? itsmBusy(btn, true) : (btn.disabled = true);
        api('save', { image: img })
            .then(d => {
                const before = new Set(items.map(x => x.id));
                items = d.items;
                const added = items.find(x => !before.has(x.id));
                flashId = added ? added.id : 0;
                pad.clear();
                render();
                toast(d.message, 'success');
                $('sgSlots').scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            })
            .catch(err => toast(err.message, 'danger'))
            .finally(() => { window.itsmBusy ? itsmBusy(btn, false) : null; btn.disabled = pad.isEmpty(); });
    });

    /* ---------- PHONE / QR ---------- */
    const phone = $('sgPhone');
    let es = null, timer = null, left = 0, qrUrl = '';
    function setStatus(state, text) {
        phone.dataset.state = state;
        $('sgStatus').querySelector('.sg-status-text').innerHTML = text;
    }
    function stopQr(reason) {
        clearInterval(timer); timer = null;
        if (es) { es.close(); es = null; }
        if (reason === 'full' || reason === 'done' || reason === 'expired') {
            $('sgQrCover').classList.remove('d-none');
            $('sgCopy').disabled = true;
            $('sgQrShow').innerHTML = '<i class="fa-solid fa-qrcode me-1"></i>' + (reason === 'idle' ? 'Show QR code' : 'New QR code');
        }
        if (reason === 'expired') setStatus('expired', 'This code expired. Get a new one to continue.');
        $('sgQrNew').disabled = true;
    }
    function listen() {
        if (!cfg.realtime || !window.EventSource) {
            setStatus('waiting', 'Waiting for your phone… <a href="#" id="sgRefresh">Refresh</a> after you save on the phone.');
            return;
        }
        es = new EventSource(cfg.realtime);
        es.addEventListener('opened', () => setStatus('connected', '<b>Phone connected.</b> Waiting for you to sign…'));
        es.addEventListener('saved', e => {
            let id = 0; try { id = JSON.parse(e.data).id; } catch (_) {}
            setStatus('done', '<b>Signature received!</b> It was added to your slots.');
            toast('Signature received from your phone.', 'success');
            stopQr('done');
            reload(id);
        });
        es.onerror = () => { /* kusang nagre-reconnect ang EventSource */ };
    }
    function showQr() {
        const btn = $('sgQrShow');
        btn.disabled = true;
        api('qr', {})
            .then(d => {
                stopQr();
                qrUrl = d.url;
                $('sgQrImg').innerHTML = d.qr_svg;
                $('sgQrCover').classList.add('d-none');
                $('sgCopy').disabled = false;
                $('sgQrNew').disabled = false;
                setStatus('waiting', 'Waiting for your phone to scan…');
                left = d.expires_in;
                const tick = () => {
                    $('sgTimer').querySelector('span').textContent = Math.floor(left / 60) + ':' + String(left % 60).padStart(2, '0');
                    $('sgTimer').classList.toggle('is-low', left <= 60);
                    if (left-- <= 0) stopQr('expired');
                };
                tick();
                timer = setInterval(tick, 1000);
                listen();
            })
            .catch(err => toast(err.message, 'danger'))
            .finally(() => { btn.disabled = false; });
    }
    $('sgQrShow').addEventListener('click', showQr);
    $('sgQrNew').addEventListener('click', showQr);
    $('sgCopy').addEventListener('click', () => {
        if (!qrUrl) return;
        (navigator.clipboard ? navigator.clipboard.writeText(qrUrl) : Promise.reject())
            .then(() => toast('Link copied. Open it on your phone.', 'success'))
            .catch(() => window.prompt('Copy this link:', qrUrl));
    });
    phone.addEventListener('click', e => { if (e.target.id === 'sgRefresh') { e.preventDefault(); reload(); } });
    // Pagbalik sa tab: kunin ulit ang listahan (kung may na-save sa phone habang wala)
    document.addEventListener('visibilitychange', () => { if (!document.hidden) reload(); });
    window.addEventListener('beforeunload', () => { if (es) es.close(); });

    render();
})();
