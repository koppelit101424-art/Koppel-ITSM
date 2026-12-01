/*
 * ============================================================================
 *  RICH EDITOR (formatting toolbar)
 * ============================================================================
 *  ANO ITO : contenteditable na may toolbar: Text style, Bold, Italic, Underline,
 *            Strikethrough, Highlight, listahan, Quote, Link, Divider, Clear,
 *            Undo / Redo. Ctrl+B / I / U / K. Nililinis ang ipine-paste; sa
 *            server, nililinis ulit (an_clean_html).
 *  GAMIT   : const ed = itsmRichEditor({ body, tb, count, onInput, onState });
 *  DATA    : body = contenteditable ; tb = rich_toolbar() ; count = bilang ng letra
 *            (optional) ; onInput() ; onState(selection)
 *  OUTPUT  : { plainLen, isEmpty, countUp, inEditor, closestIn }
 * ============================================================================
 */
window.itsmRichEditor = function (o) {
    const body = o.body, tb = o.tb;
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    try { document.execCommand('defaultParagraphSeparator', false, 'p'); } catch (_) {}
    const plainLen = () => body.innerText.replace(/\s+$/, '').length;
    const isEmpty = () => !body.innerText.trim() && !body.querySelector('hr');
    function countUp() {
        if (o.count) o.count.textContent = plainLen().toLocaleString();
        body.classList.toggle('is-empty', isEmpty());
    }
    body.addEventListener('input', () => { countUp(); if (o.onInput) o.onInput(); });
    function inEditor(node) { return node && (node === body || body.contains(node)); }
    function closestIn(node, sel) {
        const el = node && (node.nodeType === 1 ? node : node.parentElement);
        const c = el && el.closest(sel);
        return c && body.contains(c) ? c : null;
    }
    function toolbarState() {
        const sel = document.getSelection();
        if (!sel.rangeCount || !inEditor(sel.anchorNode)) return;
        ['bold', 'italic', 'underline', 'strikeThrough', 'insertUnorderedList', 'insertOrderedList'].forEach(c => {
            let on = false; try { on = document.queryCommandState(c); } catch (_) {}
            const b = tb.querySelector(`[data-rte="${c}"]`); if (b) { b.classList.toggle('active', on); b.setAttribute('aria-pressed', on); }
        });
        tb.querySelector('[data-rte="mark"]').classList.toggle('active', !!closestIn(sel.anchorNode, 'mark'));
        tb.querySelector('[data-rte="quote"]').classList.toggle('active', !!closestIn(sel.anchorNode, 'blockquote'));
        const h = closestIn(sel.anchorNode, 'h3,h4');
        tb.querySelector('[data-rte="block"]').value = h ? h.tagName.toLowerCase() : 'p';
        if (o.onState) o.onState(sel);
    }
    document.addEventListener('selectionchange', function f() {
        if (!body.isConnected) { document.removeEventListener('selectionchange', f); return; }   // umalis na sa page
        toolbarState();
    });
    function unwrap(el) { const p = el.parentNode; while (el.firstChild) p.insertBefore(el.firstChild, el); p.removeChild(el); }
    function toggleMark() {
        const sel = document.getSelection();
        if (!sel.rangeCount) return;
        const m = closestIn(sel.anchorNode, 'mark');
        if (m) { unwrap(m); return; }
        const r = sel.getRangeAt(0);
        if (r.collapsed) return;
        const mark = document.createElement('mark');
        mark.appendChild(r.extractContents());
        mark.querySelectorAll('mark').forEach(unwrap);
        r.insertNode(mark);
        sel.removeAllRanges();
        const nr = document.createRange(); nr.selectNodeContents(mark); sel.addRange(nr);
    }
    function addLink() {
        const sel = document.getSelection();
        const cur = closestIn(sel.anchorNode, 'a');
        let url = prompt('Link address (https://…)', cur ? cur.getAttribute('href') : 'https://');
        if (url === null) return;
        url = url.trim();
        if (!url || url === 'https://') { if (cur) unwrap(cur); return; }
        if (!/^(https?:\/\/|mailto:)/i.test(url)) url = (/^[^@\s]+@[^@\s]+$/.test(url) ? 'mailto:' : 'https://') + url;
        if (cur) { cur.setAttribute('href', url); return; }
        if (sel.isCollapsed) document.execCommand('insertHTML', false, `<a href="${esc(url)}">${esc(url)}</a>&nbsp;`);
        else document.execCommand('createLink', false, url);
    }
    function rteCmd(c, v) {
        body.focus();
        if (c === 'block') document.execCommand('formatBlock', false, '<' + v + '>');
        else if (c === 'quote') document.execCommand('formatBlock', false, closestIn(document.getSelection().anchorNode, 'blockquote') ? '<p>' : '<blockquote>');
        else if (c === 'mark') toggleMark();
        else if (c === 'link') addLink();
        else if (c === 'clear') {
            document.execCommand('removeFormat');
            document.execCommand('unlink');
            const sel = document.getSelection(); const m = closestIn(sel.anchorNode, 'mark'); if (m) unwrap(m);
            document.execCommand('formatBlock', false, '<p>');
        }
        else document.execCommand(c, false, null);
        countUp(); toolbarState(); if (o.onInput) o.onInput();
    }
    tb.addEventListener('mousedown', e => { if (e.target.closest('button')) e.preventDefault(); });   // huwag mawala ang selection
    tb.addEventListener('click', e => { const b = e.target.closest('button[data-rte]'); if (b) rteCmd(b.dataset.rte); });
    tb.querySelector('[data-rte="block"]').addEventListener('change', e => rteCmd('block', e.target.value));
    body.addEventListener('keydown', e => {
        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); rteCmd('link'); }
    });
    // Paste: pinapayagang formatting lang (parehong listahan ng server)
    const KEEP = { P: 'p', DIV: 'p', BR: 'br', STRONG: 'strong', B: 'strong', EM: 'em', I: 'em', U: 'u', S: 's', STRIKE: 's', DEL: 's', MARK: 'mark',
                   H1: 'h3', H2: 'h3', H3: 'h3', H4: 'h4', H5: 'h4', H6: 'h4', UL: 'ul', OL: 'ol', LI: 'li', BLOCKQUOTE: 'blockquote', A: 'a', HR: 'hr' };
    const DROP = /^(SCRIPT|STYLE|IFRAME|OBJECT|EMBED|HEAD|TITLE|META|LINK|SVG|MATH|TEMPLATE|NOSCRIPT|FORM|INPUT|BUTTON|SELECT|TEXTAREA|IMG|VIDEO|AUDIO|CANVAS)$/;
    function cleanNode(n) {
        let out = '';
        n.childNodes.forEach(c => {
            if (c.nodeType === 3) { out += esc(c.nodeValue); return; }
            if (c.nodeType !== 1 || DROP.test(c.tagName)) return;
            const t = KEEP[c.tagName];
            if (!t) { out += cleanNode(c); return; }
            if (t === 'br' || t === 'hr') { out += `<${t}>`; return; }
            if (t === 'a') { const h = c.getAttribute('href') || ''; out += /^(https?:|mailto:)/i.test(h) ? `<a href="${esc(h)}">${cleanNode(c)}</a>` : cleanNode(c); return; }
            out += `<${t}>${cleanNode(c)}</${t}>`;
        });
        return out;
    }
    body.addEventListener('paste', e => {
        const cd = e.clipboardData; if (!cd) return;
        e.preventDefault();
        const html = cd.getData('text/html');
        if (html) {
            const doc = new DOMParser().parseFromString(html, 'text/html');
            document.execCommand('insertHTML', false, cleanNode(doc.body));
        } else {
            const t = cd.getData('text/plain');
            document.execCommand('insertHTML', false, esc(t).split(/\r?\n\r?\n/).map(p => `<p>${p.replace(/\r?\n/g, '<br>')}</p>`).join(''));
        }
        countUp();
    });
    body.addEventListener('drop', e => { if (e.dataTransfer && e.dataTransfer.files.length) e.preventDefault(); });   // larawan: sa "Images & files"
    return { plainLen, isEmpty, countUp, inEditor, closestIn };
};
