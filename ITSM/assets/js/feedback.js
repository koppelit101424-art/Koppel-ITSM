/*
 * ============================================================================
 *  FEEDBACK (user) - mga report ko at Details pop-up
 * ============================================================================
 *  ANO ITO : Table ng sariling report (search, filter, bilang) at Details na
 *            pop-up na may ‹ ›, status, usapan at "Is it working now?". AJAX.
 *  GAMIT   : <script src="../assets/js/feedback.js"></script>  pagkatapos ng feedback_form.js
 *  DATA    : ?ajax=feedback
 *  OUTPUT  : Walang return.
 * ============================================================================
 */
jQuery(function ($j) {
    const el = document.getElementById('fbView');
    if (!el || !window.FBX) return;
    const { $, esc, toast, api, shot, field, pill, list, filter, nav, links } = FBX;
    const modal = bootstrap.Modal.getOrCreateInstance(el);
    let items = [], quick = 'open', cur = 0;
    const col = (html, sort) => ({ data: null, render: (d, t, x) => t === 'display' ? html(x) : sort(x) });
    const table = list([
        col(x => `<span class="lmr-no">${esc(x.ref)}</span>`, x => t(x.id) + x.ref),
        col(x => `<b class="fb-t">${esc(x.title)}</b>${x.replies || x.files ? `<div class="lmr-sub">${x.replies ? x.replies + (x.replies === 1 ? ' message' : ' messages') : ''}${x.replies && x.files ? ' · ' : ''}${x.files ? x.files + (x.files === 1 ? ' file' : ' files') : ''}</div>` : ''}`, x => x.title),
        col(x => esc(x.type_label), x => x.type_label), col(x => esc(x.area), x => x.area),
        col(x => pill(x.tone, x.status_label), x => x.status_label), col(x => esc(x.created.replace(/ \d+:.*/, '')), x => t(x.id))
    ], 'Search reference, title…', 'You have not sent any feedback yet. Click "Send feedback" to start.');
    function t(n) { return String(n).padStart(9, '0'); }
    const Q = { open: x => !x.closed, ask: x => x.status === 'resolved' && !x.confirmed, closed: x => x.closed, '': () => true };
    const f = filter(() => draw(), {});
    function draw() {
        const v = f.get();
        table.clear().rows.add(items.filter(x => Q[quick](x) && (!v.type || x.type === v.type) && (!v.status || x.status === v.status) && (!v.area || x.area === v.area))).draw(false);
        document.querySelectorAll('[data-fb-q]').forEach(b => { const n = items.filter(Q[b.dataset.fbQ]).length; b.querySelector('b').textContent = n; b.classList.toggle('is-zero', !n); b.classList.toggle('active', quick === b.dataset.fbQ); });
        document.dispatchEvent(new Event('fb:drawn'));
        if (paint) paint();
    }
    const load = () => api('mine', {}).then(d => { items = d.items; draw(); }).catch(e => toast(e.message, 'danger'));
    document.querySelectorAll('[data-fb-q]').forEach(b => b.addEventListener('click', () => { quick = b.dataset.fbQ; draw(); }));
    $j('#requestsTable').on('click', 'tbody tr[data-fb-id]', function () { open(+this.dataset.fbId); }).on('keydown', 'tbody tr[data-fb-id]', function (e) { if (e.key === 'Enter') open(+this.dataset.fbId); });

    const STEPS = ['new', 'triaged', 'in_progress', 'in_review', 'resolved'];
    const talk = m => m.kind === 'event' ? `<div class="fb-ev"><span>${esc(m.body)}</span><time>${esc(m.when)}</time></div>` : `<div class="fb-msg${m.mine ? ' is-me' : ''}"><b>${esc(m.who)}</b><p>${esc(m.body)}</p><time>${esc(m.when)}</time></div>`;
    function fill(d) {
        const x = d.item, at = STEPS.indexOf(x.status);
        x.confirmed = d.confirmed;
        cur = x.id;
        $('fbVTitle').textContent = x.title;
        $('fbVSub').textContent = x.ref + ' · ' + x.created;
        $('fbVSteps').innerHTML = at < 0 ? `<li class="is-now">${esc(x.status_label)}</li>` : STEPS.map((s, i) => `<li class="${i < at ? 'is-done' : i === at ? 'is-now' : ''}">${esc(FB.statuses[s])}</li>`).join('');
        $('fbVAsk').hidden = x.status !== 'resolved' || d.confirmed;
        $('fbVAsk').innerHTML = '<span>We marked this as done. Is it working for you now?</span><button type="button" class="btn btn-sm btn-success" data-ok="1">Yes, it works</button><button type="button" class="btn btn-sm btn-outline-secondary" data-ok="0">Still happening</button>';
        $('fbVText').innerHTML = field('Message', d.details) + (d.expected ? field('What you expected', d.expected) : '');
        $('fbVFiles').innerHTML = d.files.map(shot).join('') + FBX.marksHtml(d.marks);
        $('fbVInfo').innerHTML = field('About', x.type_label) + field('Where', x.area) + (d.impact ? field('Effect on your work', d.impact) : '') + field('Status', x.status_label);
        $('fbVTalk').innerHTML = d.messages.map(talk).join('') || '<div class="text-muted small">No updates yet. We will notify you when there is one.</div>';
        const i = items.findIndex(y => y.id === x.id);
        if (i >= 0) items[i] = Object.assign(items[i], x); else items.unshift(x);
        draw();
    }
    const paint = nav(el, table, () => cur, id => open(id));
    function open(id) {
        id = +id;
        api('get', { id }).then(d => { if (cur !== id) $('fbReply').querySelector('textarea').value = ''; fill(d); modal.show(); el.querySelector('.modal-body').scrollTop = 0; document.dispatchEvent(new CustomEvent('itsm:opened', { detail: { g: 'feedback', ids: [id] } })); }).catch(e => toast(e.message, 'danger'));
    }
    $('fbVAsk').addEventListener('click', e => {
        const b = e.target.closest('[data-ok]');
        if (!b) return;
        b.disabled = true;
        api('confirm', { id: cur, ok: b.dataset.ok === '1' ? 1 : '' }).then(d => { fill(d); toast('Thank you for letting us know.', 'success'); }).catch(x => { b.disabled = false; toast(x.message, 'danger'); });
    });
    $('fbReply').addEventListener('submit', e => {
        e.preventDefault();
        const tx = e.target.querySelector('textarea'), b = e.target.querySelector('button');
        if (!tx.value.trim() || b.disabled) return;
        b.disabled = true;
        api('reply', { id: cur, body: tx.value }).then(d => { tx.value = ''; fill(d); $('fbVTalk').lastElementChild.scrollIntoView({ block: 'nearest' }); }).catch(x => toast(x.message, 'danger')).finally(() => { b.disabled = false; });
    });
    document.addEventListener('fb:sent', () => { quick = 'open'; load(); });
    document.addEventListener('visibilitychange', () => { if (!document.hidden) load(); });
    load().then(() => { if (!items.some(Q.open) && items.length) { quick = ''; draw(); } links(open, load); });
});
