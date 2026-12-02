/*
 * ============================================================================
 *  CONTROL PANEL
 * ============================================================================
 *  ANO ITO : Estado ng environments, PR, database at release; mga pop-up na may
 *            kumpirmasyon; at buhay na hakbang + log ng bawat gawain.
 *  GAMIT   : <script src="../assets/js/deploy.js"></script>  (window.DEPLOY)
 *  DATA    : ?ajax=deploy   do=state | job | run
 *  OUTPUT  : Walang return.
 * ============================================================================
 */
(function () {
    const $ = id => document.getElementById(id);
    if (!$('dpEnvs')) return;
    const D = window.DEPLOY, esc = v => String(v == null ? '' : v).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const modal = id => bootstrap.Modal.getOrCreateInstance($(id)), toast = (m, t) => window.showToast && showToast(m, t);
    const when = t => t ? new Date(t * 1000).toLocaleString('en-US', { timeZone: 'Asia/Manila', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : '';
    const whenY = t => new Date(t * 1000).toLocaleString('en-US', { timeZone: 'Asia/Manila', weekday: 'short', month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' });
    const manila = t => { const p = Object.fromEntries(new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Manila', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).formatToParts(new Date(t)).map(x => [x.type, x.value])); return `${p.year}-${p.month}-${p.day}T${p.hour}:${p.minute}`; };
    const now = () => Date.now() + skew;                                // oras ng server, hindi ng computer
    const left = s => { const m = Math.max(0, Math.round(s / 60)), d = Math.floor(m / 1440), h = Math.floor(m % 1440 / 60); return [d ? d + 'd' : '', h ? h + 'h' : '', !d ? m % 60 + 'm' : ''].filter(Boolean).join(' '); };
    let skew = 0;
    const plural = (n, w) => n + ' ' + w + (n === 1 ? '' : 's');
    const NAMES = { commit: 'Commit and push', push: 'Push again', sync: 'Get latest from GitHub', merge: 'Merge pull request', db_copy: 'Copy production to staging', release: 'Release', switch: 'Switch production', transfer: 'Finish transfer', rollback: 'Roll back', tag: 'Create version tag', schedule: 'Schedule', unschedule: 'Cancel schedule', reschedule: 'Change schedule', schedule_now: 'Go live now', scheduled: 'Scheduled release', refresh: 'Refresh', preflight: 'Check the release', quickfix: 'Quick fix', quickfix_check: 'Check the quick fix' };
    let envHtml = '', relHtml = '', G = {}, allHist = false, S = {}, W = {}, J = [], dirty = new Set(), alive = true;
    if (window.itsmNav && itsmNav.onLeave) itsmNav.onLeave(() => { alive = false; });

    /* ---------- AJAX ---------- */
    async function api(b) {
        const body = new URLSearchParams(b);
        body.append('csrf', D.csrf); body.append('t', Date.now() + '-' + Math.random());
        const r = await fetch('index.php?ajax=deploy', { method: 'POST', body, credentials: 'same-origin' });
        let j; try { j = JSON.parse(await r.text()); } catch (_) { throw new Error('Your session may have expired. Please reload the page.'); }
        if (!j.success) { const e = new Error(j.message || 'Something went wrong.'); e.field = j.field; throw e; }
        return j;
    }
    const run = (action, o) => api(Object.assign({ do: 'run', action }, o || {})).then(j => j.id);
    const wait = ms => new Promise(r => setTimeout(r, ms));
    async function finish(id, tick) {                                   // hintayin ang gawain
        for (;;) {
            let j; try { j = (await api({ do: 'job', id })).job; } catch (e) { if (!alive) return null; await wait(2500); continue; }
            if (tick) tick(j);
            if (j.status === 'done' || j.status === 'failed') return j;
            if (!alive) return null;
            await wait(1200);
        }
    }
    async function quiet(action, o) { const j = await finish(await run(action, o)); if (!j) throw new Error('Cancelled.'); if (j.status === 'failed') throw new Error(j.message); return j.result || {}; }

    /* ---------- ESTADO ---------- */
    async function load(silent) {
        try { const r = await api({ do: 'state' }); S = r.status || {}; if (S.now) skew = S.now * 1000 - Date.now(); W = r.worker || {}; J = r.jobs || []; G = r.gh || {}; gate(); if (G.ok) draw(); } catch (e) { if (!silent) toast(e.message, 'danger'); }
    }
    const slot = n => (S.slots && S.slots.slots || {})[n] || {}, ready = () => W.setup && W.on, running = () => J.some(j => j.status === 'running');
    const gitOk = () => S.git && !S.git.error && S.git.files;
    const schedLabel = s => ({ release: `Release to Production ${s.slot} only`, release_switch: `Release to Production ${s.slot}, then make it live (${s.mode === 'gradual' ? 'users move gradually' : 'everyone moves'})`, switch: `Switch to Production ${s.slot} and move ${s.mode === 'gradual' ? 'users gradually' : 'everyone'}` }[s.kind]);
    function flow() {                                                    // [kasalukuyang hakbang 0-5, text, button]
        const g = S.git || {}, s = S.slots || {}, pr = S.pr && S.pr.number ? S.pr : null, t = slot(s.target), base = g.base || {};
        if (S.schedule) return [S.schedule.kind === 'switch' ? 3 : 2, schedLabel(S.schedule) + ' on ' + whenY(S.schedule.run_at) + '.', 'sched_edit', 'Change schedule'];
        if (s.setup && t.state === 'draining') return [4, t.users === null ? 'Users are moving to the new version.' : plural(t.users, 'user') + ` still on Production ${s.target}.`, 'transfer', 'Finish transfer'];
        if (s.setup && t.state === 'ready') return [3, `Production ${s.target} is ready.`, 'switch', 'Switch users'];
        if (pr) return [1, `Pull request #${pr.number} is open.`, 'merge', 'Review and merge'];
        if ((g.files || []).length) return [0, plural(g.files.length, 'changed file') + ' on staging.', 'commit', 'Commit and push'];
        if ((g.ahead || []).length) return [0, plural(g.ahead.length, 'commit') + ' not in a pull request.', 'push', 'Create pull request'];
        if (s.setup && base.sha && base.sha !== slot(s.active).head) return [2, 'Merged code is not live yet.', 'release', `Release to Production ${s.target}`];
        return [5, 'Everything is up to date.', '', ''];
    }
    function btn(act, label, cls, why, icon) { return `<button type="button" class="btn btn-sm ${cls || 'btn-outline-secondary'}" data-dp="${act}"${why ? ` disabled title="${esc(why)}"` : ''}>${icon ? `<i class="bi ${icon} me-1"></i> ` : ''}${label}</button>`; }
    /* Button ng Release ayon sa hakbang: isang susunod na pipindutin, isang kapalit (schedule), at ang iba ay nasa "Other actions".
       Ang hindi puwede sa hakbang na ito ay hindi ipinapakita. next = susunod na hakbang ng buong page (flow) */
    function relActs(next) {
        const s = S.slots || {}, g = S.git || {}, base = g.base || {}, n = s.target, t = slot(n), a = slot(s.active);
        const why = !ready() ? 'The worker is off.' : !D.can.release ? "You don't have permission to release." : running() ? 'Another job is running.' : '';
        let txt = '', main = null, alt = null, more = [];                  // main / alt: [gawain, label, icon] ; more: + [paliwanag, delikado]
        const back = s.rollback === n, v = esc(t.version || 'the new version');
        const mBack = ['rollback', 'Roll back', 'bi-arrow-counterclockwise', `Make Production ${n} live again.`, true];
        const mPrev = ['preview', 'Preview', 'bi-eye', `Open Production ${n} in your browser only.`];
        if (!s.setup) txt = 'Set up Production 1 and 2 first.';
        else if (S.schedule) {
            txt = `<b>Nothing to press.</b> It starts by itself on ${esc(whenY(S.schedule.run_at))}. Change or cancel it at the top of this page.`;
            if (t.state === 'ready') more = [mPrev];
        } else if (t.state === 'draining') {
            txt = t.users === null ? `Some users may still be on Production ${n}.` : t.users ? `${plural(t.users, 'user')} still on Production ${n}. You can wait, or finish now.` : `Nobody is left on Production ${n}.`;
            main = ['transfer', 'Finish transfer', 'bi-check2-circle'];
            if (back) more = [mBack];
        } else if (t.state === 'ready') {
            const newer = base.sha && base.sha !== t.head;
            txt = `${v} is in Production ${n}. Make it live now, or set a time.` + (newer ? ' <b>A newer merge is on GitHub.</b> To include it, use Other actions.' : '');
            main = ['switch', 'Switch users', 'bi-shuffle']; alt = ['sched_switch', 'Schedule switch', 'bi-calendar-event'];
            more = [mPrev, ['release', newer ? 'Release the newer version' : 'Release again', 'bi-rocket-takeoff', `Replaces ${v} in Production ${n}. Users are not affected.`],
                ['sched_release', newer ? 'Schedule the newer version' : 'Schedule a new release', 'bi-calendar-plus', 'Release again and make it live at a set time.']];
        } else if (base.sha && base.sha !== a.head) {
            txt = `Merged code is not in production yet. Release puts it in Production ${n}; users are not affected.`;
            main = ['release', 'Release to Production ' + n, 'bi-rocket-takeoff']; alt = ['sched_release', 'Schedule release', 'bi-calendar-event'];
            if (back) more = [mBack];
        } else {
            txt = base.sha ? 'Production has the newest merge. Nothing to release.' : 'No data yet.';
            if (base.sha) more = [['release', 'Release again', 'bi-rocket-takeoff', `Put the same version in Production ${n}.`]];
            if (back) more.push(mBack);
        }
        // Quick fix: maliit na ayos diretso sa live (walang switch / logout). v2 lang ang live.
        // May bukas na PR: hindi pa ito kasama (main lang ang kinukuha), kaya i-merge muna
        if (s.setup && !S.schedule && base.sha && base.sha !== a.head && a.v2) {
            const qpr = S.pr && S.pr.number ? S.pr : null, qv = esc(S.base_tag || 'the merged code');
            more.push(['quickfix', 'Quick fix (small update)' + (qpr ? '' : ': ' + qv), 'bi-lightning-charge', qpr ? `Merge pull request #${qpr.number} first. Quick fix uses only what is merged.` : `Put ${qv} straight into Production ${s.active}. Users stay logged in and see no message.`]);
        }
        const menu = more.length ? `<div class="dropdown dp-more"><button type="button" class="btn btn-sm btn-light dropdown-toggle" data-bs-toggle="dropdown" data-bs-popper-config='{"strategy":"fixed"}' aria-expanded="false"${why ? ` disabled title="${esc(why)}"` : ''}>Other actions</button><ul class="dropdown-menu dropdown-menu-end shadow">${more.map(m => `<li><button type="button" class="dropdown-item${m[4] ? ' text-danger' : ''}" data-dp="${m[0]}"><i class="bi ${m[2]}"></i><span>${m[1]}<small>${m[3]}</small></span></button></li>`).join('')}</ul></div>` : '';
        return `<div class="dp-stepbox"><p>${txt}</p>${main || alt || menu ? `<div class="dp-acts">${main ? btn(main[0], main[1], !next || next === main[0] ? 'btn-primary' : 'btn-outline-primary', why, main[2]) : ''}${alt ? btn(alt[0], alt[1], '', why, alt[2]) : ''}${menu}</div>` : ''}${why && (main || menu) ? `<span class="dp-why">${esc(why)}</span>` : ''}</div>`;
    }
    const t0 = s => slot(s.target);
    const seenSched = () => { try { return localStorage.getItem('dpSchedSeen') || ''; } catch (_) { return ''; } };
    function draw() {
        const w = $('dpWorker'), g = S.git || {}, s = S.slots || {}, db = S.db || {}, pr = S.pr && S.pr.number ? S.pr : null;
        const run1 = J.find(j => j.status === 'running');
        w.className = 'dp-worker ' + (run1 ? 'busy' : ready() ? 'on' : 'off');
        w.lastElementChild.textContent = run1 ? (NAMES[run1.action] || 'Working') + ' is running' : ready() ? 'Worker on' : 'Worker off';

        /* Paalala */
        const al = [];
        if (!ready()) al.push(`<div class="dp-alert bad"><i class="bi bi-exclamation-octagon"></i><div><b>The worker is off.</b> Buttons will not work until it is on. On the server, run this once as administrator:<br><code>${esc(D.cmd)}</code></div></div>`);
        if (G.private === false) al.push('<div class="dp-alert"><i class="bi bi-globe"></i><div><b>The repository is public.</b> Anyone can read the code and the pull requests. The owner can change it in GitHub: Settings, General, Change visibility.</div></div>');
        const noSched = !ready() || running() || !D.can.release ? 'Not available now.' : '';
        if (S.schedule) {
            const c = S.schedule, due = c.run_at * 1000 <= now();
            al.push(`<div class="dp-alert info"><i class="bi bi-calendar-check"></i><div><b>Scheduled: ${esc(schedLabel(c))}</b> ${esc(c.version || '')} <span class="dp-sha">${esc(c.sha)}</span><br>${esc(whenY(c.run_at))} Manila time, ${due ? 'starting now' : 'in ' + left(c.run_at - now() / 1000)}. Set by ${esc(c.by_name)}.${c.kind === 'release' ? '<br><b>This will not go live by itself.</b> Use Change to make it live after the release.' : ''}</div><div class="dp-alert-acts">${btn('sched_now', 'Go live now', 'btn-primary', noSched, 'bi-lightning-charge')}${btn('sched_edit', 'Change', '', noSched, 'bi-pencil')}${btn('unschedule', 'Cancel schedule', 'btn-outline-danger', noSched)}</div></div>`);
        }
        /* Resulta ng huling naka-schedule (hanggang may bagong gawain o isara) */
        const last = J.find(j => ['scheduled', 'switch', 'release', 'rollback', 'schedule', 'transfer'].includes(j.action) && j.status !== 'running');
        if (last && last.action === 'scheduled' && !S.schedule && now() / 1000 - last.at < 259200 && seenSched() !== last.id) {
            const ok = last.status === 'done';
            al.push(`<div class="dp-alert ${ok ? 'good' : 'bad'}" role="status"><i class="bi ${ok ? 'bi-check-circle' : 'bi-exclamation-octagon'}"></i><div><b>${ok ? 'The scheduled release is done.' : 'The scheduled release did not go live.'}</b> ${esc(last.message)}<br>${esc(whenY(last.at))} Manila time.</div><div class="dp-alert-acts"><button type="button" class="btn btn-sm btn-outline-secondary" data-dp="sched_log" data-id="${esc(last.id)}">View log</button>${s.setup && t0(s).state === 'ready' ? btn('switch', 'Switch users', 'btn-primary', noSched, 'bi-shuffle') + btn('sched_switch', 'Schedule again', '', noSched, 'bi-calendar-event') : !ok ? btn('release', 'Release again', 'btn-primary', noSched, 'bi-rocket-takeoff') : ''}${ok && s.rollback === s.target ? btn('rollback', 'Roll back', 'btn-outline-danger', noSched) : ''}<button type="button" class="btn btn-sm btn-light" data-dp="sched_hide" data-id="${esc(last.id)}">Dismiss</button></div></div>`);
        }
        if (g.busy) al.push(`<div class="dp-alert bad"><i class="bi bi-exclamation-octagon"></i><div>A ${esc(g.busy)} is not finished in the staging folder.</div></div>`);
        if ((g.behind || []).length) al.push(`<div class="dp-alert${(g.conflicts || []).length ? ' bad' : ''}"><i class="bi bi-cloud-arrow-down"></i><div><details><summary>GitHub has ${plural(g.behind.length, 'commit')} that staging does not have${(g.conflicts || []).length ? ', with conflicts in ' + plural(g.conflicts.length, 'file') : ''}.</summary><ul>${g.behind.map(c => `<li><span class="dp-sha">${esc(c.sha)}</span> ${esc(c.subject)} <small>(${esc(c.who)}, ${when(c.at)})</small></li>`).join('')}</ul>${(g.conflicts || []).length ? `<div class="mt-2"><b>Conflicts to fix in the editor:</b><ul>${g.conflicts.map(f => `<li>${esc(f)}</li>`).join('')}</ul></div>` : ''}</details></div>${(g.conflicts || []).length ? '' : btn('sync', 'Get latest', 'btn-outline-secondary', !ready() || running() ? 'Not available now.' : '')}</div>`);
        if (S.slots && !s.setup) al.push(`<div class="dp-alert"><i class="bi bi-hdd-stack"></i><div><b>Production 1 and 2 are not set up.</b> Commit, pull request and database copy already work. To set them up, run this on the server (it shows the plan first, add <code>--apply</code> to do it):<br><code>${esc(s.cmd || '')}</code></div></div>`);
        $('dpAlerts').innerHTML = al.join('');

        /* Environments */
        const openMenu = (n, note) => `<div class="dropdown dp-open-menu"><button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false"><i class="bi bi-box-arrow-up-right me-1"></i> Open</button><ul class="dropdown-menu shadow"><li><button type="button" class="dropdown-item" data-dp="open" data-n="${n}" data-portal="user">User portal</button></li><li><button type="button" class="dropdown-item" data-dp="open" data-n="${n}" data-portal="admin">Admin portal</button></li></ul><span>${note}</span></div>`;
        const env = (cls, name, badge, ver, meta, links) => `<article class="dp-env ${cls}"><div class="dp-env-top"><b>${name}</b><span class="dp-badge">${badge}</span></div>${ver}<div class="dp-meta">${meta}</div>${links || ''}</article>`;
        let h = env('', 'Staging', 'Development', `<div class="dp-ver">${esc(g.head_subject || 'No data yet')}</div><div class="dp-sha">${esc((g.head || '').slice(0, 7))}</div>`, `<span><b>${(g.files || []).length}</b> changed files</span><span><b>${(g.ahead || []).length}</b> commits ahead</span>`, openMenu('s', '/Koppel-ITSM-staging/'));
        [1, 2].forEach(n => {
            if (!s.setup) { h += env('empty', 'Production ' + n, 'Not set up', '<div class="dp-ver text-muted">' + (n === 1 ? 'The current production' : 'A copy for the next release') + '</div>', '', n === 1 ? openMenu('live', '/Koppel-ITSM/') : ''); return; }
            const x = slot(n), B = { live: 'Live', draining: 'Transferring users', ready: 'Ready', standby: 'Standby' };
            h += env(x.state, 'Production ' + n, B[x.state], `<div class="dp-ver">${esc(x.version ? x.version + ' ' : '')}${esc(x.subject || 'Current version (v1)')}</div><div class="dp-sha">${esc((x.head || '').slice(0, 7))}</div>`,
                `${x.state === 'live' || x.state === 'draining' ? (x.users === null ? '<span>Active users are not reported (v1)</span>' : `<span><b>${x.users}</b> active user${x.users === 1 ? '' : 's'}</span>`) : ''}${x.at ? `<span>${when(x.at)}</span>` : ''}${n === s.target && x.state === 'standby' ? '<span class="dp-target">Next release goes here</span>' : ''}`,
                n === s.active ? openMenu('live', '/Koppel-ITSM/ (users)') : D.can.release ? openMenu('p', '/Koppel-ITSM/ (only in your browser)') : '');
        });
        if (envHtml !== h) { envHtml = h; $('dpEnvs').innerHTML = h; }          // huwag isara ang bukas na menu kung walang nagbago

        /* Daloy */
        const [step, txt, act, lab] = flow();
        $('dpFlow').innerHTML = ['Commit', 'Merge', 'Release', 'Switch', 'Transfer'].map((l, i) => `<li class="${i < step ? 'done' : i === step ? 'now' : ''}"${i === step ? ' aria-current="step"' : ''}><span>${i < step ? '<i class="bi bi-check-lg"></i>' : i + 1}</span>${l}</li>`).join('');
        $('dpNext').innerHTML = S.git ? `<small>${esc(txt)}</small>${act ? btn(act, lab, act === 'sched_edit' ? '' : 'btn-primary', !ready() ? 'The worker is off.' : running() ? 'Another job is running.' : S.schedule && ['merge', 'release', 'switch'].includes(act) ? 'A release is scheduled. Cancel it first.' : '') : ''}` : '<small>No data yet. Turn on the worker, then refresh.</small>';

        /* Git */
        const nope = !ready() ? 'The worker is off.' : running() ? 'Another job is running.' : !D.can.commit ? "You don't have permission." : !gitOk() ? 'No data yet.' : '';
        $('dpGit').innerHTML = `<div class="dp-sec"><h6>Source and pull request</h6></div><ul class="dp-rows">
            <li><span>Repository</span><span>${esc(S.github || '')}</span></li>
            <li><span>Changed files</span><span>${(g.files || []).length}</span></li>
            <li><span>Pull request</span><span>${pr ? `<a href="${esc(/^https:\/\//.test(pr.url) ? pr.url : '#')}" target="_blank" rel="noopener">#${pr.number} ${esc(pr.title)}</a>` : S.pr && S.pr.error ? 'Not available' : 'None open'}</span></li>
            ${pr ? `<li><span>Can be merged</span><span class="${(pr.mergeable === 'MERGEABLE' ? 'good' : pr.mergeable === 'CONFLICTING' ? 'bad' : '')}">${({ MERGEABLE: 'Yes', CONFLICTING: 'No, conflicts', BLOCKED: 'Needs review on GitHub' }[pr.mergeable] || 'Checking')}</span></li>` : `<li><span>Commits to include</span><span>${(g.ahead || []).length}</span></li>`}
            <li><span>GitHub</span><span class="${g.error ? 'bad' : (g.behind || []).length ? 'warn' : 'good'}">${g.error ? 'Offline' : (g.behind || []).length ? plural(g.behind.length, 'commit') + ' behind' : 'Up to date'}</span></li></ul>
            <div class="dp-acts">${(g.files || []).length ? btn('commit', pr ? 'Commit to this PR' : 'Commit and push', act === 'commit' ? 'btn-primary' : 'btn-outline-primary', nope, 'bi-git') : ''}${(g.ahead || []).length && !(g.files || []).length && (!pr || pr.headRefOid !== g.head) ? btn('push', pr ? 'Push to this PR' : 'Create pull request', act === 'push' ? 'btn-primary' : 'btn-outline-primary', nope) : ''}${pr ? btn('merge', 'Review and merge', act === 'merge' ? 'btn-primary' : 'btn-outline-primary', nope || (S.schedule ? 'A release is scheduled. Cancel it first.' : pr.mergeable !== 'MERGEABLE' ? 'It cannot be merged yet.' : ''), 'bi-sign-merge-right') : ''}${S.tags && g.base && !S.base_tag ? btn('tag', 'Add version tag', '', nope, 'bi-tag') : ''}${!(g.files || []).length && !(g.ahead || []).length && !pr ? '<span class="dp-why">No changes to commit or merge.</span>' : ''}</div>`;

        /* Database */
        const R = db.prod && db.staging ? Object.keys(db.prod.rows).map(k => `<tr><td>${esc(k)}</td><td>${db.prod.rows[k].toLocaleString()}</td><td>${db.staging.rows[k].toLocaleString()}</td></tr>`).join('') : '';
        $('dpDb').innerHTML = `<div class="dp-sec"><h6>Database</h6></div>${R ? `<table class="dp-mini"><thead><tr><th></th><th>Production</th><th>Staging</th></tr></thead><tbody>${R}</tbody></table>
            <ul class="dp-rows"><li><span>Added on staging</span><span>${plural(db.create.length, 'table')}, ${plural(db.changes.length, 'change')}</span></li><li><span>Needs review</span><span class="${db.review.length ? 'bad' : 'good'}">${db.review.length || 'None'}</span></li></ul>` : `<p class="text-muted small">${esc(db.error || 'No data yet.')}</p>`}
            <div class="dp-acts">${btn('db_copy', 'Copy production to staging', 'btn-outline-primary', !ready() ? 'The worker is off.' : running() ? 'Another job is running.' : !D.can.db ? "You don't have permission." : !R ? 'No data yet.' : '', 'bi-database-down')}${R ? btn('structure', 'View structure', '') : ''}</div>`;

        /* Release */
        const t = slot(s.target);
        const relNew = `<div class="dp-sec"><h6>Release</h6></div><ul class="dp-rows">
            <li><span>Live now</span><span>${s.setup ? 'Production ' + s.active : 'Current production'}</span></li>
            <li><span>Next release</span><span>${s.setup ? 'Production ' + s.target : 'Not set up'}</span></li>
            <li><span>On GitHub</span><span>${g.base ? `<span class="dp-sha">${esc(g.base.sha.slice(0, 7))}</span> ${esc(g.base.subject)}` : 'No data yet'}</span></li>
            <li><span>Version on main</span><span class="${S.base_tag ? '' : 'warn'}">${esc(S.base_tag || 'No tag')}</span></li>
            <li><span>Live version</span><span>${s.setup ? esc(slot(s.active).version || 'v1') : 'Not set up'}${s.tag_missing ? ' <span class="warn">(no tag yet)</span>' : ''}</span></li>
            <li><span>Transfer</span><span>${s.setup ? (t.state === 'draining' ? (t.users === null ? 'In progress' : plural(t.users, 'user') + ' left') : 'None') : 'Not set up'}</span></li>
            <li><span>Schedule</span><span>${S.schedule ? esc(whenY(S.schedule.run_at)) : 'None'}</span></li>
            <li><span>Last switch</span><span>${s.switched_at ? when(s.switched_at) : 'None'}</span></li></ul>
            ${relActs(act)}`;
        if (relHtml !== relNew) { relHtml = relNew; $('dpRel').innerHTML = relNew; }      // huwag isara ang bukas na menu kung walang nagbago

        /* History */
        $('dpMore').classList.toggle('d-none', J.length <= 8); $('dpMore').textContent = allHist ? 'Show less' : `Show all (${J.length})`;
        $('dpHist').innerHTML = J.length ? J.slice(0, allHist ? 30 : 8).map(j => `<tr data-job="${esc(j.id)}"><td><button type="button" class="dp-open">${esc(NAMES[j.action] || j.action)}</button></td><td><span class="dp-st ${esc(j.status)}">${({ done: 'Done', failed: 'Failed', running: 'Running' }[j.status] || 'Waiting')}</span></td><td>${esc(j.message)}</td><td>${esc(j.by_name)}${j.gh ? `<small class="d-block text-muted">${esc(j.gh)}</small>` : ''}</td><td class="text-nowrap">${when(j.at)}</td><td class="text-nowrap">${j.ended ? Math.max(1, j.ended - j.at) + ' s' : ''}</td></tr>`).join('') : '<tr><td colspan="6" class="text-center text-muted py-4">No jobs yet.</td></tr>';
    }

    /* ---------- TAKBO NG GAWAIN ---------- */
    let shown = '';
    function drawJob(j) {
        if (shown !== j.id) return;
        $('dpJobT').lastElementChild.textContent = NAMES[j.action] || 'Job';
        const r = $('dpJobRes');
        r.className = 'dp-result ' + (j.status === 'running' ? '' : j.status);
        r.textContent = j.status === 'queued' ? 'Waiting for the worker to start this.' : j.message;
        $('dpSteps').innerHTML = (j.steps || []).map(s => `<li class="${esc(s.status)}">${s.status === 'running' ? '<i><span class="spinner-border" role="status" aria-label="Running"></span></i>' : `<i class="bi ${s.status === 'done' ? 'bi-check-circle-fill' : 'bi-x-circle-fill'}"></i>`}<div class="min-w-0">${esc(s.name)}${s.note ? `<small>${esc(s.note)}</small>` : ''}</div>${s.ms ? `<time>${s.ms < 1000 ? s.ms + ' ms' : (s.ms / 1000).toFixed(1) + ' s'}</time>` : ''}</li>`).join('');
        const l = $('dpLog'), end = l.scrollTop + l.clientHeight >= l.scrollHeight - 20;
        l.textContent = j.log || 'No log.'; if (end) l.scrollTop = l.scrollHeight;
        $('dpJobHint').textContent = j.status === 'running' || j.status === 'queued' ? 'You can close this. The job keeps running.' : '';
        const u = j.result && j.result.url, a = $('dpJobLink');
        a.classList.toggle('d-none', !(u && /^https:\/\//.test(u))); if (u && /^https:\/\//.test(u)) a.href = u;
    }
    async function watch(id) {
        shown = id;
        drawJob({ id, status: 'queued', steps: [], message: '' });
        modal('dpJob').show();
        const j = await finish(id, drawJob);
        if (!j) return null;
        if (!$('dpJob').classList.contains('show')) toast(j.message, j.status === 'done' ? 'success' : 'danger');
        await load(true);
        return j;
    }
    $('dpHist').addEventListener('click', e => { const t = e.target.closest('[data-job]'); if (t) { shown = t.dataset.job; api({ do: 'job', id: shown }).then(r => { drawJob(r.job); modal('dpJob').show(); if (r.job.status === 'running') watch(r.job.id); }).catch(x => toast(x.message, 'danger')); } });

    $('dpMore').addEventListener('click', () => { allHist = !allHist; draw(); });

    /* ---------- KUMPIRMASYON ---------- */
    let todo = null;
    const path = (a, b) => `<div class="dp-path"><div><b>${a[0]}</b>${a[1]}</div><i class="bi bi-arrow-right"></i><div class="to"><b>${b[0]}</b>${b[1]}</div></div>`;
    function ask(o) {
        todo = o;
        $('dpDoT').lastElementChild.textContent = o.title;
        $('dpDoBody').innerHTML = o.html;
        $('dpDoWord').textContent = o.word || '';
        $('dpDoTypeBox').classList.toggle('d-none', !o.word);
        $('dpDoAuth').classList.toggle('d-none', !!o.noAuth);
        $('dpDoErr').textContent = '';
        $('dpDoType').value = ''; $('dpDoPass').value = '';
        $('dpDoForm').querySelectorAll('.is-invalid').forEach(x => x.classList.remove('is-invalid'));
        const b = $('dpDoGo'); b.textContent = o.button; b.className = 'btn ' + (o.danger ? 'btn-danger' : 'btn-primary'); b.classList.toggle('d-none', !!o.noGo); b.disabled = false;
        modal('dpDo').show();
    }
    $('dpDoForm').addEventListener('submit', async e => {
        e.preventDefault();
        const o = todo, b = $('dpDoGo'); if (!o || b.disabled) return;
        const bad = (id, m) => { $(id).classList.add('is-invalid'); $(id).nextElementSibling.textContent = m; $(id).focus(); };
        $('dpDoForm').querySelectorAll('.is-invalid').forEach(x => x.classList.remove('is-invalid'));
        $('dpDoErr').textContent = '';
        if (o.word && $('dpDoType').value.trim() !== o.word) return bad('dpDoType', 'Type ' + o.word + '.');
        if (!o.noAuth && !$('dpDoPass').value) return bad('dpDoPass', 'Enter your password.');
        const data = Object.assign({}, o.data, Object.fromEntries(new FormData($('dpDoForm'))));
        if (o.check) { const m = o.check(data); if (m) { $('dpDoErr').textContent = m; return; } }
        const later = data.when === 'later';
        if (later) { const x = Date.parse((data.run_at || '') + ':00+08:00'); if (isNaN(x) || x < now() + 120000) { $('dpDoErr').textContent = 'Choose a time at least 2 minutes from now.'; $('dpRunAt').focus(); return; } data.kind = o.action; }
        b.disabled = true;
        try { const id = await run(later ? 'schedule' : o.action, data); $('dpDoPass').value = ''; $('dpDo').addEventListener('hidden.bs.modal', () => watch(id), { once: true }); modal('dpDo').hide(); }
        catch (x) { if (x.field === 'password') bad('dpDoPass', x.message); else if (x.field === 'confirm') bad('dpDoType', x.message); else $('dpDoErr').textContent = x.message; b.disabled = false; }
    });

    /* ---------- GITHUB ACCOUNT ---------- */
    const avatar = u => /^https:\/\/avatars\.githubusercontent\.com\//.test(u || '') ? u : '';
    function gate() {
        $('dpMain').classList.toggle('d-none', !G.ok); $('dpLock').classList.toggle('d-none', !!G.ok); $('dpAcct').classList.toggle('d-none', !G.connected);
        if (G.connected) {
            const av = avatar(G.avatar);
            $('dpAcctImg').classList.toggle('d-none', !av); if (av && $('dpAcctImg').src !== av) $('dpAcctImg').src = av;
            $('dpAcctName').textContent = G.login;
            $('dpAcctMenu').innerHTML = `<b>${esc(G.name || G.login)}</b><div class="small text-muted mb-2">${esc(G.login)} on GitHub</div><ul class="dp-rows mb-2"><li><span>Access</span><span class="${G.ok ? 'good' : 'bad'}">${({ admin: 'Owner or admin', write: 'Can write', read: 'Read only', none: 'No access' })[G.permission] || 'Unknown'}</span></li><li><span>Repository</span><span class="${G.private === false ? 'warn' : ''}">${G.private === false ? 'Public' : G.private ? 'Private' : 'Unknown'}</span></li><li><span>Checked</span><span>${when(G.checked)}</span></li></ul><div class="d-flex gap-2 flex-wrap"><button type="button" class="btn btn-sm btn-outline-secondary" data-dp="gh_check">Check again</button>${D.can.release ? '<button type="button" class="btn btn-sm btn-outline-secondary" data-dp="gh_app">Setup</button>' : ''}<button type="button" class="btn btn-sm btn-outline-danger" data-dp="gh_logout">Sign out</button></div>`;
        }
        if (G.ok) return;
        document.querySelectorAll('#dpCommit.show, #dpDo.show').forEach(m => bootstrap.Modal.getOrCreateInstance(m).hide());
        const w = $('dpWorker'); w.className = 'dp-worker ' + (ready() ? 'on' : 'off'); w.lastElementChild.textContent = ready() ? 'Worker on' : 'Worker off';
        const off = ready() ? '' : ' disabled title="The worker is off."';
        let h;
        if (!ready()) h = `<h5>The worker is off</h5><p>Run this once on the server as administrator, then reload this page.</p><p><code>${esc(D.cmd)}</code></p>`;
        else if (!G.app) h = `<h5>Connect GitHub</h5><p>The Control Panel needs a GitHub account with write access to the ITSM repository. Set up GitHub once, then sign in.</p>${D.can.release ? `<button type="button" class="btn btn-primary" data-dp="gh_app"><i class="bi bi-gear me-1"></i> Set up GitHub</button>` : '<p class="text-danger">Ask an admin who can release to set it up.</p>'}`;
        else if (G.connected) h = `<h5>No access to the repository</h5><p>${esc(G.error || 'This account cannot be used here.')}</p><p class="small text-muted">Signed in as ${esc(G.login)}.</p><div class="dp-lock-acts"><button type="button" class="btn btn-primary" data-dp="gh_check"${off}>Check again</button><button type="button" class="btn btn-outline-secondary" data-dp="gh_login"${off}>Use another account</button><button type="button" class="btn btn-outline-danger" data-dp="gh_logout"${off}>Sign out</button></div>`;
        else h = `<h5>Sign in with GitHub to continue</h5><p>You will be sent to github.com to sign in. Pushes, pull requests and merges will be made as your account. It needs write access to the ITSM repository.</p>${G.error || G.pending_error ? `<p class="text-danger">${esc(G.error || G.pending_error)}</p>` : ''}<div class="dp-lock-acts"><button type="button" class="btn btn-dark" data-dp="gh_login"${off}><i class="bi bi-github me-1"></i> Sign in with GitHub</button>${D.can.release ? '<button type="button" class="btn btn-light" data-dp="gh_app">Setup</button>' : ''}</div>`;
        h = `<div class="dp-lock"><span class="dp-lock-ico"><i class="bi bi-github"></i></span>${h}</div>`;
        if ($('dpLockBody').dataset.h !== h) { $('dpLockBody').innerHTML = h; $('dpLockBody').dataset.h = h; }
    }
    let signing = false;
    async function signIn() {
        $('dpGhBody').innerHTML = '<div class="py-4"><span class="spinner-border text-primary"></span><p class="mt-3 mb-0">Contacting GitHub</p></div>';
        signing = true; modal('dpGh').show();
        let r;
        try { r = await quiet('gh_login'); } catch (e) { signing = false; $('dpGhBody').innerHTML = `<p class="text-danger mb-0">${esc(e.message)}</p>`; return; }
        if (!signing) return;
        const uri = /^https:\/\/github\.com\//.test(r.uri) ? r.uri : 'https://github.com/login/device';
        $('dpGhBody').innerHTML = `<p class="mb-2">Copy this code and enter it on GitHub.</p><div class="dp-code" id="dpCode">${esc(r.code)}</div><a class="btn btn-dark w-100" href="${esc(uri)}" target="_blank" rel="noopener noreferrer" id="dpGhOpen"><i class="bi bi-github me-1"></i> Copy code and open GitHub</a><p class="small text-muted mt-3 mb-0"><span class="spinner-border spinner-border-sm me-1"></span> Waiting for you to approve on GitHub. The code works until ${new Date(r.expires * 1000).toLocaleTimeString('en-US', { timeZone: 'Asia/Manila', hour: 'numeric', minute: '2-digit' })}.</p><p class="small text-muted mt-2 mb-0">To use a different account, sign out of github.com first or open the link in a private window. Never enter a code that someone else sent you.</p>`;
        $('dpGhOpen').addEventListener('click', () => {
            const c = r.code;
            if (navigator.clipboard && window.isSecureContext) navigator.clipboard.writeText(c).catch(() => {});
            else { const s = getSelection(), g = document.createRange(); g.selectNodeContents($('dpCode')); s.removeAllRanges(); s.addRange(g); try { document.execCommand('copy'); } catch (_) {} }
        });
        while (signing && alive) {
            await wait(2500);
            try { const x = await api({ do: 'state' }); G = x.gh || {}; W = x.worker || {}; } catch (_) { continue; }
            if (G.pending) continue;
            signing = false; modal('dpGh').hide(); await load(true);
            if (G.ok) { toast('Signed in as ' + G.login + '.', 'success'); run('refresh').then(finish).then(() => load(true)).catch(() => {}); }
            else toast(G.pending_error || G.error || 'GitHub sign-in did not finish.', 'danger');
        }
    }
    $('dpGh').addEventListener('hidden.bs.modal', () => { if (signing) { signing = false; run('gh_cancel').catch(() => {}); } });
    $('dpAppForm').addEventListener('submit', async e => {
        e.preventDefault(); const b = $('dpAppGo'); if (b.disabled) return;
        $('dpAppErr').textContent = '';
        if (!$('dpClient').value.trim() || !$('dpAppPass').value) { $('dpAppErr').textContent = 'Enter the Client ID and your ITSM password.'; return; }
        b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Checking';
        try { const r = await quiet('gh_config', { client_id: $('dpClient').value.trim(), password: $('dpAppPass').value }); modal('dpApp').hide(); toast(r.message, 'success'); await load(true); }
        catch (x) { $('dpAppErr').textContent = x.message; } finally { b.disabled = false; b.textContent = 'Check and save'; $('dpAppPass').value = ''; }
    });

    /* ---------- MGA HANDLER ---------- */
    const list = (t, a) => a && a.length ? `<details class="dp-dbl mb-2"><summary>${t} (${a.length})</summary><ul>${a.map(x => `<li>${esc(x)}</li>`).join('')}</ul></details>` : '';
    const opt = (type, name, val, title, sub, on, off) => `<label class="dp-opt"><input type="${type}" class="form-check-input" name="${name}" value="${val}"${on ? ' checked' : ''}${off ? ' disabled' : ''}><span><b>${title}</b><small>${sub}</small></span></label>`;
    /* Pagkatapos ng release: magiging live (default) */
    const afterOpts = v => [['now', 'Make it live: move everyone'], ...(slot(S.slots.active).gradual ? [['gradual', 'Make it live: move users gradually']] : []), ['', 'Release only, not live yet']].map(([k, l]) => `<option value="${k}"${k === v ? ' selected' : ''}>${l}</option>`).join('');
    const pickInput = q => { const r = $('dpDoBody').querySelector(q); if (r) { r.checked = true; r.dispatchEvent(new Event('input', { bubbles: true })); } };
    /* Susunod na 12 MN sa Manila (d = ilang gabi pa). 12:00 AM = simula ng bagong araw, kaya ang gabi ng kahapon ang nakasulat. */
    const midnight = d => Date.parse(manila(now()).slice(0, 10) + 'T00:00:00+08:00') + 864e5 * (d + 1 + (manila(now()).slice(11) >= '23:55' ? 1 : 0));
    const night = t => new Date(t - 36e5).toLocaleDateString('en-US', { timeZone: 'Asia/Manila', weekday: 'long' }) + ' night';
    const nights = () => `<div class="col-12 order-first dp-nights" role="group" aria-label="Quick choices">${[0, 1, 2].map(d => `<button type="button" class="btn btn-sm btn-outline-secondary" data-at="${manila(midnight(d))}"><b>12:00 AM midnight</b><small>${night(midnight(d))}</small></button>`).join('')}</div>`;
    const sched = kind => `<div class="dp-when"><div class="dp-seg" role="radiogroup" aria-label="When"><label><input type="radio" name="when" value="now" checked><span>${kind === 'release' ? 'Release now' : 'Switch now'}</span></label><label><input type="radio" name="when" value="later"><span><i class="bi bi-calendar-event me-1"></i>Schedule</span></label></div>
        <div class="dp-later d-none"><div class="row g-3"><div class="col-md-6"><label class="form-label" for="dpRunAt">Date and time (Asia/Manila)</label><input type="datetime-local" class="form-control" id="dpRunAt" name="run_at" min="${manila(now() + 300000)}" max="${manila(now() + 5184e6)}" value="${manila(midnight(0))}"><div class="form-text" id="dpRunTxt"></div></div>
        ${nights()}
        ${kind === 'release' ? `<div class="col-md-6"><label class="form-label" for="dpAfter">After the release</label><select class="form-select" id="dpAfter" name="after">${afterOpts('now')}</select></div>` : ''}</div>
        <p class="small text-muted mt-2 mb-0">Everything is checked again at that time. It will not continue if GitHub has a newer merge or a check fails. If the server is off, it runs only within 15 minutes of the time you set. Merge, release and roll back are locked until it is done or cancelled.</p></div></div>`;
    $('dpDo').addEventListener('click', e => { const q = e.target.closest('[data-at]'); if (!q) return; $('dpRunAt').value = q.dataset.at; $('dpRunAt').dispatchEvent(new Event('input', { bubbles: true })); });
    $('dpDo').addEventListener('input', e => {
        if (e.target.name === 'when' && todo) { const l = e.target.value === 'later'; $('dpDoBody').querySelector('.dp-later').classList.toggle('d-none', !l); $('dpDoGo').textContent = l ? 'Schedule' : todo.button; }
        const t = $('dpRunTxt'), v = ($('dpRunAt') || {}).value;
        if (t) { const x = v ? Date.parse(v + ':00+08:00') : NaN; $('dpDoBody').querySelectorAll('[data-at]').forEach(q => { const on = q.dataset.at === v; q.classList.toggle('active', on); q.setAttribute('aria-pressed', on); }); t.textContent = isNaN(x) ? '' : x < now() + 120000 ? 'Choose a time at least 2 minutes from now.' : whenY(x / 1000) + ', in ' + left((x - now()) / 1000) + '. Manila time now: ' + new Date(now()).toLocaleTimeString('en-US', { timeZone: 'Asia/Manila', hour: 'numeric', minute: '2-digit' }); }
    });
    /* Form ng version tag (merge at Add version tag): puwedeng i-edit */
    const verOk = v => /^v\d{1,3}\.\d{1,3}$/.test((v || '').trim()), usedTags = () => Object.keys(S.tags || {});
    const verForm = title => `<div class="dp-when"><div class="row g-3"><div class="col-md-5"><label class="form-label" for="dpVer">Version tag <span class="text-danger">*</span></label><input class="form-control" id="dpVer" name="version" value="${esc(S.next_version || '')}" placeholder="v2.01" maxlength="8" autocomplete="off" spellcheck="false"><div class="form-text">Change log: ${esc(S.log_version || 'none')}. Use a new version each time.</div></div><div class="col-md-7"><span class="form-label d-block">Tags already used</span><div class="dp-tags">${usedTags().slice(0, 10).map(t => `<span>${esc(t)}</span>`).join('') || 'None'}</div></div><div class="col-12"><label class="form-label" for="dpNotes">Version notes</label><textarea class="form-control" id="dpNotes" name="notes" rows="2" maxlength="2000">${esc(title || '')}</textarea></div></div></div>`;
    const verCheck = d => !verOk(d.version) ? 'Enter a version like v2.01.' : usedTags().some(t => t === d.version.trim()) ? d.version.trim() + ' is already used. Use a new version.' : '';
    const H = {
        gh_login: () => signIn(),
        gh_app: () => { $('dpClient').value = G.client_id || ''; $('dpAppErr').textContent = ''; $('dpAppPass').value = ''; modal('dpApp').show(); },
        gh_check: async b => { b.disabled = true; try { const r = await quiet('gh_check'); toast(r.message, 'info'); } catch (e) { toast(e.message, 'danger'); } b.disabled = false; await load(true); },
        gh_logout: () => itsmConfirm({ title: 'Sign out of GitHub?', message: 'You cannot use the Control Panel until you sign in again.', confirmText: 'Sign out', variant: 'warning' }).then(async ok => { if (!ok) return; try { await quiet('gh_logout'); await load(true); } catch (e) { toast(e.message, 'danger'); } }),
        tag: () => { const b = S.git.base; ask({ title: 'Add version tag', action: 'tag', button: 'Add tag', check: verCheck, data: { sha: b.sha }, html: `<p class="mb-0">Tag the code that is on main now: <span class="dp-sha">${esc(b.sha.slice(0, 7))}</span> ${esc(b.subject)}</p>` + verForm('') }); },
        unschedule: () => itsmConfirm({ title: 'Cancel the schedule?', message: schedLabel(S.schedule) + ' on ' + whenY(S.schedule.run_at) + ' will not run.', confirmText: 'Cancel schedule', variant: 'danger' }).then(async ok => { if (!ok) return; try { await watch(await run('unschedule')); } catch (e) { toast(e.message, 'danger'); } }),
        commit: () => openCommit(false), push: () => openCommit(true),
        sync: async () => { try { await watch(await run('sync')); } catch (e) { toast(e.message, 'danger'); } },
        merge: () => { const p = S.pr; ask({ title: 'Review and merge', action: 'merge', button: 'Merge and tag', check: verCheck, data: { number: p.number, sha: p.headRefOid },
            html: `<p><b>#${p.number} ${esc(p.title)}</b></p><pre class="dp-diff" style="white-space:pre-wrap;max-height:240px">${esc(p.body)}</pre><p class="small text-muted mt-2">Merging puts this on <b>main</b>. It does not release it. <a href="${esc(/^https:\/\//.test(p.url) ? p.url : '#')}" target="_blank" rel="noopener">See all changes on GitHub</a></p>` + verForm(p.title) }); },
        db_copy: () => { const d = S.db; ask({ title: 'Copy production to staging', action: 'db_copy', word: 'COPY TO STAGING', button: 'Copy to staging', danger: true,
            html: path(['Production', 'read only'], ['Staging', 'will be replaced']) + `<p class="small">Tickets, LMRs, assets and users on staging will be replaced. A backup is made first. The staging structure is kept: ${plural(d.create.length, 'table')} and ${plural(d.changes.length, 'change')} are added to the copy. Uploaded files are not copied.</p>`
                + (d.keep.length ? opt('checkbox', 'keep_content', '1', 'Keep staging settings and content', esc(d.keep.join(', ')), true) : '') + opt('checkbox', 'hide_email', '1', 'Hide real email addresses', 'So staging cannot email employees. Admin accounts keep theirs.', true) + opt('checkbox', 'keep_creds', '1', 'Do not copy the Credentials page', 'Production passwords stay in production.', true)
                + list('Start empty or rebuilt from production', d.reset) + (d.review.length ? `<ul class="dp-ck">${d.review.map(x => `<li class="block"><i class="bi bi-x-circle-fill"></i>${esc(x)}</li>`).join('')}</ul>` : '') }); },
        structure: () => { const d = S.db; ask({ title: 'Structure: staging and production', noAuth: true, noGo: true, html: (list('New tables on staging', d.create) + list('New columns, indexes and wider columns', d.changes) + list('Needs review', d.review) + list('Only in production', d.extra)).replace(/<details /g, '<details open ') || '<p>The structure is the same.</p>' }); },
        release: async b => {
            if (b.closest('.dropdown-menu')) toast('Checking the release…', 'info');          // nakasara na ang menu
            b.disabled = true; const old = b.innerHTML; b.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Checking';
            let r; try { r = await quiet('preflight'); } catch (e) { toast(e.message, 'danger'); return; } finally { b.disabled = false; b.innerHTML = old; }
            const li = (a, c, i) => a.map(x => `<li class="${c}"><i class="bi ${i}"></i><span>${esc(x)}</span></li>`).join('');
            ask({ title: 'Release to Production ' + r.slot, action: 'release', word: 'RELEASE', button: 'Release', noGo: r.block.length > 0, noAuth: r.block.length > 0, data: { sha: r.sha },
                check: d => !/^v\d{1,3}\.\d{1,3}$/.test((d.version || '').trim()) ? 'Enter a version like v2.01.' : r.warn.length && !d.ack ? 'Confirm the warnings first.' : '',
                html: path(['GitHub main', `<span class="dp-sha">${esc(r.sha.slice(0, 7))}</span> ${esc(r.subject)}`], ['Production ' + r.slot, 'standby, no users']) + `<ul class="dp-ck">${li(r.block, 'block', 'bi-x-circle-fill')}${li(r.warn, 'warn', 'bi-exclamation-triangle-fill')}${li(r.ok, 'ok', 'bi-check-circle-fill')}</ul>` + list('New tables', r.db.create) + list('New columns, indexes and wider columns', r.db.changes)
                    + (r.block.length ? '<p class="small mb-0">Fix the items in red, then try again.</p>' : `<p class="small text-muted">Users are not affected by this step. The production database is backed up first.</p>` + `<div class="row g-3 mb-3"><div class="col-md-6"><label class="form-label" for="dpVer">Version tag</label><input class="form-control" id="dpVer" name="version" value="${esc(r.version)}" maxlength="8" autocomplete="off" spellcheck="false"${r.tag ? ' readonly' : ''}><div class="form-text">${r.tag ? 'Set when the pull request was merged.' : 'Main has no tag yet. It is created when this goes live.'}</div></div><div class="col-md-6"><span class="form-label d-block">Tags already used</span><div class="dp-tags">${r.tags.length ? r.tags.slice(-8).reverse().map(t => `<span>${esc(t)}</span>`).join('') : 'None'}</div></div></div>` + (r.content.length ? opt('checkbox', 'copy_content', '1', 'Bring the staging content of these new tables', esc(r.content.join(', ')), true) : '') + (r.warn.length ? opt('checkbox', 'ack', '1', 'I have read the warnings', 'Continue anyway.', false) : '') + sched('release')) });
        },
        /* Quick fix: palitan lang ang mga file na nagbago, sa LIVE na production (walang switch, walang logout) */
        quickfix: async b => {
            if (S.pr && S.pr.number) { toast(`Merge pull request #${S.pr.number} first. Quick fix uses only what is merged on main, so it would not include that pull request.`, 'warning'); return; }
            if (b.closest('.dropdown-menu')) toast('Checking the quick fix…', 'info');
            b.disabled = true; const old = b.innerHTML; b.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Checking';
            let r; try { r = await quiet('quickfix_check'); } catch (e) { toast(e.message, 'danger'); return; } finally { b.disabled = false; b.innerHTML = old; }
            const li = (a, c, i) => a.map(x => `<li class="${c}"><i class="bi ${i}"></i><span>${esc(x)}</span></li>`).join('');
            const files = Object.entries(r.files || {}).map(([f, k]) => (k === 'A' ? 'new: ' : k === 'D' ? 'removed: ' : '') + f);
            const now1 = slot(S.slots.active).version || 'live version';
            ask({ title: `Quick fix ${r.version} to Production ${r.slot}`, action: 'quickfix', word: 'QUICK FIX', button: 'Apply fix', noGo: r.block.length > 0, noAuth: r.block.length > 0, data: { sha: r.sha },
                check: d => !/^v\d{1,3}\.\d{1,3}$/.test((d.version || '').trim()) ? 'Enter a version like v2.01.' : r.warn.length && !d.ack ? 'Confirm the warnings first.' : '',
                html: path(['GitHub main: ' + esc(r.version), `<span class="dp-sha">${esc(r.sha.slice(0, 7))}</span> ${esc(r.subject)}`], ['Production ' + r.slot, `live now: ${esc(now1)}, users stay`]) + `<ul class="dp-ck">${li(r.block, 'block', 'bi-x-circle-fill')}${li(r.warn, 'warn', 'bi-exclamation-triangle-fill')}${li(r.ok, 'ok', 'bi-check-circle-fill')}</ul>` + list('Files that change', files)
                    + (r.block.length ? '<p class="small mb-0">Fix the items in red, or use Release.</p>' : `<p class="small text-muted">For small fixes only. Only these files are replaced in the live production. Nobody is logged out and no message is shown. If the site test fails, the old files are put back.</p><div class="row g-3 mb-3"><div class="col-md-6"><label class="form-label" for="dpVer">Version tag</label><input class="form-control" id="dpVer" name="version" value="${esc(r.version)}" maxlength="8" autocomplete="off" spellcheck="false"${r.tag ? ' readonly' : ''}><div class="form-text">${r.tag ? 'Set when the pull request was merged.' : 'Created after the fix is live.'}</div></div><div class="col-md-6"><span class="form-label d-block">Tags already used</span><div class="dp-tags">${r.tags.length ? r.tags.slice(-8).reverse().map(t => `<span>${esc(t)}</span>`).join('') : 'None'}</div></div></div>` + (r.warn.length ? opt('checkbox', 'ack', '1', 'I have read the warnings', 'Continue anyway.', false) : '')) });
        },
        /* Iisang link (/Koppel-ITSM/): live = karaniwan ; iba = preview, sa browser na ito lang */
        open: b => {
            const go = '/ITSM/' + (b.dataset.portal === 'admin' ? 'admin' : 'user') + '/index.php';
            if (b.dataset.n === 's') { window.open('/Koppel-ITSM-staging' + go, '_blank', 'noopener'); return; }
            if (b.dataset.n === 'live') { document.cookie = 'ITSM_PREVIEW=; path=/Koppel-ITSM; max-age=0; SameSite=Lax'; window.open('/Koppel-ITSM' + go, '_blank', 'noopener'); return; }
            if (!ready()) { toast('The worker is off.', 'danger'); return; }
            H.preview(go);
        },
        preview: async go => {
            go = typeof go === 'string' ? go : '/ITSM/admin/index.php';
            const w = window.open('', '_blank');
            try { const r = await quiet('preview'); document.cookie = `ITSM_PREVIEW=${r.token}; path=/Koppel-ITSM; max-age=7200; SameSite=Lax`; if (w) w.location = '/Koppel-ITSM' + go; toast(`Production ${r.slot} is open in this browser only, for up to 2 hours. It uses the real production data. Open the live production to go back.`, 'info'); }
            catch (e) { if (w) w.close(); toast(e.message, 'danger'); }
        },
        switch: () => { const s = S.slots, v2 = slot(s.active).gradual; ask({ title: 'Switch users', action: 'switch', word: 'SWITCH', button: 'Switch', data: { slot: s.target },
            html: path(['Production ' + s.active, 'live now'], ['Production ' + s.target, esc(slot(s.target).version || 'new version')])
                + opt('radio', 'mode', 'gradual', 'Gradual', v2 ? 'New logins open the new version. People who are logged in finish their work, see a message, and move when they log in again.' : 'Not available for this release. The version that is live now (v1) cannot tell its users to log in again.', v2, !v2)
                + opt('radio', 'mode', 'now', 'Everyone now', 'Everyone has to log in again right away. Unsaved work in open pages can be lost.', !v2) + sched('switch') }); },
        sched_switch: () => { H.switch(); $('dpDoT').lastElementChild.textContent = 'Schedule the switch'; pickInput('[name=when][value=later]'); pickInput('[name=mode][value=now]'); },
        sched_release: async b => { await H.release(b); if (todo && todo.action === 'release' && $('dpRunAt')) { $('dpDoT').lastElementChild.textContent = 'Schedule the release'; pickInput('[name=when][value=later]'); } },
        sched_edit: () => { const c = S.schedule; if (!c) return; ask({ title: 'Change the schedule', action: 'reschedule', word: 'CHANGE', button: 'Save changes', data: { made_at: c.made_at },
            check: d => { const x = Date.parse((d.run_at || '') + ':00+08:00'); return isNaN(x) || x < now() + 120000 ? 'Choose a time at least 2 minutes from now.' : ''; },
            html: `<p class="small">${esc(c.version || '')} <span class="dp-sha">${esc(c.sha)}</span> stays the same. To use a different version, cancel the schedule and make a new one.</p><div class="row g-3"><div class="col-md-6"><label class="form-label" for="dpRunAt">Date and time (Asia/Manila)</label><input type="datetime-local" class="form-control" id="dpRunAt" name="run_at" min="${manila(now() + 300000)}" max="${manila(now() + 5184e6)}" value="${manila(c.run_at * 1000)}"><div class="form-text" id="dpRunTxt"></div></div>${nights()}
                <div class="col-md-6"><label class="form-label" for="dpMode">${c.kind === 'switch' ? 'How to move users' : 'After the release'}</label><select class="form-select" id="dpMode" name="mode">${c.kind === 'switch' ? `<option value="now"${c.mode === 'now' ? ' selected' : ''}>Everyone now</option>${slot(S.slots.active).gradual ? `<option value="gradual"${c.mode === 'gradual' ? ' selected' : ''}>Gradual</option>` : ''}` : afterOpts(c.mode)}</select></div></div>` });
            $('dpRunAt').dispatchEvent(new Event('input', { bubbles: true })); },
        sched_now: () => { const c = S.schedule; if (!c) return; ask({ title: 'Go live now', action: 'schedule_now', word: 'GO LIVE', button: 'Go live now', danger: true, data: { made_at: c.made_at },
            html: path(['Production ' + S.slots.active, 'live now'], ['Production ' + c.slot, esc(c.version || 'new version')]) + `<p class="small mb-0">This runs now instead of ${esc(whenY(c.run_at))}. ${c.mode === 'gradual' ? 'Users move when they log in again.' : 'Everyone has to log in again right away. Unsaved work in open pages can be lost.'}</p>` }); },
        sched_log: b => { shown = b.dataset.id; api({ do: 'job', id: shown }).then(r => { drawJob(r.job); modal('dpJob').show(); }).catch(x => toast(x.message, 'danger')); },
        sched_hide: b => { try { localStorage.setItem('dpSchedSeen', b.dataset.id); } catch (_) {} draw(); },
        transfer: () => { const s = S.slots, t = slot(s.target); ask({ title: 'Finish transfer', action: 'transfer', word: 'TRANSFER', button: 'Finish transfer',
            html: path(['Production ' + s.target, t.users === null ? '' : plural(t.users, 'active user')], ['Production ' + s.active, 'live']) + `<p class="small">Anyone still on Production ${s.target} has to log in again. After this, Production ${s.target} is free for the next release.</p>` }); },
        rollback: () => { const s = S.slots; ask({ title: 'Roll back', action: 'rollback', word: 'ROLL BACK', button: 'Roll back', danger: true,
            html: path(['Production ' + s.active, 'has the problem'], ['Production ' + s.target, esc(slot(s.target).version || 'previous version')]) + '<p class="small">The previous version becomes live again and everyone has to log in again. Data entered in the new version stays in the database.</p>' }); }
    };
    document.querySelector('.content').addEventListener('click', e => { const b = e.target.closest('[data-dp]'); if (b && !b.disabled && H[b.dataset.dp]) H[b.dataset.dp](b); });
    $('dpRefresh').addEventListener('click', async e => {
        const b = e.currentTarget, i = b.innerHTML; b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Refreshing';
        try { if (ready() && G.ok) await quiet('refresh'); else if (ready() && G.connected) await quiet('gh_check'); await load(); } catch (x) { toast(x.message, 'danger'); } finally { b.disabled = false; b.innerHTML = i; }
    });

    /* ---------- COMMIT ---------- */
    const F = $('dpCommitForm');
    let pushOnly = false, files = [];
    function openCommit(only) {
        pushOnly = only;
        const pr = S.pr && S.pr.number ? S.pr : null;
        files = only ? [] : (S.git.files || []);
        dirty = new Set(files.map(f => f.p));
        $('dpCommitT').lastElementChild.textContent = only ? 'Create pull request' : 'Commit and pull request';
        $('dpCommitGo').lastElementChild.textContent = only ? 'Push and create' : 'Commit and push';
        F.querySelector('.dp-files').classList.toggle('d-none', only);
        F.querySelector('.dp-commit').style.gridTemplateColumns = only ? '1fr' : '';
        ['dpType', 'dpScope', 'dpSubject', 'dpBody'].forEach(i => { $(i).disabled = only; });
        $('dpFormBox').firstElementChild.classList.toggle('d-none', only); $('dpFormBox').children[1].classList.toggle('d-none', only);
        const n = $('dpPrNote'), conf = (S.git.conflicts || []).length;
        n.className = 'dp-note' + (conf ? ' warn' : '');
        n.textContent = (pr ? `This will be added to pull request #${pr.number}.` : 'A new pull request will be created.') + (G.private === false ? ' The repository is public, so do not include names, emails or passwords.' : ' Do not include passwords.') + (conf ? ` ${plural(conf, 'file')} will conflict with GitHub, so it cannot be merged until they are fixed.` : '');
        if (pr && !F.elements.pr_summary.value) {
            F.elements.pr_title.value = pr.title;
            const sec = k => { const m = new RegExp('## ' + k + '\\n([\\s\\S]*?)(?=\\n## |$)').exec((pr.body || '').replace(/\r/g, '')); return m ? m[1].replace(/​/g, '').trim() : ''; };
            F.elements.pr_summary.value = sec('Summary') || pr.body; F.elements.pr_test.value = sec('How to test'); F.elements.pr_risk.value = sec('Risk and rollback'); const d = sec('Database changes'); F.elements.pr_db.value = d === 'None' ? '' : d;
        }
        if (!pr && !F.elements.pr_db.value && S.db && S.db.create) F.elements.pr_db.value = [S.db.create.length ? 'New tables: ' + S.db.create.join(', ') : '', S.db.changes.length ? 'Columns and indexes: ' + S.db.changes.join(', ') : ''].filter(Boolean).join('\n').slice(0, 2000);
        $('dpCommitErr').textContent = ''; $('dpFind').value = ''; back(); drawFiles();
        F.querySelectorAll('.is-invalid').forEach(x => x.classList.remove('is-invalid'));
        modal('dpCommit').show();
    }
    function drawFiles() {
        const q = $('dpFind').value.toLowerCase(), K = { added: 'A', deleted: 'D', modified: 'M', conflict: '!' };
        const l = files.filter(f => f.p.toLowerCase().includes(q));
        $('dpList').innerHTML = l.map(f => { const i = f.p.lastIndexOf('/'); return `<div class="dp-file"><input type="checkbox" class="form-check-input" data-f="${esc(f.p)}"${dirty.has(f.p) ? ' checked' : ''} aria-label="Include ${esc(f.p)}"><span class="dp-k ${esc(f.s)}" title="${esc(f.s)}">${K[f.s] || 'M'}</span><button type="button" data-diff="${esc(f.p)}" title="View changes">${esc(f.p.slice(i + 1))}<small>${esc(f.p.slice(0, Math.max(i, 0)))}</small></button><span class="dp-n"><b>+${esc(f.a)}</b> <i>-${esc(f.d)}</i></span></div>`; }).join('') || '<div class="text-center text-muted small py-4">No files.</div>';
        $('dpSel').textContent = `${dirty.size} of ${files.length} selected`;
        $('dpAll').checked = l.length > 0 && l.every(f => dirty.has(f.p)); $('dpAll').indeterminate = !$('dpAll').checked && l.some(f => dirty.has(f.p));
    }
    $('dpSuggest').addEventListener('click', () => {                    // pinupunan lang ang walang laman
        const put = (k, v) => { if (!F.elements[k].value.trim()) F.elements[k].value = v; };
        put('pr_test', '1. Log in to the user portal and the admin portal on staging.\n2. Create and view a ticket, an IT LMR and a Purchasing LMR.\n3. Print an LMR and open an attachment.\n4. Check that each department still sees the same requests.');
        put('pr_risk', 'Risk: everyone has to log in again after the switch.\nRollback: use Roll back in the Control Panel. Database changes only add, so the previous version still works and no data is removed.');
        F.elements.pr_test.focus();
    });
    $('dpFind').addEventListener('input', drawFiles);
    $('dpAll').addEventListener('change', e => { const q = $('dpFind').value.toLowerCase(); files.filter(f => f.p.toLowerCase().includes(q)).forEach(f => e.target.checked ? dirty.add(f.p) : dirty.delete(f.p)); drawFiles(); });
    $('dpList').addEventListener('change', e => { const f = e.target.dataset.f; if (f) { e.target.checked ? dirty.add(f) : dirty.delete(f); drawFiles(); } });
    function back() { $('dpDiffBox').classList.add('d-none'); $('dpFormBox').classList.remove('d-none'); }
    $('dpDiffBack').addEventListener('click', back);
    let diffFor = '';
    $('dpList').addEventListener('click', async e => {
        const b = e.target.closest('[data-diff]'); if (!b) return;
        const f = diffFor = b.dataset.diff;
        $('dpDiffBox').classList.remove('d-none'); $('dpFormBox').classList.add('d-none'); $('dpDiffName').textContent = f; $('dpDiff').textContent = 'Loading...';
        try { const r = await quiet('diff', { file: f }); if (diffFor !== f) return; $('dpDiff').innerHTML = (r.diff || 'No text changes.').split('\n').map(l => `<span class="${/^(\+\+\+|---|@@|diff|index)/.test(l) ? 'h' : l[0] === '+' ? 'a' : l[0] === '-' ? 'd' : ''}">${esc(l)}</span>`).join('\n') + (r.cut ? '\n...' : ''); }
        catch (x) { if (diffFor === f) $('dpDiff').textContent = x.message; }
    });
    function preview() { const t = $('dpType').value, s = $('dpScope').value.trim(), m = $('dpSubject').value.trim(); $('dpPreview').textContent = m ? `${t}${s ? '(' + s + ')' : ''}: ${m}` : ''; }
    ['dpType', 'dpScope', 'dpSubject'].forEach(i => $(i).addEventListener('input', preview));
    $('dpSubject').addEventListener('change', () => { const t = F.elements.pr_title; if (!t.value) t.value = $('dpSubject').value; });
    F.addEventListener('submit', async e => {
        e.preventDefault();
        const b = $('dpCommitGo'); if (b.disabled) return;
        back();
        $('dpCommitErr').textContent = '';
        let first = null;
        F.querySelectorAll('[required]').forEach(x => { const bad = !x.disabled && !x.value.trim(); x.classList.toggle('is-invalid', bad); if (bad && !first) first = x; });
        if (first) { first.focus(); $('dpCommitErr').textContent = 'Fill in the required fields.'; return; }
        if (!pushOnly && !dirty.size) { $('dpCommitErr').textContent = 'Select at least one file.'; return; }
        const data = Object.fromEntries(new FormData(F)); if (!pushOnly) data.files = JSON.stringify([...dirty]);
        b.disabled = true;
        try {
            const id = await run(pushOnly ? 'push' : 'commit', data);
            $('dpCommit').addEventListener('hidden.bs.modal', async () => { const j = await watch(id); if (j && j.status === 'done') { F.reset(); preview(); } }, { once: true });
            modal('dpCommit').hide();
        } catch (x) { $('dpCommitErr').textContent = x.message; } finally { b.disabled = false; }
    });

    load();
    const timer = setInterval(() => { if (!alive) return clearInterval(timer); if (!document.hidden) load(true); }, 8000);
})();
