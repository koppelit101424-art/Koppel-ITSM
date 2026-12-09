/*
 * ============================================================================
 *  INVENTORY GROUPS - row ng group + mga unit sa ilalim (Assets table)
 * ============================================================================
 *  ANO ITO : Sa Assets table, ang maraming unit ng iisang uri (hal. 12
 *            Keyboard na iba-iba ang brand / model / serial) ay iisang row:
 *              ▸ Keyboard   12 units · 3 models   Logitech, A4Tech +1 ...
 *            Pagpindot sa row -> lalabas sa ilalim ang bawat unit (tunay na
 *            row ng table, pareho ang columns, may QR / Code / Serial).
 *            Ang item na walang group ay normal na row pa rin.
 *
 *            1. Buod ng group (bilang, brand, qty, status...) mula sa mga unit
 *            2. Bukas / sara (click sa row, Enter / Space sa ▸)
 *            3. Search: kapag tugma ang serial / code ng isang unit sa loob,
 *               bukas ang group at iyon lang ang unit na nakikita
 *            4. Checkbox ng group = piliin lahat ng unit nito (bulk bar)
 *            5. Helpers para sa ibang script:
 *                 invUnits(opts)      -> lahat ng UNIT na <tr> (hindi group)
 *                 invEntryOf(tr)      -> row ng table ng unit (group o sarili)
 *                 invRemoveUnits(ids) -> alisin ang mga nabura
 *                 invGroups.addItems(response ng ?ajax=save_items)
 *
 *  GAMIT   : <script src="../assets/js/inventory_groups.js"></script>
 *            PAGKATAPOS ng table at ng <template class="inv-grp-units">, at
 *            BAGO ang inv_js.php (dapat buo ang buod bago ang DataTable).
 *
 *  DATA    : <tr class="inv-grp-row" data-group-id> (inventory_group_row_html)
 *            <template class="inv-grp-units" data-group-id> (mga unit)
 *            data-* ng bawat unit (inventory_row_html)
 *
 *  OUTPUT  : Walang return; window.invUnits, invEntryOf, invRemoveUnits,
 *            invGroups.
 * ============================================================================
 */
