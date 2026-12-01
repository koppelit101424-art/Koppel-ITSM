/*
 * ============================================================================
 *  CHANGE LOG FORM - galaw
 * ============================================================================
 *  ANO ITO : New version / Edit / Delete ng change log (AJAX, walang reload).
 *            Ang worker ang nagse-save; hinihintay ang resulta nito.
 *  GAMIT   : kusa (shared/changelog_form.php)
 *  DATA    : ?ajax=changelog ; #changelogModal, #clForm
 *  OUTPUT  : Pinapalitan ang .cl-layout pagka-save.
 * ============================================================================
 */
(function () {
    const listEl = document.getElementById('changelogModal'), mEl = document.getElementById('clForm');
    if (!listEl || !mEl) return;
    const $ = id => document.getElementById(id);
    document.body.appendChild(mEl);                       // labas sa header (z-index)
    const form = mEl.querySelector('form'), body = $('clFBody'), forSel = $('clFFor');
    const F = n => form.elements[n];
    const toast = (m, t) => window.showToast ? showToast(m, t) : alert(m);
    const list = () => bootstrap.Modal.getOrCreateInstance(listEl);
    const modal = bootstrap.Modal.getOrCreateInstance(mEl);
    const LINES = 'li, p, div, h4, blockquote, ol';
    let busy = false, loading = false, before = '', back = '';

    /* ---------- EDITOR ---------- */
    const clearErr = f => { const b = form.querySelector(`[data-field="${f}"]`); if (b) b.classList.remove('is-invalid'); };
    function setErrs(es) {
        Object.keys(es || {}).forEach(f => {
            const b = form.querySelector(`[data-field="${f}"]`);
            if (b) { b.classList.add('is-invalid'); b.querySelector('.an-err').textContent = es[f]; }
        });
        const x = form.querySelector('.is-invalid');
        if (x) { const t = x.querySelector('input, select, .an-rte'); if (t) t.focus(); }
    }
    /* Linya na may "Who sees this": bullet ng pinakalabas na listahan, o block sa pinakalabas */
    function lineOf(node) {
        let el = node && (node.nodeType === 1 ? node : node.parentElement), hit = null;
        while (el && el !== body) {
            if (el.matches(LINES)) hit = el.matches('li') || !hit || !el.querySelector('li, p, h3, h4, blockquote') ? el : hit;
            el = el.parentElement;
        }
        const ol = hit && hit.closest('ol');
        return ol && body.contains(ol) ? ol : hit;                  // numbered list = isang buo
    }
    function pickedLines() {
        const sel = document.getSelection();
        if (!sel.rangeCount || !body.contains(sel.anchorNode)) return [];
        const r = sel.getRangeAt(0), set = new Set();
        if (r.collapsed) { const l = lineOf(sel.anchorNode); return l ? [l] : []; }
        const w = document.createTreeWalker(body, NodeFilter.SHOW_TEXT);
        while (w.nextNode()) if (w.currentNode.nodeValue.trim() && r.intersectsNode(w.currentNode)) {
            const n = w.currentNode;
            if (n === r.endContainer && r.endOffset === 0) continue;
            const l = lineOf(n);
            if (l) set.add(l);
        }
        return [...set];
    }
    const ed = itsmRichEditor({
        body, tb: $('clTb'), onInput: () => clearErr('body'),
        onState: () => { const l = pickedLines()[0]; forSel.value = (l && l.dataset.for) || 'admin'; }
    });
    let keep = [];
    forSel.addEventListener('mousedown', () => { keep = pickedLines(); });
    forSel.addEventListener('keydown', () => { if (!keep.length) keep = pickedLines(); });
    forSel.addEventListener('change', () => {
        const ls = (keep.length ? keep : pickedLines()).filter(l => body.contains(l));
        keep = [];
        if (!ls.length) { toast('Click a line first.', 'warning'); return; }
        ls.forEach(l => { if (forSel.value === 'admin') l.removeAttribute('data-for'); else l.dataset.for = forSel.value; });
        body.focus();
    });
    body.addEventListener('blur', () => { keep = pickedLines(); });
    /* Bagong section: pagkatapos ng section na kinaroroonan ng cursor */
    form.querySelectorAll('[data-cl-sec]').forEach(b => {
        b.addEventListener('mousedown', e => e.preventDefault());
        b.addEventListener('click', () => {
            const sel = document.getSelection();
            let top = sel.rangeCount && body.contains(sel.anchorNode) ? sel.anchorNode : null;
            while (top && top !== body && top.parentNode !== body) top = top.parentNode;
            if (ed.isEmpty()) { body.innerHTML = ''; top = null; }
            let at = null;
            if (top && top !== body) { at = top.nextSibling; while (at && !/^H3$/.test(at.nodeName)) at = at.nextSibling; }
            const h = document.createElement('h3'), ul = document.createElement('ul'), li = document.createElement('li');
            h.textContent = b.dataset.clSec;
            li.appendChild(document.createElement('br'));
            ul.appendChild(li);
            body.insertBefore(h, at); body.insertBefore(ul, at);
            body.focus();
            sel.collapse(li, 0);
            li.scrollIntoView({ block: 'nearest' });
            ed.countUp(); clearErr('body');
        });
    });
    form.addEventListener('input', e => { const b = e.target.closest('[data-field]'); if (b) b.classList.remove('is-invalid'); });

    /* ---------- AJAX ---------- */
    async function api(fields) {
        const fd = fields instanceof FormData ? fields : new FormData();
        if (fd !== fields) Object.keys(fields).forEach(k => fd.set(k, fields[k]));
        fd.set('csrf', form.dataset.csrf);
        if (!['save', 'delete'].includes(fd.get('do'))) fd.set('t', Date.now() + '-' + Math.random());   // basa lang: hindi "doble" (submit_guard.php)
        const r = await fetch('index.php?ajax=changelog', { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' }, body: fd });
        let d; try { d = JSON.parse(await r.text()); } catch (_) { throw new Error(r.redirected ? 'Your session has expired. Please log in again.' : 'Unexpected server response.'); }
        if (!r.ok || !d.success) { const e = new Error(d.message || 'Something went wrong.'); e.errors = d.errors; throw e; }
        return d;
    }
    async function wait(id) {
        for (const end = Date.now() + 90000; Date.now() < end;) {
            await new Promise(ok => setTimeout(ok, 600));
            const d = await api({ do: 'job', id });
            if (d.status === 'done') return d;
            if (d.status === 'failed') throw new Error(d.message);
        }
        throw new Error('The worker did not answer. Check the Control Panel, then open the change log again.');
    }
    const state = () => JSON.stringify([...new FormData(form)]) + body.innerHTML;

    /* ---------- BUKSAN ---------- */
    async function open(version) {
        if (loading) return;
        loading = true;
        try {
            const x = (await api({ do: 'get', version })).entry;
            form.reset();
            form.querySelectorAll('.is-invalid').forEach(i => i.classList.remove('is-invalid'));
            ['version', 'title', 'user_title', 'update', 'date', 'time', 'base'].forEach(k => { F(k).value = x[k]; });
            F('is_new').value = x.is_new ? '1' : '';
            F('version').readOnly = !x.is_new;
            body.innerHTML = x.body;
            body.querySelectorAll('[data-for="admin"]').forEach(l => l.removeAttribute('data-for'));
            ed.countUp();
            $('clFTitleH').textContent = x.is_new ? 'New version' : 'Edit ' + x.version;
            $('clFDel').classList.toggle('d-none', !x.can_delete);
            keep = []; back = x.is_new ? '' : x.version;
            before = state();
            swap(listEl, list(), () => modal.show());
        } catch (e) { toast(e.message, 'danger'); }
        loading = false;
    }
    function swap(el, m, then) {
        if (!el.classList.contains('show')) { then(); return; }
        el.addEventListener('hidden.bs.modal', then, { once: true });
        m.hide();
    }
    listEl.addEventListener('click', e => {
        const b = e.target.closest('[data-cl-act]');
        if (!b) return;
        if (b.dataset.clAct === 'new') { open(''); return; }
        const v = listEl.querySelector('.cl-ver.active');
        if (v) open(v.dataset.version); else toast('No version to edit yet.', 'warning');
    });

    /* ---------- ISARA: may hindi pa na-save? ---------- */
    let sure = false;
    mEl.addEventListener('hide.bs.modal', e => {
        if (busy) { e.preventDefault(); return; }
        if (sure || state() === before) return;
        e.preventDefault();
        if (!window.itsmConfirm) { if (confirm('Discard your changes?')) { sure = true; modal.hide(); } return; }
        itsmConfirm({ title: 'Discard your changes?', message: 'What you typed is not saved yet.', confirmText: 'Discard', variant: 'danger' }).then(ok => { if (ok) { sure = true; modal.hide(); } });
    });
    mEl.addEventListener('hidden.bs.modal', () => {
        sure = false;
        if (back) listEl.dataset.clOpen = back;
        list().show();
    });

    /* ---------- SAVE / DELETE ---------- */
    async function send(fields, btn) {
        busy = true;
        window.itsmBusy ? itsmBusy(btn, true) : (btn.disabled = true);
        try {
            const d = await wait((await api(fields)).id);
            const box = listEl.querySelector('.cl-layout');
            if (d.html && box) box.outerHTML = d.html;
            busy = false; sure = true;
            toast(d.message, 'success');
            modal.hide();
        } catch (e) { busy = false; setErrs(e.errors); toast(e.message, 'danger'); }
        window.itsmBusy ? itsmBusy(btn, false) : (btn.disabled = false);
    }
    form.addEventListener('submit', e => {
        e.preventDefault();
        if (busy) return;
        const es = {};
        if (!/^v?\d{1,3}\.\d{2}$/i.test(F('version').value.trim())) es.version = 'Use a version like v2.01.';
        if (!F('title').value.trim()) es.title = 'Please enter a title.';
        if (!F('date').value) es.date = 'Please enter a date.';
        if (ed.isEmpty()) es.body = 'Please write at least one change.';
        if (Object.keys(es).length) { setErrs(es); return; }
        const fd = new FormData(form);
        fd.set('do', 'save');
        fd.set('body', body.innerHTML);
        back = 'v' + F('version').value.trim().replace(/^v/i, '');
        send(fd, $('clFSave'));
    });
    $('clFDel').addEventListener('click', async () => {
        const v = F('version').value;
        const ask = { title: 'Delete ' + v + '?', message: 'This version is not committed yet. This cannot be undone.', confirmText: 'Delete', variant: 'danger' };
        if (busy || !(window.itsmConfirm ? await itsmConfirm(ask) : confirm(ask.title))) return;
        back = '';
        send({ do: 'delete', version: v, base: F('base').value }, $('clFDel'));
    });
})();
