/*
 * ============================================================================
 *  LMR FORM VIEWER (live na form, hindi file)
 * ============================================================================
 *  ANO ITO : Para sa Purchasing LMR na galing sa IT LMR. Sa halip na PDF na
 *            kopya, ang mismong form ang ipinapakita (kung ano ang kalagayan
 *            NGAYON: lahat ng pirma). Dalawang bahagi:
 *              - mini preview (card sa Attachments): pinaliit na form
 *              - viewer (pop-up): buong form + Download PDF, Print, Open
 *  GAMIT   : <link rel="stylesheet" href="../assets/css/lmr_form_viewer.css">
 *            <script src="../assets/js/lmr_form_viewer.js"></script>
 *            lmrFormViewer.thumb(viewUrl, title)        -> HTML ng mini preview
 *            lmrFormViewer.open({ title, view, print, pdf, pdfName })
 *              view  = URL ng form na walang auto print (?view=1)
 *              print = URL ng form na kusang nagpi-print (bagong tab: fallback)
 *              pdf   = URL ng PDF ('' = walang Download)
 *  DATA    : wala (URL lang galing sa tumatawag)
 *  OUTPUT  : window.lmrFormViewer
 * ============================================================================
 */
(function () {
    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const fresh = u => u + (u.indexOf('?') < 0 ? '?' : '&') + '_=' + Date.now();     // laging bago (pinakabagong pirma)

    let box = null, frame = null, last = null, opener = null;

    function build() {
        box = document.createElement('div');
        box.className = 'lfv';
        box.hidden = true;
        box.setAttribute('role', 'dialog');
        box.setAttribute('aria-modal', 'true');
        box.setAttribute('aria-labelledby', 'lfvTitle');
        box.innerHTML = `
            <div class="lfv-panel">
                <div class="lfv-head">
                    <div class="lfv-title-wrap">
                        <div class="lfv-title" id="lfvTitle"></div>
                        <div class="lfv-sub"><i class="bi bi-pen"></i>Shows the signatures as of now</div>
                    </div>
                    <div class="lfv-actions">
                        <a class="lfv-btn" data-lfv="pdf" download><i class="bi bi-download"></i><span>Download PDF</span></a>
                        <button type="button" class="lfv-btn" data-lfv="print"><i class="bi bi-printer"></i><span>Print</span></button>
                        <a class="lfv-btn" data-lfv="tab" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right"></i><span>Open in new tab</span></a>
                        <button type="button" class="lfv-close" data-lfv="close" aria-label="Close"><i class="bi bi-x-lg"></i></button>
                    </div>
                </div>
                <div class="lfv-body">
                    <div class="lfv-loading"><span class="spinner-border spinner-border-sm me-2"></span>Loading the form…</div>
                </div>
            </div>`;
        document.body.appendChild(box);
        box.addEventListener('click', onClick);
        document.addEventListener('keydown', e => {
            if (box.hidden) return;
            if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); close(); }
        }, true);
    }

    /*
     * Bagong iframe tuwing bubuksan (inaalis pagsara). Ang pagpalit ng src ng dating
     * iframe ay nagdadagdag ng entry sa history ng browser, kaya ang Back ng page
     * (history.back) ay sa iframe napupunta at parang hindi gumagana.
     */
    function makeFrame(url) {
        if (frame) frame.remove();
        frame = document.createElement('iframe');
        frame.className = 'lfv-frame';
        frame.title = 'LMR form';
        frame.src = url;                                      // bago pa idagdag sa page: walang history entry
        frame.addEventListener('load', () => {
            box.classList.remove('is-loading');
            // Palugit sa paligid ng form sa screen lang (hindi apektado ang print / ang form mismo)
            try {
                const d = frame.contentDocument;
                if (d && d.head && !d.getElementById('lfvPad')) {
                    const st = d.createElement('style');
                    st.id = 'lfvPad';
                    st.textContent = '@media screen { html { background: #fff; } body { margin: 0; padding: 28px 32px 36px; } }';
                    d.head.appendChild(st);
                }
            } catch (_) { /* ibang origin: hayaan */ }
        });
        box.querySelector('.lfv-body').appendChild(frame);
    }

    function onClick(e) {
        if (e.target === box) return close();
        const b = e.target.closest('[data-lfv]');
        if (!b) return;
        if (b.dataset.lfv === 'close') close();
        if (b.dataset.lfv === 'print') {
            try { frame.contentWindow.focus(); frame.contentWindow.print(); }
            catch (_) { if (last && last.print) window.open(last.print, '_blank', 'noopener'); }
        }
    }

    function open(o) {
        if (!box) build();
        // Nasa loob ng bukas na Bootstrap modal (kung mayroon): hindi inaagaw ng focus trap nito ang mga button
        const host = document.querySelector('.modal.show') || document.body;
        if (box.parentNode !== host) host.appendChild(box);
        last = o;
        opener = document.activeElement;
        box.querySelector('#lfvTitle').textContent = o.title || 'LMR form';
        const pdf = box.querySelector('[data-lfv="pdf"]');
        pdf.hidden = !o.pdf;
        if (o.pdf) { pdf.href = o.pdf + (o.pdf.indexOf('?') < 0 ? '?' : '&') + 'dl=1'; pdf.setAttribute('download', o.pdfName || 'LMR_form.pdf'); }
        box.querySelector('[data-lfv="tab"]').href = o.view;
        box.classList.add('is-loading');
        makeFrame(fresh(o.view));
        box.hidden = false;
        document.documentElement.classList.add('lfv-open');
        box.querySelector('[data-lfv="close"]').focus();
    }

    function close() {
        if (!box || box.hidden) return;
        box.hidden = true;
        if (frame) { frame.remove(); frame = null; }          // alisin (hindi src = about:blank: may history entry)
        document.documentElement.classList.remove('lfv-open');
        if (opener && opener.focus) opener.focus();
    }

    // Mini preview: pinaliit na form (hindi napipindot ang loob; ang card ang nagbubukas)
    function thumb(view, title) {
        return `<span class="lfv-thumb"><iframe src="${esc(fresh(view))}" title="Preview of ${esc(title || 'LMR form')}" tabindex="-1" loading="lazy" aria-hidden="true"></iframe></span>`;
    }

    window.lmrFormViewer = { open, close, thumb };
})();