(function () {
    'use strict';
    var tableEl = document.getElementById('inventoryTable');
    if (!tableEl) return;

    var units = {};     // group_id -> [<tr> ng unit]
    var grpTr = {};     // group_id -> <tr> ng group
    var userOpen = {};  // group_id -> true (binuksan ng user; para pagkatapos ng search)
    var api = null;     // DataTable (pagka-init)

    function esc(v) {
        return String(v == null ? '' : v).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function cap(k) { return k.charAt(0).toUpperCase() + k.slice(1); }
    function plural(n, one, many) { return n + ' ' + (n === 1 ? one : (many || one + 's')); }
    function hasSerial(s) { s = String(s || '').trim(); return s !== '' && !/^(n\/?a|n\.a\.?|none|null|nil|-{1,3}|no serial)$/i.test(s); }
    function isoOf(mdY) { var m = /^(\d{2})-(\d{2})-(\d{4})$/.exec(mdY || ''); return m ? m[3] + '-' + m[1] + '-' + m[2] : ''; }

    // Mga natatanging value (hindi case-sensitive), ayon sa dami
    function distinct(list) {
        var map = {};
        list.forEach(function (v) {
            v = String(v || '').trim();
            if (!v) return;
            var k = v.toLowerCase();
            (map[k] = map[k] || { v: v, n: 0 }).n++;
        });
        return Object.keys(map).map(function (k) { return map[k]; }).sort(function (a, b) { return b.n - a.n || a.v.localeCompare(b.v); });
    }
    // "HP, Epson +3"
    function shortList(d, max) {
        if (!d.length) return '';
        max = max || 2;
        return d.slice(0, max).map(function (x) { return x.v; }).join(', ') + (d.length > max ? ' +' + (d.length - max) : '');
    }

    /*
     * ------------------------------------------------------------------------
     *  summarize() - buod ng mga unit ng isang group
     * ------------------------------------------------------------------------
     */
    function summarize(list) {
        var s = { n: list.length, qty: 0, stock: 0, use: 0, consumed: 0, attention: 0, other: 0, serials: 0, maxId: 0, latest: '', latestTxt: '', index: [] };
        list.forEach(function (u) {
            var d = u.dataset;
            s.qty += parseInt(d.qty, 10) || 0;
            // data-state (asset_ledger.php): stock | deployed | borrowed | installed | repair | missing | unknown | ...
            var st = d.state || '';
            if (d.status === 'In Stock') s.stock++;
            else if (d.status === 'Consumed') s.consumed++;
            else if (!st || st === 'use' || st === 'deployed' || st === 'borrowed' || st === 'installed') s.use++;
            else if (st === 'repair' || st === 'missing' || st === 'unknown') s.attention++;
            else s.other++;
            if (hasSerial(d.serial)) s.serials++;
            s.maxId = Math.max(s.maxId, parseInt(d.itemId, 10) || 0);
            var iso = isoOf(d.received);
            if (iso > s.latest) { s.latest = iso; s.latestTxt = d.received; }
            s.index.push(d.code, d.serial, d.brand, d.model, d.desc, d.condition, d.itemId);
        });
        s.brands = distinct(list.map(function (u) { return u.dataset.brand; }));
        s.models = distinct(list.map(function (u) { return u.dataset.model; }));
        s.conds  = distinct(list.map(function (u) { return u.dataset.condition; }));
        s.descs  = distinct(list.map(function (u) { return u.dataset.desc; }));
        s.codes  = list.map(function (u) { return u.dataset.code; }).filter(Boolean);
        return s;
    }

    var MUTED = '<span class="inv-muted">—</span>';
    function countsLabel(d) { return d.length === 1 ? esc(d[0].v) : d.map(function (x) { return esc(x.v) + ' <span class="inv-muted">×' + x.n + '</span>'; }).join(' · '); }

    /*
     * ------------------------------------------------------------------------
     *  render() - punuin ang mga cell ng row ng group
     * ------------------------------------------------------------------------
     */
    function render(gid) {
        var tr = grpTr[gid];
        if (!tr) return;
        var s = summarize(units[gid] || []);
        var c = tr.cells;
        var type = tr.dataset.gType || '';
        var badge = '<span class="inv-grp-badge" title="' + plural(s.n, 'unit') + '">' + s.n + '</span>';
        var brandTxt  = shortList(s.brands) || '';
        var modelTxt  = s.models.length === 1 ? s.models[0].v : plural(s.models.length, 'model');
        var serialTxt = s.serials ? plural(s.serials, 'serial') : '';
        var condHtml  = s.conds.length ? countsLabel(s.conds) : MUTED;

        // data-* na pang-sort (inventory_table.js: g + pangalan)
        tr.dataset.gItemId = s.maxId;
        tr.dataset.gCode = s.codes[0] || '';
        tr.dataset.gBrand = brandTxt;
        tr.dataset.gModel = modelTxt;
        tr.dataset.gSerial = serialTxt;
        tr.dataset.gDesc = shortList(s.descs, 1);
        tr.dataset.gCondition = s.conds.map(function (x) { return x.v; }).join(', ');

        c[1].innerHTML = badge;
        c[1].setAttribute('data-order', s.maxId);
        c[2].innerHTML = badge;
        c[3].innerHTML = '<span class="inv-muted">' + esc(plural(s.codes.length, 'code')) + '</span>';

        tr.querySelector('.inv-grp-meta').textContent = plural(s.n, 'unit') + (s.models.length > 1 ? ' · ' + plural(s.models.length, 'model') : '');
        tr.querySelector('.inv-grp-index').textContent = s.index.join(' ');
        var toggle = tr.querySelector('.inv-grp-toggle');
        if (toggle) toggle.setAttribute('aria-label', 'Show ' + plural(s.n, 'unit') + ' of ' + (tr.dataset.gName || ''));

        c[5].setAttribute('data-order', brandTxt);
        c[5].innerHTML =
              '<span class="inv-v inv-v-brand">' + (brandTxt ? esc(brandTxt) : MUTED) + '</span>'
            + '<span class="inv-v inv-v-model">' + esc(modelTxt) + '</span>'
            + '<span class="inv-v inv-v-serial">' + (serialTxt ? esc(serialTxt) : MUTED) + '</span>'
            + '<span class="inv-v inv-v-desc">' + (s.descs.length ? esc(shortList(s.descs, 1)) : MUTED) + '</span>'
            + '<span class="inv-v inv-v-type">' + esc(type) + '</span>'
            + '<span class="inv-v inv-v-condition">' + condHtml + '</span>';
        c[6].innerHTML = brandTxt ? esc(brandTxt) : MUTED;
        c[7].innerHTML = esc(modelTxt);
        c[8].innerHTML = serialTxt ? esc(serialTxt) : MUTED;
        c[9].textContent = s.qty;
        c[10].textContent = s.latestTxt;
        c[10].setAttribute('data-order', s.latest);
        c[11].innerHTML = '<span class="inv-grp-status">'
            + (s.stock ? '<span class="inv-pill inv-pill-stock">' + s.stock + ' in stock</span>' : '')
            + (s.use ? '<span class="inv-pill inv-pill-use">' + s.use + ' in use</span>' : '')
            + (s.consumed ? '<span class="inv-pill inv-pill-consumed">' + s.consumed + ' consumed</span>' : '')
            + (s.attention ? '<span class="inv-pill inv-pill-missing" title="In repair, missing or no record">' + s.attention + ' need attention</span>' : '')
            + (s.other ? '<span class="inv-pill inv-pill-retired" title="Retired, disposed or archived">' + s.other + ' retired</span>' : '')
            + '</span>';
        c[12].innerHTML = condHtml;
    }

    function adopt(tr, gid) {
        tr.classList.add('inv-unit-row');
        tr.dataset.groupId = gid;
        return tr;
    }

    // 1. Basahin ang mga <template> at buuin ang buod (bago ang DataTable)
    Array.prototype.forEach.call(tableEl.querySelectorAll('tbody tr.inv-grp-row'), function (tr) {
        grpTr[tr.dataset.groupId] = tr;
    });
    Array.prototype.forEach.call(document.querySelectorAll('template.inv-grp-units'), function (tpl) {
        var gid = tpl.dataset.groupId;
        units[gid] = Array.prototype.filter.call(tpl.content.children, function (n) { return n.tagName === 'TR'; })
            .map(function (tr) { return adopt(document.importNode(tr, true), gid); });
        tpl.remove();
    });
    Object.keys(grpTr).forEach(function (gid) { units[gid] = units[gid] || []; render(gid); });

    // =====================================================================
    //  SEARCH: aling unit ng group ang tugma sa tina-type
    // =====================================================================
    function words() {
        var t = api ? String(api.search() || '') : '';
        return t.toLowerCase().split(/\s+/).filter(Boolean);
    }
    function hay(u) {
        if (u._hay == null) {
            var d = u.dataset;
            u._hay = [d.code, d.serial, d.brand, d.model, d.desc, d.name, d.type, d.condition, d.status, d.itemId, d.received]
                .join(' ').toLowerCase();
        }
        return u._hay;
    }
    // Mga unit na tugma; kapag walang tugma isa-isa (hal. pangalan ng group
    // ang tinamaan), lahat
    function matching(gid, w) {
        var list = units[gid] || [];
        if (!w.length) return list;
        var m = list.filter(function (u) { return w.every(function (x) { return hay(u).indexOf(x) !== -1; }); });
        return m.length ? m : list;
    }

    // =====================================================================
    //  BUKAS / SARA
    // =====================================================================
    function shown(gid) { return !!(api && grpTr[gid] && api.row(grpTr[gid]).child.isShown()); }

    function setOpen(gid, on) {
        var tr = grpTr[gid];
        if (!api || !tr) return;
        var row = api.row(tr);
        if (!row.length) return;
        if (on) {
            row.child(units[gid] || []);
            row.child.show();
        } else if (row.child.isShown()) {
            row.child.hide();
        }
        tr.classList.toggle('inv-grp-open', on);
        var b = tr.querySelector('.inv-grp-toggle');
        if (b) b.setAttribute('aria-expanded', on ? 'true' : 'false');
    }

    function toggle(gid) {
        var on = !shown(gid);
        if (on) userOpen[gid] = true; else delete userOpen[gid];
        setOpen(gid, on);
        if (on) applyFilter();
    }

    // Pagkatapos ng bawat draw: search -> bukas ang tugma at iyon lang ang unit
    function applyFilter() {
        if (!api) return;
        var w = words();
        api.rows({ page: 'current' }).nodes().each(function (tr) {
            if (!tr.classList.contains('inv-grp-row')) return;
            var gid = tr.dataset.groupId;
            var keep = matching(gid, w);
            (units[gid] || []).forEach(function (u) { u.classList.toggle('inv-unit-hidden', keep.indexOf(u) === -1); });
            setOpen(gid, w.length ? true : !!userOpen[gid]);
        });
    }

    // =====================================================================
    //  HELPERS PARA SA IBANG SCRIPT
    // =====================================================================
    /*
     * invUnits(opts) -> lahat ng unit na <tr>, sa pagkakasunod ng table.
     * opts = gaya ng DataTables rows() (hal. { search: 'applied', order: 'applied' }).
     * Kapag search: 'applied', ang tugmang unit lang sa loob ng group.
     */
    window.invUnits = function (opts) {
        var t = api || window.inventoryTable;
        if (!t) return [];
        opts = opts || {};
        var w = opts.search === 'applied' ? words() : [];
        var out = [];
        t.rows(opts).nodes().each(function (tr) {
            if (tr.classList.contains('inv-grp-row')) out.push.apply(out, matching(tr.dataset.groupId, w));
            else out.push(tr);
        });
        return out;
    };

    // Row ng table ng isang unit: ang row ng group nito, o ang sarili
    window.invEntryOf = function (tr) {
        var gid = tr && tr.classList.contains('inv-unit-row') ? tr.dataset.groupId : null;
        return gid && grpTr[gid] ? grpTr[gid] : tr;
    };

    // Buksan ang group ng unit (hal. ?view_item, ‹ › ng details)
    window.invRevealUnit = function (tr) {
        var gid = tr && tr.classList.contains('inv-unit-row') ? tr.dataset.groupId : null;
        if (gid && !shown(gid)) { userOpen[gid] = true; setOpen(gid, true); }
    };

    function refreshGroup(gid) {
        if (!grpTr[gid]) return;
        if (!(units[gid] || []).length) {               // wala nang unit: alisin ang group
            if (api) api.row(grpTr[gid]).remove();
            delete grpTr[gid]; delete units[gid]; delete userOpen[gid];
            return;
        }
        render(gid);
        if (api) {
            api.row(grpTr[gid]).invalidate('dom');
            if (shown(gid)) setOpen(gid, true);          // palitan ang listahan ng unit
        }
    }

    // Alisin ang mga nabura (group man o mag-isa)
    window.invRemoveUnits = function (ids) {
        var gone = {};
        (ids || []).forEach(function (id) { gone[String(id)] = true; });
        Object.keys(units).forEach(function (gid) {
            var before = units[gid].length;
            units[gid] = units[gid].filter(function (u) { return !gone[String(u.dataset.itemId)]; });
            if (units[gid].length !== before) refreshGroup(gid);
        });
        if (api) {
            api.rows(function (idx, d, node) { return !node.classList.contains('inv-grp-row') && gone[String(node.dataset.itemId)]; }).remove();
            api.draw(false);
        }
    };

    function parseRow(html) {
        var holder = document.createElement('tbody');
        holder.innerHTML = html || '';
        return holder.querySelector('tr');
    }

    /*
     * invGroups.addItems(data) - sagot ng ?ajax=save_items
     *   may group -> idagdag ang mga unit sa group (o bagong row ng group), bukas
     *   walang group -> bagong row (inventory_table.js: "inventory:item-added")
     */
    /*
     * TAB (all_assets.php: window.INV_KIND = equipment | consumables | all)
     *   kindMismatch(tr) -> true kapag ang row ay hindi bagay sa tab na bukas
     *   kindNote()       -> toast kung saang tab makikita ang item
     */
    function kindMismatch(tr) {
        var k = window.INV_KIND;
        if (!tr || !k || k === 'all' || !tr.dataset.tracking) return false;
        var cons = tr.dataset.tracking === 'consumable';
        return k === 'equipment' ? cons : !cons;
    }
    function kindNote(n) {
        var where = window.INV_KIND === 'equipment' ? 'Consumables' : 'Equipment';
        if (window.showToast) showToast((n > 1 ? n + ' items are' : 'This item is') + ' now in the ' + where + ' tab.', 'info');
    }

    function addItems(data) {
        var items = (data && data.items) || [];
        var first = items.length ? parseRow(items[0].row_html) : null;
        if (kindMismatch(first)) { kindNote(items.length); return; }   // na-save, pero nasa kabilang tab
        if (!data.group) {
            items.forEach(function (it) {
                document.dispatchEvent(new CustomEvent('inventory:item-added', { detail: { rowHtml: it.row_html } }));
            });
            return;
        }
        var gid = String(data.group.group_id);
        var fresh = items.map(function (it) { return parseRow(it.row_html); }).filter(Boolean)
            .map(function (tr) { tr.classList.add('inv-row-new'); return adopt(tr, gid); });

        if (!grpTr[gid]) {
            var tr = parseRow(data.group.row_html);
            if (!tr) return;
            grpTr[gid] = tr;
            units[gid] = fresh;
            render(gid);
            if (api) { api.row.add(tr).draw(); api.page('first').draw('page'); }
            tr.classList.add('inv-row-new');
        } else {
            units[gid] = fresh.concat(units[gid]);
            refreshGroup(gid);
            if (api) api.draw(false);
            grpTr[gid].classList.remove('inv-row-new');
            void grpTr[gid].offsetWidth;
            grpTr[gid].classList.add('inv-row-new');
        }
        userOpen[gid] = true;
        setOpen(gid, true);
        applyFilter();
    }

    window.invGroups = {
        addItems: addItems,
        refresh: refreshGroup,
        toggle: toggle,
        unitsOf: function (gid) { return (units[gid] || []).slice(); },
        groupRow: function (gid) { return grpTr[gid] || null; },
        list: function () { return Object.keys(grpTr); }
    };

    /*
     * invLive.apply(doc) - bagong HTML ng page (live_tables.js): row lang na bago,
     * nagbago o nabura ang ginagalaw; hindi lumilipat ng page at hindi nagbubukas ng group
     */
    function liveSig(tr) {
        var o = {};
        Array.prototype.forEach.call(tr.attributes, function (a) { if (a.name.indexOf('data-') === 0) o[a.name] = a.value; });
        delete o['data-dt-row'];
        return JSON.stringify(o);
    }
    window.invLive = {
        apply: function (doc) {
            if (!api) return;
            var src = doc.getElementById('inventoryTable');
            if (!src) return;
            var now = {}, fresh = {}, grpSrc = {}, flash = [], dirty = {};
            window.invUnits({}).forEach(function (tr) { now[tr.dataset.itemId] = tr; });
            Array.prototype.forEach.call(src.querySelectorAll('tbody tr'), function (tr) {
                if (tr.classList.contains('inv-grp-row')) grpSrc[tr.dataset.groupId] = tr;
                else if (tr.dataset.itemId) fresh[tr.dataset.itemId] = tr;
            });
            Array.prototype.forEach.call(doc.querySelectorAll('template.inv-grp-units'), function (tpl) {
                Array.prototype.forEach.call(tpl.content.children, function (tr) { if (tr.dataset && tr.dataset.itemId) { tr.dataset.groupId = tpl.dataset.groupId; fresh[tr.dataset.itemId] = tr; } });
            });
            var gone = Object.keys(now).filter(function (id) { return !fresh[id]; });
            if (gone.length) window.invRemoveUnits(gone);
            Object.keys(fresh).forEach(function (id) {
                var f = fresh[id], old = now[id];
                if (old) {
                    if (liveSig(old) !== liveSig(f)) document.dispatchEvent(new CustomEvent('inventory:item-updated', { detail: { itemId: id, rowHtml: f.outerHTML } }));
                    return;
                }
                var gid = f.dataset.groupId, tr = document.importNode(f, true);
                if (gid && (grpTr[gid] || grpSrc[gid])) {
                    adopt(tr, gid);
                    if (!grpTr[gid]) {                                  // bagong group
                        grpTr[gid] = document.importNode(grpSrc[gid], true);
                        units[gid] = [];
                        api.row.add(grpTr[gid]);
                    }
                    units[gid] = [tr].concat(units[gid]);
                    dirty[gid] = true;
                    flash.push(grpTr[gid]);
                } else api.row.add(tr);
                flash.push(tr);
            });
            Object.keys(dirty).forEach(refreshGroup);
            if (flash.length) api.draw(false);
            flash.forEach(function (tr) { tr.classList.remove('inv-row-new'); void tr.offsetWidth; tr.classList.add('inv-row-new'); });
        }
    };

    // =====================================================================
    //  PAGKA-INIT NG DATATABLE (inv_js.php)
    // =====================================================================
    jQuery(tableEl).one('init.dt', function () {
        api = jQuery(tableEl).DataTable();
        api.on('draw', applyFilter);
        applyFilter();
    });

    // Click sa row ng group = bukas / sara (hindi sa checkbox / + button)
    tableEl.addEventListener('click', function (e) {
        var tr = e.target.closest('tr.inv-grp-row');
        if (!tr || e.target.closest('.inv-check-cell, .inv-grp-add, a, input, select')) return;
        e.preventDefault();
        toggle(tr.dataset.groupId);
    });
    tableEl.addEventListener('keydown', function (e) {
        var b = e.target.closest('.inv-grp-toggle');
        if (b && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); toggle(b.closest('tr').dataset.groupId); }
    });

    // "+" sa row ng group: Add Item pop-up na naka-set na sa group na ito
    tableEl.addEventListener('click', function (e) {
        var b = e.target.closest('.inv-grp-add');
        if (!b) return;
        e.preventDefault();
        e.stopPropagation();
        var tr = b.closest('tr.inv-grp-row');
        document.dispatchEvent(new CustomEvent('inventory:add-to-group', { detail: {
            groupId: tr.dataset.groupId, name: tr.dataset.gName, typeId: tr.dataset.gTypeId } }));
    });

    // Checkbox ng group: piliin / alisin ang LAHAT ng unit nito
    tableEl.addEventListener('change', function (e) {
        if (!e.target.classList.contains('inv-grp-check')) return;
        var gid = e.target.closest('tr').dataset.groupId;
        var ids = (units[gid] || []).map(function (u) { return String(u.dataset.itemId); });
        if (window.invBulk) window.invBulk.set(ids, e.target.checked);
    });
    // Tugma ang checkbox ng group sa napili (galing sa inventory_bulk.js)
    document.addEventListener('inventory:selection', function (e) {
        var sel = (e.detail && e.detail.selected) || new Set();
        Object.keys(grpTr).forEach(function (gid) {
            var box = grpTr[gid].querySelector('.inv-grp-check');
            if (!box) return;
            var list = units[gid] || [];
            var n = list.filter(function (u) { return sel.has(String(u.dataset.itemId)); }).length;
            box.checked = list.length > 0 && n === list.length;
            box.indeterminate = n > 0 && n < list.length;
            grpTr[gid].classList.toggle('inv-row-selected', box.checked);
        });
    });

    // Na-edit na unit (inventory_table.js ang nagpapalit ng row): i-update ang buod
    document.addEventListener('inventory:item-updated', function (e) {
        var id = String((e.detail || {}).itemId);
        // Napalitan ang type (hal. naging Consumables): alisin sa tab na ito
        if (kindMismatch(parseRow((e.detail || {}).rowHtml))) {
            setTimeout(function () { if (window.invRemoveUnits) window.invRemoveUnits([id]); kindNote(1); }, 0);
            return;
        }
        setTimeout(function () {
            Object.keys(units).forEach(function (gid) {
                var u = units[gid].filter(function (x) { return String(x.dataset.itemId) === id; })[0];
                if (u) { u._hay = null; refreshGroup(gid); if (api) api.draw(false); }
            });
        }, 0);
    });
})();
