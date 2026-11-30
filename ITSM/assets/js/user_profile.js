/*
 * ============================================================================
 *  USER PROFILE POP-UP
 * ============================================================================
 *  ANO ITO : Click sa pangalan ng user (link papunta sa
 *            "organization/includes/user_assets") = pop-up na parang social
 *            media profile, imbis na lumipat ng page:
 *              [header: User Profile                      ✕]
 *              [cover]  (avatar) Pangalan
 *                       Position · Department      [Active] [Admin]
 *              About: Emp ID, Email, Company, Area, Hired, Resigned
 *              [🕒 Issued / Borrowed Assets History] [💻 Assigned Desktop]
 *              [footer: Open full page | Close]
 *
 *  GAMIT   : Awtomatiko sa lahat ng page (admin). Puwede ring tawagin:
 *              itsmUserProfile.open(userId)
 *              itsmUserProfile.open(userId, { list: [ids...] })  -> may ‹ › / ← →
 *            Ctrl/Cmd/Shift/middle-click sa link = lumang page pa rin.
 *
 *  DATA    : GET index.php?ajax=user_profile&user_id=ID
 *            (admin/organization/includes/user_profile_data.php)
 *
 *  OUTPUT  : Bootstrap modal #userProfileModal (ginagawa dito mismo).
 * ============================================================================
 */
