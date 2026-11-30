/*
 * ============================================================================
 *  ABOUT ITSM - portfolio ng mga contributor
 * ============================================================================
 *  ANO ITO : Portrait cards; click = profile pop-up (about, ambag, skills, GitHub)
 *            na may ‹ ›. Admin: Add / Edit / Remove na pop-up, portrait na ina-upload
 *            o galing sa GitHub. AJAX ang lahat.
 *  GAMIT   : <script src="../assets/js/about.js"></script>  (window.ABOUT)
 *  DATA    : ?ajax=about
 *  OUTPUT  : Walang return.
 * ============================================================================
 */
(function () {
    const grid = document.getElementById('abGrid');
    if (!grid) return;
    const $ = id => document.getElementById(id), esc = v => String(v == null ? '' : v).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    let items = ABOUT.items, cur = 0;
    const ini = n => n.trim().split(/\s+/).filter((x, i, a) => i === 0 || i === a.length - 1).map(x => x[0] || '').join('').toUpperCase();
    const face = x => x.photo ? `<img src="${esc(x.photo)}" alt="Portrait of ${esc(x.name)}" loading="lazy">` : `<span class="ab-ini" aria-hidden="true">${esc(ini(x.name || '?'))}</span>`;
    const ghUrl = u => 'https://github.com/' + encodeURIComponent(u), skills = x => (x.skills || '').split(',').map(s => s.trim()).filter(Boolean);
    const tags = l => l.length ? `<div class="ab-tags">${l.map(s => `<span>${esc(s)}</span>`).join('')}</div>` : '';
    function draw() {
        $('abCount').textContent = items.length;
        grid.innerHTML = items.map(x => `<article class="ab-person">
            <button type="button" class="ab-open" data-ab="${x.id}" aria-label="View profile of ${esc(x.name)}"></button>
            <div class="ab-face">${face(x)}</div>
            <div class="ab-txt"><b>${esc(x.name)}</b><small>${esc(x.role)}</small>${x.bio || x.contribution ? `<p>${esc(x.bio || x.contribution)}</p>` : ''}${tags(skills(x).slice(0, 4))}
                <div class="ab-foot"><span>View profile <i class="bi bi-arrow-right"></i></span>${x.github ? `<a href="${ghUrl(x.github)}" target="_blank" rel="noopener" title="GitHub: ${esc(x.github)}" aria-label="GitHub profile of ${esc(x.name)}"><i class="bi bi-github"></i></a>` : ''}</div></div></article>`).join('') || '<div class="text-muted">No contributors yet.</div>';
    }
    draw();

    /* ---------- PROFILE ---------- */
    const view = bootstrap.Modal.getOrCreateInstance($('abView'));
    function profile(id) {
        const i = items.findIndex(x => x.id === id), x = items[i];
        if (!x) return;
        cur = id;
        const g = x.gh;
        $('abVCount').textContent = (i + 1) + ' / ' + items.length;
        document.querySelector('[data-ab-step="-1"]').disabled = i === 0;
        document.querySelector('[data-ab-step="1"]').disabled = i === items.length - 1;
        const sec = (t, h) => h ? `<section><h6>${t}</h6>${h}</section>` : '';
        $('abVBody').innerHTML = `<div class="ab-prof"><div class="ab-face">${face(x)}</div><div class="ab-pmain"><h4 id="abVName">${esc(x.name)}</h4><div class="ab-role">${esc(x.role)}</div>
            ${sec('About', x.bio ? `<p>${esc(x.bio)}</p>` : '')}${sec('Contribution to ITSM', x.contribution ? `<p>${esc(x.contribution)}</p>` : '')}${sec('Skills', tags(skills(x)))}</div></div>`
            + (x.github ? `<section class="ab-ghsec"><div class="ab-ghhead"><i class="bi bi-github"></i><div class="min-w-0"><b>${esc(x.github)}</b>${g ? `<small>${g.repos} public ${g.repos === 1 ? 'repository' : 'repositories'} · ${g.followers} ${g.followers === 1 ? 'follower' : 'followers'}</small>` : ''}</div><a class="btn btn-sm btn-outline-secondary ms-auto" href="${ghUrl(x.github)}" target="_blank" rel="noopener">View on GitHub <i class="bi bi-box-arrow-up-right ms-1"></i></a></div>
                ${g && g.top.length ? `<div class="ab-repos">${g.top.filter(r => /^https:\/\/github\.com\//.test(r.url)).map(r => `<a href="${esc(r.url)}" target="_blank" rel="noopener"><b>${esc(r.name)}</b>${r.desc ? `<span>${esc(r.desc)}</span>` : ''}${r.lang ? `<small>${esc(r.lang)}</small>` : ''}</a>`).join('')}</div>` : ''}</section>` : '');
        $('abVBody').scrollTop = 0;
        view.show();
    }
    grid.addEventListener('click', e => { const b = e.target.closest('[data-ab]'); if (b) profile(+b.dataset.ab); });
    const step = d => { const n = items[items.findIndex(x => x.id === cur) + d]; if (n) profile(n.id); };
    document.querySelectorAll('[data-ab-step]').forEach(b => b.addEventListener('click', () => step(+b.dataset.abStep)));
    document.addEventListener('keydown', e => { if (!$('abView') || !$('abView').classList.contains('show')) return; if (e.key === 'ArrowLeft') step(-1); if (e.key === 'ArrowRight') step(1); });

    /* ---------- ADMIN ---------- */
    if (!ABOUT.can) return;
    const toast = (m, t) => window.showToast && showToast(m, t), form = $('abForm'), modal = bootstrap.Modal.getOrCreateInstance($('abModal')), F = n => form.elements.namedItem(n);
    const api = b => { if (!(b instanceof FormData)) b = new URLSearchParams(b); b.append('t', Date.now()); return fetch('index.php?ajax=about', { method: 'POST', body: b, credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then(async r => { let j; try { j = JSON.parse(await r.text()); } catch (_) { throw new Error('Your session may have expired. Please reload the page.'); } if (!j.success) { const e = new Error(j.message); e.errors = j.errors || {}; throw e; } return j; }); };
    const errors = e => form.querySelectorAll('[data-f]').forEach(b => { const m = e[b.dataset.f] || ''; b.querySelectorAll('.form-control').forEach(c => c.classList.toggle('is-invalid', !!m)); b.querySelector('.ab-err').textContent = m; });
    let blob = '', edit = null;
    function pic(src) { if (blob && blob !== src) { URL.revokeObjectURL(blob); blob = ''; } $('abPick').innerHTML = face({ name: F('name').value || '?', photo: src }); $('abNoPhoto').disabled = !src; }
    function open(x) {
        edit = x;
        form.reset();
        $('abModalT').textContent = x ? 'Edit contributor' : 'Add contributor';
        ['id', 'name', 'role', 'contribution', 'sort_order', 'bio', 'skills', 'github'].forEach(k => { F(k).value = x ? x[k] : ''; });
        F('gh_photo').value = F('no_photo').value = '';
        F('show_repos').checked = !x || !x.gh || x.gh.top.length > 0;
        $('abDel').classList.toggle('d-none', !x);
        $('abGhBox').innerHTML = '';
        errors({});
        pic(x ? x.photo : '');
        modal.show();
    }
    $('abModal').addEventListener('shown.bs.modal', () => F('name').focus());
    $('abAdd').addEventListener('click', () => open(null));
    $('abVEdit').addEventListener('click', () => { $('abView').addEventListener('hidden.bs.modal', () => open(items.find(x => x.id === cur)), { once: true }); view.hide(); });
    $('abPhoto').addEventListener('change', e => {
        const f = e.target.files[0];
        if (!f) return;
        if (!/\.(jpe?g|png|webp)$/i.test(f.name) || f.size > 5242880) { e.target.value = ''; errors({ photo: 'Use a JPG, PNG or WEBP image up to 5 MB.' }); return; }
        errors({});
        F('gh_photo').value = F('no_photo').value = '';
        const u = URL.createObjectURL(f);
        pic(u);
        blob = u;
    });
    $('abNoPhoto').addEventListener('click', () => { $('abPhoto').value = ''; F('gh_photo').value = ''; F('no_photo').value = '1'; pic(''); });
    $('abGhGet').addEventListener('click', e => {
        const b = e.currentTarget;
        errors({});
        b.disabled = true;
        b.innerHTML = '<span class="spinner-border spinner-border-sm"></span>';
        api({ action: 'github', github: F('github').value.trim().replace(/^(https?:\/\/)?(www\.)?github\.com\//i, '').replace(/^@|\/$/g, '') }).then(d => {
            const g = d.gh;
            F('github').value = g.login;
            $('abGhBox').innerHTML = `${g.avatar ? `<img src="${esc(g.avatar)}" alt="">` : ''}<div class="min-w-0"><b>${esc(g.name || g.login)}</b><small>${g.repos} public repositories</small></div><span class="ms-auto d-flex gap-1">${g.avatar ? '<button type="button" class="btn btn-sm btn-outline-secondary" data-gh="photo">Use photo</button>' : ''}${g.bio ? '<button type="button" class="btn btn-sm btn-outline-secondary" data-gh="bio">Use bio</button>' : ''}</span>`;
            $('abGhBox').onclick = ev => {
                const a = (ev.target.closest('[data-gh]') || {}).dataset;
                if (a && a.gh === 'photo') { $('abPhoto').value = ''; F('no_photo').value = ''; F('gh_photo').value = '1'; pic(g.avatar); }
                if (a && a.gh === 'bio') F('bio').value = (F('bio').value.trim() ? F('bio').value.trim() + '\n' : '') + g.bio;
            };
        }).catch(x => errors({ github: x.message })).finally(() => { b.disabled = false; b.textContent = 'Get profile'; });
    });
    const done = d => { items = d.items; draw(); modal.hide(); toast(d.message, 'success'); };
    let timer = 0, found = [], busy = false;
    F('name').addEventListener('input', () => {
        const u = found.find(x => x.name === F('name').value);
        if (u && !F('role').value) F('role').value = u.role;
        clearTimeout(timer);
        if (!u && F('name').value.trim().length > 1) timer = setTimeout(() => api({ action: 'users', q: F('name').value }).then(d => { found = d.users; $('abUsers').innerHTML = found.map(x => `<option value="${esc(x.name)}">${esc(x.role)}</option>`).join(''); }).catch(() => {}), 250);
    });
    form.addEventListener('submit', e => {
        e.preventDefault();
        if (busy) return;
        busy = true;
        window.itsmBusy && itsmBusy($('abSave'), true);
        const b = new FormData(form);
        b.append('action', 'save');
        api(b).then(done).catch(x => { errors(x.errors || {}); toast(x.message, 'danger'); }).finally(() => { busy = false; window.itsmBusy && itsmBusy($('abSave'), false); });
    });
    $('abDel').addEventListener('click', () => itsmConfirm({ title: 'Remove this contributor?', message: F('name').value, confirmText: 'Remove', variant: 'danger' }).then(ok => { if (ok) api({ action: 'delete', id: F('id').value }).then(done).catch(x => toast(x.message, 'danger')); }));
})();