(function () {
    const LINK = 'organization/includes/user_assets';
    let modalEl = null;
    let modal = null;
    let lastId = null;
    let reqNo = 0;

    const esc = v => String(v ?? '').replace(/[&<>"']/g, c =>
        ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const val = v => (v !== null && v !== undefined && String(v).trim() !== '') ? esc(v) : '<span class="up-muted">—</span>';

    function initials(name) {
        const parts = String(name || '').replace(/[,]/g, ' ').split(/\s+/).filter(Boolean);
        return ((parts[0] || '?')[0] + (parts.length > 1 ? parts[parts.length - 1][0] : '')).toUpperCase();
    }

    // Kulay ng avatar na pare-pareho bawat pangalan
    function hue(name) {
        let h = 0;
        for (const ch of String(name || '')) h = (h * 31 + ch.charCodeAt(0)) % 360;
        return h;
    }

    /* ------------------------------------------------------------------
     *  build() - gawin ang modal (isang beses lang)
     * ------------------------------------------------------------------ */
    function build() {
        if (modalEl) return;
        modalEl = document.createElement('div');
        modalEl.className = 'modal fade up-modal';
        modalEl.id = 'userProfileModal';
        modalEl.tabIndex = -1;
        modalEl.setAttribute('aria-hidden', 'true');
        modalEl.setAttribute('aria-labelledby', 'upName');
        modalEl.innerHTML = `
          <!-- ‹ › susunod / naunang user (kapag binuksan mula sa listahan, hal. Users table) -->
          <button type="button" class="up-nav-btn up-nav-prev d-none" data-up-nav="-1" title="Previous user (←)" aria-label="Previous user"><i class="bi bi-chevron-left"></i></button>
          <button type="button" class="up-nav-btn up-nav-next d-none" data-up-nav="1" title="Next user (→)" aria-label="Next user"><i class="bi bi-chevron-right"></i></button>
          <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
            <div class="modal-content border-0 shadow-lg">
              <div class="modal-header up-modal-head">
                <h5 class="modal-title"><i class="bi bi-person-circle me-2"></i>User Profile</h5>
                <span class="up-nav-count ms-auto me-3 d-none" data-up-count></span>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
              </div>
              <div class="modal-body p-0" data-up-body></div>
              <div class="modal-footer up-modal-foot">
                <a class="btn btn-outline-secondary btn-sm d-none" data-up-fullpage href="#">
                  <i class="bi bi-box-arrow-up-right me-1"></i>Open full page
                </a>
                <button type="button" class="btn btn-primary btn-sm px-4" data-bs-dismiss="modal">Close</button>
              </div>
            </div>
          </div>`;
        document.body.appendChild(modalEl);
        modal = bootstrap.Modal.getOrCreateInstance(modalEl);

        // ‹ › at ← →
        modalEl.addEventListener('click', function (e) {
            const b = e.target.closest('[data-up-nav]');
            if (b && !b.disabled) step(Number(b.dataset.upNav));
        });
        document.addEventListener('keydown', function (e) {
            if (!modalEl.classList.contains('show') || !nav.list.length) return;
            if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return;
            if (e.target.closest && e.target.closest('input, textarea, select, [contenteditable="true"]')) return;
            if (document.querySelector('.modal.show:not(#userProfileModal)')) return;   // may ibang pop-up sa ibabaw
            e.preventDefault();
            step(e.key === 'ArrowLeft' ? -1 : 1);
        });

        // Tabs
        modalEl.addEventListener('click', function (e) {
            const tab = e.target.closest('[data-up-tab]');
            if (!tab) return;
            modalEl.querySelectorAll('[data-up-tab]').forEach(t => {
                const on = t === tab;
                t.classList.toggle('active', on);
                t.setAttribute('aria-selected', on);
            });
            modalEl.querySelectorAll('[data-up-pane]').forEach(p =>
                p.classList.toggle('d-none', p.dataset.upPane !== tab.dataset.upTab));
        });
    }

    function setBody(html) {
        modalEl.querySelector('[data-up-body]').innerHTML = html;
    }

    function loading() {
        modalEl.querySelector('[data-up-fullpage]').classList.add('d-none');   // wala pang user
        setBody(`
          <div class="up-cover"></div>
          <div class="up-loading"><div class="spinner-border text-primary" role="status"></div><div class="mt-2 small text-muted">Loading profile…</div></div>`);
    }

    function errorView(message) {
        modalEl.querySelector('[data-up-fullpage]').classList.add('d-none');   // wala pang user
        setBody(`
          <div class="up-cover"></div>
          <div class="up-loading text-danger"><i class="bi bi-exclamation-triangle fs-3"></i><div class="mt-2">${esc(message)}</div></div>`);
    }

    /* ------------------------------------------------------------------
     *  Isang item sa history (parang "post" sa feed)
     * ------------------------------------------------------------------ */
    function historyItem(h) {
        const icon = { issued: 'bi-box-arrow-up-right', borrowed: 'bi-arrow-left-right', returned: 'bi-arrow-counterclockwise' }[h.action] || 'bi-box';
        const label = { issued: 'Issued', borrowed: 'Borrowed', returned: 'Returned' }[h.action] || h.action;
        const status = h.in_use
            ? '<span class="up-pill up-pill-use">In use</span>'
            : `<span class="up-pill up-pill-ret">Returned${h.returned ? ' ' + esc(h.returned) : ''}</span>`;
        const brandModel = [h.brand, h.model].filter(v => v && v.trim()).join(' · ');

        return `
          <div class="up-post">
            <div class="up-post-icon up-act-${esc(h.action)}"><i class="bi ${icon}"></i></div>
            <div class="up-post-main">
              <div class="d-flex justify-content-between align-items-start gap-2">
                <div>
                  <div class="up-post-title">${esc(h.name)} <span class="up-code">${esc(h.item_code)}</span></div>
                  <div class="up-post-meta">${esc(label)} · ${esc(h.date)} · Qty ${esc(h.quantity)}</div>
                </div>
                ${status}
              </div>
              <div class="up-post-grid">
                <div><span>Brand / Model</span>${brandModel ? esc(brandModel) : '<span class="up-muted">—</span>'}</div>
                <div><span>Serial No.</span><span class="up-code">${val(h.serial)}</span></div>
              </div>
              ${h.remarks && h.remarks.trim() ? `<div class="up-post-remarks"><i class="bi bi-chat-left-text me-1"></i>${esc(h.remarks)}</div>` : ''}
            </div>
          </div>`;
    }

    function field(label, v, code) {
        return `<div class="up-field"><span>${esc(label)}</span><div class="${code ? 'up-code' : ''}">${val(v)}</div></div>`;
    }

    /* ------------------------------------------------------------------
     *  Isang naka-assign na desktop (card)
     * ------------------------------------------------------------------ */
    function desktopCard(d) {
        return `
          <div class="up-desk">
            <div class="up-desk-head">
              ${d.qr ? `<img src="inventory/qrcodes/${esc(d.qr)}" alt="QR" class="up-desk-qr">` : '<div class="up-desk-icon"><i class="bi bi-pc-display"></i></div>'}
              <div class="min-w-0">
                <div class="up-desk-title">${val(d.computer)}</div>
                <div class="up-post-meta">${d.area ? esc(d.area) + ' · ' : ''}Assigned ${val(d.assigned)}</div>
              </div>
            </div>
            <div class="row g-3">
              <div class="col-md-4">
                <div class="up-desk-sec">Device</div>
                ${field('CPU', d.cpu)}${field('RAM', d.ram)}${field('Storage', d.rom)}${field('Motherboard', d.motherboard)}
              </div>
              <div class="col-md-4">
                <div class="up-desk-sec">Network &amp; Security</div>
                ${field('IP Address', d.ip)}${field('MAC Address', d.mac)}${field('Windows Key', d.windows_key)}${field('Antivirus', d.antivirus)}${field('Tag Number', d.tag)}
              </div>
              <div class="col-md-4">
                <div class="up-desk-sec">Peripherals</div>
                ${field('Monitor', d.monitor)}${field('Keyboard', d.keyboard)}${field('Mouse', d.mouse)}${field('AVR', d.avr)}
              </div>
            </div>
            ${d.remarks && d.remarks.trim() ? `<div class="up-post-remarks mt-2"><i class="bi bi-chat-left-text me-1"></i>${esc(d.remarks)}</div>` : ''}
          </div>`;
    }

    function render(data) {
        const u = data.user;
        const inUse = data.history.filter(h => h.in_use).length;
        // Positions / departments: account muna, saka ang dagdag (para sa permissions)
        const positions = (u.positions && u.positions.length ? u.positions : [u.position]).filter(v => v && String(v).trim());
        const depts = (u.departments && u.departments.length ? u.departments : [u.department]).filter(v => v && String(v).trim());
        const sub = depts.length ? esc(depts[0]) + (depts.length > 1 ? ' <span class="up-muted">+ ' + (depts.length - 1) + ' more department' + (depts.length > 2 ? 's' : '') + '</span>' : '') : '';
        const chip = (v, main, cls, what) => '<span class="up-pos-chip ' + cls + (main ? ' is-main' : ' is-side') + '"'
            + ' title="' + (main ? 'Main ' + what + ' (on the account)' : 'Also assigned (permissions only)') + '">'
            + (main ? '<i class="bi bi-star-fill"></i>' : '') + esc(v) + '</span>';
        const posChips = positions.map((p, i) => chip(p, i === 0, '', 'position')).join('');
        const deptChips = depts.map((d, i) => chip(d, i === 0, 'up-dept-chip', 'department')).join('');
        const mainPosChip = positions.length ? chip(positions[0], true, '', 'position') : '';
        const mainDeptChip = depts.length ? chip(depts[0], true, 'up-dept-chip', 'department') : '';
        const pageUrl = `?page=${LINK}&user_id=${encodeURIComponent(u.user_id)}`;

        const full = modalEl.querySelector('[data-up-fullpage]');
        full.href = pageUrl;
        full.classList.remove('d-none');

        setBody(`
          <div class="up-cover"></div>

          <div class="up-head">
            <div class="up-avatar" style="--up-hue:${hue(u.fullname)}">${esc(initials(u.fullname))}</div>
            <div class="up-ident">
              <h4 class="up-name" id="upName">${esc(u.fullname)}</h4>
              <div class="up-pos-chips">${posChips || '<span class="up-muted">No position</span>'}</div>
              <div class="up-sub">${sub}</div>
              <div class="up-chips">
                <span class="up-chip ${u.is_active ? 'up-chip-on' : 'up-chip-off'}"><i class="bi bi-circle-fill"></i>${u.is_active ? 'Active' : 'Inactive'}</span>
                ${u.user_type ? `<span class="up-chip"><i class="bi bi-person-badge"></i>${esc(u.user_type.charAt(0).toUpperCase() + u.user_type.slice(1))}</span>` : ''}
                ${u.company ? `<span class="up-chip"><i class="bi bi-building"></i>${esc(u.company)}</span>` : ''}
              </div>
            </div>
          </div>

          <div class="up-stats">
            <div><b>${data.history.length}</b><span>Transactions</span></div>
            <div><b>${inUse}</b><span>In use</span></div>
            <div><b>${data.desktops.length}</b><span>Desktops</span></div>
          </div>

          <div class="up-about">
            <div class="up-about-title">About</div>
            <div class="up-about-grid">
              <div><i class="bi bi-person-vcard"></i><span>Employee ID</span><b>${val(u.emp_id)}</b></div>
              <div><i class="bi bi-envelope"></i><span>Email</span><b>${val(u.email)}</b></div>
              <div><i class="bi bi-diagram-3"></i><span>Department</span><b class="up-chip-list">${mainDeptChip || val('')}</b></div>
              <div><i class="bi bi-briefcase"></i><span>Position</span><b class="up-chip-list">${mainPosChip || val('')}</b></div>
              <div><i class="bi bi-geo-alt"></i><span>Area</span><b>${val(u.area)}</b></div>
              <div><i class="bi bi-calendar-check"></i><span>Date Hired</span><b>${val(u.date_hired)}</b></div>
              <div><i class="bi bi-calendar-x"></i><span>Date Resigned</span><b>${val(u.date_resigned)}</b></div>
            </div>
          </div>

          <div class="up-tabs" role="tablist">
            <button type="button" class="up-tab active" role="tab" aria-selected="true" data-up-tab="history">
              🕒 Issued / Borrowed Assets History <span class="up-count">${data.history.length}</span>
            </button>
            <button type="button" class="up-tab" role="tab" aria-selected="false" data-up-tab="desktops">
              💻 Assigned Desktop <span class="up-count">${data.desktops.length}</span>
            </button>
          </div>

          <div class="up-pane" data-up-pane="history">
            ${data.history.length ? data.history.map(historyItem).join('')
              : '<div class="up-empty"><i class="bi bi-inbox"></i>No assets have been issued to this user.</div>'}
          </div>
          <div class="up-pane d-none" data-up-pane="desktops">
            ${data.desktops.length ? data.desktops.map(desktopCard).join('')
              : '<div class="up-empty"><i class="bi bi-pc-display"></i>No desktop assigned.</div>'}
          </div>`);
    }

    /* ------------------------------------------------------------------
     *  NAVIGATION: ‹ › sa listahang ibinigay (hal. naka-filter na Users table)
     * ------------------------------------------------------------------ */
    const nav = { list: [] };
    function updateNav() {
        const i = nav.list.indexOf(String(lastId));
        const on = nav.list.length > 1 && i >= 0;
        modalEl.querySelectorAll('[data-up-nav]').forEach(b => {
            b.classList.toggle('d-none', !on);
            b.disabled = !on || (b.dataset.upNav === '-1' ? i <= 0 : i >= nav.list.length - 1);
        });
        const c = modalEl.querySelector('[data-up-count]');
        c.classList.toggle('d-none', !on);
        c.textContent = on ? (i + 1) + ' of ' + nav.list.length : '';
    }
    function step(d) {
        const i = nav.list.indexOf(String(lastId));
        const next = nav.list[i + d];
        if (i < 0 || !next) return;
        open(next, { keepList: true });
        if (typeof nav.onMove === 'function') nav.onMove(next);
    }

    /* ------------------------------------------------------------------
     *  open(userId, opts) - buksan ang profile
     *    opts.list   = [user_id, ...]  -> may ‹ › (← →) sa pagkakasunod na ito
     *    opts.onMove = fn(id)          -> tinatawag kapag lumipat ng user
     * ------------------------------------------------------------------ */
    async function open(userId, opts) {
        userId = parseInt(userId, 10);
        if (!userId || typeof bootstrap === 'undefined') return false;
        opts = opts || {};
        build();
        lastId = userId;
        if (!opts.keepList) { nav.list = (opts.list || []).map(String); nav.onMove = opts.onMove || null; }
        updateNav();
        const my = ++reqNo;

        // Isara muna ang ibang bukas na modal (hal. Details) para walang patong
        document.querySelectorAll('.modal.show').forEach(m => {
            if (m !== modalEl) bootstrap.Modal.getOrCreateInstance(m).hide();
        });

        loading();
        modal.show();

        try {
            const res  = await fetch('index.php?ajax=user_profile&user_id=' + userId, { credentials: 'same-origin' });
            const text = await res.text();
            let data;
            try { data = JSON.parse(text); }
            catch (_) {
                throw new Error(res.redirected || /login/i.test(text)
                    ? 'Your session has expired. Please log in again.'
                    : 'Server error. Please try again.');
            }
            if (!data.success) throw new Error(data.message || 'Profile could not be loaded.');
            if (my === reqNo) render(data);
        } catch (err) {
            if (my === reqNo) errorView(err.message);
        }
        return true;
    }

    // Click sa link ng user -> pop-up (capture: mauna sa row click ng table)
    document.addEventListener('click', function (e) {
        if (e.defaultPrevented || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
        const a = e.target.closest('a[href*="' + LINK + '"]');
        if (!a || a.closest('#userProfileModal')) return;
        const id = new URL(a.href, location.href).searchParams.get('user_id');
        if (!id) return;
        e.preventDefault();
        e.stopPropagation();
        open(id);
    }, true);

    window.itsmUserProfile = { open, reload: () => lastId && open(lastId, { keepList: true }) };
})();
